<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\AgentCard;

use NeuronCore\A2A\Model\AgentCard\AgentInterface;
use PHPUnit\Framework\TestCase;

class AgentInterfaceTest extends TestCase
{
    public function test_defaults_to_json_rpc_on_protocol_version_one_point_zero(): void
    {
        $this->assertSame(
            ['url' => 'https://agent.example.com/a2a', 'protocolBinding' => 'JSONRPC', 'protocolVersion' => '1.0'],
            (new AgentInterface('https://agent.example.com/a2a'))->toArray()
        );
    }

    public function test_emits_the_tenant_when_set(): void
    {
        $interface = new AgentInterface('https://agent.example.com/a2a', tenant: 'acme');

        $this->assertSame('acme', $interface->toArray()['tenant']);
    }

    /**
     * @dataProvider interfaces
     */
    public function test_round_trips_through_its_array_form(AgentInterface $interface): void
    {
        $this->assertSame(\serialize($interface), \serialize(AgentInterface::fromArray($interface->toArray())));
    }

    /**
     * @return array<string, array{AgentInterface}>
     */
    public static function interfaces(): array
    {
        return [
            'minimal' => [new AgentInterface('https://agent.example.com/a2a')],
            'full' => [new AgentInterface('https://agent.example.com/a2a', 'HTTP+JSON', '1.1', 'acme')],
        ];
    }

    public function test_a_missing_binding_or_version_reads_as_empty_not_as_the_constructor_default(): void
    {
        $interface = AgentInterface::fromArray(['url' => 'https://agent.example.com/a2a']);

        $this->assertSame('', $interface->protocolBinding);
        $this->assertSame('', $interface->protocolVersion);
        $this->assertNull($interface->tenant);
    }

    public function test_an_interface_without_url_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Field 'url' is required.");

        AgentInterface::fromArray(['protocolBinding' => 'JSONRPC', 'protocolVersion' => '1.0']);
    }
}
