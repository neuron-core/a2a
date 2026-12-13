<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Server;

use NeuronCore\A2A\Contract\TaskRepositoryInterface;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Exception\InvalidAgentResponseException;
use NeuronCore\A2A\Model\Event\TaskArtifactUpdateEvent;
use NeuronCore\A2A\Model\Event\TaskStatusUpdateEvent;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Support\Json;

/**
 * Runs one handler: applies each event it yields to the task and saves the task.
 *
 * @internal
 */
class TaskExecution
{
    /**
     * Appended chunks can arrive many times a second while a text is generated. Saving each one would load
     * the store for nothing, so they are saved at most this often (seconds); every other event is saved at once.
     */
    protected const CHUNK_SAVE_INTERVAL = 0.3;

    /**
     * The text stored in the FAILED status of a task whose handler threw. Clients read it,
     * so it never repeats the exception's own message.
     */
    protected const FAILURE_MESSAGE = 'The agent failed to process the request.';

    /**
     * The handler, held only while it is read.
     */
    protected ?\Generator $events;

    protected TaskStatusUpdateEvent|TaskArtifactUpdateEvent|null $upcoming = null;

    protected bool $hasUnsavedChanges = false;

    protected float $savedAt = 0.0;

    /**
     * @param iterable<mixed> $events What the handler yields.
     */
    public function __construct(
        protected TaskRepositoryInterface $repository,
        protected Task $task,
        protected RequestContext $context,
        iterable $events,
        protected ErrorReporter $errors,
    ) {
        $this->events = (static fn (): \Generator => yield from $events)();
    }

    /**
     * Reads the handler's first answer without applying it, so the caller can still take the snapshot
     * a stream starts with. Returns the direct reply when the handler answered with a Message.
     */
    public function start(bool $acceptsReply): ?Message
    {
        $first = $this->events->current();

        if ($acceptsReply && $first instanceof Message) {
            $this->stopReading();
            $this->ensureEncodable($first);

            return $first;
        }

        try {
            $this->upcoming = $this->validated($first);
        } catch (\Throwable $exception) {
            $this->stopReading();

            throw $exception;
        }

        return null;
    }

    /**
     * Applies and saves the handler's next event, then returns it; null once the handler is done.
     * A store failure also ends the execution: whatever the handler did next could not be saved.
     */
    public function next(): TaskStatusUpdateEvent|TaskArtifactUpdateEvent|null
    {
        if ($this->events === null) {
            return null;
        }

        try {
            return $this->applyNext();
        } catch (\Throwable $exception) {
            $this->stopReading();

            throw $exception;
        }
    }

    /**
     * Keeps running the handler and saving its events when nobody reads them any more.
     */
    public function finish(): void
    {
        while ($this->next() !== null) {
        }
    }

    public function task(): Task
    {
        return $this->task;
    }

    protected function applyNext(): TaskStatusUpdateEvent|TaskArtifactUpdateEvent|null
    {
        $event = $this->upcoming ?? $this->nextHandlerEvent();
        $this->upcoming = null;

        if ($event === null) {
            $this->stopReading();

            return $this->hasUnsavedChanges && !$this->save() ? $this->storedStatus() : null;
        }

        $this->task = TaskUpdater::withEvent($this->task, $event);
        $this->hasUnsavedChanges = true;

        if ($this->isDeferrableChunk($event)) {
            return $event;
        }

        if (!$this->save()) {
            return $this->storedStatus();
        }

        if ($this->task->status->state->isTerminal()) {
            $this->stopReading();
        }

        return $event;
    }

    /**
     * Once the first event is out, a failing handler fails the task instead of the request.
     */
    protected function nextHandlerEvent(): TaskStatusUpdateEvent|TaskArtifactUpdateEvent|null
    {
        try {
            $this->events->next();

            return $this->events->valid() ? $this->validated($this->events->current()) : null;
        } catch (\Throwable $exception) {
            return $this->failed($exception);
        }
    }

    protected function failed(\Throwable $exception): TaskStatusUpdateEvent
    {
        $this->errors->report($exception);

        return $this->context->status(TaskState::FAILED, static::FAILURE_MESSAGE);
    }

    protected function validated(mixed $event): TaskStatusUpdateEvent|TaskArtifactUpdateEvent
    {
        if (($event instanceof TaskStatusUpdateEvent || $event instanceof TaskArtifactUpdateEvent)
            && $event->taskId === $this->task->id
            && $event->contextId === $this->task->contextId
        ) {
            $this->ensureEncodable($event);

            return $event;
        }

        throw new InvalidAgentResponseException('The agent must yield status and artifact updates of this task.');
    }

    /**
     * The task is saved and answered as JSON: a value JSON cannot hold (NAN, INF, a resource) is refused
     * before it is applied, otherwise it would break the save or the answer later on.
     */
    protected function ensureEncodable(Message|TaskStatusUpdateEvent|TaskArtifactUpdateEvent $item): void
    {
        try {
            Json::encode($item->toArray());
        } catch (\JsonException $exception) {
            throw new InvalidAgentResponseException('The agent answered with data that cannot be encoded as JSON.', $exception);
        }
    }

    protected function isDeferrableChunk(TaskStatusUpdateEvent|TaskArtifactUpdateEvent $event): bool
    {
        return $event instanceof TaskArtifactUpdateEvent
            && $event->append
            && !$event->lastChunk
            && \hrtime(true) / 1e9 - $this->savedAt < static::CHUNK_SAVE_INTERVAL;
    }

    protected function save(): bool
    {
        $this->hasUnsavedChanges = false;
        $this->savedAt = \hrtime(true) / 1e9;

        return $this->repository->save($this->task);
    }

    /**
     * The store refused the save because the task was finished elsewhere (e.g. canceled):
     * the stored state wins and the handler is not read any more.
     */
    protected function storedStatus(): TaskStatusUpdateEvent
    {
        $this->stopReading();
        $this->task = $this->repository->find($this->task->id) ?? $this->task;

        return new TaskStatusUpdateEvent($this->task->id, $this->task->contextId, $this->task->status);
    }

    /**
     * Releasing the handler runs its finally blocks right here, instead of wherever PHP would free it later.
     * The answer no longer depends on the handler at this point, so a failing cleanup is only reported.
     */
    protected function stopReading(): void
    {
        $this->errors->runOrReport(function (): void {
            $this->events = null;
        });
    }
}
