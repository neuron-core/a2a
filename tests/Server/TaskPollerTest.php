<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server;

use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\Event\TaskArtifactUpdateEvent;
use NeuronCore\A2A\Model\Event\TaskStatusUpdateEvent;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Server\A2AServer;
use NeuronCore\A2A\Server\TaskPoller;
use NeuronCore\A2A\Support\Json;
use NeuronCore\A2A\Tests\Server\Stub\RecordingTaskPoller;
use NeuronCore\A2A\Tests\Server\Stub\ScriptedTaskRepository;
use NeuronCore\A2A\Tests\Server\Stub\ServerRequests;
use PHPUnit\Framework\TestCase;

class TaskPollerTest extends TestCase
{
    use ServerRequests;

    public function test_the_server_polls_from_a_quarter_second_up_to_two_seconds_for_five_minutes_at_most(): void
    {
        $poller = new \ReflectionClass(TaskPoller::class);
        $timeout = (new \ReflectionMethod(A2AServer::class, '__construct'))->getParameters()[4];

        $this->assertSame(0.25, $poller->getConstant('FIRST_INTERVAL'));
        $this->assertSame(2.0, $poller->getConstant('MAX_INTERVAL'));
        $this->assertSame('pollTimeout', $timeout->getName());
        $this->assertSame(300.0, $timeout->getDefaultValue());
    }

    public function test_the_interval_doubles_while_nothing_changes_and_starts_over_after_a_change(): void
    {
        $working = $this->task(TaskState::WORKING);
        $poller = $this->poller([$working, $working, $working, $working, $working, $this->task(TaskState::INPUT_REQUIRED), $working]);

        $this->watched($poller, $working);

        $this->assertSame([0.25, 0.5, 1.0, 2.0, 2.0, 2.0, 0.25, 0.25], $poller->waits);
    }

    public function test_a_status_change_becomes_a_status_update(): void
    {
        $events = $this->watched($this->poller([$this->task(TaskState::COMPLETED)]), $this->task(TaskState::WORKING));

        $this->assertCount(1, $events);
        $this->assertSame(
            ['taskId' => 'task-1', 'contextId' => 'context-1', 'status' => $this->task(TaskState::COMPLETED)->status->toArray()],
            $events[0]?->toArray()
        );
    }

    public function test_only_new_or_changed_artifacts_and_a_changed_status_become_events(): void
    {
        $before = $this->task(TaskState::WORKING, artifacts: ['a-1' => 'same', 'a-2' => 'old']);
        $after = fn (): Task => $this->task(TaskState::WORKING, artifacts: ['a-1' => 'same', 'a-2' => 'new']);

        $events = $this->watched($this->poller([$after(), $after()]), $before);

        $this->assertCount(2, $events);
        $this->assertInstanceOf(TaskArtifactUpdateEvent::class, $events[0]);
        $this->assertSame('a-2', $events[0]->artifact->artifactId);
        $this->assertNull($events[1]);
    }

    public function test_artifacts_are_compared_by_their_wire_form_so_a_task_read_again_from_json_is_unchanged(): void
    {
        $json = '{"id":"task-1","contextId":"context-1","status":{"state":"TASK_STATE_WORKING","timestamp":"2026-12-10T12:00:00.000Z"},'
            . '"artifacts":[{"artifactId":"a-1","parts":[{"data":{"tool":"search","args":{}}}]}]}';
        $read = fn (): Task => Task::fromArray(Json::decode($json));

        $this->assertSame([null, null], $this->watched($this->poller([$read(), $read()]), $read()));
    }

    public function test_each_read_that_finds_no_change_yields_null(): void
    {
        $working = $this->task(TaskState::WORKING);

        $events = $this->watched($this->poller([$working, $working, $this->task(TaskState::COMPLETED)]), $working);

        $this->assertCount(3, $events);
        $this->assertSame([null, null], \array_slice($events, 0, 2));
        $this->assertInstanceOf(TaskStatusUpdateEvent::class, $events[2]);
    }

    public function test_a_new_status_message_is_a_new_status_even_at_the_same_state_and_time(): void
    {
        $events = $this->watched($this->poller([$this->task(TaskState::WORKING, statusMessage: 'Step 2.')]), $this->task(TaskState::WORKING));

        $this->assertInstanceOf(TaskStatusUpdateEvent::class, $events[0]);
    }

    public function test_a_new_timestamp_is_a_new_status_even_at_the_same_state(): void
    {
        $restamped = $this->task(TaskState::WORKING);
        $restamped->status->timestamp = '2026-12-10T12:00:01.000Z';

        $events = $this->watched($this->poller([$restamped]), $this->task(TaskState::WORKING));

        $this->assertInstanceOf(TaskStatusUpdateEvent::class, $events[0]);
    }

    public function test_it_stops_at_a_final_state(): void
    {
        $poller = $this->poller([$this->task(TaskState::FAILED), $this->task(TaskState::WORKING)]);

        $this->assertCount(1, $this->watched($poller, $this->task(TaskState::WORKING)));
        $this->assertCount(1, $poller->waits);
    }

    public function test_it_stops_when_the_task_waits_for_the_client_only_when_asked(): void
    {
        $found = [$this->task(TaskState::INPUT_REQUIRED), $this->task(TaskState::COMPLETED)];

        $this->assertCount(1, $this->watched($this->poller($found), $this->task(TaskState::WORKING), stopsWhenInterrupted: true));
        $this->assertCount(2, $this->watched($this->poller($found), $this->task(TaskState::WORKING), stopsWhenInterrupted: false));
    }

    public function test_it_ends_at_once_for_a_task_already_settled(): void
    {
        $poller = $this->poller([$this->task(TaskState::COMPLETED)]);

        $this->assertSame([], $this->watched($poller, $this->task(TaskState::AUTH_REQUIRED), stopsWhenInterrupted: true));
        $this->assertSame([], $poller->waits);
    }

    public function test_it_keeps_the_last_task_read(): void
    {
        $completed = $this->task(TaskState::COMPLETED);
        $watch = $this->poller([$completed])->watch($this->task(TaskState::WORKING), false);

        $this->assertCount(1, \iterator_to_array($watch, false));
        $this->assertEquals($completed, $watch->getReturn());
    }

    public function test_it_ends_at_the_timeout(): void
    {
        $poller = $this->poller([$this->task(TaskState::COMPLETED)], timeout: 0.0);

        $this->assertSame([], $this->watched($poller, $this->task(TaskState::WORKING)));
    }

    public function test_settled_waits_until_the_task_finishes_or_waits_for_the_client(): void
    {
        $waiting = $this->task(TaskState::INPUT_REQUIRED);
        $poller = $this->poller([$this->task(TaskState::WORKING), $waiting, $this->task(TaskState::COMPLETED)]);

        $this->assertEquals($waiting, $poller->settled($this->task(TaskState::WORKING)));
        $this->assertCount(2, $poller->waits);
    }

    /**
     * @param list<Task> $found
     */
    protected function poller(array $found, float $timeout = 60.0): RecordingTaskPoller
    {
        return new RecordingTaskPoller(new ScriptedTaskRepository($found), $timeout);
    }

    /**
     * @return list<TaskStatusUpdateEvent|TaskArtifactUpdateEvent|null>
     */
    protected function watched(RecordingTaskPoller $poller, Task $task, bool $stopsWhenInterrupted = false): array
    {
        return \iterator_to_array($poller->watch($task, $stopsWhenInterrupted), false);
    }
}
