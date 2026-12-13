<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\JsonRpc;

use NeuronCore\A2A\JsonRpc\JsonRpcResponse;
use PHPUnit\Framework\TestCase;

class JsonRpcResponseTest extends TestCase
{
    public function test_converts_to_a_result_envelope_echoing_the_id(): void
    {
        $this->assertSame(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['status' => 'ok']], (new JsonRpcResponse(['status' => 'ok'], 1))->toArray());
        $this->assertSame(['jsonrpc' => '2.0', 'id' => 'abc-123', 'result' => true], (new JsonRpcResponse(true, 'abc-123'))->toArray());
        $this->assertSame(['jsonrpc' => '2.0', 'id' => null, 'result' => 42], (new JsonRpcResponse(42))->toArray());
    }
}
