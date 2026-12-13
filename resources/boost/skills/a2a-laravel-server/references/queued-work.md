# Queued work for long tasks

A handler runs inside the HTTP request, so a PHP web worker stays busy until it ends. Work that takes long belongs on the queue, where it can be retried and scaled apart from the web workers:

1. The handler yields `WORKING`, so the task is stored, then dispatches the job and returns.
2. The server sees that the handler ended with the task still `WORKING`. It watches the store and sends the client every change the job saves, for about `pollTimeout` seconds (see "Workers and streaming" in SKILL.md). A `SendMessage` with `returnImmediately: true` is answered right away instead, with the `WORKING` task.
3. The job reads the task from the store, does the work, and saves the result with a final state.

Run a queue worker (`php artisan queue:work`). With the `sync` connection (common in tests) the job runs inside the request, which works too.

## Handler

```php
<?php

namespace App\A2A;

use App\Jobs\AnswerSupportQuestion;
use NeuronCore\A2A\Contract\MessageHandlerInterface;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Server\RequestContext;

class SupportMessageHandler implements MessageHandlerInterface
{
    public function handle(RequestContext $context): iterable
    {
        yield $context->status(TaskState::WORKING);

        AnswerSupportQuestion::dispatch($context->task->id);
    }
}
```

## Job

```php
<?php

namespace App\Jobs;

use App\A2A\DatabaseTaskRepository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\Artifact;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\PartInterface;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\TaskStatus;

class AnswerSupportQuestion implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $taskId,
    ) {}

    public function handle(): void
    {
        $tasks = $this->tasks();
        $task = $tasks->find($this->taskId);

        if ($task === null || $task->status->state->isTerminal()) {
            return;
        }

        $question = collect(collect($task->history)->last()->parts)
            ->map(fn (PartInterface $part): string => $part instanceof TextPart ? $part->text : '')
            ->implode("\n");

        // Call the real agent here.
        $answer = "You said: {$question}";

        $task->artifacts[] = new Artifact((string) Str::uuid(), [new TextPart($answer)]);
        $task->status = new TaskStatus(TaskState::COMPLETED, timestamp: $this->now());

        // False when the client canceled the task meanwhile: the answer is dropped.
        $tasks->save($task);
    }

    public function failed(?\Throwable $exception): void
    {
        $tasks = $this->tasks();
        $task = $tasks->find($this->taskId);

        if ($task !== null) {
            $reason = new Message((string) Str::uuid(), Role::AGENT, [new TextPart('The agent could not answer.')], $task->contextId, $task->id);
            $task->status = new TaskStatus(TaskState::FAILED, $reason, $this->now());
            $tasks->save($task);
        }
    }

    /**
     * Not scoped to an agent or a caller: a job runs without a logged-in user, and it only updates
     * the task it was given.
     */
    protected function tasks(): DatabaseTaskRepository
    {
        return new DatabaseTaskRepository([]);
    }

    /**
     * Every new status needs a new time: clients and the server's own watch notice changes by it.
     */
    protected function now(): string
    {
        return now('UTC')->format('Y-m-d\TH:i:s.v\Z');
    }
}
```

## Rules for the job

- **Give every new status a fresh timestamp**, in the format above, to the millisecond. `ListTasks` sorts by it, the server notices a new status by its state, time or message, and it tells a new question from the one a late answer read by its time: a status saved without a timestamp, or with whole seconds, can let a late answer resume the task twice.
- **A new or changed artifact reaches the client whole**: the server compares artifacts by id. Give each new artifact its own id.
- **Check for cancellation between long steps**: read the task again and stop if `$task->status->state->isTerminal()`. Saving a canceled task is refused anyway, so nothing breaks when the check is skipped.
- **Canceling does not interrupt a running job**: the queue cannot stop it, so the job checks between steps, and its last save is refused. Implement `NeuronCore\A2A\Contract\CancelableHandlerInterface` on the handler only to stop work that something else can stop (e.g. a job on an external service): its `cancel(Task $task)` runs after the task was stored as `CANCELED`.
- **To wait for the client**, save `INPUT_REQUIRED` with a message that says what is missing. The client's follow-up message reaches the handler again, with `$context->task` holding the history.
- **A lost job leaves the task `WORKING`**: if the queue worker is down, the queue is cleared or the worker dies before `failed()` runs, nothing finishes the task, and follow-ups are refused until a client cancels it. Monitor the queue; a scheduled command can mark tasks that stayed `WORKING` longer than the job's timeout as `FAILED`, through `new DatabaseTaskRepository([])`.
