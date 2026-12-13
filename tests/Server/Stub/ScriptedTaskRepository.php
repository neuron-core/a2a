<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server\Stub;

use NeuronCore\A2A\Contract\TaskRepositoryInterface;
use NeuronCore\A2A\Model\Request\ListTasksRequest;
use NeuronCore\A2A\Model\Response\ListTasksResponse;
use NeuronCore\A2A\Model\Task;

/**
 * Plays a store that another process keeps changing: find() returns the scripted tasks one call after
 * the other, then null as if the task was deleted.
 */
class ScriptedTaskRepository implements TaskRepositoryInterface
{
    /**
     * @var list<Task>
     */
    public array $saved = [];

    /**
     * @param list<Task> $found What find() returns, call after call.
     * @param list<bool|\Throwable> $saveResults What save() returns (or throws), call after call; true once used up.
     * @param \Throwable|null $listFailure What list() throws, if anything.
     */
    public function __construct(
        protected array $found = [],
        protected array $saveResults = [],
        protected ?\Throwable $listFailure = null,
    ) {
    }

    public function save(Task $task): bool
    {
        $result = \array_shift($this->saveResults) ?? true;

        if ($result instanceof \Throwable) {
            throw $result;
        }

        $this->saved[] = $task;

        return $result;
    }

    /**
     * Shares the scripted results and the record of save().
     */
    public function claim(Task $task, Task $waiting): bool
    {
        return $this->save($task);
    }

    public function find(string $taskId): ?Task
    {
        return \array_shift($this->found);
    }

    public function list(ListTasksRequest $request): ListTasksResponse
    {
        if ($this->listFailure !== null) {
            throw $this->listFailure;
        }

        return new ListTasksResponse([]);
    }

    public function generateTaskId(): string
    {
        return 'task-1';
    }

    public function generateContextId(): string
    {
        return 'context-1';
    }
}
