<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\AgentCard;

use NeuronCore\A2A\Support\ProtoJson;

class AgentSkill
{
    /**
     * @param array<string> $tags
     * @param array<string> $examples
     * @param array<string> $inputModes
     * @param array<string> $outputModes
     * @param array<array<string, mixed>> $securityRequirements Raw SecurityRequirement JSON; an empty one means anyone may call.
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $description,
        public array $tags,
        public array $examples = [],
        public array $inputModes = [],
        public array $outputModes = [],
        public array $securityRequirements = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: ProtoJson::string($data, 'id', true),
            name: ProtoJson::string($data, 'name') ?? '',
            description: ProtoJson::string($data, 'description') ?? '',
            tags: ProtoJson::stringList($data, 'tags'),
            examples: ProtoJson::stringList($data, 'examples'),
            inputModes: ProtoJson::stringList($data, 'inputModes'),
            outputModes: ProtoJson::stringList($data, 'outputModes'),
            securityRequirements: ProtoJson::mapList($data, 'securityRequirements'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'tags' => \array_values($this->tags),
        ] + ProtoJson::omitDefaults([
            'examples' => \array_values($this->examples),
            'inputModes' => \array_values($this->inputModes),
            'outputModes' => \array_values($this->outputModes),
            'securityRequirements' => \array_values(\array_map(ProtoJson::object(...), $this->securityRequirements)),
        ]);
    }
}
