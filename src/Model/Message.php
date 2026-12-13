<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model;

use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Model\Part\PartFactory;
use NeuronCore\A2A\Model\Part\PartInterface;
use NeuronCore\A2A\Support\ProtoJson;

class Message
{
    /**
     * @param array<PartInterface> $parts
     * @param array<string, mixed> $metadata
     * @param array<string> $extensions
     * @param array<string> $referenceTaskIds
     */
    public function __construct(
        public string $messageId,
        public Role $role,
        public array $parts,
        public ?string $contextId = null,
        public ?string $taskId = null,
        public array $metadata = [],
        public array $extensions = [],
        public array $referenceTaskIds = [],
    ) {
        if ($parts === []) {
            throw new \InvalidArgumentException('A message must have at least one part.');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            messageId: ProtoJson::string($data, 'messageId', true),
            role: ProtoJson::enum($data, 'role', Role::class, true),
            parts: \array_map(PartFactory::fromArray(...), ProtoJson::mapList($data, 'parts')),
            contextId: ProtoJson::string($data, 'contextId'),
            taskId: ProtoJson::string($data, 'taskId'),
            metadata: ProtoJson::map($data, 'metadata'),
            extensions: ProtoJson::stringList($data, 'extensions'),
            referenceTaskIds: ProtoJson::stringList($data, 'referenceTaskIds'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'messageId' => $this->messageId,
            'role' => $this->role->value,
            'parts' => \array_values(\array_map(fn (PartInterface $part): array => $part->toArray(), $this->parts)),
        ] + ProtoJson::omitDefaults([
            'contextId' => $this->contextId,
            'taskId' => $this->taskId,
            'metadata' => $this->metadata,
            'extensions' => \array_values($this->extensions),
            'referenceTaskIds' => \array_values($this->referenceTaskIds),
        ]);
    }
}
