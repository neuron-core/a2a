<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\AgentCard;

use NeuronCore\A2A\Model\AgentCard\AgentCapabilities;
use NeuronCore\A2A\Model\AgentCard\AgentExtension;
use PHPUnit\Framework\TestCase;

class AgentCapabilitiesTest extends TestCase
{
    public function test_always_emits_the_three_booleans(): void
    {
        $this->assertSame(
            ['streaming' => false, 'pushNotifications' => false, 'extendedAgentCard' => false],
            (new AgentCapabilities())->toArray()
        );
    }

    public function test_emits_the_enabled_capabilities(): void
    {
        $this->assertSame(
            ['streaming' => true, 'pushNotifications' => false, 'extendedAgentCard' => true],
            (new AgentCapabilities(streaming: true, extendedAgentCard: true))->toArray()
        );
    }

    /**
     * @dataProvider capabilities
     */
    public function test_round_trips_through_its_array_form(AgentCapabilities $capabilities): void
    {
        $this->assertSame(\serialize($capabilities), \serialize(AgentCapabilities::fromArray($capabilities->toArray())));
    }

    /**
     * @return array<string, array{AgentCapabilities}>
     */
    public static function capabilities(): array
    {
        return [
            'minimal' => [new AgentCapabilities()],
            'full' => [new AgentCapabilities(true, true, true, [new AgentExtension('https://example.com/ext', required: true)])],
        ];
    }

    public function test_missing_capabilities_read_as_not_supported(): void
    {
        $this->assertEquals(new AgentCapabilities(), AgentCapabilities::fromArray([]));
    }
}
