<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Repository;

use NeuronCore\A2A\Contract\TaskRepositoryInterface;
use NeuronCore\A2A\Exception\InvalidParamsException;
use NeuronCore\A2A\Model\Request\ListTasksRequest;
use NeuronCore\A2A\Model\Response\ListTasksResponse;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Support\Uuid;

class InMemoryTaskRepository implements TaskRepositoryInterface
{
    /**
     * Tasks are kept in their wire form, so, as with a real store, nobody shares an object with it.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $tasks = [];

    public function save(Task $task): bool
    {
        if ($this->find($task->id)?->status->state->isTerminal()) {
            return false;
        }

        $this->tasks[$task->id] = $task->toArray();

        return true;
    }

    public function claim(Task $task, Task $waiting): bool
    {
        if (!$this->hasStatusOf($waiting)) {
            return false;
        }

        $this->tasks[$task->id] = $task->toArray();

        return true;
    }

    public function find(string $taskId): ?Task
    {
        return isset($this->tasks[$taskId]) ? Task::fromArray($this->tasks[$taskId]) : null;
    }

    public function list(ListTasksRequest $request): ListTasksResponse
    {
        $tasks = \array_filter(\array_map(Task::fromArray(...), $this->tasks), fn (Task $task): bool => $this->matches($task, $request));
        $tasks = \array_combine(\array_map($this->sortKey(...), $tasks), $tasks);
        \krsort($tasks, \SORT_STRING);

        $remaining = $this->after($tasks, $request->pageToken);
        $page = \array_slice($remaining, 0, $request->pageSize);
        $hasMore = \count($remaining) > \count($page);

        return new ListTasksResponse(
            tasks: \array_values($page),
            nextPageToken: $hasMore ? \base64_encode(\array_key_last($page)) : '',
            pageSize: (int) $request->pageSize,
            totalSize: \count($tasks),
        );
    }

    public function generateTaskId(): string
    {
        return Uuid::v4();
    }

    public function generateContextId(): string
    {
        return Uuid::v4();
    }

    /**
     * Every step of a task stores a new status with a new timestamp: an unchanged status means nobody claimed,
     * answered or finished the task since $read was read.
     */
    protected function hasStatusOf(Task $read): bool
    {
        $stored = $this->find($read->id)?->status;

        return $stored !== null
            && $stored->state === $read->status->state
            && $stored->timestamp === $read->status->timestamp;
    }

    protected function matches(Task $task, ListTasksRequest $request): bool
    {
        return ($request->contextId === null || $task->contextId === $request->contextId)
            && ($request->status === null || $task->status->state === $request->status)
            && ($request->statusTimestampAfter === null || $this->updatedSince($task, $request->statusTimestampAfter));
    }

    protected function updatedSince(Task $task, string $timestamp): bool
    {
        return $task->status->timestamp !== null
            && new \DateTimeImmutable($task->status->timestamp) >= new \DateTimeImmutable($timestamp);
    }

    /**
     * The page token is the sort key of the last task already returned, so tasks saved meanwhile
     * never shift the next pages.
     *
     * @param array<string, Task> $tasks By sort key.
     * @return array<string, Task>
     */
    protected function after(array $tasks, ?string $pageToken): array
    {
        if ($pageToken === null) {
            return $tasks;
        }

        $cursor = \base64_decode($pageToken, true);

        if ($cursor === false || \preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6} .+\z/s', $cursor) !== 1) {
            throw new InvalidParamsException("Field 'pageToken' is not a valid page token.");
        }

        return \array_filter($tasks, fn (string $sortKey): bool => \strcmp($sortKey, $cursor) < 0, \ARRAY_FILTER_USE_KEY);
    }

    /**
     * Status time in a fixed-width UTC form, then the id to break ties.
     */
    protected function sortKey(Task $task): string
    {
        $updatedAt = new \DateTimeImmutable($task->status->timestamp ?? '@0');

        return $updatedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u') . ' ' . $task->id;
    }
}
