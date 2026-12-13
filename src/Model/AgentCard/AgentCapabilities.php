<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\AgentCard;

use NeuronCore\A2A\Support\ProtoJson;

class AgentCapabilities
{
    /**
     * @param array<AgentExtension> $extensions
     */
    public function __construct(
        public bool $streaming = false,
        public bool $pushNotifications = false,
        public bool $extendedAgentCard = false,
        public array $extensions = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            streaming: ProtoJson::bool($data, 'streaming'),
            pushNotifications: ProtoJson::bool($data, 'pushNotifications'),
            extendedAgentCard: ProtoJson::bool($data, 'extendedAgentCard'),
            extensions: \array_map(AgentExtension::fromArray(...), ProtoJson::mapList($data, 'extensions')),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'streaming' => $this->streaming,
            'pushNotifications' => $this->pushNotifications,
            'extendedAgentCard' => $this->extendedAgentCard,
        ] + ProtoJson::omitDefaults([
            'extensions' => \array_values(\array_map(fn (AgentExtension $extension): array => $extension->toArray(), $this->extensions)),
        ]);
    }
}
