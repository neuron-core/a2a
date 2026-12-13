# Database task store

The server reads and writes tasks through `NeuronCore\A2A\Contract\TaskRepositoryInterface`. This store keeps the tasks of every agent in one table, through Laravel's query builder. It works with MySQL, MariaDB, PostgreSQL and SQLite.

What the contract asks for, and how this store does it:

- **`save()` never changes a finished task.** It returns `false` when the stored copy is already in a final state (e.g. the client canceled it while the agent was still working). The check and the write run in one transaction, with the row locked, because several PHP workers share the table.
- **Each caller only sees its own tasks, of the agent it calls.** The constructor takes the scope, e.g. `['agent' => 'support', 'owner' => '42']`. `find()`, `list()` and `save()` only touch tasks that match it, and a new task is stored with it. An empty scope sees every task: only queued jobs use it, to update the task they were given.
- **`list()` filters, sorts newest first and pages.** `sort_key` holds the status time in UTC (fixed width, so text order is time order) followed by the task id. The page token is the `sort_key` of the last task returned, so tasks saved in the meantime never shift the next page.
- **The task is stored as JSON text, not in a `json` column.** `Json::encode()` and `Json::decode()` keep it lossless (an empty `{}` stays an object). A `json` column may rewrite numbers and key order.

## Migration

`php artisan make:migration create_a2a_tasks_table`, then:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('a2a_tasks', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('agent');
            $table->string('owner');
            $table->string('context_id')->index();
            $table->string('state', 32);
            $table->string('sort_key');
            $table->longText('payload');

            $table->index(['agent', 'owner', 'sort_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('a2a_tasks');
    }
};
```

## Repository

`app/A2A/DatabaseTaskRepository.php`:

```php
<?php

namespace App\A2A;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NeuronCore\A2A\Contract\TaskRepositoryInterface;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Exception\InvalidParamsException;
use NeuronCore\A2A\Model\Request\ListTasksRequest;
use NeuronCore\A2A\Model\Response\ListTasksResponse;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Support\Json;

class DatabaseTaskRepository implements TaskRepositoryInterface
{
    /**
     * @param  array<string, string>  $scope  The agent and the caller, e.g. ['agent' => 'support', 'owner' => '42']:
     *                                        only tasks that match them are found, listed, created and updated.
     */
    public function __construct(
        protected array $scope,
    ) {}

    /**
     * The scope is written once, when the task is created: a queued job that saves it later keeps it.
     */
    public function save(Task $task): bool
    {
        return DB::transaction(function () use ($task): bool {
            $stored = $this->lockedRow($task->id);

            if ($stored !== null && TaskState::from($stored->state)->isTerminal()) {
                return false;
            }

            $row = [
                'context_id' => $task->contextId,
                'state' => $task->status->state->value,
                'sort_key' => $this->sortKey($task),
                'payload' => Json::encode($task->toArray()),
            ];

            if ($stored === null) {
                DB::table('a2a_tasks')->insert(['id' => $task->id] + $this->scope + $row);
            } else {
                DB::table('a2a_tasks')->where('id', $task->id)->update($row);
            }

            return true;
        }, attempts: 3);
    }

    public function find(string $taskId): ?Task
    {
        $payload = $this->visibleTasks()->where('id', $taskId)->value('payload');

        return $payload === null ? null : Task::fromArray(Json::decode($payload));
    }

    public function list(ListTasksRequest $request): ListTasksResponse
    {
        $query = $this->visibleTasks()
            ->when($request->contextId !== null, fn (Builder $query) => $query->where('context_id', $request->contextId))
            ->when($request->status !== null, fn (Builder $query) => $query->where('state', $request->status->value))
            ->when($request->statusTimestampAfter !== null, fn (Builder $query) => $query->where('sort_key', '>=', $this->utc($request->statusTimestampAfter)));

        $totalSize = (clone $query)->count();
        $pageSize = (int) $request->pageSize;

        $rows = $query
            ->when($request->pageToken !== null, fn (Builder $query) => $query->where('sort_key', '<', $this->cursor($request->pageToken)))
            ->orderByDesc('sort_key')
            ->limit($pageSize + 1)
            ->get(['sort_key', 'payload']);

        $page = $rows->take($pageSize);

        return new ListTasksResponse(
            tasks: $page->map(fn (object $row): Task => Task::fromArray(Json::decode($row->payload)))->all(),
            nextPageToken: $rows->count() > $pageSize ? base64_encode($page->last()->sort_key) : '',
            pageSize: $pageSize,
            totalSize: $totalSize,
        );
    }

    public function generateTaskId(): string
    {
        return (string) Str::uuid();
    }

    public function generateContextId(): string
    {
        return (string) Str::uuid();
    }

    protected function visibleTasks(): Builder
    {
        return DB::table('a2a_tasks')->where($this->scope);
    }

    /**
     * Only an existing row is locked: on MySQL, locking a row that does not exist yet locks the gap
     * where it would go, and two new tasks in the same gap then deadlock.
     */
    protected function lockedRow(string $taskId): ?object
    {
        $query = $this->visibleTasks()->where('id', $taskId);

        return $query->exists() ? $query->lockForUpdate()->first() : null;
    }

    protected function sortKey(Task $task): string
    {
        return $this->utc($task->status->timestamp ?? '@0').' '.$task->id;
    }

    protected function utc(string $timestamp): string
    {
        return (new \DateTimeImmutable($timestamp))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u');
    }

    /**
     * The server answers an unreadable page token with an "invalid params" error.
     */
    protected function cursor(string $pageToken): string
    {
        $cursor = base64_decode($pageToken, true);

        if ($cursor === false || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6} .+\z/s', $cursor) !== 1) {
            throw new InvalidParamsException("Field 'pageToken' is not a valid page token.");
        }

        return $cursor;
    }
}
```

## Notes

- **SQLite** (Laravel's default database) has no row locks, and Laravel opens its transactions as `DEFERRED`: two workers saving at once then fail with "database is locked" instead of waiting. With PHP 8.4 or newer and `laravel/framework` 12.26 or newer, set `'transaction_mode' => 'IMMEDIATE'` on the `sqlite` connection in `config/database.php` (add the key if your config file is older and lacks it), so a writer waits for the lock. Older versions ignore that key: there, and for many concurrent streams anyway, use MySQL, MariaDB or PostgreSQL.
- **MySQL and MariaDB** compare text ignoring letter case and trailing spaces by default. With numeric user ids or UUIDs as owners this does not matter. If owners are other strings, pass them in one canonical form (e.g. lowercase, trimmed).
- The server validates `pageSize` (1 to 100, default 50) and trims history and artifacts before it answers: the store returns whole tasks.
- Old tasks are never deleted. To prune them, delete rows by `sort_key` (it starts with the status time), e.g. from a scheduled command.
