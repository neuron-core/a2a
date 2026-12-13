<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server;

use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Server\A2AServer;
use NeuronCore\A2A\Server\RequestContext;
use NeuronCore\A2A\Tests\Server\Stub\ScriptedHandler;
use NeuronCore\A2A\Tests\Server\Stub\ScriptedTaskRepository;
use NeuronCore\A2A\Tests\Server\Stub\ServerRequests;
use NeuronCore\A2A\Tests\Server\Stub\TestA2AServer;
use NeuronCore\A2A\Tests\Support\CapturesErrorLog;
use PHPUnit\Framework\TestCase;

class A2AServerConstructorTest extends TestCase
{
    use CapturesErrorLog;
    use ServerRequests;

    public function test_without_a_logger_the_server_writes_failures_to_the_php_error_log(): void
    {
        $server = new A2AServer(
            agentCard: (new TestA2AServer())->getAgentCard(),
            taskRepository: new ScriptedTaskRepository(saveResults: [new \RuntimeException('store down')]),
            messageHandler: new ScriptedHandler(fn (RequestContext $context): \Generator => yield $context->status(TaskState::COMPLETED)),
        );

        $error = $this->error($server->handleRequest($this->request('SendMessage', $this->sendParams())));

        $this->assertSame(-32603, $error['code']);
        $this->assertStringContainsString('RuntimeException: store down', (string) \file_get_contents($this->errorLog));
    }

    public function test_the_poll_timeout_bounds_a_subscription(): void
    {
        $server = new A2AServer(
            agentCard: (new TestA2AServer())->getAgentCard(),
            taskRepository: new ScriptedTaskRepository([$this->task(TaskState::WORKING), $this->task(TaskState::COMPLETED)]),
            messageHandler: new ScriptedHandler(),
            pollTimeout: 0.0,
        );

        $envelopes = $this->streamed($server->handleRequest($this->request('SubscribeToTask', ['id' => 'task-1'])));

        $this->assertSame(['task WORKING'], $this->outline($envelopes));
    }
}
