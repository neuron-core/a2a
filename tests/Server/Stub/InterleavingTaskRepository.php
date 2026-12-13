<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server\Stub;

use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Repository\InMemoryTaskRepository;

/**
 * Plays two requests arriving at the same moment: the next find() reads the task, then runs the other request
 * before returning what it read.
 */
class InterleavingTaskRepository extends InMemoryTaskRepository
{
    protected ?\Closure $meanwhile = null;

    public function afterNextFind(\Closure $request): void
    {
        $this->meanwhile = $request;
    }

    public function find(string $taskId): ?Task
    {
        $task = parent::find($taskId);
        $meanwhile = $this->meanwhile;
        $this->meanwhile = null;

        if ($meanwhile !== null) {
            $meanwhile();
        }

        return $task;
    }
}
