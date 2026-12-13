<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model;

use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\Artifact;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Model\TaskStatus;
use NeuronCore\A2A\Support\Json;
use NeuronCore\A2A\Tests\Support\AssertsWireJson;
use PHPUnit\Framework\TestCase;

class TaskTest extends TestCase
{
    use AssertsWireJson;

    public function test_round_trips_proto_json(): void
    {
        $json = '{
            "id": "t-1",
            "contextId": "c-1",
            "status": {"state": "TASK_STATE_COMPLETED", "timestamp": "2026-12-10T12:00:00.123Z"},
            "artifacts": [{"artifactId": "a-1", "parts": [{"text": "result"}]}],
            "history": [{"messageId": "m-1", "role": "ROLE_USER", "parts": [{"text": "go"}], "taskId": "t-1"}],
            "metadata": {"owner": "u-1", "tags": {}}
        }';

        $task = Task::fromArray(Json::decode($json));

        $this->assertInstanceOf(Artifact::class, $task->artifacts[0]);
        $this->assertInstanceOf(Message::class, $task->history[0]);
        $this->assertWireJson($json, $task->toArray());
    }

    public function test_reads_snake_case_fields(): void
    {
        $task = Task::fromArray(['id' => 't-1', 'context_id' => 'c-1', 'status' => ['state' => 'TASK_STATE_WORKING']]);

        $this->assertSame('c-1', $task->contextId);
    }

    public function test_a_missing_context_id_reads_as_empty(): void
    {
        $task = Task::fromArray(['id' => 't-1', 'status' => ['state' => 'TASK_STATE_WORKING']]);

        $this->assertSame('', $task->contextId);
    }

    public function test_emits_repeated_fields_as_json_arrays_whatever_their_keys(): void
    {
        $task = new Task(
            id: 't-1',
            contextId: 'c-1',
            status: new TaskStatus(TaskState::WORKING),
            history: [3 => new Message('m-1', Role::USER, [new TextPart('go')])],
            artifacts: [1 => new Artifact('a-1', [new TextPart('result')])],
        );

        $this->assertWireJson('{
            "id": "t-1",
            "contextId": "c-1",
            "status": {"state": "TASK_STATE_WORKING"},
            "artifacts": [{"artifactId": "a-1", "parts": [{"text": "result"}]}],
            "history": [{"messageId": "m-1", "role": "ROLE_USER", "parts": [{"text": "go"}]}]
        }', $task->toArray());
    }

    public function test_omits_fields_holding_their_default(): void
    {
        $task = new Task('t-1', 'c-1', new TaskStatus(TaskState::SUBMITTED));

        $this->assertWireJson('{"id":"t-1","contextId":"c-1","status":{"state":"TASK_STATE_SUBMITTED"}}', $task->toArray());
    }

    public function test_emits_keys_in_proto_order(): void
    {
        $task = new Task(
            id: 't-1',
            contextId: 'c-1',
            status: new TaskStatus(TaskState::WORKING),
            history: [new Message('m-1', Role::USER, [new TextPart('go')])],
            artifacts: [new Artifact('a-1', [new TextPart('result')])],
            metadata: ['priority' => 'high'],
        );

        $this->assertSame(['id', 'contextId', 'status', 'artifacts', 'history', 'metadata'], \array_keys($task->toArray()));
    }

    /**
     * @dataProvider invalidTasks
     */
    public function test_rejects_invalid_input(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Task::fromArray(Json::decode($json));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidTasks(): array
    {
        return [
            'missing id' => ['{"contextId":"c-1","status":{"state":"TASK_STATE_WORKING"}}'],
            'missing status' => ['{"id":"t-1","contextId":"c-1"}'],
            'history not a list' => ['{"id":"t-1","contextId":"c-1","status":{"state":"TASK_STATE_WORKING"},"history":{"a":1}}'],
            'metadata not an object' => ['{"id":"t-1","contextId":"c-1","status":{"state":"TASK_STATE_WORKING"},"metadata":[1]}'],
        ];
    }
}
