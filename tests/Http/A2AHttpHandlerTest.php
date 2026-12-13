<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Http;

use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Http\A2AHttpHandler;
use NeuronCore\A2A\Http\HttpRequest;
use NeuronCore\A2A\Http\HttpResponse;
use NeuronCore\A2A\Model\AgentCard\AgentCapabilities;
use NeuronCore\A2A\Model\Part\DataPart;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Repository\InMemoryTaskRepository;
use NeuronCore\A2A\Server\RequestContext;
use NeuronCore\A2A\Support\Json;
use NeuronCore\A2A\Tests\Server\Stub\ScriptedHandler;
use NeuronCore\A2A\Tests\Server\Stub\ScriptedTaskRepository;
use NeuronCore\A2A\Tests\Server\Stub\ServerRequests;
use NeuronCore\A2A\Tests\Server\Stub\TestA2AServer;
use PHPUnit\Framework\TestCase;

class A2AHttpHandlerTest extends TestCase
{
    use ServerRequests;

    protected const VERSION_NOT_SUPPORTED = '{"jsonrpc":"2.0","id":7,"error":{"code":-32009,"message":"This agent supports A2A version 1.0 only.",'
        . '"data":[{"@type":"type.googleapis.com/google.rpc.ErrorInfo","reason":"VERSION_NOT_SUPPORTED","domain":"a2a-protocol.org"}]}}';

    protected const TASK_NOT_FOUND = '{"jsonrpc":"2.0","id":7,"error":{"code":-32001,"message":"Task not found",'
        . '"data":[{"@type":"type.googleapis.com/google.rpc.ErrorInfo","reason":"TASK_NOT_FOUND","domain":"a2a-protocol.org"}]}}';

    protected TestA2AServer $server;

    protected function setUp(): void
    {
        $this->server = new TestA2AServer();
    }

    public function test_a_get_on_any_path_ending_with_the_well_known_path_serves_the_card_without_a_version(): void
    {
        foreach (['/.well-known/agent-card.json', '/a2a/agent/.well-known/agent-card.json'] as $path) {
            $response = $this->handle(new HttpRequest('GET', $path));

            $this->assertSame(200, $response->status);
            $this->assertSame('application/json', $response->headers['Content-Type']);
            $this->assertSame('public, max-age=3600', $response->headers['Cache-Control']);
            $this->assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $response->headers['ETag']);
            $this->assertSame(Json::encode($this->server->getAgentCard()->toArray()), $response->body);
        }
    }

    public function test_a_head_on_the_card_is_answered_like_a_get(): void
    {
        $get = $this->handle(new HttpRequest('GET', '/a2a/agent/.well-known/agent-card.json'));

        $this->assertEquals($get, $this->handle(new HttpRequest('HEAD', '/a2a/agent/.well-known/agent-card.json')));
    }

    public function test_a_changed_card_gets_a_new_etag(): void
    {
        $etag = $this->handle(new HttpRequest('GET', '/.well-known/agent-card.json'))->headers['ETag'];
        $this->server = new TestA2AServer(capabilities: new AgentCapabilities(streaming: false));

        $response = $this->handle(new HttpRequest('GET', '/.well-known/agent-card.json', ['If-None-Match' => $etag]));

        $this->assertSame(200, $response->status);
        $this->assertNotSame($etag, $response->headers['ETag']);
    }

    public function test_a_card_the_client_already_has_is_not_sent_again(): void
    {
        $etag = $this->handle(new HttpRequest('GET', '/.well-known/agent-card.json'))->headers['ETag'];

        foreach ([$etag, "W/{$etag}", "\"other\", {$etag}"] as $ifNoneMatch) {
            $response = $this->handle(new HttpRequest('GET', '/.well-known/agent-card.json', ['if-none-match' => $ifNoneMatch]));

            $this->assertSame(304, $response->status);
            $this->assertSame(['Cache-Control' => 'public, max-age=3600', 'ETag' => $etag], $response->headers);
            $this->assertSame('', $response->body);
        }

        $stale = $this->handle(new HttpRequest('GET', '/.well-known/agent-card.json', ['If-None-Match' => '"other"']));
        $this->assertSame(200, $stale->status);
    }

    public function test_any_other_request_than_a_post_is_not_allowed(): void
    {
        foreach ([['GET', '/a2a'], ['PUT', '/'], ['HEAD', '/a2a']] as [$method, $path]) {
            $response = $this->handle(new HttpRequest($method, $path));

            $this->assertSame(405, $response->status);
            $this->assertSame(['Allow' => 'POST'], $response->headers);
        }
    }

    public function test_a_body_that_is_not_json_is_a_parse_error_with_a_null_id(): void
    {
        foreach (['', '{"jsonrpc": "2.0", "id": 7', 'GetTask'] as $body) {
            $this->assertJsonAnswer('{"jsonrpc":"2.0","id":null,"error":{"code":-32700,"message":"Invalid JSON payload"}}', $this->post($body));
        }
    }

    public function test_a_body_that_is_not_one_json_object_is_an_invalid_request_with_a_null_id(): void
    {
        foreach (['[]', '[{"jsonrpc":"2.0","id":7,"method":"GetTask"}]', '"GetTask"', '7', '{}'] as $body) {
            $this->assertJsonAnswer(
                '{"jsonrpc":"2.0","id":null,"error":{"code":-32600,"message":"Request payload validation error"}}',
                $this->post($body)
            );
        }
    }

    public function test_an_invalid_envelope_echoes_its_id_when_the_id_is_valid(): void
    {
        $answer = $this->answer($this->post('{"jsonrpc":"1.0","id":"req-1","method":"GetTask"}'));
        $this->assertSame('req-1', $answer['id']);
        $this->assertSame(-32600, $answer['error']['code']);

        $answer = $this->answer($this->post('{"jsonrpc":"2.0","id":1.5,"method":"GetTask"}'));
        $this->assertNull($answer['id']);
        $this->assertSame(-32600, $answer['error']['code']);
    }

    public function test_the_envelope_is_checked_before_the_version(): void
    {
        $answer = $this->answer($this->post('{"jsonrpc":"2.0","id":7}', []));

        $this->assertSame(-32600, $answer['error']['code']);
    }

    public function test_a_missing_or_unsupported_version_is_refused_before_the_server_reads_the_request(): void
    {
        $versions = [[], ['A2A-Version' => ''], ['A2A-Version' => '0.3'], ['A2A-Version' => '99.0'], ['A2A-Version' => '1'], ['A2A-Version' => '1.1']];

        foreach ($versions as $headers) {
            $this->assertJsonAnswer(static::VERSION_NOT_SUPPORTED, $this->post($this->rpc('GetTask', ['id' => 'missing']), $headers));
        }
    }

    public function test_version_1_0_is_accepted_whatever_its_patch_and_wherever_it_is_sent(): void
    {
        $requests = [
            [['a2a-version' => '1.0'], []],
            [['A2A-Version' => ' 1.0.3 '], []],
            [[], ['A2A-Version' => '1.0']],
        ];

        foreach ($requests as [$headers, $query]) {
            $this->assertJsonAnswer(static::TASK_NOT_FOUND, $this->post($this->rpc('GetTask', ['id' => 'missing']), $headers, $query));
        }
    }

    public function test_the_header_wins_over_the_query_parameter(): void
    {
        $response = $this->post($this->rpc('GetTask', ['id' => 'missing']), ['A2A-Version' => '99.0'], ['A2A-Version' => '1.0']);

        $this->assertJsonAnswer(static::VERSION_NOT_SUPPORTED, $response);
    }

    public function test_the_content_type_of_the_request_is_ignored(): void
    {
        $response = $this->post($this->rpc('GetTask', ['id' => 'missing']), ['A2A-Version' => '1.0', 'Content-Type' => 'text/plain']);

        $this->assertJsonAnswer(static::TASK_NOT_FOUND, $response);
    }

    public function test_the_answer_of_the_server_is_sent_as_json(): void
    {
        $repository = new InMemoryTaskRepository();
        $repository->save($this->task(TaskState::WORKING));
        $this->server = new TestA2AServer($repository);

        $response = $this->post($this->rpc('GetTask', ['id' => 'task-1', 'historyLength' => 0]));

        $this->assertJsonAnswer(Json::encode(['jsonrpc' => '2.0', 'id' => 7, 'result' => [
            'id' => 'task-1',
            'contextId' => 'context-1',
            'status' => ['state' => 'TASK_STATE_WORKING', 'timestamp' => '2026-12-10T12:00:00.000Z'],
        ]]), $response);
    }

    public function test_a_stream_is_sent_as_server_sent_events_one_envelope_per_data_line(): void
    {
        $this->server = new TestA2AServer(handler: new ScriptedHandler(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING, "Line one\nline two");
            yield $context->status(TaskState::COMPLETED);
        }));

        $response = $this->post($this->rpc('SendStreamingMessage', $this->sendParams()));

        $this->assertSame(200, $response->status);
        $this->assertSame(
            ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-cache', 'X-Accel-Buffering' => 'no'],
            $response->headers
        );
        $frames = $this->frames($response);
        foreach ($frames as $frame) {
            $this->assertMatchesRegularExpression('/^data: [^\n]+\n\n$/', $frame);
        }
        $envelopes = \array_map(fn (string $frame): array => Json::decode(\substr($frame, 6)), $frames);
        $this->assertSame(['task SUBMITTED', 'statusUpdate WORKING', 'statusUpdate COMPLETED'], $this->outline($envelopes));
        $this->assertSame([7, 7, 7], \array_column($envelopes, 'id'));
    }

    public function test_a_stream_body_is_produced_only_as_it_is_read(): void
    {
        $progress = new \stdClass();
        $progress->reached = false;
        $this->server = new TestA2AServer(handler: new ScriptedHandler(function (RequestContext $context) use ($progress): \Generator {
            yield $context->status(TaskState::WORKING);
            $progress->reached = true;
            yield $context->status(TaskState::COMPLETED);
        }));

        $response = $this->post($this->rpc('SendStreamingMessage', $this->sendParams()));

        $this->assertInstanceOf(\Generator::class, $response->body);
        $this->assertFalse($progress->reached);
        $this->assertCount(3, $this->frames($response));
        $this->assertTrue($progress->reached);
    }

    public function test_text_that_is_not_valid_utf8_is_still_answered_as_json(): void
    {
        $this->server = new TestA2AServer(handler: $this->invalidUtf8Handler());

        $answer = $this->answer($this->post($this->rpc('SendMessage', $this->sendParams())));

        $this->assertSame('TASK_STATE_COMPLETED', $answer['result']['task']['status']['state']);
        $this->assertSame([['text' => "caff\u{FFFD}"]], $answer['result']['task']['artifacts'][0]['parts']);
    }

    public function test_text_that_is_not_valid_utf8_is_still_streamed(): void
    {
        $this->server = new TestA2AServer(handler: $this->invalidUtf8Handler());

        $frames = $this->frames($this->post($this->rpc('SendStreamingMessage', $this->sendParams())));

        $envelopes = \array_map(fn (string $frame): array => Json::decode(\substr($frame, 6)), $frames);
        $this->assertSame(['task SUBMITTED', 'statusUpdate WORKING', 'artifactUpdate a-1', 'statusUpdate COMPLETED'], $this->outline($envelopes));
        $this->assertSame([['text' => "caff\u{FFFD}"]], $envelopes[2]['result']['artifactUpdate']['artifact']['parts']);
    }

    public function test_an_event_that_cannot_be_encoded_as_json_is_answered_as_a_failed_task_in_json(): void
    {
        $this->server = new TestA2AServer(handler: new ScriptedHandler(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->artifact([new DataPart(\NAN)], 'a-1');
            yield $context->status(TaskState::COMPLETED);
        }));

        $answer = $this->answer($this->post($this->rpc('SendMessage', $this->sendParams())));

        $this->assertSame('TASK_STATE_FAILED', $answer['result']['task']['status']['state']);
    }

    public function test_a_failure_during_a_stream_is_sent_as_its_last_data_frame(): void
    {
        $repository = new ScriptedTaskRepository(saveResults: [true, new \RuntimeException('store down')]);
        $this->server = new TestA2AServer($repository, new ScriptedHandler(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->status(TaskState::COMPLETED);
        }));

        $frames = $this->frames($this->post($this->rpc('SendStreamingMessage', $this->sendParams())));

        $this->assertCount(3, $frames);
        $this->assertSame("data: {\"jsonrpc\":\"2.0\",\"id\":7,\"error\":{\"code\":-32603,\"message\":\"Internal error\"}}\n\n", $frames[2]);
    }

    public function test_a_stream_writes_a_keep_alive_comment_while_nothing_changes(): void
    {
        $found = [$this->task(TaskState::WORKING), $this->task(TaskState::WORKING), $this->task(TaskState::COMPLETED)];
        $this->server = new TestA2AServer(new ScriptedTaskRepository($found), pollTimeout: 60.0);

        $frames = $this->frames($this->post($this->rpc('SubscribeToTask', ['id' => 'task-1'])));

        $this->assertCount(3, $frames);
        $this->assertSame(": keep-alive\n\n", $frames[1]);
        $this->assertStringStartsWith('data: ', $frames[2]);
    }

    public function test_a_failure_before_a_stream_starts_is_sent_as_json(): void
    {
        $this->server = new TestA2AServer(capabilities: new AgentCapabilities(streaming: false));

        $answer = $this->answer($this->post($this->rpc('SendStreamingMessage', $this->sendParams())));

        $this->assertSame(-32004, $answer['error']['code']);
    }

    /**
     * Text cut by substr() in the middle of a multibyte character, as an LLM answer truncated by bytes would be.
     */
    protected function invalidUtf8Handler(): ScriptedHandler
    {
        return new ScriptedHandler(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->artifact([new TextPart(\substr('caffè', 0, 5))], 'a-1');
            yield $context->status(TaskState::COMPLETED);
        });
    }

    protected function handle(HttpRequest $request): HttpResponse
    {
        return (new A2AHttpHandler($this->server))->handle($request);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     */
    protected function post(string $body, array $headers = ['A2A-Version' => '1.0'], array $query = []): HttpResponse
    {
        return $this->handle(new HttpRequest('POST', '/', $headers, $query, $body));
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function rpc(string $method, array $params): string
    {
        return Json::encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params]);
    }

    /**
     * @return array<string, mixed> The decoded JSON-RPC envelope of a plain JSON answer.
     */
    protected function answer(HttpResponse $response): array
    {
        $this->assertSame(200, $response->status);
        $this->assertSame(['Content-Type' => 'application/json'], $response->headers);
        $this->assertIsString($response->body);

        return Json::decode($response->body);
    }

    protected function assertJsonAnswer(string $expectedJson, HttpResponse $response): void
    {
        $this->answer($response);
        $this->assertSame($expectedJson, $response->body);
    }

    /**
     * @return list<string>
     */
    protected function frames(HttpResponse $response): array
    {
        $this->assertIsIterable($response->body);

        return \iterator_to_array($response->body, false);
    }
}
