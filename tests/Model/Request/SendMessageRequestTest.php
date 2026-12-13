<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\Request;

use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\Request\SendMessageRequest;
use NeuronCore\A2A\Support\Json;
use NeuronCore\A2A\Tests\Support\AssertsWireJson;
use PHPUnit\Framework\TestCase;

class SendMessageRequestTest extends TestCase
{
    use AssertsWireJson;

    public function test_round_trips_proto_json(): void
    {
        $json = '{
            "message": {"messageId": "m-1", "role": "ROLE_USER", "parts": [{"text": "hi"}]},
            "configuration": {"historyLength": 2},
            "metadata": {"source": {}}
        }';

        $request = SendMessageRequest::fromArray(Json::decode($json));

        $this->assertSame(2, $request->configuration->historyLength);
        $this->assertWireJson($json, $request->toArray());
    }

    public function test_omits_default_configuration_and_ignores_tenant(): void
    {
        $request = SendMessageRequest::fromArray(Json::decode('{
            "tenant": "acme",
            "message": {"messageId": "m-1", "role": "ROLE_USER", "parts": [{"text": "hi"}]}
        }'));

        $this->assertWireJson('{"message":{"messageId":"m-1","role":"ROLE_USER","parts":[{"text":"hi"}]}}', $request->toArray());
    }

    public function test_configuration_defaults_when_built_in_code(): void
    {
        $request = new SendMessageRequest(new Message('m-1', Role::USER, [new TextPart('hi')]));

        $this->assertNull($request->configuration->historyLength);
        $this->assertFalse($request->configuration->returnImmediately);
    }

    /**
     * @dataProvider invalidRequests
     */
    public function test_rejects_invalid_input(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SendMessageRequest::fromArray(Json::decode($json));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidRequests(): array
    {
        return [
            'missing message' => ['{"configuration":{}}'],
            'message not an object' => ['{"message":"hi"}'],
            'invalid message' => ['{"message":{"messageId":"m-1","role":"ROLE_USER","parts":[]}}'],
            'invalid configuration' => ['{"message":{"messageId":"m-1","role":"ROLE_USER","parts":[{"text":"hi"}]},"configuration":{"historyLength":"all"}}'],
        ];
    }
}
