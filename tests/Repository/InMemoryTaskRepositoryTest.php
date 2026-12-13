<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Repository;

use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Exception\InvalidParamsException;
use NeuronCore\A2A\Model\Request\ListTasksRequest;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Model\TaskStatus;
use NeuronCore\A2A\Repository\InMemoryTaskRepository;
use PHPUnit\Framework\TestCase;

class InMemoryTaskRepositoryTest extends TestCase
{
    protected InMemoryTaskRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new InMemoryTaskRepository();
    }

    public function test_saves_and_finds_a_copy_of_the_task(): void
    {
        $task = $this->task('task-1');

        $this->assertTrue($this->repository->save($task));
        $task->status->state = TaskState::FAILED;

        $found = $this->repository->find('task-1');
        $this->assertInstanceOf(Task::class, $found);
        $this->assertSame(TaskState::WORKING, $found->status->state);
        $this->assertNotSame($found, $this->repository->find('task-1'));
    }

    public function test_finds_nothing_for_an_unknown_task(): void
    {
        $this->assertNull($this->repository->find('unknown'));
    }

    public function test_a_finished_task_is_never_overwritten(): void
    {
        $this->repository->save($this->task('task-1', TaskState::CANCELED));

        $this->assertFalse($this->repository->save($this->task('task-1', TaskState::COMPLETED)));
        $this->assertSame(TaskState::CANCELED, $this->repository->find('task-1')?->status->state);
    }

    public function test_a_task_still_waiting_as_it_was_read_is_claimed(): void
    {
        $waiting = $this->task('task-1', TaskState::INPUT_REQUIRED, '2026-12-10T12:00:00.000Z');
        $this->repository->save($waiting);

        $this->assertTrue($this->repository->claim($this->task('task-1', TaskState::WORKING, '2026-12-10T12:00:01.000Z'), $waiting));
        $this->assertSame(TaskState::WORKING, $this->repository->find('task-1')?->status->state);
    }

    /**
     * @dataProvider changesSinceTheRead
     */
    public function test_a_task_that_changed_since_it_was_read_is_not_claimed(TaskState $state, string $timestamp): void
    {
        $waiting = $this->task('task-1', TaskState::INPUT_REQUIRED, '2026-12-10T12:00:00.000Z');
        $this->repository->save($this->task('task-1', $state, $timestamp));

        $this->assertFalse($this->repository->claim($this->task('task-1', TaskState::WORKING, '2026-12-10T12:00:03.000Z'), $waiting));
        $this->assertSame($timestamp, $this->repository->find('task-1')?->status->timestamp);
    }

    /**
     * @return array<string, array{TaskState, string}>
     */
    public static function changesSinceTheRead(): array
    {
        return [
            'claimed by another follow-up' => [TaskState::WORKING, '2026-12-10T12:00:01.000Z'],
            'waiting again after another round' => [TaskState::INPUT_REQUIRED, '2026-12-10T12:00:02.000Z'],
            'canceled' => [TaskState::CANCELED, '2026-12-10T12:00:01.000Z'],
        ];
    }

    public function test_an_unknown_task_is_not_claimed(): void
    {
        $waiting = $this->task('task-1', TaskState::INPUT_REQUIRED);

        $this->assertFalse($this->repository->claim($this->task('task-1'), $waiting));
        $this->assertNull($this->repository->find('task-1'));
    }

    public function test_lists_the_newest_status_first_then_by_id(): void
    {
        $this->saveTasks([
            'task-a' => '2026-12-10T10:00:00.000Z',
            'task-b' => '2026-12-10T12:00:00.000Z',
            'task-c' => '2026-12-10T11:00:00.000+00:00',
            'task-d' => '2026-12-10T12:00:00.000Z',
        ]);

        $this->assertSame(['task-d', 'task-b', 'task-c', 'task-a'], $this->listedIds(new ListTasksRequest(pageSize: 50)));
    }

    public function test_filters_by_context_status_and_status_time_and_counts_the_matches(): void
    {
        $this->saveTasks(['task-a' => '2026-12-10T10:00:00.000Z', 'task-b' => '2026-12-10T12:00:00.000Z']);
        $this->repository->save($this->task('task-c', TaskState::COMPLETED, '2026-12-10T12:00:00.000Z'));
        $other = $this->task('task-d', TaskState::WORKING, '2026-12-10T12:00:00.000Z');
        $other->contextId = 'context-2';
        $this->repository->save($other);

        $response = $this->repository->list(new ListTasksRequest(
            contextId: 'context-1',
            status: TaskState::WORKING,
            pageSize: 50,
            statusTimestampAfter: '2026-12-10T11:00:00Z',
        ));

        $this->assertSame(['task-b'], \array_column($response->tasks, 'id'));
        $this->assertSame(1, $response->totalSize);
    }

    public function test_the_status_time_filter_includes_the_given_time(): void
    {
        $this->saveTasks(['task-a' => '2026-12-10T12:00:00.000Z']);

        $this->assertSame(['task-a'], $this->listedIds(new ListTasksRequest(pageSize: 50, statusTimestampAfter: '2026-12-10T12:00:00Z')));
    }

    public function test_pages_follow_each_other_without_overlap_even_when_tasks_are_added(): void
    {
        $this->saveTasks([
            'task-a' => '2026-12-10T10:00:00.000Z',
            'task-b' => '2026-12-10T11:00:00.000Z',
            'task-c' => '2026-12-10T12:00:00.000Z',
        ]);

        $first = $this->repository->list(new ListTasksRequest(pageSize: 2));
        $this->saveTasks(['task-z' => '2026-12-10T13:00:00.000Z']);
        $second = $this->repository->list(new ListTasksRequest(pageSize: 2, pageToken: $first->nextPageToken));

        $this->assertTrue(\array_is_list($first->tasks));
        $this->assertSame(['task-c', 'task-b'], \array_column($first->tasks, 'id'));
        $this->assertSame(['task-a'], \array_column($second->tasks, 'id'));
        $this->assertSame('', $second->nextPageToken);
        $this->assertSame([2, 3, 2, 4], [$first->pageSize, $first->totalSize, $second->pageSize, $second->totalSize]);
    }

    /**
     * @dataProvider unreadablePageTokens
     */
    public function test_an_unreadable_page_token_is_refused(string $pageToken): void
    {
        $this->saveTasks(['task-a' => '2026-12-10T10:00:00.000Z']);

        $this->expectException(InvalidParamsException::class);
        $this->expectExceptionMessage("Field 'pageToken' is not a valid page token.");

        $this->repository->list(new ListTasksRequest(pageSize: 50, pageToken: $pageToken));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unreadablePageTokens(): array
    {
        return [
            'not base64' => ['***'],
            'well-formed base64 that is not a cursor' => ['abcd'],
        ];
    }

    public function test_generates_random_uuids(): void
    {
        $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

        $this->assertMatchesRegularExpression($uuid, $this->repository->generateTaskId());
        $this->assertMatchesRegularExpression($uuid, $this->repository->generateContextId());
        $this->assertNotSame($this->repository->generateTaskId(), $this->repository->generateTaskId());
    }

    /**
     * @param array<string, string> $timestamps Status timestamp by task id.
     */
    protected function saveTasks(array $timestamps): void
    {
        foreach ($timestamps as $id => $timestamp) {
            $this->repository->save($this->task($id, TaskState::WORKING, $timestamp));
        }
    }

    /**
     * @return list<string>
     */
    protected function listedIds(ListTasksRequest $request): array
    {
        return \array_column($this->repository->list($request)->tasks, 'id');
    }

    protected function task(string $id, TaskState $state = TaskState::WORKING, ?string $timestamp = null): Task
    {
        return new Task($id, 'context-1', new TaskStatus($state, timestamp: $timestamp));
    }
}
