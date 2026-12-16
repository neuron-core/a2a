<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Client;

use NeuronCore\A2A\Client\A2AClient;
use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Exception\A2AException;
use NeuronCore\A2A\Exception\TaskNotFoundException;
use NeuronCore\A2A\Exception\UnsupportedOperationException;
use NeuronCore\A2A\Http\A2AHttpHandler;
use NeuronCore\A2A\Model\AgentCard\AgentCapabilities;
use NeuronCore\A2A\Model\AgentCard\AgentCard;
use NeuronCore\A2A\Model\AgentCard\AgentInterface;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\Request\ListTasksRequest;
use NeuronCore\A2A\Model\Request\SendMessageRequest;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Repository\InMemoryTaskRepository;
use NeuronCore\A2A\Server\RequestContext;
use NeuronCore\A2A\Support\Json;
use NeuronCore\A2A\Tests\Client\Stub\ClientRequests;
use NeuronCore\A2A\Tests\Client\Stub\InProcessTransport;
use NeuronCore\A2A\Tests\Server\Stub\ScriptedHandler;
use NeuronCore\A2A\Tests\Server\Stub\ScriptedTaskRepository;
use NeuronCore\A2A\Tests\Server\Stub\ServerRequests;
use NeuronCore\A2A\Tests\Server\Stub\TestA2AServer;
use PHPUnit\Framework\TestCase;

/**
 * Every operation end to end, against A2AHttpHandler and A2AServer served in the same process.
 */
class A2AClientTest extends TestCase
{
    use ClientRequests;
    use ServerRequests;

    protected const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    protected InProcessTransport $transport;

    protected InMemoryTaskRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new InMemoryTaskRepository();
    }

    public function test_every_request_carries_the_version_the_json_headers_and_the_caller_headers(): void
    {
        $client = $this->client($this->agent(), ['Authorization' => 'Bearer token-1', 'A2A-Extensions' => 'https://example.com/ext']);

        $client->sendMessage($this->message());

        $request = $this->transport->requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('http://agent.example.com/a2a', $request['url']);
        $this->assertSame([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'A2A-Version' => '1.0',
            'Authorization' => 'Bearer token-1',
            'A2A-Extensions' => 'https://example.com/ext',
        ], $request['headers']);
    }

    public function test_the_protocol_headers_win_over_caller_headers_whatever_the_case_of_their_names(): void
    {
        $client = $this->client($this->agent(), [
            'content-type' => 'text/plain',
            'accept' => 'text/html',
            'a2a-version' => '0.3',
            'Authorization' => 'Bearer token-1',
            'x-trace' => 'trace-1',
        ]);

        $client->sendMessage($this->message());

        $this->assertSame([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'A2A-Version' => '1.0',
            'Authorization' => 'Bearer token-1',
            'x-trace' => 'trace-1',
        ], $this->transport->requests[0]['headers']);
    }

    /**
     * @dataProvider operations
     */
    public function test_each_operation_sends_its_json_rpc_request(\Closure $call, string $method, string $params, string $accept): void
    {
        $client = $this->client($this->agentWithTask());

        $this->complete($call($client));

        $request = $this->transport->requests[0];
        $sent = Json::decode($request['body']);
        $this->assertSame($accept, $request['headers']['Accept']);
        $this->assertSame('2.0', $sent['jsonrpc']);
        $this->assertMatchesRegularExpression(static::UUID_V4, $sent['id']);
        $this->assertSame($method, $sent['method']);
        $this->assertSame(Json::encode(Json::decode($params)), Json::encode($sent['params']));
    }

    /**
     * @dataProvider operations
     */
    public function test_each_operation_sends_the_tenant_of_the_agent_interface_when_set(\Closure $call, string $method, string $params): void
    {
        $client = $this->client($this->agentWithTask(), tenant: 'acme');

        $this->complete($call($client));

        $this->assertEquals(['tenant' => 'acme'] + (array) Json::decode($params), Json::decode($this->transport->requests[0]['body'])['params']);
    }

    /**
     * @return array<string, array{\Closure(A2AClient): mixed, string, string, string}>
     */
    public static function operations(): array
    {
        $message = new SendMessageRequest(new Message('m-1', Role::USER, [new TextPart('hello')]));
        $messageParams = '{"message":{"messageId":"m-1","role":"ROLE_USER","parts":[{"text":"hello"}]}}';

        return [
            'SendMessage' => [fn (A2AClient $client) => $client->sendMessage($message), 'SendMessage', $messageParams, 'application/json'],
            'SendStreamingMessage' => [fn (A2AClient $client) => $client->sendStreamingMessage($message), 'SendStreamingMessage', $messageParams, 'text/event-stream'],
            'GetTask' => [fn (A2AClient $client) => $client->getTask('task-1'), 'GetTask', '{"id":"task-1"}', 'application/json'],
            'GetTask with a history length' => [fn (A2AClient $client) => $client->getTask('task-1', 0), 'GetTask', '{"id":"task-1","historyLength":0}', 'application/json'],
            'ListTasks' => [fn (A2AClient $client) => $client->listTasks(), 'ListTasks', '{}', 'application/json'],
            'ListTasks with filters' => [
                fn (A2AClient $client) => $client->listTasks(new ListTasksRequest(contextId: 'context-1', status: TaskState::WORKING, pageSize: 10)),
                'ListTasks',
                '{"contextId":"context-1","status":"TASK_STATE_WORKING","pageSize":10}',
                'application/json',
            ],
            'CancelTask' => [fn (A2AClient $client) => $client->cancelTask('task-1'), 'CancelTask', '{"id":"task-1"}', 'application/json'],
            'SubscribeToTask' => [fn (A2AClient $client) => $client->subscribeToTask('task-1'), 'SubscribeToTask', '{"id":"task-1"}', 'text/event-stream'],
            'GetExtendedAgentCard' => [fn (A2AClient $client) => $client->getExtendedAgentCard(), 'GetExtendedAgentCard', '{}', 'application/json'],
        ];
    }

    public function test_from_card_calls_the_first_json_rpc_interface_for_a2a_1_with_its_tenant(): void
    {
        $card = $this->card([
            new AgentInterface('https://agent.example.com/grpc', 'GRPC', '1.0'),
            new AgentInterface('https://agent.example.com/v03', 'JSONRPC', '0.3'),
            new AgentInterface('https://agent.example.com/v10', 'JSONRPC', '10.0'),
            new AgentInterface('https://agent.example.com/v1', 'jsonrpc', '1.1', 'acme'),
            new AgentInterface('https://agent.example.com/other', 'JSONRPC', '1.0'),
        ]);
        $this->transport = new InProcessTransport(new A2AHttpHandler($this->agent()));

        A2AClient::fromCard($card, ['Authorization' => 'Bearer token-1'], $this->transport)->listTasks();

        $request = $this->transport->requests[0];
        $this->assertSame('https://agent.example.com/v1', $request['url']);
        $this->assertSame('Bearer token-1', $request['headers']['Authorization']);
        $this->assertSame('acme', Json::decode($request['body'])['params']['tenant']);
    }

    public function test_from_card_refuses_a_card_without_a_json_rpc_interface_for_a2a_1(): void
    {
        $card = $this->card([new AgentInterface('https://agent.example.com/grpc', 'GRPC'), new AgentInterface('https://agent.example.com', 'JSONRPC', '0.3')]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The agent offers no JSON-RPC interface for A2A 1.0.');

        A2AClient::fromCard($card);
    }

    public function test_send_message_returns_the_task(): void
    {
        $client = $this->client($this->agent(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->artifact([new TextPart('You said: hello')], 'a-1');
            yield $context->status(TaskState::COMPLETED);
        }));

        $task = $client->sendMessage($this->message());

        $this->assertInstanceOf(Task::class, $task);
        $this->assertSame(TaskState::COMPLETED, $task->status->state);
        $this->assertEquals([new TextPart('You said: hello')], $task->artifacts[0]->parts);
        $this->assertSame('m-1', $task->history[0]->messageId);
    }

    public function test_send_message_returns_a_direct_reply_as_a_message(): void
    {
        $client = $this->client($this->agent(fn (RequestContext $context): array => [$context->reply('Hi!')]));

        $reply = $client->sendMessage($this->message());

        $this->assertInstanceOf(Message::class, $reply);
        $this->assertSame(Role::AGENT, $reply->role);
        $this->assertEquals([new TextPart('Hi!')], $reply->parts);
    }

    public function test_a_follow_up_message_continues_the_task(): void
    {
        $client = $this->client($this->agent(fn (RequestContext $context): array => $context->message->messageId === 'm-1'
            ? [$context->status(TaskState::INPUT_REQUIRED, 'Which city?')]
            : [$context->status(TaskState::COMPLETED, 'Sunny in Rome.')]));

        $question = $client->sendMessage($this->message('Weather?'));
        $this->assertInstanceOf(Task::class, $question);
        $answer = $client->sendMessage($this->message('Rome', 'm-2', $question->id));

        $this->assertSame(TaskState::INPUT_REQUIRED, $question->status->state);
        $this->assertInstanceOf(Task::class, $answer);
        $this->assertSame($question->id, $answer->id);
        $this->assertSame(TaskState::COMPLETED, $answer->status->state);
        $this->assertEquals([new TextPart('Sunny in Rome.')], $answer->status->message?->parts);
    }

    public function test_get_task_returns_the_stored_task_with_the_history_length_asked(): void
    {
        $client = $this->client($this->agent(fn (RequestContext $context): array => [$context->status(TaskState::COMPLETED)]));
        $sent = $client->sendMessage($this->message());
        $this->assertInstanceOf(Task::class, $sent);

        $this->assertEquals($sent, $client->getTask($sent->id));
        $this->assertSame([], $client->getTask($sent->id, 0)->history);
    }

    public function test_list_tasks_returns_a_page_of_tasks(): void
    {
        $client = $this->client($this->agent(fn (RequestContext $context): array => [$context->status(TaskState::COMPLETED)]));
        $client->sendMessage($this->message());
        $client->sendMessage($this->message('again', 'm-2'));

        $all = $client->listTasks();
        $page = $client->listTasks(new ListTasksRequest(pageSize: 1));

        $this->assertCount(2, $all->tasks);
        $this->assertSame(2, $all->totalSize);
        $this->assertCount(1, $page->tasks);
        $this->assertNotSame('', $page->nextPageToken);
    }

    public function test_cancel_task_returns_the_canceled_task(): void
    {
        $client = $this->client($this->agent(fn (RequestContext $context): array => [$context->status(TaskState::WORKING)]));
        $working = $client->sendMessage($this->message());
        $this->assertInstanceOf(Task::class, $working);

        $canceled = $client->cancelTask($working->id);

        $this->assertSame($working->id, $canceled->id);
        $this->assertSame(TaskState::CANCELED, $canceled->status->state);
    }

    public function test_get_extended_agent_card_returns_the_card(): void
    {
        $agent = $this->agent();

        $this->assertEquals($agent->getAgentCard(), $this->client($agent)->getExtendedAgentCard());
    }

    public function test_a_streamed_message_yields_the_task_then_each_event(): void
    {
        $client = $this->client($this->agent(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->artifact([new TextPart('You said: hello')], 'a-1');
            yield $context->status(TaskState::COMPLETED);
        }));

        $items = \iterator_to_array($client->sendStreamingMessage($this->message()), false);

        $this->assertSame(['task SUBMITTED', 'status WORKING', 'artifact You said: hello', 'status COMPLETED'], $this->outlineItems($items));
    }

    public function test_a_streamed_direct_reply_yields_one_message(): void
    {
        $client = $this->client($this->agent(fn (RequestContext $context): array => [$context->reply('Hi!')]));

        $items = \iterator_to_array($client->sendStreamingMessage($this->message()), false);

        $this->assertSame(['message Hi!'], $this->outlineItems($items));
    }

    public function test_a_subscription_yields_the_task_then_its_changes_and_skips_keep_alives(): void
    {
        $tasks = [$this->task(TaskState::WORKING), $this->task(TaskState::WORKING), $this->task(TaskState::COMPLETED)];
        $client = $this->client(new TestA2AServer(new ScriptedTaskRepository($tasks), pollTimeout: 60.0));

        $items = \iterator_to_array($client->subscribeToTask('task-1'), false);

        $this->assertSame(['task WORKING', 'status COMPLETED'], $this->outlineItems($items));
    }

    /**
     * @dataProvider \NeuronCore\A2A\Tests\Exception\A2AExceptionTest::errors
     */
    public function test_each_a2a_error_the_agent_answers_is_thrown_as_its_exception(A2AException $error): void
    {
        $client = $this->client($this->agent(function () use ($error): never {
            throw new ($error::class)('Raised by the agent.');
        }));

        try {
            $client->sendMessage($this->message());
            $this->fail('The agent error should have been thrown.');
        } catch (A2AException $thrown) {
            $this->assertSame($error::class, $thrown::class);
            $this->assertSame('Raised by the agent.', $thrown->getMessage());
        }
    }

    public function test_an_error_answered_before_a_subscription_is_thrown_by_the_call(): void
    {
        $client = $this->client($this->agent());

        $this->expectException(TaskNotFoundException::class);

        $client->subscribeToTask('unknown');
    }

    public function test_an_error_answered_before_a_streamed_message_is_thrown_by_the_call(): void
    {
        $client = $this->client(new TestA2AServer(capabilities: new AgentCapabilities(streaming: false)));

        $this->expectException(UnsupportedOperationException::class);

        $client->sendStreamingMessage($this->message());
    }

    public function test_leaving_a_stream_early_releases_it_and_the_agent_still_finishes_its_work(): void
    {
        $log = new \SplQueue();
        $client = $this->client($this->agent(function (RequestContext $context) use ($log): \Generator {
            try {
                yield $context->status(TaskState::WORKING);
                yield $context->status(TaskState::COMPLETED);
            } finally {
                $log->push('handler finished');
            }
        }));
        $stream = $client->sendStreamingMessage($this->message());
        $first = null;

        foreach ($stream as $first) {
            break;
        }
        $this->assertInstanceOf(Task::class, $first);
        $this->assertSame([], \iterator_to_array($log));
        unset($stream);

        $this->assertSame(['handler finished'], \iterator_to_array($log));
        $this->assertSame(TaskState::COMPLETED, $this->repository->find($first->id)?->status->state);
    }

    /**
     * @param array<string, string> $headers
     */
    protected function client(TestA2AServer $agent, array $headers = [], ?string $tenant = null): A2AClient
    {
        $this->transport = new InProcessTransport(new A2AHttpHandler($agent));

        return new A2AClient('http://agent.example.com/a2a', $headers, $this->transport, $tenant);
    }

    /**
     * An agent with streaming and an extended card, whose handler yields what the script returns, and whose tasks are
     * kept in $this->repository.
     *
     * @param (\Closure(RequestContext): iterable<mixed>)|null $script
     */
    protected function agent(?\Closure $script = null): TestA2AServer
    {
        $script ??= fn (RequestContext $context): array => [$context->status(TaskState::COMPLETED)];

        return new TestA2AServer($this->repository, new ScriptedHandler($script), new AgentCapabilities(streaming: true, extendedAgentCard: true));
    }

    /**
     * The agent, storing the WORKING task "task-1".
     */
    protected function agentWithTask(): TestA2AServer
    {
        $this->repository->save($this->task(TaskState::WORKING));

        return $this->agent();
    }

    /**
     * @param array<AgentInterface> $interfaces
     */
    protected function card(array $interfaces): AgentCard
    {
        return new AgentCard('Agent', 'Does things', $interfaces, '1.0.0', new AgentCapabilities(), [], [], []);
    }

    /**
     * Reads a stream to its end.
     */
    protected function complete(mixed $result): void
    {
        if ($result instanceof \Generator) {
            \iterator_to_array($result, false);
        }
    }
}
