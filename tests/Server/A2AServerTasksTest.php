<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server;

use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Repository\InMemoryTaskRepository;
use NeuronCore\A2A\Tests\Server\Stub\CancelableHandler;
use NeuronCore\A2A\Tests\Server\Stub\ScriptedTaskRepository;
use NeuronCore\A2A\Tests\Server\Stub\ServerRequests;
use NeuronCore\A2A\Tests\Server\Stub\TestA2AServer;
use PHPUnit\Framework\TestCase;

class A2AServerTasksTest extends TestCase
{
    use ServerRequests;

    protected InMemoryTaskRepository $repository;

    protected TestA2AServer $server;

    protected function setUp(): void
    {
        $this->repository = new InMemoryTaskRepository();
        $this->server = new TestA2AServer($this->repository);
    }

    public function test_get_task_returns_the_stored_task(): void
    {
        $task = $this->task(TaskState::WORKING);
        $this->repository->save($task);

        $this->assertSame($task->toArray(), $this->result($this->server->handleRequest($this->request('GetTask', ['id' => 'task-1']))));
    }

    public function test_get_task_of_an_unknown_task_is_task_not_found(): void
    {
        $this->assertSame(-32001, $this->error($this->server->handleRequest($this->request('GetTask', ['id' => 'unknown'])))['code']);
    }

    public function test_get_task_needs_an_id(): void
    {
        $this->assertSame(-32602, $this->error($this->server->handleRequest($this->request('GetTask')))['code']);
    }

    public function test_get_task_trims_the_history_by_history_length_in_either_case(): void
    {
        $this->repository->save($this->task(TaskState::WORKING));

        $answer = $this->server->handleRequest($this->request('GetTask', ['id' => 'task-1', 'history_length' => 0]));

        $this->assertArrayNotHasKey('history', $this->result($answer));
    }

    public function test_get_task_refuses_a_negative_history_length(): void
    {
        $answer = $this->server->handleRequest($this->request('GetTask', ['id' => 'task-1', 'historyLength' => -1]));

        $this->assertSame(-32602, $this->error($answer)['code']);
    }

    public function test_list_tasks_filters_by_context_and_counts_the_matches(): void
    {
        $this->repository->save($this->task(TaskState::WORKING, 'task-1'));
        $this->repository->save($this->task(TaskState::WORKING, 'task-2'));
        $other = $this->task(TaskState::WORKING, 'task-3');
        $other->contextId = 'context-2';
        $this->repository->save($other);

        $result = $this->result($this->server->handleRequest($this->request('ListTasks', ['context_id' => 'context-1'])));

        $this->assertSame(['task-2', 'task-1'], \array_column($result['tasks'], 'id'));
        $this->assertSame(2, $result['totalSize']);
    }

    public function test_list_tasks_answers_all_four_fields_with_fifty_tasks_per_page_by_default(): void
    {
        $result = $this->result($this->server->handleRequest($this->request('ListTasks')));

        $this->assertSame(['tasks' => [], 'nextPageToken' => '', 'pageSize' => 50, 'totalSize' => 0], $result);
    }

    public function test_list_tasks_reads_the_page_size_from_a_numeric_string(): void
    {
        $result = $this->result($this->server->handleRequest($this->request('ListTasks', ['pageSize' => '10'])));

        $this->assertSame(10, $result['pageSize']);
    }

    /**
     * @dataProvider invalidListParams
     *
     * @param array<string, mixed> $params
     */
    public function test_list_tasks_refuses_invalid_params(array $params): void
    {
        $this->assertSame(-32602, $this->error($this->server->handleRequest($this->request('ListTasks', $params)))['code']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidListParams(): array
    {
        return [
            'page size zero' => [['pageSize' => 0]],
            'page size over a hundred' => [['pageSize' => 101]],
            'negative history length' => [['historyLength' => -1]],
            'unknown status' => [['status' => 'TASK_STATE_DONE']],
            'unknown status number' => [['status' => 99]],
            'unreadable timestamp' => [['statusTimestampAfter' => 'yesterday-ish']],
            'timestamp word' => [['statusTimestampAfter' => 'now']],
            'timestamp without offset' => [['statusTimestampAfter' => '2023-10-27T10:00:00']],
            'unreadable page token' => [['pageToken' => '***']],
            'base64 that is not a page token' => [['pageToken' => 'abcd']],
        ];
    }

    public function test_any_other_store_failure_while_listing_is_reported_as_an_internal_error(): void
    {
        $failure = new \InvalidArgumentException('SQLSTATE secret');
        $server = new TestA2AServer(new ScriptedTaskRepository(listFailure: $failure));

        $error = $this->error($server->handleRequest($this->request('ListTasks')));

        $this->assertSame(['code' => -32603, 'message' => 'Internal error'], $error);
        $this->assertSame([$failure], $server->reported());
    }

    public function test_list_tasks_filters_by_a_status_given_as_its_proto_number(): void
    {
        $this->repository->save($this->task(TaskState::WORKING, 'task-1'));
        $this->repository->save($this->task(TaskState::INPUT_REQUIRED, 'task-2'));

        $result = $this->result($this->server->handleRequest($this->request('ListTasks', ['status' => 6])));

        $this->assertSame(['task-2'], \array_column($result['tasks'], 'id'));
    }

    public function test_list_tasks_drops_artifacts_unless_asked_and_trims_history(): void
    {
        $this->repository->save($this->task(TaskState::COMPLETED, artifacts: ['a-1' => 'result']));

        $plain = $this->result($this->server->handleRequest($this->request('ListTasks', ['historyLength' => 0])))['tasks'][0];
        $full = $this->result($this->server->handleRequest($this->request('ListTasks', ['includeArtifacts' => true])))['tasks'][0];

        $this->assertArrayNotHasKey('artifacts', $plain);
        $this->assertArrayNotHasKey('history', $plain);
        $this->assertCount(1, $full['artifacts']);
        $this->assertCount(1, $full['history']);
    }

    public function test_cancel_task_stores_and_returns_the_canceled_task(): void
    {
        $this->repository->save($this->task(TaskState::INPUT_REQUIRED, statusMessage: 'Which city?'));

        $task = $this->result($this->server->handleRequest($this->request('CancelTask', ['id' => 'task-1'])));

        $this->assertSame('TASK_STATE_CANCELED', $task['status']['state']);
        $this->assertNotSame('2026-12-10T12:00:00.000Z', $task['status']['timestamp']);
        $this->assertSame(['m-0', 'm-agent'], \array_column($task['history'], 'messageId'));
        $this->assertSame($task, $this->repository->find('task-1')?->toArray());
    }

    public function test_cancel_task_of_an_unknown_task_is_task_not_found(): void
    {
        $this->assertSame(-32001, $this->error($this->server->handleRequest($this->request('CancelTask', ['id' => 'unknown'])))['code']);
    }

    /**
     * @dataProvider finalStates
     */
    public function test_a_finished_task_is_not_cancelable(TaskState $state): void
    {
        $this->repository->save($this->task($state));

        $error = $this->error($this->server->handleRequest($this->request('CancelTask', ['id' => 'task-1'])));

        $this->assertSame(-32002, $error['code']);
        $this->assertSame('TASK_NOT_CANCELABLE', $error['data'][0]['reason']);
    }

    /**
     * @return array<string, array{TaskState}>
     */
    public static function finalStates(): array
    {
        return [
            'completed' => [TaskState::COMPLETED],
            'canceled' => [TaskState::CANCELED],
            'rejected' => [TaskState::REJECTED],
            'failed' => [TaskState::FAILED],
        ];
    }

    public function test_a_task_finished_while_canceling_is_not_cancelable(): void
    {
        $server = new TestA2AServer(new ScriptedTaskRepository([$this->task(TaskState::WORKING)], [false]));

        $this->assertSame(-32002, $this->error($server->handleRequest($this->request('CancelTask', ['id' => 'task-1'])))['code']);
    }

    public function test_a_cancelable_handler_is_told_once_the_cancel_is_saved(): void
    {
        $this->repository->save($this->task(TaskState::WORKING));
        $storedWhenTold = null;
        $handler = new CancelableHandler(function (Task $task) use (&$storedWhenTold): void {
            $storedWhenTold = $this->repository->find($task->id)?->status->state;
        });

        (new TestA2AServer($this->repository, $handler))->handleRequest($this->request('CancelTask', ['id' => 'task-1']));

        $this->assertSame(['task-1'], \array_column($handler->canceled, 'id'));
        $this->assertSame(TaskState::CANCELED, $storedWhenTold);
    }

    public function test_a_failing_cancelable_handler_is_reported_and_the_task_still_canceled(): void
    {
        $this->repository->save($this->task(TaskState::WORKING));
        $failure = new \RuntimeException('worker unreachable');
        $server = new TestA2AServer($this->repository, new CancelableHandler(function () use ($failure): never {
            throw $failure;
        }));

        $task = $this->result($server->handleRequest($this->request('CancelTask', ['id' => 'task-1'])));

        $this->assertSame('TASK_STATE_CANCELED', $task['status']['state']);
        $this->assertSame([$failure], $server->reported());
    }
}
