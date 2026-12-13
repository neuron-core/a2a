<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Tck;

use NeuronCore\A2A\Model\Request\ListTasksRequest;
use NeuronCore\A2A\Model\Response\ListTasksResponse;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Repository\InMemoryTaskRepository;
use NeuronCore\A2A\Support\Json;

/**
 * Each worker of the PHP built-in server is a separate process, so the tasks live in files they all share,
 * one JSON file per task. Filtering, sorting and paging are inherited: they run on every task read from disk.
 */
class FileTaskRepository extends InMemoryTaskRepository
{
    public function __construct(
        protected string $directory,
    ) {
        if (!\is_dir($directory) && !@\mkdir($directory, 0777, true) && !\is_dir($directory)) {
            throw new \RuntimeException("Cannot create the task directory '{$directory}'.");
        }
    }

    public function save(Task $task): bool
    {
        return $this->writeIf($task, fn (): bool => !$this->find($task->id)?->status->state->isTerminal());
    }

    public function claim(Task $task, Task $waiting): bool
    {
        return $this->writeIf($task, fn (): bool => $this->hasStatusOf($waiting));
    }

    public function find(string $taskId): ?Task
    {
        $json = @\file_get_contents($this->path($taskId));

        return $json === false ? null : Task::fromArray(Json::decode($json));
    }

    public function list(ListTasksRequest $request): ListTasksResponse
    {
        $this->tasks = [];

        foreach (\glob($this->directory . '/*.json') ?: [] as $file) {
            $task = Json::decode((string) \file_get_contents($file));
            $this->tasks[$task['id']] = $task;
        }

        return parent::list($request);
    }

    /**
     * The check and the write run under one lock shared by all workers. The file is replaced through a rename,
     * so a reader never sees half of it.
     *
     * @param \Closure(): bool $check Whether the stored copy may be replaced.
     */
    protected function writeIf(Task $task, \Closure $check): bool
    {
        $lock = \fopen($this->directory . '/.lock', 'c');
        \flock($lock, \LOCK_EX);

        try {
            if (!$check()) {
                return false;
            }

            $file = \tempnam($this->directory, '.saving');
            \file_put_contents($file, Json::encode($task->toArray()));
            \rename($file, $this->path($task->id));

            return true;
        } finally {
            \fclose($lock);
        }
    }

    /**
     * Task ids come from the client, so they are hashed instead of being used as file names.
     */
    protected function path(string $taskId): string
    {
        return $this->directory . '/' . \sha1($taskId) . '.json';
    }
}
