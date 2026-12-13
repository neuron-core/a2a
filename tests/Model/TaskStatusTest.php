<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model;

use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\TaskStatus;
use NeuronCore\A2A\Support\Json;
use NeuronCore\A2A\Tests\Support\AssertsWireJson;
use PHPUnit\Framework\TestCase;

class TaskStatusTest extends TestCase
{
    use AssertsWireJson;

    public function test_round_trips_proto_json(): void
    {
        $json = '{
            "state": "TASK_STATE_INPUT_REQUIRED",
            "message": {"messageId": "m-1", "role": "ROLE_AGENT", "parts": [{"text": "Which city?"}]},
            "timestamp": "2026-12-10T12:00:00.123Z"
        }';

        $status = TaskStatus::fromArray(Json::decode($json));

        $this->assertSame(TaskState::INPUT_REQUIRED, $status->state);
        $this->assertWireJson($json, $status->toArray());
    }

    public function test_omits_fields_holding_their_default(): void
    {
        $this->assertWireJson('{"state":"TASK_STATE_SUBMITTED"}', (new TaskStatus(TaskState::SUBMITTED))->toArray());
    }

    /**
     * @dataProvider invalidStatuses
     */
    public function test_rejects_invalid_input(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TaskStatus::fromArray(Json::decode($json));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidStatuses(): array
    {
        return [
            'missing state' => ['{"timestamp":"2026-12-10T12:00:00.000Z"}'],
            'unspecified state' => ['{"state":"TASK_STATE_UNSPECIFIED"}'],
            'legacy state name' => ['{"state":"completed"}'],
            'invalid timestamp' => ['{"state":"TASK_STATE_WORKING","timestamp":"not-a-timestamp"}'],
            'invalid message' => ['{"state":"TASK_STATE_WORKING","message":{"role":"ROLE_AGENT"}}'],
        ];
    }
}
