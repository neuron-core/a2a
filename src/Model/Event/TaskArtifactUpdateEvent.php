<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\Event;

use NeuronCore\A2A\Model\Artifact;
use NeuronCore\A2A\Support\ProtoJson;

class TaskArtifactUpdateEvent
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $taskId,
        public string $contextId,
        public Artifact $artifact,
        public bool $append = false,
        public bool $lastChunk = false,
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
            artifact: Artifact::fromArray(ProtoJson::map($data, 'artifact', true)),
            append: ProtoJson::bool($data, 'append'),
            lastChunk: ProtoJson::bool($data, 'lastChunk'),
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
            'artifact' => $this->artifact->toArray(),
        ] + ProtoJson::omitDefaults([
            'append' => $this->append,
            'lastChunk' => $this->lastChunk,
            'metadata' => $this->metadata,
        ]);
    }
}
