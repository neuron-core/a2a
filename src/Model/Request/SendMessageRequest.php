<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\Request;

use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Support\ProtoJson;

class SendMessageRequest
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public Message $message,
        public SendMessageConfiguration $configuration = new SendMessageConfiguration(),
        public array $metadata = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            message: Message::fromArray(ProtoJson::map($data, 'message', true)),
            configuration: SendMessageConfiguration::fromArray(ProtoJson::map($data, 'configuration')),
            metadata: ProtoJson::map($data, 'metadata'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['message' => $this->message->toArray()] + ProtoJson::omitDefaults([
            'configuration' => $this->configuration->toArray(),
            'metadata' => $this->metadata,
        ]);
    }
}
