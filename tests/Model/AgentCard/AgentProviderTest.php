<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\AgentCard;

use NeuronCore\A2A\Model\AgentCard\AgentProvider;
use PHPUnit\Framework\TestCase;

class AgentProviderTest extends TestCase
{
    public function test_round_trips_through_its_array_form(): void
    {
        $provider = new AgentProvider('Example Inc.', 'https://example.com');

        $this->assertSame(\serialize($provider), \serialize(AgentProvider::fromArray($provider->toArray())));
    }

    public function test_missing_fields_read_as_empty(): void
    {
        $this->assertEquals(new AgentProvider('', ''), AgentProvider::fromArray([]));
    }
}
