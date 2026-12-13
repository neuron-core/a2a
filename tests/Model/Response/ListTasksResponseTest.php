<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\Response;

use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\Response\ListTasksResponse;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Model\TaskStatus;
use NeuronCore\A2A\Tests\Support\AssertsWireJson;
use PHPUnit\Framework\TestCase;

class ListTasksResponseTest extends TestCase
{
    use AssertsWireJson;

    public function test_always_emits_its_four_fields(): void
    {
        $this->assertWireJson(
            '{"tasks":[],"nextPageToken":"","pageSize":0,"totalSize":0}',
            (new ListTasksResponse([]))->toArray()
        );
    }

    public function test_emits_the_tasks(): void
    {
        $response = new ListTasksResponse([new Task('t-1', 'c-1', new TaskStatus(TaskState::WORKING))], 'next', 1, 5);

        $this->assertWireJson(
            '{"tasks":[{"id":"t-1","contextId":"c-1","status":{"state":"TASK_STATE_WORKING"}}],"nextPageToken":"next","pageSize":1,"totalSize":5}',
            $response->toArray()
        );
    }

    /**
     * @dataProvider responses
     */
    public function test_round_trips_through_its_array_form(ListTasksResponse $response): void
    {
        $this->assertSame(\serialize($response), \serialize(ListTasksResponse::fromArray($response->toArray())));
    }

    /**
     * @return array<string, array{ListTasksResponse}>
     */
    public static function responses(): array
    {
        return [
            'minimal' => [new ListTasksResponse([])],
            'full' => [new ListTasksResponse([new Task('t-1', 'c-1', new TaskStatus(TaskState::WORKING), metadata: ['owner' => 'u-1'])], 'next', 1, 5)],
        ];
    }

    public function test_reads_the_empty_response_protobuf_writes_as_an_empty_object(): void
    {
        $this->assertEquals(new ListTasksResponse([]), ListTasksResponse::fromArray([]));
    }

    public function test_reads_sizes_written_as_strings(): void
    {
        $response = ListTasksResponse::fromArray(['pageSize' => '10', 'totalSize' => '42']);

        $this->assertSame(10, $response->pageSize);
        $this->assertSame(42, $response->totalSize);
    }

    public function test_refuses_tasks_that_are_not_a_list(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ListTasksResponse::fromArray(['tasks' => ['id' => 't-1']]);
    }
}
