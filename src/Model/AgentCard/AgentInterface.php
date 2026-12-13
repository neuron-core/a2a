<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\AgentCard;

use NeuronCore\A2A\Support\ProtoJson;

class AgentInterface
{
    public function __construct(
        public string $url,
        public string $protocolBinding = 'JSONRPC',
        public string $protocolVersion = '1.0',
        public ?string $tenant = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            url: ProtoJson::string($data, 'url', true),
            protocolBinding: ProtoJson::string($data, 'protocolBinding') ?? '',
            protocolVersion: ProtoJson::string($data, 'protocolVersion') ?? '',
            tenant: ProtoJson::string($data, 'tenant'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'url' => $this->url,
            'protocolBinding' => $this->protocolBinding,
            'protocolVersion' => $this->protocolVersion,
        ] + ProtoJson::omitDefaults([
            'tenant' => $this->tenant,
        ]);
    }
}
