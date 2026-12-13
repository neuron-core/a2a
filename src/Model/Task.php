<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model;

use NeuronCore\A2A\Support\ProtoJson;

class Task
{
    /**
     * @param array<Message> $history
     * @param array<Artifact> $artifacts
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $id,
        public string $contextId,
        public TaskStatus $status,
        public array $history = [],
        public array $artifacts = [],
        public array $metadata = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: ProtoJson::string($data, 'id', true),
            contextId: ProtoJson::string($data, 'contextId') ?? '',
            status: TaskStatus::fromArray(ProtoJson::map($data, 'status', true)),
            history: \array_map(Message::fromArray(...), ProtoJson::mapList($data, 'history')),
            artifacts: \array_map(Artifact::fromArray(...), ProtoJson::mapList($data, 'artifacts')),
            metadata: ProtoJson::map($data, 'metadata'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'contextId' => $this->contextId,
            'status' => $this->status->toArray(),
        ] + ProtoJson::omitDefaults([
            'artifacts' => \array_values(\array_map(fn (Artifact $artifact): array => $artifact->toArray(), $this->artifacts)),
            'history' => \array_values(\array_map(fn (Message $message): array => $message->toArray(), $this->history)),
            'metadata' => $this->metadata,
        ]);
    }
}
