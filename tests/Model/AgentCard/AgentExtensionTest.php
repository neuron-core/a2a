<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\AgentCard;

use NeuronCore\A2A\Model\AgentCard\AgentExtension;
use PHPUnit\Framework\TestCase;

class AgentExtensionTest extends TestCase
{
    public function test_only_the_uri_is_emitted_by_default(): void
    {
        $this->assertSame(['uri' => 'https://example.com/ext'], (new AgentExtension('https://example.com/ext'))->toArray());
    }

    public function test_emits_the_optional_fields_when_set(): void
    {
        $extension = new AgentExtension('https://example.com/ext', 'Adds tracing', true, ['level' => 'debug']);

        $this->assertSame(
            ['uri' => 'https://example.com/ext', 'description' => 'Adds tracing', 'required' => true, 'params' => ['level' => 'debug']],
            $extension->toArray()
        );
    }

    /**
     * @dataProvider extensions
     */
    public function test_round_trips_through_its_array_form(AgentExtension $extension): void
    {
        $this->assertSame(\serialize($extension), \serialize(AgentExtension::fromArray($extension->toArray())));
    }

    /**
     * @return array<string, array{AgentExtension}>
     */
    public static function extensions(): array
    {
        return [
            'minimal' => [new AgentExtension('https://example.com/ext')],
            'full' => [new AgentExtension('https://example.com/ext', 'Adds tracing', true, ['level' => 'debug', 'sampling' => ['rate' => 0.5]])],
        ];
    }
}
