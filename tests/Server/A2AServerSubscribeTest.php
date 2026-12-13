<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server;

use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Model\TaskStatus;
use NeuronCore\A2A\Server\TaskUpdater;
use NeuronCore\A2A\Tests\Server\Stub\ScriptedTaskRepository;
use NeuronCore\A2A\Tests\Server\Stub\ServerRequests;
use NeuronCore\A2A\Tests\Server\Stub\TestA2AServer;
use PHPUnit\Framework\TestCase;

class A2AServerSubscribeTest extends TestCase
{
    use ServerRequests;

    public function test_subscribing_to_an_unknown_task_is_task_not_found(): void
    {
        $answer = $this->server([])->handleRequest($this->request('SubscribeToTask', ['id' => 'unknown']));

        $this->assertSame(-32001, $this->error($answer)['code']);
    }

    public function test_subscribing_to_a_finished_task_is_a_plain_unsupported_operation_error(): void
    {
        $answer = $this->server([$this->task(TaskState::COMPLETED)])->handleRequest($this->request('SubscribeToTask', ['id' => 'task-1']));

        $this->assertSame(-32004, $this->error($answer)['code']);
    }

    public function test_a_subscription_starts_with_the_stored_task(): void
    {
        $task = $this->task(TaskState::WORKING);

        $envelopes = $this->streamed($this->server([$task])->handleRequest($this->request('SubscribeToTask', ['id' => 'task-1'])));

        $this->assertSame([['task' => $task->toArray()]], \array_column($envelopes, 'result'));
    }

    public function test_a_subscription_stays_open_while_the_task_waits_for_the_client_and_closes_at_the_final_state(): void
    {
        $server = $this->server([
            $this->task(TaskState::WORKING),
            $this->task(TaskState::INPUT_REQUIRED),
            $this->task(TaskState::WORKING, statusMessage: 'Thanks.'),
            $this->task(TaskState::COMPLETED),
            $this->task(TaskState::WORKING),
        ]);

        $envelopes = $this->streamed($server->handleRequest($this->request('SubscribeToTask', ['id' => 'task-1'])));

        $this->assertSame(
            ['task WORKING', 'statusUpdate INPUT_REQUIRED', 'statusUpdate WORKING', 'statusUpdate COMPLETED'],
            $this->outline($envelopes)
        );
    }

    public function test_a_claimed_follow_up_reaches_subscribers_as_working(): void
    {
        $waiting = $this->task(TaskState::INPUT_REQUIRED, statusMessage: 'Which city?');
        $answered = TaskUpdater::withMessage($waiting, new Message('m-2', Role::USER, [new TextPart('Rome')], 'context-1', 'task-1'));
        $claimed = TaskUpdater::withStatus($answered, new TaskStatus(TaskState::WORKING));
        $server = $this->server([$waiting, $claimed, $this->task(TaskState::COMPLETED)]);

        $envelopes = $this->streamed($server->handleRequest($this->request('SubscribeToTask', ['id' => 'task-1'])));

        $this->assertSame(['task INPUT_REQUIRED', 'statusUpdate WORKING', 'statusUpdate COMPLETED'], $this->outline($envelopes));
    }

    public function test_a_subscription_streams_each_new_or_changed_artifact_before_the_status(): void
    {
        $server = $this->server([
            $this->task(TaskState::WORKING, artifacts: ['a-1' => 'draft']),
            $this->task(TaskState::COMPLETED, artifacts: ['a-1' => 'final', 'a-2' => 'extra']),
        ]);

        $envelopes = $this->streamed($server->handleRequest($this->request('SubscribeToTask', ['id' => 'task-1'])));

        $this->assertSame(
            ['task WORKING', 'artifactUpdate a-1', 'artifactUpdate a-2', 'statusUpdate COMPLETED'],
            $this->outline($envelopes)
        );
        $this->assertSame([['text' => 'final']], $envelopes[1]['result']['artifactUpdate']['artifact']['parts']);
        $this->assertArrayNotHasKey('append', $envelopes[1]['result']['artifactUpdate']);
    }

    public function test_a_subscription_ends_when_the_task_disappears(): void
    {
        $envelopes = $this->streamed($this->server([$this->task(TaskState::WORKING)])->handleRequest($this->request('SubscribeToTask', ['id' => 'task-1'])));

        $this->assertSame(['task WORKING'], $this->outline($envelopes));
    }

    public function test_a_subscription_sends_a_keep_alive_for_each_read_without_change(): void
    {
        $server = $this->server([$this->task(TaskState::WORKING), $this->task(TaskState::WORKING), $this->task(TaskState::COMPLETED)]);

        $envelopes = $this->streamed($server->handleRequest($this->request('SubscribeToTask', ['id' => 'task-1'])));

        $this->assertSame(['task WORKING', 'keep-alive', 'statusUpdate COMPLETED'], $this->outline($envelopes));
    }

    public function test_a_subscription_needs_a_task_id(): void
    {
        $this->assertSame(-32602, $this->error($this->server([])->handleRequest($this->request('SubscribeToTask')))['code']);
    }

    /**
     * @param list<Task> $found
     */
    protected function server(array $found): TestA2AServer
    {
        return new TestA2AServer(new ScriptedTaskRepository($found), pollTimeout: 60.0);
    }
}
