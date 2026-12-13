<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model;

use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\DataPart;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Support\Json;
use NeuronCore\A2A\Tests\Support\AssertsWireJson;
use PHPUnit\Framework\TestCase;

class MessageTest extends TestCase
{
    use AssertsWireJson;

    public function test_round_trips_proto_json(): void
    {
        $json = '{
            "messageId": "m-1",
            "role": "ROLE_USER",
            "parts": [{"text": "hi"}, {"data": {"a": {}}}],
            "contextId": "c-1",
            "taskId": "t-1",
            "metadata": {"trace": {}},
            "extensions": ["https://example.com/ext"],
            "referenceTaskIds": ["t-0"]
        }';

        $message = Message::fromArray(Json::decode($json));

        $this->assertSame(Role::USER, $message->role);
        $this->assertInstanceOf(TextPart::class, $message->parts[0]);
        $this->assertInstanceOf(DataPart::class, $message->parts[1]);
        $this->assertWireJson($json, $message->toArray());
    }

    public function test_reads_snake_case_fields(): void
    {
        $message = Message::fromArray(Json::decode('{
            "message_id": "m-1",
            "role": "ROLE_AGENT",
            "parts": [{"text": "hi", "media_type": "text/plain"}],
            "context_id": "c-1",
            "task_id": "t-1",
            "reference_task_ids": ["t-0"]
        }'));

        $this->assertWireJson('{
            "messageId": "m-1",
            "role": "ROLE_AGENT",
            "parts": [{"text": "hi", "mediaType": "text/plain"}],
            "contextId": "c-1",
            "taskId": "t-1",
            "referenceTaskIds": ["t-0"]
        }', $message->toArray());
    }

    public function test_omits_fields_holding_their_default(): void
    {
        $message = new Message('m-1', Role::USER, [new TextPart('hi')]);

        $this->assertWireJson('{"messageId":"m-1","role":"ROLE_USER","parts":[{"text":"hi"}]}', $message->toArray());
    }

    public function test_emits_repeated_fields_as_json_arrays_whatever_their_keys(): void
    {
        $message = new Message(
            messageId: 'm-1',
            role: Role::USER,
            parts: [1 => new TextPart('b')],
            extensions: [2 => 'https://example.com/ext'],
            referenceTaskIds: [5 => 't-0'],
        );

        $this->assertWireJson('{
            "messageId": "m-1",
            "role": "ROLE_USER",
            "parts": [{"text": "b"}],
            "extensions": ["https://example.com/ext"],
            "referenceTaskIds": ["t-0"]
        }', $message->toArray());
    }

    public function test_requires_at_least_one_part(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A message must have at least one part.');

        new Message('m-1', Role::USER, []);
    }

    /**
     * @dataProvider invalidMessages
     */
    public function test_rejects_invalid_input(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Message::fromArray(Json::decode($json));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidMessages(): array
    {
        return [
            'missing message id' => ['{"role":"ROLE_USER","parts":[{"text":"hi"}]}'],
            'missing role' => ['{"messageId":"m-1","parts":[{"text":"hi"}]}'],
            'unspecified role' => ['{"messageId":"m-1","role":"ROLE_UNSPECIFIED","parts":[{"text":"hi"}]}'],
            'legacy role name' => ['{"messageId":"m-1","role":"user","parts":[{"text":"hi"}]}'],
            'missing parts' => ['{"messageId":"m-1","role":"ROLE_USER"}'],
            'empty parts' => ['{"messageId":"m-1","role":"ROLE_USER","parts":[]}'],
            'parts not a list' => ['{"messageId":"m-1","role":"ROLE_USER","parts":{"text":"hi"}}'],
            'invalid part' => ['{"messageId":"m-1","role":"ROLE_USER","parts":[{"kind":"text"}]}'],
            'non-string extensions' => ['{"messageId":"m-1","role":"ROLE_USER","parts":[{"text":"hi"}],"extensions":[1]}'],
        ];
    }
}
