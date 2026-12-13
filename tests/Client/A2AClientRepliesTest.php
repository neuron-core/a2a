<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Client;

use NeuronCore\A2A\Client\A2AClient;
use NeuronCore\A2A\Client\TransportException;
use NeuronCore\A2A\Exception\InternalErrorException;
use NeuronCore\A2A\Exception\TaskNotFoundException;
use NeuronCore\A2A\Http\HttpResponse;
use NeuronCore\A2A\Model\Response\ListTasksResponse;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Tests\Client\Stub\ClientRequests;
use NeuronCore\A2A\Tests\Client\Stub\ScriptedTransport;
use PHPUnit\Framework\TestCase;

/**
 * How the client reads what an agent answers, valid or not, through a transport that answers what each test scripts.
 * In the scripted bodies, {id} stands for the id of the request.
 */
class A2AClientRepliesTest extends TestCase
{
    use ClientRequests;

    protected const WORKING = '{"jsonrpc":"2.0","id":"{id}","result":{"statusUpdate":{"taskId":"t-1","contextId":"c-1","status":{"state":"TASK_STATE_WORKING"}}}}';

    protected const COMPLETED = '{"jsonrpc":"2.0","id":"{id}","result":{"statusUpdate":{"taskId":"t-1","contextId":"c-1","status":{"state":"TASK_STATE_COMPLETED"}}}}';

    protected const ARTIFACT = '{"jsonrpc":"2.0","id":"{id}","result":{"artifactUpdate":{"taskId":"t-1","contextId":"c-1","artifact":{"artifactId":"a-1","parts":[{"text":"caffè"}]}}}}';

    protected const TASK = '{"jsonrpc":"2.0","id":"{id}","result":{"task":{"id":"t-1","contextId":"c-1","status":{"state":"TASK_STATE_WORKING"}}}}';

    protected const TASK_NOT_FOUND = '{"jsonrpc":"2.0","id":"{id}","error":{"code":-32001,"message":"Task t-1 is gone."}}';

    /**
     * @dataProvider lineEnds
     */
    public function test_reads_events_whatever_their_line_ends(string $end): void
    {
        $body = 'data: ' . static::WORKING . "{$end}{$end}data: " . static::COMPLETED . "{$end}{$end}";

        $this->assertSame(['status WORKING', 'status COMPLETED'], $this->streamed($body));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function lineEnds(): array
    {
        return ['LF' => ["\n"], 'CRLF' => ["\r\n"], 'CR' => ["\r"]];
    }

    public function test_a_chunk_may_end_anywhere_even_inside_a_line_end_or_a_character(): void
    {
        $body = 'data: ' . static::WORKING . "\r\n\r\n: keep-alive\r\n\r\ndata: " . static::ARTIFACT . "\r\n\r\n";
        $expected = ['status WORKING', 'artifact caffè'];
        $length = \strlen($this->withId($body, \str_repeat('0', 36)));

        for ($cut = 1; $cut < $length; $cut++) {
            $this->assertSame($expected, $this->streamed($body, [$cut]), "Cut at byte {$cut}.");
        }

        $this->assertSame($expected, $this->streamed($body, \range(1, $length - 1)));
    }

    public function test_a_carriage_return_ending_a_chunk_and_a_line_feed_starting_the_next_end_one_line_only(): void
    {
        $chunks = fn (string $id): array => [
            'data: {"jsonrpc":"2.0",' . "\r",
            '',
            "\n",
            "data: \"id\":\"{$id}\",\r",
            "\ndata: \"result\":" . \strstr(static::WORKING, '{"statusUpdate"') . "\r",
            "\n\r\n",
        ];
        $client = $this->client(fn (string $id): HttpResponse => new HttpResponse(200, ['Content-Type' => 'text/event-stream'], $chunks($id)));

        $this->assertSame(['status WORKING'], $this->outlineItems(\iterator_to_array($client->sendStreamingMessage($this->message()), false)));
    }

    public function test_a_byte_order_mark_starting_the_stream_is_skipped_even_when_split_across_chunks(): void
    {
        $body = "\u{FEFF}data: " . static::WORKING . "\n\ndata: " . static::COMPLETED . "\n\n";

        $this->assertSame(['status WORKING', 'status COMPLETED'], $this->streamed($body));
        $this->assertSame(['status WORKING', 'status COMPLETED'], $this->streamed($body, [1, 2]));
    }

    public function test_the_data_lines_of_one_event_are_joined_and_comments_inside_it_are_skipped(): void
    {
        $body = "data: {\"jsonrpc\":\"2.0\",\n: keep-alive\ndata: \"id\":\"{id}\",\ndata:\"result\":" . \strstr(static::WORKING, '{"statusUpdate"') . "\n\n";

        $this->assertSame(['status WORKING'], $this->streamed($body));
    }

    public function test_data_lines_are_joined_with_a_line_feed_not_glued_together(): void
    {
        $body = "data: {\"jsonrpc\":\"2.0\",\"id\":\"{id}\",\"result\":{\"statusUpdate\":{\"taskId\":\"t-1\",\"contextId\":\"c-1\",\"status\":{\"state\":\"TASK_STATE_WORK\ndata: ING\"}}}}\n\n";

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage("The agent's reply is not valid: it is not JSON.");

        $this->streamed($body);
    }

    public function test_events_without_data_and_fields_other_than_data_are_ignored(): void
    {
        $body = "event: ping\n\nid: 7\nretry: 1000\n\n\n\nevent: message\nid: 8\nretry: 500\nunknown\nunknown-field: x\ndataset: x\ndata: " . static::WORKING . "\n\n";

        $this->assertSame(['status WORKING'], $this->streamed($body));
    }

    public function test_an_event_the_body_ends_before_is_dropped(): void
    {
        $this->assertSame(['status WORKING'], $this->streamed('data: ' . static::WORKING . "\n\ndata: " . static::COMPLETED . "\n"));
        $this->assertSame(['status WORKING'], $this->streamed('data: ' . static::WORKING . "\n\ndata: " . static::COMPLETED));
    }

    public function test_a_stream_may_come_as_a_single_string(): void
    {
        $body = 'data: ' . static::WORKING . "\n\ndata: " . static::COMPLETED . "\n\n";
        $client = $this->client(fn (string $id): HttpResponse => new HttpResponse(200, ['Content-Type' => 'text/event-stream'], $this->withId($body, $id)));

        $this->assertSame(['status WORKING', 'status COMPLETED'], $this->outlineItems(\iterator_to_array($client->sendStreamingMessage($this->message()), false)));
    }

    public function test_an_error_event_is_thrown_and_ends_the_stream(): void
    {
        $body = 'data: ' . static::WORKING . "\n\ndata: " . static::TASK_NOT_FOUND . "\n\ndata: " . static::COMPLETED . "\n\n";
        $items = [];

        try {
            foreach ($this->client($this->eventStream($body))->sendStreamingMessage($this->message()) as $item) {
                $items[] = $item;
            }
            $this->fail('The error event should have been thrown.');
        } catch (TaskNotFoundException $exception) {
            $this->assertSame('Task t-1 is gone.', $exception->getMessage());
            $this->assertCount(1, $items);
        }
    }

    public function test_an_event_answering_another_request_fails_after_the_earlier_items(): void
    {
        $body = 'data: ' . static::WORKING . "\n\ndata: " . $this->withId(static::COMPLETED, 'another') . "\n\n";
        $items = [];

        try {
            foreach ($this->client($this->eventStream($body))->sendStreamingMessage($this->message()) as $item) {
                $items[] = $item;
            }
            $this->fail('The event should have been refused.');
        } catch (TransportException $exception) {
            $this->assertSame(200, $exception->getCode());
            $this->assertSame("The agent's reply is not valid: it answers another request.", $exception->getMessage());
            $this->assertCount(1, $items);
        }
    }

    public function test_leaving_a_stream_early_releases_the_body(): void
    {
        $log = new \SplQueue();
        $client = $this->client(function (string $id) use ($log): HttpResponse {
            $body = (function () use ($id, $log): \Generator {
                try {
                    yield $this->withId('data: ' . static::WORKING . "\n\n", $id);
                    yield $this->withId('data: ' . static::COMPLETED . "\n\n", $id);
                } finally {
                    $log->push('body released');
                }
            })();

            return new HttpResponse(200, ['Content-Type' => 'text/event-stream'], $body);
        });
        $stream = $client->sendStreamingMessage($this->message());

        foreach ($stream as $item) {
            break;
        }
        $this->assertSame([], \iterator_to_array($log));
        unset($stream);

        $this->assertSame(['body released'], \iterator_to_array($log));
    }

    public function test_a_stream_request_answered_with_plain_json_yields_its_result_as_the_only_item(): void
    {
        $client = $this->client(fn (string $id): HttpResponse => new HttpResponse(200, ['content-type' => 'application/json'], $this->withId(static::TASK, $id)));

        $this->assertSame(['task WORKING'], $this->outlineItems(\iterator_to_array($client->subscribeToTask('t-1'), false)));
    }

    public function test_a_stream_request_answered_with_a_plain_json_error_throws_at_the_call(): void
    {
        $client = $this->client(fn (string $id): HttpResponse => new HttpResponse(200, ['Content-Type' => 'application/json'], $this->withId(static::TASK_NOT_FOUND, $id)));

        $this->expectException(TaskNotFoundException::class);

        $client->subscribeToTask('t-1');
    }

    public function test_a_plain_answer_may_come_in_chunks(): void
    {
        $client = $this->client(fn (string $id): HttpResponse => new HttpResponse(200, [], \str_split($this->withId(static::TASK, $id), 7)));

        $this->assertInstanceOf(Task::class, $client->sendMessage($this->message()));
    }

    public function test_a_subscription_refuses_a_message(): void
    {
        $message = '{"jsonrpc":"2.0","id":"{id}","result":{"message":{"messageId":"m-9","role":"ROLE_AGENT","parts":[{"text":"Hi"}]}}}';
        $stream = $this->client($this->eventStream("data: {$message}\n\n"))->subscribeToTask('t-1');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage("The agent's reply is not valid: Exactly one of task, statusUpdate, artifactUpdate must be set.");

        \iterator_to_array($stream);
    }

    /**
     * @dataProvider httpErrors
     */
    public function test_a_status_other_than_200_fails_with_that_status(\Closure $call): void
    {
        $client = $this->client(fn (): HttpResponse => new HttpResponse(401, ['Content-Type' => 'application/json'], '{"error":"unauthorized"}'));

        try {
            $call($client);
            $this->fail('The call should have failed.');
        } catch (TransportException $exception) {
            $this->assertSame(401, $exception->getCode());
            $this->assertSame('The agent answered with HTTP status 401.', $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{\Closure(A2AClient): mixed}>
     */
    public static function httpErrors(): array
    {
        return [
            'plain call' => [fn (A2AClient $client) => $client->getTask('t-1')],
            'stream, at the call' => [fn (A2AClient $client) => $client->subscribeToTask('t-1')],
        ];
    }

    /**
     * @dataProvider invalidReplies
     */
    public function test_a_reply_that_is_not_a_json_rpc_response_fails(string $reply, string $message): void
    {
        $client = $this->client(fn (string $id): HttpResponse => new HttpResponse(200, [], $this->withId($reply, $id)));

        try {
            $client->getTask('t-1');
            $this->fail('The reply should have been refused.');
        } catch (TransportException $exception) {
            $this->assertSame(200, $exception->getCode());
            $this->assertSame("The agent's reply is not valid: {$message}", $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidReplies(): array
    {
        $task = '{"id":"t-1","contextId":"c-1","status":{"state":"TASK_STATE_WORKING"}}';

        return [
            'html' => ['<html>Bad gateway</html>', 'it is not JSON.'],
            'empty body' => ['', 'it is not JSON.'],
            'no jsonrpc member' => ['{"id":"{id}","result":' . $task . '}', 'it is not a JSON-RPC response.'],
            'another jsonrpc version' => ['{"jsonrpc":"1.0","id":"{id}","result":' . $task . '}', 'it is not a JSON-RPC response.'],
            'neither result nor error' => ['{"jsonrpc":"2.0","id":"{id}"}', 'it is not a JSON-RPC response.'],
            'both result and error' => ['{"jsonrpc":"2.0","id":"{id}","result":' . $task . ',"error":{"code":-32001,"message":"x"}}', 'it is not a JSON-RPC response.'],
            'a batch' => ['[{"jsonrpc":"2.0","id":"{id}","result":' . $task . '}]', 'it is not a JSON-RPC response.'],
            'another id' => ['{"jsonrpc":"2.0","id":"another","result":' . $task . '}', 'it answers another request.'],
            'no id' => ['{"jsonrpc":"2.0","result":' . $task . '}', 'it answers another request.'],
            'error without code' => ['{"jsonrpc":"2.0","id":"{id}","error":{"message":"x"}}', 'its error has no code or no message.'],
            'error without message' => ['{"jsonrpc":"2.0","id":"{id}","error":{"code":-32001}}', 'its error has no code or no message.'],
            'error not an object' => ['{"jsonrpc":"2.0","id":"{id}","error":"Task not found"}', 'its error has no code or no message.'],
            'result not an object' => ['{"jsonrpc":"2.0","id":"{id}","result":"t-1"}', "Field 'result' must be an object."],
            'result a list' => ['{"jsonrpc":"2.0","id":"{id}","result":[' . $task . ']}', "Field 'result' must be an object."],
            'task without id' => ['{"jsonrpc":"2.0","id":"{id}","result":{"status":{"state":"TASK_STATE_WORKING"}}}', "Field 'id' is required."],
        ];
    }

    public function test_a_result_the_models_cannot_read_keeps_their_exception(): void
    {
        $client = $this->client(fn (string $id): HttpResponse => new HttpResponse(200, [], $this->withId('{"jsonrpc":"2.0","id":"{id}","result":{"id":"t-1"}}', $id)));

        try {
            $client->getTask('t-1');
            $this->fail('The reply should have been refused.');
        } catch (TransportException $exception) {
            $this->assertInstanceOf(\InvalidArgumentException::class, $exception->getPrevious());
        }
    }

    /**
     * @dataProvider sendMessageResults
     */
    public function test_a_send_message_result_must_be_a_task_or_a_message(string $result): void
    {
        $reply = '{"jsonrpc":"2.0","id":"{id}","result":' . $result . '}';
        $client = $this->client(fn (string $id): HttpResponse => new HttpResponse(200, [], $this->withId($reply, $id)));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage("The agent's reply is not valid: Exactly one of task, message must be set.");

        $client->sendMessage($this->message());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function sendMessageResults(): array
    {
        $task = '{"id":"t-1","contextId":"c-1","status":{"state":"TASK_STATE_WORKING"}}';
        $message = '{"messageId":"m-9","role":"ROLE_AGENT","parts":[{"text":"Hi"}]}';

        return [
            'neither' => ['{}'],
            'both' => ['{"task":' . $task . ',"message":' . $message . '}'],
            'a status update' => ['{"statusUpdate":{"taskId":"t-1","contextId":"c-1","status":{"state":"TASK_STATE_WORKING"}}}'],
        ];
    }

    public function test_an_error_is_thrown_whatever_its_id(): void
    {
        $client = $this->client(fn (): HttpResponse => new HttpResponse(200, [], '{"jsonrpc":"2.0","id":null,"error":{"code":-32001,"message":"Task t-1 is gone."}}'));

        $this->expectException(TaskNotFoundException::class);
        $this->expectExceptionMessage('Task t-1 is gone.');

        $client->getTask('t-1');
    }

    public function test_an_unknown_error_code_is_an_internal_error_that_keeps_the_code_and_the_message(): void
    {
        $client = $this->client(fn (string $id): HttpResponse => new HttpResponse(200, [], $this->withId('{"jsonrpc":"2.0","id":"{id}","error":{"code":-32099,"message":"Quota exceeded."}}', $id)));

        $this->expectException(InternalErrorException::class);
        $this->expectExceptionMessage('Error -32099: Quota exceeded.');

        $client->getTask('t-1');
    }

    public function test_reads_the_empty_list_protobuf_writes_as_an_empty_object(): void
    {
        $client = $this->client(fn (string $id): HttpResponse => new HttpResponse(200, [], $this->withId('{"jsonrpc":"2.0","id":"{id}","result":{}}', $id)));

        $this->assertEquals(new ListTasksResponse([]), $client->listTasks());
    }

    /**
     * @param \Closure(string): HttpResponse $answer
     */
    protected function client(\Closure $answer): A2AClient
    {
        return new A2AClient('https://agent.example.com/a2a', [], new ScriptedTransport($answer));
    }

    /**
     * An event stream answer: the body, with the request id in place of {id}, cut into chunks at the given offsets.
     *
     * @param list<int> $cuts
     * @return \Closure(string): HttpResponse
     */
    protected function eventStream(string $body, array $cuts = []): \Closure
    {
        return function (string $id) use ($body, $cuts): HttpResponse {
            $text = $this->withId($body, $id);
            $chunks = [];

            foreach (\array_map(null, [0, ...$cuts], [...$cuts, \strlen($text)]) as [$start, $end]) {
                $chunks[] = \substr($text, $start, $end - $start);
            }

            return new HttpResponse(200, ['content-type' => 'Text/Event-Stream; charset=utf-8'], $chunks);
        };
    }

    /**
     * Streams a message answered with the given event stream.
     *
     * @param list<int> $cuts
     * @return list<string> One line per item.
     */
    protected function streamed(string $body, array $cuts = []): array
    {
        return $this->outlineItems(\iterator_to_array($this->client($this->eventStream($body, $cuts))->sendStreamingMessage($this->message()), false));
    }

    protected function withId(string $text, string $id): string
    {
        return \str_replace('{id}', $id, $text);
    }
}
