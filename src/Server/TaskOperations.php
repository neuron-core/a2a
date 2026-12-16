<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Server;

use NeuronCore\A2A\Contract\CancelableHandlerInterface;
use NeuronCore\A2A\Contract\MessageHandlerInterface;
use NeuronCore\A2A\Contract\TaskRepositoryInterface;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Exception\TaskNotCancelableException;
use NeuronCore\A2A\Exception\TaskNotFoundException;
use NeuronCore\A2A\Exception\UnsupportedOperationException;
use NeuronCore\A2A\JsonRpc\JsonRpcError;
use NeuronCore\A2A\JsonRpc\JsonRpcResponse;
use NeuronCore\A2A\Model\Request\ListTasksRequest;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Model\TaskStatus;

/**
 * GetTask, ListTasks, CancelTask and SubscribeToTask: what a client does with tasks that already exist.
 *
 * @internal
 */
class TaskOperations
{
    public function __construct(
        protected TaskRepositoryInterface $repository,
        protected MessageHandlerInterface $handler,
        protected TaskPoller $poller,
        protected ResponseStream $stream,
        protected ErrorReporter $errors,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getTask(string $taskId, ?int $historyLength): array
    {
        return TaskUpdater::withHistoryLength($this->findTask($taskId), $historyLength)->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function listTasks(ListTasksRequest $request): array
    {
        $response = $this->repository->list($request);
        $response->tasks = \array_map(function (Task $task) use ($request): Task {
            $task = TaskUpdater::withHistoryLength($task, $request->historyLength);
            $task->artifacts = $request->includeArtifacts ? $task->artifacts : [];

            return $task;
        }, $response->tasks);

        return $response->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelTask(string $taskId): array
    {
        $task = TaskUpdater::withStatus($this->findTask($taskId), new TaskStatus(TaskState::CANCELED));

        if (!$this->repository->save($task)) {
            throw new TaskNotCancelableException();
        }

        $this->stopHandler($task);

        return $task->toArray();
    }

    /**
     * @return \Generator<int, JsonRpcResponse|JsonRpcError|null, mixed, void>
     */
    public function subscribeToTask(string $taskId, string|int|null $id): \Generator
    {
        $task = $this->findTask($taskId);

        if ($task->status->state->isTerminal()) {
            throw new UnsupportedOperationException('The task is already finished.');
        }

        return $this->stream->start($id, ['task' => $task->toArray()], $this->poller->watch($task, false));
    }

    /**
     * The task is canceled whatever happens here, so a failure is only reported.
     */
    protected function stopHandler(Task $task): void
    {
        $handler = $this->handler;

        if ($handler instanceof CancelableHandlerInterface) {
            $this->errors->runOrReport(function () use ($handler, $task): void {
                $handler->cancel($task);
            });
        }
    }

    protected function findTask(string $taskId): Task
    {
        return $this->repository->find($taskId) ?? throw new TaskNotFoundException();
    }
}
