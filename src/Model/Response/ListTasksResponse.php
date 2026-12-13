<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\Response;

use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Support\ProtoJson;

class ListTasksResponse
{
    /**
     * @param array<Task> $tasks
     */
    public function __construct(
        public array $tasks,
        public string $nextPageToken = '',
        public int $pageSize = 0,
        public int $totalSize = 0,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            tasks: \array_map(Task::fromArray(...), ProtoJson::mapList($data, 'tasks')),
            nextPageToken: ProtoJson::string($data, 'nextPageToken') ?? '',
            pageSize: ProtoJson::int($data, 'pageSize') ?? 0,
            totalSize: ProtoJson::int($data, 'totalSize') ?? 0,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'tasks' => \array_values(\array_map(fn (Task $task): array => $task->toArray(), $this->tasks)),
            'nextPageToken' => $this->nextPageToken,
            'pageSize' => $this->pageSize,
            'totalSize' => $this->totalSize,
        ];
    }
}
