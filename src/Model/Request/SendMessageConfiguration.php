<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\Request;

use NeuronCore\A2A\Support\ProtoJson;

class SendMessageConfiguration
{
    /**
     * @param array<string> $acceptedOutputModes
     */
    public function __construct(
        public array $acceptedOutputModes = [],
        public ?int $historyLength = null,
        public bool $returnImmediately = false,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            acceptedOutputModes: ProtoJson::stringList($data, 'acceptedOutputModes'),
            historyLength: ProtoJson::int($data, 'historyLength'),
            returnImmediately: ProtoJson::bool($data, 'returnImmediately'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ProtoJson::omitDefaults([
            'acceptedOutputModes' => \array_values($this->acceptedOutputModes),
            'historyLength' => $this->historyLength,
            'returnImmediately' => $this->returnImmediately,
        ]);
    }
}
