<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\Part;

use NeuronCore\A2A\Model\Part\DataPart;
use PHPUnit\Framework\TestCase;

class DataPartTest extends TestCase
{
    public function test_only_the_data_is_emitted_by_default(): void
    {
        $data = ['string' => 'value', 'number' => 123, 'boolean' => true, 'list' => [1, 2], 'nested' => ['a' => 'b']];

        $this->assertSame(['data' => $data], (new DataPart($data))->toArray());
    }

    public function test_emits_the_optional_fields_when_set(): void
    {
        $part = new DataPart(['status' => 'ok'], 'application/json', 'status.json', ['source' => 'api']);

        $this->assertSame(
            ['data' => ['status' => 'ok'], 'metadata' => ['source' => 'api'], 'filename' => 'status.json', 'mediaType' => 'application/json'],
            $part->toArray()
        );
    }
}
