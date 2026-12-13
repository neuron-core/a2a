<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\JsonRpc;

use NeuronCore\A2A\JsonRpc\JsonRpcError;
use PHPUnit\Framework\TestCase;

class JsonRpcErrorTest extends TestCase
{
    public function test_converts_to_an_error_envelope_without_data_by_default(): void
    {
        $this->assertSame(
            ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Invalid JSON payload']],
            (new JsonRpcError(-32700, 'Invalid JSON payload'))->toArray()
        );
    }

    public function test_emits_the_data_and_the_id_when_set(): void
    {
        $this->assertSame(
            ['jsonrpc' => '2.0', 'id' => 2, 'error' => ['code' => -32603, 'message' => 'Internal error', 'data' => ['details' => 'Task not found']]],
            (new JsonRpcError(-32603, 'Internal error', ['details' => 'Task not found'], 2))->toArray()
        );
    }
}
