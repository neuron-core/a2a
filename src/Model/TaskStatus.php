<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model;

use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Support\ProtoJson;

class TaskStatus
{
    public function __construct(
        public TaskState $state,
        public ?Message $message = null,
        public ?string $timestamp = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $message = ProtoJson::map($data, 'message');

        return new self(
            state: ProtoJson::enum($data, 'state', TaskState::class, true),
            message: $message === [] ? null : Message::fromArray($message),
            timestamp: ProtoJson::timestamp($data, 'timestamp'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['state' => $this->state->value] + ProtoJson::omitDefaults([
            'message' => $this->message?->toArray(),
            'timestamp' => $this->timestamp,
        ]);
    }
}
