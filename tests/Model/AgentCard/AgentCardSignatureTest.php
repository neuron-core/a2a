<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\AgentCard;

use NeuronCore\A2A\Model\AgentCard\AgentCardSignature;
use PHPUnit\Framework\TestCase;

class AgentCardSignatureTest extends TestCase
{
    /**
     * @dataProvider signatures
     */
    public function test_round_trips_through_its_array_form(AgentCardSignature $signature): void
    {
        $this->assertSame(\serialize($signature), \serialize(AgentCardSignature::fromArray($signature->toArray())));
    }

    /**
     * @return array<string, array{AgentCardSignature}>
     */
    public static function signatures(): array
    {
        return [
            'minimal' => [new AgentCardSignature('eyJhbGciOiJFUzI1NiJ9', 'c2lnbmF0dXJl')],
            'full' => [new AgentCardSignature('eyJhbGciOiJFUzI1NiJ9', 'c2lnbmF0dXJl', ['kid' => 'key-1'])],
        ];
    }

    public function test_missing_fields_read_as_their_default(): void
    {
        $this->assertEquals(new AgentCardSignature('', ''), AgentCardSignature::fromArray([]));
    }
}
