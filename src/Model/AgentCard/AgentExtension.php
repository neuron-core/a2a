<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\AgentCard;

use NeuronCore\A2A\Support\ProtoJson;

class AgentExtension
{
    /**
     * @param array<string, mixed> $params
     */
    public function __construct(
        public string $uri,
        public ?string $description = null,
        public bool $required = false,
        public array $params = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            uri: ProtoJson::string($data, 'uri') ?? '',
            description: ProtoJson::string($data, 'description'),
            required: ProtoJson::bool($data, 'required'),
            params: ProtoJson::map($data, 'params'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['uri' => $this->uri] + ProtoJson::omitDefaults([
            'description' => $this->description,
            'required' => $this->required,
            'params' => $this->params,
        ]);
    }
}
