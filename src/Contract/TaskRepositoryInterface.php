<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Contract;

use NeuronCore\A2A\Exception\InvalidParamsException;
use NeuronCore\A2A\Model\Request\ListTasksRequest;
use NeuronCore\A2A\Model\Response\ListTasksResponse;
use NeuronCore\A2A\Model\Task;

interface TaskRepositoryInterface
{
    /**
     * Persists the task. Returns false, without writing, when the stored copy is already in a terminal state:
     * a finished task never changes again, even if its agent is still working on it (e.g. it was canceled).
     * When several workers share the store, the check and the write must happen atomically.
     */
    public function save(Task $task): bool;

    public function find(string $taskId): ?Task;

    /**
     * Filters (contextId, status, statusTimestampAfter), sorts by status timestamp newest first, pages with an
     * opaque pageToken and pageSize, and counts totalSize. The server validates pageSize (always set when it
     * calls) and trims history/artifacts.
     *
     * @throws InvalidParamsException When the pageToken cannot be read.
     */
    public function list(ListTasksRequest $request): ListTasksResponse;

    public function generateTaskId(): string;

    public function generateContextId(): string;
}
