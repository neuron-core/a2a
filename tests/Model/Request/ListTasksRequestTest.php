<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\Request;

use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\Request\ListTasksRequest;
use NeuronCore\A2A\Support\Json;
use NeuronCore\A2A\Tests\Support\AssertsWireJson;
use PHPUnit\Framework\TestCase;

class ListTasksRequestTest extends TestCase
{
    use AssertsWireJson;

    public function test_round_trips_proto_json(): void
    {
        $json = '{
            "contextId": "c-1",
            "status": "TASK_STATE_WORKING",
            "pageSize": 10,
            "pageToken": "abc",
            "historyLength": 0,
            "statusTimestampAfter": "2026-12-10T12:00:00.000Z",
            "includeArtifacts": true
        }';

        $request = ListTasksRequest::fromArray(Json::decode($json));

        $this->assertSame(TaskState::WORKING, $request->status);
        $this->assertWireJson($json, $request->toArray());
    }

    public function test_reads_snake_case_fields(): void
    {
        $request = ListTasksRequest::fromArray([
            'context_id' => 'c-1',
            'page_size' => 10,
            'page_token' => 'abc',
            'history_length' => 1,
            'status_timestamp_after' => '2026-12-10T12:00:00.000Z',
            'include_artifacts' => true,
        ]);

        $this->assertSame('c-1', $request->contextId);
        $this->assertSame(10, $request->pageSize);
        $this->assertSame('abc', $request->pageToken);
        $this->assertSame(1, $request->historyLength);
        $this->assertSame('2026-12-10T12:00:00.000Z', $request->statusTimestampAfter);
        $this->assertTrue($request->includeArtifacts);
    }

    public function test_an_unspecified_status_means_no_filter(): void
    {
        $this->assertNull(ListTasksRequest::fromArray(['status' => 'TASK_STATE_UNSPECIFIED'])->status);
    }

    public function test_a_status_also_reads_from_its_proto_number(): void
    {
        $this->assertSame(TaskState::WORKING, ListTasksRequest::fromArray(['status' => 2])->status);
        $this->assertSame(TaskState::AUTH_REQUIRED, ListTasksRequest::fromArray(['status' => 8])->status);
        $this->assertNull(ListTasksRequest::fromArray(['status' => 0])->status);
    }

    public function test_empty_strings_read_as_unset(): void
    {
        $request = ListTasksRequest::fromArray(['contextId' => '', 'pageToken' => '', 'statusTimestampAfter' => '']);

        $this->assertNull($request->contextId);
        $this->assertNull($request->pageToken);
        $this->assertNull($request->statusTimestampAfter);
    }

    public function test_defaults_when_empty(): void
    {
        $request = ListTasksRequest::fromArray([]);

        $this->assertNull($request->status);
        $this->assertNull($request->pageSize);
        $this->assertFalse($request->includeArtifacts);
        $this->assertSame([], $request->toArray());
    }

    /**
     * @dataProvider invalidRequests
     */
    public function test_rejects_invalid_input(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ListTasksRequest::fromArray(Json::decode($json));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidRequests(): array
    {
        return [
            'legacy status name' => ['{"status":"working"}'],
            'unknown status number' => ['{"status":99}'],
            'non-integer page size' => ['{"pageSize":"ten"}'],
            'invalid timestamp' => ['{"statusTimestampAfter":"not-a-timestamp"}'],
            'numeric include artifacts' => ['{"includeArtifacts":1}'],
        ];
    }
}
