# Database task store

The server reads and writes tasks through `NeuronCore\A2A\Contract\TaskRepositoryInterface`. This store keeps the tasks of every agent in one table, through Doctrine DBAL. It works with MySQL, MariaDB, PostgreSQL and SQLite.

What the contract asks for, and how this store does it:

- **`save()` never changes a finished task.** It returns `false` when the stored copy is already in a final state (e.g. the client canceled it while the agent was still working). The check and the write are one `UPDATE ... WHERE state NOT IN (final states)`: the database runs it as one step, so a task that another worker finished meanwhile is never overwritten. No transaction, no lock and no retry are needed.
- **`claim()` lets only one answer resume a task that waits for the client.** When the client answers a task in `INPUT_REQUIRED` or `AUTH_REQUIRED`, the server stores it as `WORKING` with `claim()`. Its `UPDATE` only matches while the row still has the status the server read (same `state` and `sort_key`), so of two answers sent at the same moment only one runs the agent, and the other gets error -32004.
- **Each caller only sees its own tasks, of the agent it calls.** The constructor takes the scope, e.g. `['agent' => 'support', 'owner' => 'client-a']`. `find()`, `list()` and `save()` only touch tasks that match it, and a new task is stored with it. An empty scope sees every task: only queued jobs use it, to update the task they were given.
- **`list()` filters, sorts newest first and pages.** `sort_key` holds the status time in UTC (fixed width, so text order is time order) followed by the task id. The page token is the `sort_key` of the last task returned, so tasks saved in the meantime never shift the next page.
- **The task is stored as JSON text, not in a `json` column.** `Json::encode()` and `Json::decode()` keep it lossless (an empty `{}` stays an object). A `json` column may rewrite numbers and key order.

## Doctrine

If the app has no Doctrine yet: `composer require symfony/orm-pack`. Its recipe sets `DATABASE_URL` in `.env` to a PostgreSQL in Docker (`compose.yaml`), reachable only through the Symfony CLI (`symfony console ...`) once `docker compose up -d` runs. Point `DATABASE_URL` at the app's database instead, in `.env.local`. For a quick start with SQLite, uncomment the SQLite line of `.env` and comment out the `postgresql://` line below it: the last `DATABASE_URL` line wins. SQLite needs PHP's `pdo_sqlite` extension (`php -m | grep pdo_sqlite`).

## Table

The table is described by an entity, so that `doctrine:migrations:diff` creates it and never drops it: Doctrine's migrations drop every table that no entity describes. `src/Entity/A2ATask.php`:

```php
<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Describes the a2a_tasks table. App\A2A\DatabaseTaskRepository reads and writes its rows with DBAL:
 * never load it through the EntityManager.
 */
#[ORM\Entity]
#[ORM\Table(name: 'a2a_tasks')]
#[ORM\Index(columns: ['context_id'])]
#[ORM\Index(columns: ['agent', 'owner', 'sort_key'])]
class A2ATask
{
    #[ORM\Id]
    #[ORM\Column(length: 255)]
    protected string $id;

    #[ORM\Column(length: 255)]
    protected string $agent;

    #[ORM\Column(length: 255)]
    protected string $owner;

    #[ORM\Column(length: 255)]
    protected string $contextId;

    #[ORM\Column(length: 32)]
    protected string $state;

    #[ORM\Column(length: 255)]
    protected string $sortKey;

    #[ORM\Column(type: Types::TEXT)]
    protected string $payload;
}
```

Then generate the migration, check that it only creates `a2a_tasks` (and `messenger_messages` if the app uses Messenger's Doctrine transport: keep it, the queued work needs it), and run it:

```bash
php bin/console doctrine:migrations:diff
php bin/console doctrine:migrations:migrate
```

For the tests, the test database needs the table too. The test environment ignores `.env.local`: put its `DATABASE_URL` in `.env.test` (or `.env.test.local`). Then, with MySQL, MariaDB or PostgreSQL, `php bin/console --env=test doctrine:database:create`, and for every database `php bin/console --env=test doctrine:migrations:migrate -n`.

## Repository

`src/A2A/DatabaseTaskRepository.php`:

```php
<?php

namespace App\A2A;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use NeuronCore\A2A\Contract\TaskRepositoryInterface;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Exception\InvalidParamsException;
use NeuronCore\A2A\Model\Request\ListTasksRequest;
use NeuronCore\A2A\Model\Response\ListTasksResponse;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Support\Json;
use Symfony\Component\Uid\Uuid;

class DatabaseTaskRepository implements TaskRepositoryInterface
{
    /**
     * @param  array<string, string>  $scope  The agent and the caller, e.g. ['agent' => 'support', 'owner' => 'client-a']:
     *                                        only tasks that match them are found, listed, created and updated.
     */
    public function __construct(
        protected Connection $connection,
        protected array $scope,
    ) {}

    /**
     * The scope is written once, when the task is created: a queued job that saves it later keeps it.
     */
    public function save(Task $task): bool
    {
        if ($this->storedState($task->id) === null) {
            $this->connection->insert('a2a_tasks', ['id' => $task->id] + $this->scope + $this->row($task));

            return true;
        }

        $updated = $this->update($task)
            ->andWhere('state NOT IN (:final)')
            ->setParameter('final', $this->finalStates(), ArrayParameterType::STRING)
            ->executeStatement();

        // MySQL and MariaDB count the rows a statement changed, not the ones it matched: saving an unchanged
        // task updates 0 rows there.
        return $updated > 0 || ! TaskState::from($this->storedState($task->id))->isTerminal();
    }

    /**
     * A claim always moves the task from a waiting state to WORKING, so the row changes and the count of
     * updated rows is exact on every database.
     */
    public function claim(Task $task, Task $waiting): bool
    {
        return $this->update($task)
            ->andWhere('state = :waiting_state')
            ->andWhere('sort_key = :waiting_sort_key')
            ->setParameter('waiting_state', $waiting->status->state->value)
            ->setParameter('waiting_sort_key', $this->sortKey($waiting))
            ->executeStatement() > 0;
    }

    public function find(string $taskId): ?Task
    {
        $payload = $this->visibleTasks()->select('payload')->andWhere('id = :id')->setParameter('id', $taskId)->fetchOne();

        return $payload === false ? null : Task::fromArray(Json::decode($payload));
    }

    public function list(ListTasksRequest $request): ListTasksResponse
    {
        $query = $this->visibleTasks();

        if ($request->contextId !== null) {
            $query->andWhere('context_id = :context_id')->setParameter('context_id', $request->contextId);
        }

        if ($request->status !== null) {
            $query->andWhere('state = :state')->setParameter('state', $request->status->value);
        }

        if ($request->statusTimestampAfter !== null) {
            $query->andWhere('sort_key >= :after')->setParameter('after', $this->utc($request->statusTimestampAfter));
        }

        $totalSize = (int) (clone $query)->select('COUNT(*)')->fetchOne();
        $pageSize = (int) $request->pageSize;

        if ($request->pageToken !== null) {
            $query->andWhere('sort_key < :cursor')->setParameter('cursor', $this->cursor($request->pageToken));
        }

        $rows = $query->select('sort_key', 'payload')->orderBy('sort_key', 'DESC')->setMaxResults($pageSize + 1)->fetchAllAssociative();
        $page = array_slice($rows, 0, $pageSize);

        return new ListTasksResponse(
            tasks: array_map(fn (array $row): Task => Task::fromArray(Json::decode($row['payload'])), $page),
            nextPageToken: count($rows) > $pageSize ? base64_encode(end($page)['sort_key']) : '',
            pageSize: $pageSize,
            totalSize: $totalSize,
        );
    }

    public function generateTaskId(): string
    {
        return Uuid::v4()->toRfc4122();
    }

    public function generateContextId(): string
    {
        return Uuid::v4()->toRfc4122();
    }

    protected function visibleTasks(): QueryBuilder
    {
        $query = $this->connection->createQueryBuilder()->from('a2a_tasks');

        foreach ($this->scope as $column => $value) {
            $query->andWhere("{$column} = :{$column}")->setParameter($column, $value);
        }

        return $query;
    }

    /**
     * Writes the task over its row; the caller adds the condition.
     */
    protected function update(Task $task): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->update('a2a_tasks')
            ->set('context_id', ':context_id')
            ->set('state', ':state')
            ->set('sort_key', ':sort_key')
            ->set('payload', ':payload')
            ->where('id = :id')
            ->setParameters($this->row($task) + ['id' => $task->id]);
    }

    /**
     * @return array<string, string>
     */
    protected function row(Task $task): array
    {
        return [
            'context_id' => $task->contextId,
            'state' => $task->status->state->value,
            'sort_key' => $this->sortKey($task),
            'payload' => Json::encode($task->toArray()),
        ];
    }

    protected function storedState(string $taskId): ?string
    {
        $state = $this->visibleTasks()->select('state')->andWhere('id = :id')->setParameter('id', $taskId)->fetchOne();

        return $state === false ? null : $state;
    }

    /**
     * @return list<string>
     */
    protected function finalStates(): array
    {
        return array_values(array_map(
            fn (TaskState $state): string => $state->value,
            array_filter(TaskState::cases(), fn (TaskState $state): bool => $state->isTerminal()),
        ));
    }

    protected function sortKey(Task $task): string
    {
        return $this->utc($task->status->timestamp ?: '@0').' '.$task->id;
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

- **Don't call `save()` inside a transaction that does more**, such as Messenger's `doctrine_transaction` middleware around a queued job: until it commits, other workers don't see the update and the row stays locked, so progress is hidden and `CancelTask` waits.
- **SQLite** works: each write is a single statement, and PDO makes a writer wait up to 60 seconds for the database lock. Don't lower that wait (`PDO::ATTR_TIMEOUT`), and use the `pdo_sqlite` driver, not `sqlite3`, which does not wait. Messenger's Doctrine transport (the recipe's `MESSENGER_TRANSPORT_DSN`) is different: it reserves each message in a transaction, which on SQLite fails with "database is locked" while web workers save tasks, and `messenger:consume` then stops. With queued work, keep the queue out of the SQLite file (e.g. a Redis transport). For many concurrent streams, use MySQL, MariaDB or PostgreSQL.
- **MySQL and MariaDB** compare text ignoring letter case and accents by default, and, depending on the collation, trailing spaces too. With the client names of the "Authentication" section this does not matter, as long as no two differ only that way. If owners are other strings, pass them in one canonical form (e.g. lowercase, trimmed).
- The server validates `pageSize` (1 to 100, default 50) and trims history and artifacts before it answers: the store returns whole tasks.
- Old tasks are never deleted. To prune them, delete rows by `sort_key` (it starts with the status time), e.g. from a scheduled command.
