<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server;

use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\JsonRpc\JsonRpcError;
use NeuronCore\A2A\Model\AgentCard\AgentCapabilities;
use NeuronCore\A2A\JsonRpc\JsonRpcResponse;
use NeuronCore\A2A\Repository\InMemoryTaskRepository;
use NeuronCore\A2A\Server\RequestContext;
use NeuronCore\A2A\Tests\Server\Stub\ScriptedHandler;
use NeuronCore\A2A\Tests\Server\Stub\ScriptedTaskRepository;
use NeuronCore\A2A\Tests\Server\Stub\ServerRequests;
use NeuronCore\A2A\Tests\Server\Stub\TestA2AServer;
use PHPUnit\Framework\TestCase;

class A2AServerDispatchTest extends TestCase
{
    use ServerRequests;

    public function test_unknown_methods_answer_method_not_found(): void
    {
        $error = $this->error((new TestA2AServer())->handleRequest($this->request('message/send')));

        $this->assertSame(['code' => -32601, 'message' => 'Method not found'], $error);
    }

    /**
     * @dataProvider pushNotificationMethods
     */
    public function test_push_notification_methods_are_refused_before_their_params_are_read(string $method): void
    {
        $answer = (new TestA2AServer())->handleRequest($this->request($method, ['task_id' => 'unknown', 'url' => 'https://example.com']));

        $this->assertSame([
            'code' => -32003,
            'message' => 'Push notifications are not supported',
            'data' => [[
                '@type' => 'type.googleapis.com/google.rpc.ErrorInfo',
                'reason' => 'PUSH_NOTIFICATION_NOT_SUPPORTED',
                'domain' => 'a2a-protocol.org',
            ]],
        ], $this->error($answer));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pushNotificationMethods(): array
    {
        return [
            'create' => ['CreateTaskPushNotificationConfig'],
            'get' => ['GetTaskPushNotificationConfig'],
            'list' => ['ListTaskPushNotificationConfigs'],
            'delete' => ['DeleteTaskPushNotificationConfig'],
        ];
    }

    /**
     * @dataProvider streamingMethods
     */
    public function test_streaming_methods_are_refused_without_the_streaming_capability_before_their_params_are_read(string $method): void
    {
        $server = new TestA2AServer(capabilities: new AgentCapabilities(streaming: false));

        $error = $this->error($server->handleRequest($this->request($method)));

        $this->assertSame(-32004, $error['code']);
        $this->assertSame('UNSUPPORTED_OPERATION', $error['data'][0]['reason']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function streamingMethods(): array
    {
        return [
            'send' => ['SendStreamingMessage'],
            'subscribe' => ['SubscribeToTask'],
        ];
    }

    public function test_the_extended_agent_card_is_refused_unless_the_card_declares_it(): void
    {
        $error = $this->error((new TestA2AServer())->handleRequest($this->request('GetExtendedAgentCard')));

        $this->assertSame(-32004, $error['code']);
    }

    public function test_the_extended_agent_card_is_the_agent_card_when_declared(): void
    {
        $server = new TestA2AServer(capabilities: new AgentCapabilities(extendedAgentCard: true));

        $this->assertSame($server->getAgentCard()->toArray(), $this->result($server->handleRequest($this->request('GetExtendedAgentCard'))));
    }

    public function test_bad_params_answer_invalid_params_with_the_reason_and_no_data(): void
    {
        $error = $this->error((new TestA2AServer())->handleRequest($this->request('SendMessage')));

        $this->assertSame(['code' => -32602, 'message' => "Field 'message' is required."], $error);
    }

    public function test_a2a_errors_carry_an_error_info_with_their_reason(): void
    {
        $error = $this->error((new TestA2AServer())->handleRequest($this->request('GetTask', ['id' => 'unknown'])));

        $this->assertSame([
            'code' => -32001,
            'message' => 'Task not found',
            'data' => [[
                '@type' => 'type.googleapis.com/google.rpc.ErrorInfo',
                'reason' => 'TASK_NOT_FOUND',
                'domain' => 'a2a-protocol.org',
            ]],
        ], $error);
    }

    public function test_any_other_failure_is_reported_and_answered_as_a_bare_internal_error(): void
    {
        $failure = new \RuntimeException('SQLSTATE[HY000]: secret connection string');
        $server = new TestA2AServer(new ScriptedTaskRepository(saveResults: [$failure]), new ScriptedHandler(
            fn (RequestContext $context): \Generator => yield $context->status(TaskState::COMPLETED)
        ));

        $error = $this->error($server->handleRequest($this->request('SendMessage', $this->sendParams())));

        $this->assertSame(['code' => -32603, 'message' => 'Internal error'], $error);
        $this->assertSame([$failure], $server->reported());
    }

    public function test_errors_echo_the_request_id(): void
    {
        $answer = (new TestA2AServer())->handleRequest($this->request('Unknown'));

        $this->assertInstanceOf(JsonRpcError::class, $answer);
        $this->assertSame(7, $answer->id);
    }

    public function test_results_echo_the_request_id(): void
    {
        $repository = new InMemoryTaskRepository();
        $repository->save($this->task(TaskState::WORKING));

        $answer = (new TestA2AServer($repository))->handleRequest($this->request('GetTask', ['id' => 'task-1']));

        $this->assertInstanceOf(JsonRpcResponse::class, $answer);
        $this->assertSame(7, $answer->id);
    }
}
