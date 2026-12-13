<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\Event;

use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\Event\TaskStatusUpdateEvent;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\TaskStatus;
use NeuronCore\A2A\Support\Json;
use NeuronCore\A2A\Tests\Support\AssertsWireJson;
use PHPUnit\Framework\TestCase;

class TaskStatusUpdateEventTest extends TestCase
{
    use AssertsWireJson;

    public function test_emits_the_required_fields_only_by_default(): void
    {
        $event = new TaskStatusUpdateEvent('t-1', 'c-1', new TaskStatus(TaskState::COMPLETED, timestamp: '2026-12-10T12:00:00.123Z'));

        $this->assertWireJson(
            '{"taskId":"t-1","contextId":"c-1","status":{"state":"TASK_STATE_COMPLETED","timestamp":"2026-12-10T12:00:00.123Z"}}',
            $event->toArray()
        );
    }

    public function test_emits_metadata_when_set(): void
    {
        $event = new TaskStatusUpdateEvent('t-1', 'c-1', new TaskStatus(TaskState::WORKING), ['step' => 2]);

        $this->assertWireJson(
            '{"taskId":"t-1","contextId":"c-1","status":{"state":"TASK_STATE_WORKING"},"metadata":{"step":2}}',
            $event->toArray()
        );
    }

    /**
     * @dataProvider events
     */
    public function test_round_trips_through_its_array_form(TaskStatusUpdateEvent $event): void
    {
        $this->assertSame(\serialize($event), \serialize(TaskStatusUpdateEvent::fromArray($event->toArray())));
    }

    /**
     * @return array<string, array{TaskStatusUpdateEvent}>
     */
    public static function events(): array
    {
        $message = new Message('m-1', Role::AGENT, [new TextPart('Which city?')], 'c-1', 't-1');

        return [
            'minimal' => [new TaskStatusUpdateEvent('t-1', 'c-1', new TaskStatus(TaskState::WORKING))],
            'full' => [new TaskStatusUpdateEvent('t-1', 'c-1', new TaskStatus(TaskState::INPUT_REQUIRED, $message, '2026-12-10T12:00:00.123Z'), ['step' => 2])],
        ];
    }

    public function test_a_missing_context_id_reads_as_empty(): void
    {
        $event = TaskStatusUpdateEvent::fromArray(['taskId' => 't-1', 'status' => ['state' => 'TASK_STATE_WORKING']]);

        $this->assertSame('', $event->contextId);
    }

    /**
     * @dataProvider invalidEvents
     */
    public function test_refuses_an_event_without_task_id_or_status(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TaskStatusUpdateEvent::fromArray(Json::decode($json));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidEvents(): array
    {
        return [
            'missing task id' => ['{"contextId":"c-1","status":{"state":"TASK_STATE_WORKING"}}'],
            'missing status' => ['{"taskId":"t-1","contextId":"c-1"}'],
            'status without state' => ['{"taskId":"t-1","contextId":"c-1","status":{}}'],
        ];
    }
}
