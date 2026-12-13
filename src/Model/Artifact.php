<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model;

use NeuronCore\A2A\Model\Part\PartFactory;
use NeuronCore\A2A\Model\Part\PartInterface;
use NeuronCore\A2A\Support\ProtoJson;

class Artifact
{
    /**
     * @param array<PartInterface> $parts
     * @param array<string, mixed> $metadata
     * @param array<string> $extensions
     */
    public function __construct(
        public string $artifactId,
        public array $parts,
        public ?string $name = null,
        public ?string $description = null,
        public array $metadata = [],
        public array $extensions = [],
    ) {
        if ($parts === []) {
            throw new \InvalidArgumentException('An artifact must have at least one part.');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            artifactId: ProtoJson::string($data, 'artifactId', true),
            parts: \array_map(PartFactory::fromArray(...), ProtoJson::mapList($data, 'parts')),
            name: ProtoJson::string($data, 'name'),
            description: ProtoJson::string($data, 'description'),
            metadata: ProtoJson::map($data, 'metadata'),
            extensions: ProtoJson::stringList($data, 'extensions'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'artifactId' => $this->artifactId,
            'parts' => \array_values(\array_map(fn (PartInterface $part): array => $part->toArray(), $this->parts)),
        ] + ProtoJson::omitDefaults([
            'name' => $this->name,
            'description' => $this->description,
            'metadata' => $this->metadata,
            'extensions' => \array_values($this->extensions),
        ]);
    }
}
