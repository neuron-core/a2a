<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\JsonRpc;

use NeuronCore\A2A\Exception\InvalidRequestException;
use NeuronCore\A2A\JsonRpc\JsonRpcRequest;
use NeuronCore\A2A\Support\Json;
use PHPUnit\Framework\TestCase;

class JsonRpcRequestTest extends TestCase
{
    public function test_creates_request_from_array(): void
    {
        $request = JsonRpcRequest::fromArray([
            'jsonrpc' => '2.0',
            'method' => 'SendMessage',
            'params' => ['foo' => 'bar'],
            'id' => 1,
        ]);

        $this->assertSame('2.0', $request->jsonrpc);
        $this->assertSame('SendMessage', $request->method);
        $this->assertSame(['foo' => 'bar'], $request->params);
        $this->assertSame(1, $request->id);
    }

    /**
     * @dataProvider validIds
     */
    public function test_accepts_string_integer_and_null_ids(string $json, string|int|null $expected): void
    {
        $this->assertSame($expected, JsonRpcRequest::fromArray(Json::decode($json))->id);
    }

    /**
     * @return array<string, array{string, string|int|null}>
     */
    public static function validIds(): array
    {
        return [
            'string' => ['{"jsonrpc":"2.0","method":"GetTask","id":"abc-123"}', 'abc-123'],
            'integer' => ['{"jsonrpc":"2.0","method":"GetTask","id":7}', 7],
            'null' => ['{"jsonrpc":"2.0","method":"GetTask","id":null}', null],
            'absent' => ['{"jsonrpc":"2.0","method":"GetTask"}', null],
        ];
    }

    public function test_absent_params_become_an_empty_array(): void
    {
        $request = JsonRpcRequest::fromArray(['jsonrpc' => '2.0', 'method' => 'GetExtendedAgentCard', 'id' => 1]);

        $this->assertSame([], $request->params);
    }

    public function test_empty_object_params_become_an_empty_array(): void
    {
        $request = JsonRpcRequest::fromArray(Json::decode('{"jsonrpc":"2.0","method":"GetExtendedAgentCard","params":{},"id":1}'));

        $this->assertSame([], $request->params);
    }

    /**
     * @dataProvider invalidEnvelopes
     */
    public function test_rejects_an_invalid_envelope(string $json): void
    {
        $this->expectException(InvalidRequestException::class);
        $this->expectExceptionCode(-32600);

        JsonRpcRequest::fromArray(Json::decode($json));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidEnvelopes(): array
    {
        return [
            'missing jsonrpc' => ['{"method":"GetTask","id":1}'],
            'wrong jsonrpc version' => ['{"jsonrpc":"1.0","method":"GetTask","id":1}'],
            'numeric jsonrpc version' => ['{"jsonrpc":2.0,"method":"GetTask","id":1}'],
            'missing method' => ['{"jsonrpc":"2.0","id":1}'],
            'empty method' => ['{"jsonrpc":"2.0","method":"","id":1}'],
            'non-string method' => ['{"jsonrpc":"2.0","method":5,"id":1}'],
            'fractional id' => ['{"jsonrpc":"2.0","method":"GetTask","id":1.5}'],
            'boolean id' => ['{"jsonrpc":"2.0","method":"GetTask","id":true}'],
            'object id' => ['{"jsonrpc":"2.0","method":"GetTask","id":{"a":1}}'],
            'list params' => ['{"jsonrpc":"2.0","method":"GetTask","params":["t-1"],"id":1}'],
            'string params' => ['{"jsonrpc":"2.0","method":"GetTask","params":"t-1","id":1}'],
            'null params' => ['{"jsonrpc":"2.0","method":"GetTask","params":null,"id":1}'],
        ];
    }
}
