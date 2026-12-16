<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Server;

use NeuronCore\A2A\JsonRpc\JsonRpcError;
use NeuronCore\A2A\JsonRpc\JsonRpcResponse;
use NeuronCore\A2A\Model\Event\TaskArtifactUpdateEvent;
use NeuronCore\A2A\Model\Event\TaskStatusUpdateEvent;

/**
 * Turns a first result and the events that follow it into the JSON-RPC items of a stream.
 *
 * @internal
 */
class ResponseStream
{
    public function __construct(
        protected ErrorReporter $errors,
    ) {
    }

    /**
     * The stream is started before it is returned: from then on, the execution behind it runs to its end
     * even if the stream is dropped unread.
     *
     * @param array<string, mixed> $first
     * @param \Iterator<mixed, TaskStatusUpdateEvent|TaskArtifactUpdateEvent|null> $events
     * @return \Generator<int, JsonRpcResponse|JsonRpcError|null, mixed, void>
     */
    public function start(string|int|null $id, array $first, \Iterator $events, ?TaskExecution $execution = null): \Generator
    {
        $stream = $this->items($id, $first, $events, $execution);
        $stream->current();

        return $stream;
    }

    /**
     * Streams the first result, then each event; a null event ("still waiting") passes through as null.
     * The client may leave at any time: the script keeps running, and the execution behind the stream
     * still runs to its end so its work is saved.
     *
     * @param array<string, mixed> $first
     * @param \Iterator<mixed, TaskStatusUpdateEvent|TaskArtifactUpdateEvent|null> $events
     * @return \Generator<int, JsonRpcResponse|JsonRpcError|null, mixed, void>
     */
    protected function items(string|int|null $id, array $first, \Iterator $events, ?TaskExecution $execution): \Generator
    {
        \ignore_user_abort(true);
        \set_time_limit(0);

        try {
            yield new JsonRpcResponse($first, $id);

            $failure = $this->advance($events->rewind(...), $id);

            while ($failure === null && $events->valid()) {
                yield $this->item($events->current(), $id);
                $failure = $this->advance($events->next(...), $id);
            }

            if ($failure !== null) {
                yield $failure;
            }
        } finally {
            $this->errors->runOrReport(function () use ($execution): void {
                $execution?->finish();
            });
        }
    }

    /**
     * Moving on runs the handler or reads the store. Once the stream has started, a failure can only be
     * sent as its last item.
     */
    protected function advance(\Closure $move, string|int|null $id): ?JsonRpcError
    {
        try {
            $move();
        } catch (\Throwable $exception) {
            return $this->errors->toJsonRpcError($exception, $id);
        }

        return null;
    }

    protected function item(TaskStatusUpdateEvent|TaskArtifactUpdateEvent|null $event, string|int|null $id): ?JsonRpcResponse
    {
        return match (true) {
            $event instanceof TaskStatusUpdateEvent => new JsonRpcResponse(['statusUpdate' => $event->toArray()], $id),
            $event instanceof TaskArtifactUpdateEvent => new JsonRpcResponse(['artifactUpdate' => $event->toArray()], $id),
            default => null,
        };
    }
}
