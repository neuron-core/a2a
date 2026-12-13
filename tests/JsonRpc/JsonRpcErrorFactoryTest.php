<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\JsonRpc;

use NeuronCore\A2A\Exception\InvalidParamsException;
use NeuronCore\A2A\Exception\TaskNotFoundException;
use NeuronCore\A2A\JsonRpc\JsonRpcErrorFactory;
use PHPUnit\Framework\TestCase;

class JsonRpcErrorFactoryTest extends TestCase
{
    public function test_an_a2a_error_carries_its_reason_as_error_info(): void
    {
        $error = JsonRpcErrorFactory::fromException(new TaskNotFoundException(), 'req-1');

        $this->assertSame([
            'jsonrpc' => '2.0',
            'id' => 'req-1',
            'error' => [
                'code' => -32001,
                'message' => 'Task not found',
                'data' => [[
                    '@type' => 'type.googleapis.com/google.rpc.ErrorInfo',
                    'reason' => 'TASK_NOT_FOUND',
                    'domain' => 'a2a-protocol.org',
                ]],
            ],
        ], $error->toArray());
    }

    public function test_a_plain_json_rpc_error_carries_no_data(): void
    {
        $error = JsonRpcErrorFactory::fromException(new InvalidParamsException("Field 'id' is required."), null);

        $this->assertSame(
            ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32602, 'message' => "Field 'id' is required."]],
            $error->toArray()
        );
    }
}
