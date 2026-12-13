<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\Event;

use NeuronCore\A2A\Model\TaskStatus;
use NeuronCore\A2A\Support\ProtoJson;

class TaskStatusUpdateEvent
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $taskId,
        public string $contextId,
        public TaskStatus $status,
        public array $metadata = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            taskId: ProtoJson::string($data, 'taskId', true),
            contextId: ProtoJson::string($data, 'contextId') ?? '',
            status: TaskStatus::fromArray(ProtoJson::map($data, 'status', true)),
            metadata: ProtoJson::map($data, 'metadata'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'taskId' => $this->taskId,
            'contextId' => $this->contextId,
            'status' => $this->status->toArray(),
        ] + ProtoJson::omitDefaults([
            'metadata' => $this->metadata,
        ]);
    }
}
