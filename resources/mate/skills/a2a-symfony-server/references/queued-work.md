# Queued work for long tasks

A handler runs inside the HTTP request, so a PHP web worker stays busy until it ends. Work that takes long belongs on a Messenger queue, where it can be retried and scaled apart from the web workers:

1. The handler yields `WORKING`, so the task is stored, then dispatches a message and returns.
2. The server sees that the handler ended with the task still `WORKING`. It watches the store and sends the client every change the job saves, for about `pollTimeout` seconds (see "Workers and streaming" in SKILL.md). A `SendMessage` with `returnImmediately: true` is answered right away instead, with the `WORKING` task.
3. A Messenger worker handles the message: it reads the task from the store, does the work, and saves the result with a final state.

## Setup

If the app has no Messenger yet: `composer require symfony/messenger symfony/doctrine-messenger`. In `config/packages/messenger.yaml`, uncomment the `async` transport, and run messages inside the request in tests. Before Symfony 8.2, both `messenger:` keys sit under `framework:`, as in the recipe's file:

```yaml
messenger:
    transports:
        async: '%env(MESSENGER_TRANSPORT_DSN)%'

when@test:
    messenger:
        transports:
            async: 'sync://'
```

The recipe's `MESSENGER_TRANSPORT_DSN` keeps messages in the database, in a `messenger_messages` table that it does not create by itself: run `php bin/console doctrine:migrations:diff` and `php bin/console doctrine:migrations:migrate`.

Run a worker: `php bin/console messenger:consume async -vv` locally. In production, run `php bin/console messenger:consume async --time-limit=3600` under Supervisor or systemd, restarted when it exits, and `php bin/console messenger:stop-workers` on every deploy.

## Message

`src/Message/AnswerSupportQuestion.php`:

```php
<?php

namespace App\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage('async')]
class AnswerSupportQuestion
{
    public function __construct(
        public readonly string $taskId,
    ) {}
}
```

## Handler

```php
<?php

namespace App\A2A;

use App\Message\AnswerSupportQuestion;
use NeuronCore\A2A\Contract\MessageHandlerInterface;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Server\RequestContext;
use Symfony\Component\Messenger\MessageBusInterface;

class SupportMessageHandler implements MessageHandlerInterface
{
    public function __construct(
        protected MessageBusInterface $bus,
    ) {}

    public function handle(RequestContext $context): iterable
    {
        yield $context->status(TaskState::WORKING);

        $this->bus->dispatch(new AnswerSupportQuestion($context->task->id));
    }
}
```

## Job

`src/MessageHandler/AnswerSupportQuestionHandler.php`:

```php
<?php

namespace App\MessageHandler;

use App\A2A\DatabaseTaskRepository;
use App\Message\AnswerSupportQuestion;
use Doctrine\DBAL\Connection;
use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\Artifact;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\PartInterface;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\TaskStatus;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
#[AsEventListener(method: 'failed')]
class AnswerSupportQuestionHandler
{
    public function __construct(
        protected Connection $connection,
    ) {}

    public function __invoke(AnswerSupportQuestion $message): void
    {
        $tasks = $this->tasks();
        $task = $tasks->find($message->taskId);

        if ($task === null || $task->status->state->isTerminal()) {
            return;
        }

        $question = implode("\n", array_map(
            fn (PartInterface $part): string => $part instanceof TextPart ? $part->text : '',
            end($task->history)->parts,
        ));

        // Call the real agent here.
        $answer = "You said: {$question}";

        $task->artifacts[] = new Artifact(Uuid::v4()->toRfc4122(), [new TextPart($answer)]);
        $task->status = new TaskStatus(TaskState::COMPLETED, timestamp: $this->now());

        // False when the client canceled the task meanwhile: the answer is dropped.
        $tasks->save($task);
    }

    /**
     * The worker calls it after every failed attempt of any message: only the last attempt of this one
     * marks the task FAILED.
     */
    public function failed(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();

        if (! $message instanceof AnswerSupportQuestion || $event->willRetry()) {
            return;
        }

        $tasks = $this->tasks();
        $task = $tasks->find($message->taskId);

        if ($task !== null) {
            $reason = new Message(Uuid::v4()->toRfc4122(), Role::AGENT, [new TextPart('The agent could not answer.')], $task->contextId, $task->id);
            $task->status = new TaskStatus(TaskState::FAILED, $reason, $this->now());
            $tasks->save($task);
        }
    }

    /**
     * Not scoped to an agent or a caller: a worker has no caller, and the job only updates the task it was given.
     */
    protected function tasks(): DatabaseTaskRepository
    {
        return new DatabaseTaskRepository($this->connection, []);
    }

    /**
     * Every new status needs a new time: clients and the server's own watch notice changes by it.
     */
    protected function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
    }
}
```

## Rules for the job

- **Give every new status a fresh timestamp**, in the format above, to the millisecond. `ListTasks` sorts by it, the server notices a new status by its state, time or message, and it tells a new question from the one a late answer read by its time: a status saved without a timestamp, or with whole seconds, can let a late answer resume the task twice.
- **A new or changed artifact reaches the client whole**: the server compares artifacts by id. Give each new artifact its own id.
- **Check for cancellation between long steps**: read the task again and stop if `$task->status->state->isTerminal()`. Saving a canceled task is refused anyway, so nothing breaks when the check is skipped.
- **Canceling does not interrupt a running job**: Messenger cannot stop it, so the job checks between steps, and its last save is refused. Implement `NeuronCore\A2A\Contract\CancelableHandlerInterface` on the handler only to stop work that something else can stop (e.g. a job on an external service): its `cancel(Task $task)` runs after the task was stored as `CANCELED`.
- **To wait for the client**, save `INPUT_REQUIRED` with a message that says what is missing. The client's follow-up message reaches the handler again, with `$context->task` holding the history.
- **Build the store with an empty scope**, as `tasks()` does. A worker has no caller: a store scoped through `Security` would look for the task as `guest` and find nothing.
- **Each retry runs the whole job again**, the agent's call included. Messenger retries 3 times by default (after about 1, 2 and 4 seconds). If the call is expensive, lower the retries with the long form of the transport, `async: { dsn: '%env(MESSENGER_TRANSPORT_DSN)%', retry_strategy: { max_retries: 1 } }`, and throw `Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException` for errors that a retry cannot fix. With a `failure_transport`, the message is kept there after the last attempt, but the task is already `FAILED`: retrying it from there does nothing, and the client must send a new message.
- **A job longer than an hour** is handed to a second worker by the Doctrine transport: raise its `redeliver_timeout` option above the longest job.
- **A database that drops idle connections** (MySQL's `wait_timeout`, a proxy) fails the job's last save if the agent's call takes longer than that limit. Call `$this->connection->close()` right before such a call: Doctrine reconnects on the next query.
- **A lost message leaves the task `WORKING`**: if no worker runs, or the message is removed from the queue, nothing finishes the task, and follow-ups are refused until a client cancels it. Monitor the workers; a scheduled command can mark tasks that stayed `WORKING` longer than the longest job as `FAILED`, through `new DatabaseTaskRepository($connection, [])`.

## Tests

With `sync://` in the test environment, the job runs inside the request: a blocking `SendMessage` answers `TASK_STATE_COMPLETED`, and the functional tests of SKILL.md pass unchanged. A job that throws there fails the task through the server, so `failed()` never runs: test it directly, in `tests/MessageHandler/AnswerSupportQuestionHandlerTest.php`:

```php
<?php

namespace App\Tests\MessageHandler;

use App\A2A\DatabaseTaskRepository;
use App\Message\AnswerSupportQuestion;
use App\MessageHandler\AnswerSupportQuestionHandler;
use Doctrine\DBAL\Connection;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Model\TaskStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

class AnswerSupportQuestionHandlerTest extends KernelTestCase
{
    public function test_the_last_failed_attempt_fails_the_task(): void
    {
        $tasks = new DatabaseTaskRepository(self::getContainer()->get(Connection::class), ['agent' => 'support', 'owner' => 'client-a']);
        $taskId = $tasks->generateTaskId();
        $tasks->save(new Task($taskId, $tasks->generateContextId(), new TaskStatus(TaskState::WORKING, timestamp: '2026-01-01T00:00:00.000Z')));

        // Called directly: dispatching the event would also run Messenger's retry listener.
        self::getContainer()->get(AnswerSupportQuestionHandler::class)->failed(
            new WorkerMessageFailedEvent(new Envelope(new AnswerSupportQuestion($taskId)), 'async', new \RuntimeException('The agent is down.')),
        );

        $this->assertSame(TaskState::FAILED, $tasks->find($taskId)?->status->state);
    }
}
```
