<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Server;

use NeuronCore\A2A\Contract\TaskRepositoryInterface;
use NeuronCore\A2A\Model\Event\TaskArtifactUpdateEvent;
use NeuronCore\A2A\Model\Event\TaskStatusUpdateEvent;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Model\TaskStatus;
use NeuronCore\A2A\Support\Json;

/**
 * Watches a task that changes in another request or process by re-reading it from the store,
 * and turns each change into the events a stream would have carried.
 *
 * @internal
 */
class TaskPoller
{
    /**
     * Seconds between two reads of the store. The interval doubles, up to MAX_INTERVAL, while nothing changes,
     * and starts over after a change.
     */
    protected const FIRST_INTERVAL = 0.25;

    protected const MAX_INTERVAL = 2.0;

    /**
     * @param float $timeout Seconds after which a watch ends anyway: each open watch holds a PHP worker.
     */
    public function __construct(
        protected TaskRepositoryInterface $repository,
        protected float $timeout,
    ) {
    }

    /**
     * Yields each change, and null after each read that found none (a stream sends it as a keep-alive).
     * Returns the last version of the task read from the store.
     *
     * @param bool $stopsWhenInterrupted Also stop when the task waits for the client (INPUT_REQUIRED, AUTH_REQUIRED).
     * @return \Generator<int, TaskStatusUpdateEvent|TaskArtifactUpdateEvent|null, mixed, Task>
     */
    public function watch(Task $task, bool $stopsWhenInterrupted): \Generator
    {
        $deadline = \hrtime(true) / 1e9 + $this->timeout;
        $interval = static::FIRST_INTERVAL;

        while (!$this->isSettled($task, $stopsWhenInterrupted) && \hrtime(true) / 1e9 < $deadline && \connection_aborted() === 0) {
            $this->wait($interval);
            $read = $this->repository->find($task->id);

            if ($read === null) {
                return $task;
            }

            $changes = $this->changesBetween($task, $read);
            $task = $read;
            $interval = $changes === [] ? \min($interval * 2, static::MAX_INTERVAL) : static::FIRST_INTERVAL;

            foreach ($changes ?: [null] as $change) {
                yield $change;
            }
        }

        return $task;
    }

    /**
     * Waits, without yielding anything, until the task finishes or waits for the client.
     */
    public function settled(Task $task): Task
    {
        $watch = $this->watch($task, true);

        while ($watch->valid()) {
            $watch->next();
        }

        return $watch->getReturn();
    }

    protected function wait(float $seconds): void
    {
        \usleep((int) ($seconds * 1_000_000));
    }

    protected function isSettled(Task $task, bool $stopsWhenInterrupted): bool
    {
        $state = $task->status->state;

        return $state->isTerminal()
            || ($stopsWhenInterrupted && $state->isInterrupted());
    }

    /**
     * Artifacts are compared in their wire form: a store decoding JSON builds new objects on every read
     * (e.g. for an empty {} in a data part), and objects never compare equal by identity.
     *
     * @return list<TaskStatusUpdateEvent|TaskArtifactUpdateEvent>
     */
    protected function changesBetween(Task $before, Task $after): array
    {
        $known = [];
        foreach ($before->artifacts as $artifact) {
            $known[$artifact->artifactId] = Json::encode($artifact->toArray());
        }

        $changes = [];
        foreach ($after->artifacts as $artifact) {
            if (($known[$artifact->artifactId] ?? null) !== Json::encode($artifact->toArray())) {
                $changes[] = new TaskArtifactUpdateEvent($after->id, $after->contextId, $artifact);
            }
        }

        if ($this->hasNewStatus($before->status, $after->status)) {
            $changes[] = new TaskStatusUpdateEvent($after->id, $after->contextId, $after->status);
        }

        return $changes;
    }

    /**
     * A new status brings a new state, time or message.
     */
    protected function hasNewStatus(TaskStatus $before, TaskStatus $after): bool
    {
        return $after->state !== $before->state
            || $after->timestamp !== $before->timestamp
            || $after->message?->messageId !== $before->message?->messageId;
    }
}
