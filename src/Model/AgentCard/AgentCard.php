<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\AgentCard;

use NeuronCore\A2A\Support\ProtoJson;

class AgentCard
{
    /**
     * @param array<AgentInterface> $supportedInterfaces
     * @param array<string> $defaultInputModes
     * @param array<string> $defaultOutputModes
     * @param array<AgentSkill> $skills
     * @param array<string, array<string, mixed>> $securitySchemes Raw SecurityScheme JSON by scheme name.
     * @param array<array<string, mixed>> $securityRequirements Raw SecurityRequirement JSON; an empty one means anyone may call.
     * @param array<AgentCardSignature> $signatures
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $supportedInterfaces,
        public string $version,
        public AgentCapabilities $capabilities,
        public array $defaultInputModes,
        public array $defaultOutputModes,
        public array $skills,
        public ?AgentProvider $provider = null,
        public ?string $documentationUrl = null,
        public array $securitySchemes = [],
        public array $securityRequirements = [],
        public array $signatures = [],
        public ?string $iconUrl = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $provider = ProtoJson::map($data, 'provider');

        return new self(
            name: ProtoJson::string($data, 'name') ?? '',
            description: ProtoJson::string($data, 'description') ?? '',
            supportedInterfaces: \array_map(AgentInterface::fromArray(...), ProtoJson::mapList($data, 'supportedInterfaces')),
            version: ProtoJson::string($data, 'version') ?? '',
            capabilities: AgentCapabilities::fromArray(ProtoJson::map($data, 'capabilities')),
            defaultInputModes: ProtoJson::stringList($data, 'defaultInputModes'),
            defaultOutputModes: ProtoJson::stringList($data, 'defaultOutputModes'),
            skills: \array_map(AgentSkill::fromArray(...), ProtoJson::mapList($data, 'skills')),
            provider: $provider === [] ? null : AgentProvider::fromArray($provider),
            documentationUrl: ProtoJson::string($data, 'documentationUrl'),
            securitySchemes: \array_map(fn (mixed $scheme): array => ProtoJson::toMap($scheme ?? [], 'securitySchemes'), ProtoJson::map($data, 'securitySchemes')),
            securityRequirements: ProtoJson::mapList($data, 'securityRequirements'),
            signatures: \array_map(AgentCardSignature::fromArray(...), ProtoJson::mapList($data, 'signatures')),
            iconUrl: ProtoJson::string($data, 'iconUrl'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'supportedInterfaces' => \array_values(\array_map(fn (AgentInterface $interface): array => $interface->toArray(), $this->supportedInterfaces)),
            'version' => $this->version,
            'capabilities' => $this->capabilities->toArray(),
            'defaultInputModes' => \array_values($this->defaultInputModes),
            'defaultOutputModes' => \array_values($this->defaultOutputModes),
            'skills' => \array_values(\array_map(fn (AgentSkill $skill): array => $skill->toArray(), $this->skills)),
        ] + ProtoJson::omitDefaults([
            'provider' => $this->provider?->toArray(),
            'documentationUrl' => $this->documentationUrl,
            'securitySchemes' => \array_map(ProtoJson::object(...), $this->securitySchemes),
            'securityRequirements' => \array_values(\array_map(ProtoJson::object(...), $this->securityRequirements)),
            'signatures' => \array_values(\array_map(fn (AgentCardSignature $signature): array => $signature->toArray(), $this->signatures)),
            'iconUrl' => $this->iconUrl,
        ]);
    }
}
