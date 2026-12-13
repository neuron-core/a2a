<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\AgentCard;

use NeuronCore\A2A\Support\ProtoJson;

class AgentProvider
{
    public function __construct(
        public string $organization,
        public string $url,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            organization: ProtoJson::string($data, 'organization') ?? '',
            url: ProtoJson::string($data, 'url') ?? '',
        );
    }

    public function toArray(): array
    {
        return [
            'organization' => $this->organization,
            'url' => $this->url,
        ];
    }
}
