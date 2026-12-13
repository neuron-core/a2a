<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\AgentCard;

use NeuronCore\A2A\Support\ProtoJson;

class AgentCardSignature
{
    /**
     * @param array<string, mixed>|null $header
     */
    public function __construct(
        public string $protected,
        public string $signature,
        public ?array $header = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            protected: ProtoJson::string($data, 'protected') ?? '',
            signature: ProtoJson::string($data, 'signature') ?? '',
            header: ProtoJson::value($data, 'header') === null ? null : ProtoJson::map($data, 'header'),
        );
    }

    public function toArray(): array
    {
        $data = [
            'protected' => $this->protected,
            'signature' => $this->signature,
        ];

        if ($this->header !== null) {
            $data['header'] = ProtoJson::object($this->header);
        }

        return $data;
    }
}
