<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Server;

use NeuronCore\A2A\Contract\MessageHandlerInterface;
use NeuronCore\A2A\Contract\TaskRepositoryInterface;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Exception\InvalidParamsException;
use NeuronCore\A2A\Exception\TaskNotFoundException;
use NeuronCore\A2A\Exception\UnsupportedOperationException;
use NeuronCore\A2A\JsonRpc\JsonRpcError;
use NeuronCore\A2A\JsonRpc\JsonRpcResponse;
use NeuronCore\A2A\Model\Event\TaskArtifactUpdateEvent;
use NeuronCore\A2A\Model\Event\TaskStatusUpdateEvent;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Request\SendMessageRequest;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Model\TaskStatus;

/**
 * SendMessage and SendStreamingMessage: starts a new task or resumes one waiting for the client, runs the
 * handler up to its first answer, then answers once it settles or as a stream.
 *
 * @internal
 */
class MessageOperations
{
    public function __construct(
        protected TaskRepositoryInterface $repository,
        protected MessageHandlerInterface $handler,
        protected TaskPoller $poller,
        protected ResponseStream $stream,
        protected ErrorReporter $errors,
    ) {
    }

    /**
     * A non-blocking request (returnImmediately) still runs the handler to its end, because PHP cannot keep
     * working once it has answered: it only skips waiting for work the handler left to another process.
     *
     * @return array<string, mixed>
     */
    public function sendMessage(SendMessageRequest $request): array
    {
        $execution = $this->execute($request);

        if ($execution instanceof Message) {
            return ['message' => $execution->toArray()];
        }

        $execution->finish();
        $task = $request->configuration->returnImmediately ? $execution->task() : $this->poller->settled($execution->task());

        return ['task' => TaskUpdater::withHistoryLength($task, $request->configuration->historyLength)->toArray()];
    }

    /**
     * @return \Generator<int, JsonRpcResponse|JsonRpcError|null, mixed, void>
     */
    public function sendStreamingMessage(SendMessageRequest $request, string|int|null $id): \Generator
    {
        $execution = $this->execute($request);

        if ($execution instanceof Message) {
            return $this->stream->start($id, ['message' => $execution->toArray()], new \EmptyIterator());
        }

        $snapshot = TaskUpdater::withHistoryLength($execution->task(), $request->configuration->historyLength)->toArray();
        $events = $this->eventsFrom($execution->next(), $execution);

        return $this->stream->start($id, ['task' => $snapshot], $events, $execution);
    }

    /**
     * Runs the handler up to its first answer: a direct reply, or the start of the task's execution.
     * Anything failing until then reaches the client as an error and stores nothing for a new task. A follow-up
     * puts its task back exactly as it was loaded, so the client can answer again; a refused restore means the
     * task was canceled meanwhile, which is fine.
     */
    protected function execute(SendMessageRequest $request): TaskExecution|Message
    {
        if ($request->message->taskId === null) {
            $task = $this->newTask($request->message);

            return $this->run($request, $task, $task, acceptsReply: true);
        }

        $stored = $this->waitingTask($request->message);
        $resumed = TaskUpdater::withMessage($stored, $request->message);
        $claimed = $this->claimed($resumed, $stored);

        try {
            return $this->run($request, $resumed, $claimed, acceptsReply: false);
        } catch (\Throwable $exception) {
            $this->repository->save($stored);

            throw $exception;
        }
    }

    /**
     * The handler sees $seen: for a follow-up, the status the task waited in, so it can tell INPUT_REQUIRED
     * from AUTH_REQUIRED. The execution applies the events to $task.
     */
    protected function run(SendMessageRequest $request, Task $seen, Task $task, bool $acceptsReply): TaskExecution|Message
    {
        $context = new RequestContext($request->message, clone $seen, $request->configuration, $request->metadata);
        $execution = new TaskExecution($this->repository, $task, $context, $this->handler->handle($context), $this->errors);

        return $execution->start($acceptsReply) ?? $execution;
    }

    /**
     * The draft is saved only with the handler's first event, so a direct reply or an early error leaves
     * nothing behind.
     */
    protected function newTask(Message $message): Task
    {
        $message->taskId = $this->repository->generateTaskId();
        $message->contextId ??= $this->repository->generateContextId();

        return new Task(
            $message->taskId,
            $message->contextId,
            new TaskStatus(TaskState::SUBMITTED, timestamp: TaskUpdater::now()),
            [$message],
        );
    }

    /**
     * Only a task waiting for the client takes a new message: a running task already has a worker
     * writing to it, and a finished task never changes again.
     */
    protected function waitingTask(Message $message): Task
    {
        $task = $this->repository->find((string) $message->taskId) ?? throw new TaskNotFoundException();

        if (!$task->status->state->isInterrupted()) {
            throw new UnsupportedOperationException('The task does not accept new messages in its current state.');
        }

        if ($message->contextId !== null && $message->contextId !== $task->contextId) {
            throw new InvalidParamsException("Field 'contextId' does not match the context of the task.");
        }

        $message->contextId = $task->contextId;

        return $task;
    }

    /**
     * Saving the follow-up as WORKING claims the task, only while it still waits as it was read: of two
     * follow-ups that read it at the same moment, the second gets -32004.
     */
    protected function claimed(Task $resumed, Task $waiting): Task
    {
        $task = TaskUpdater::withStatus($resumed, new TaskStatus(TaskState::WORKING));

        if (!$this->repository->claim($task, $waiting)) {
            throw new UnsupportedOperationException('The task changed meanwhile.');
        }

        return $task;
    }

    /**
     * The handler's events up to the one that finishes the task or makes it wait for the client, then, when the
     * handler left the task running elsewhere (e.g. in a queued job), the changes read from the store until it
     * does. The caller applies the first event before the stream starts: the task is stored before the client
     * reads its id, and a failed save is still answered as a plain error.
     *
     * @return \Generator<int, TaskStatusUpdateEvent|TaskArtifactUpdateEvent|null, mixed, void>
     */
    protected function eventsFrom(TaskStatusUpdateEvent|TaskArtifactUpdateEvent|null $first, TaskExecution $execution): \Generator
    {
        for ($event = $first; $event !== null; $event = $execution->next()) {
            yield $event;

            if ($event instanceof TaskStatusUpdateEvent && $event->status->state->isInterrupted()) {
                return;
            }
        }

        yield from $this->poller->watch($execution->task(), true);
    }
}
