<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server;

use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\JsonRpc\JsonRpcError;
use NeuronCore\A2A\Model\Part\DataPart;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Repository\InMemoryTaskRepository;
use NeuronCore\A2A\Server\RequestContext;
use NeuronCore\A2A\Tests\Server\Stub\ScriptedHandler;
use NeuronCore\A2A\Tests\Server\Stub\ScriptedTaskRepository;
use NeuronCore\A2A\Tests\Server\Stub\ServerRequests;
use NeuronCore\A2A\Tests\Server\Stub\TestA2AServer;
use PHPUnit\Framework\TestCase;

class A2AServerStreamingTest extends TestCase
{
    use ServerRequests;

    protected const TIMESTAMP = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/';

    protected InMemoryTaskRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new InMemoryTaskRepository();
    }

    public function test_a_stream_sends_the_task_then_each_event_and_closes_at_the_final_state(): void
    {
        $server = $this->server(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->artifact([new TextPart('result')], 'a-1');
            yield $context->status(TaskState::COMPLETED);
            yield $context->status(TaskState::WORKING);
        });

        $envelopes = $this->streamed($server->handleRequest($this->request('SendStreamingMessage', $this->sendParams())));

        $this->assertSame(
            ['task SUBMITTED', 'statusUpdate WORKING', 'artifactUpdate a-1', 'statusUpdate COMPLETED'],
            $this->outline($envelopes)
        );
        $this->assertSame(['jsonrpc' => '2.0', 'id' => 7], \array_slice($envelopes[0], 0, 2));
    }

    public function test_the_first_item_is_the_task_before_the_first_event_with_its_history_trimmed(): void
    {
        $server = $this->server(fn (RequestContext $context): \Generator => yield $context->status(TaskState::COMPLETED));

        $envelopes = $this->streamed($server->handleRequest($this->request('SendStreamingMessage', $this->sendParams([], ['historyLength' => 0]))));

        $snapshot = $envelopes[0]['result']['task'];
        $this->assertSame('TASK_STATE_SUBMITTED', $snapshot['status']['state']);
        $this->assertArrayHasKey('timestamp', $snapshot['status']);
        $this->assertArrayNotHasKey('history', $snapshot);
    }

    public function test_the_task_is_stored_with_its_first_event_before_the_client_reads_its_id(): void
    {
        $stream = $this->server(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->status(TaskState::COMPLETED);
        })->handleRequest($this->request('SendStreamingMessage', $this->sendParams()));
        $this->assertInstanceOf(\Generator::class, $stream);

        $snapshot = $stream->current()->result['task'];

        $this->assertSame('TASK_STATE_SUBMITTED', $snapshot['status']['state']);
        $this->assertSame(TaskState::WORKING, $this->repository->find($snapshot['id'])?->status->state);
    }

    public function test_a_stream_closes_right_after_the_task_waits_for_the_client_even_if_the_handler_goes_on(): void
    {
        $server = $this->server(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::INPUT_REQUIRED, 'Which city?');
            yield $context->artifact([new TextPart('late')], 'a-9');
        });

        $envelopes = $this->streamed($server->handleRequest($this->request('SendStreamingMessage', $this->sendParams())));

        $this->assertSame(['task SUBMITTED', 'statusUpdate INPUT_REQUIRED'], $this->outline($envelopes));
        $stored = $this->repository->find($envelopes[0]['result']['task']['id']);
        $this->assertInstanceOf(Task::class, $stored);
        $this->assertSame(['a-9'], \array_column($stored->artifacts, 'artifactId'));
    }

    public function test_streamed_events_carry_their_full_payload_and_the_server_timestamp(): void
    {
        $server = $this->server(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->artifact([new TextPart('x')], 'a-1', append: true);
            yield $context->status(TaskState::COMPLETED);
        });

        $envelopes = $this->streamed($server->handleRequest($this->request('SendStreamingMessage', $this->sendParams())));

        $task = $envelopes[0]['result']['task'];
        $ids = ['taskId' => $task['id'], 'contextId' => $task['contextId']];
        $working = $envelopes[1]['result']['statusUpdate'];
        $completed = $envelopes[3]['result']['statusUpdate'];
        $this->assertSame($ids + ['status' => ['state' => 'TASK_STATE_WORKING', 'timestamp' => $working['status']['timestamp']]], $working);
        $this->assertMatchesRegularExpression(static::TIMESTAMP, $working['status']['timestamp']);
        $this->assertSame(
            $ids + ['artifact' => ['artifactId' => 'a-1', 'parts' => [['text' => 'x']]], 'append' => true],
            $envelopes[2]['result']['artifactUpdate']
        );
        $this->assertSame('TASK_STATE_COMPLETED', $completed['status']['state']);
        $this->assertMatchesRegularExpression(static::TIMESTAMP, $completed['status']['timestamp']);
    }

    public function test_a_follow_up_stream_starts_with_the_claimed_task_and_the_new_message(): void
    {
        $this->repository->save($this->task(TaskState::INPUT_REQUIRED));
        $server = $this->server(fn (RequestContext $context): \Generator => yield $context->status(TaskState::COMPLETED));

        $envelopes = $this->streamed($server->handleRequest($this->request('SendStreamingMessage', $this->sendParams(['taskId' => 'task-1', 'messageId' => 'm-2']))));

        $snapshot = $envelopes[0]['result']['task'];
        $this->assertSame('TASK_STATE_WORKING', $snapshot['status']['state']);
        $this->assertSame(['m-0', 'm-2'], \array_column($snapshot['history'], 'messageId'));
    }

    public function test_a_direct_reply_is_streamed_alone(): void
    {
        $server = $this->server(fn (RequestContext $context): \Generator => yield $context->reply('Hi!'));

        $envelopes = $this->streamed($server->handleRequest($this->request('SendStreamingMessage', $this->sendParams())));

        $this->assertSame(['message'], $this->outline($envelopes));
    }

    public function test_errors_before_the_first_event_are_answered_as_plain_errors(): void
    {
        $answer = $this->server(fn (): array => [])->handleRequest($this->request('SendStreamingMessage', $this->sendParams()));

        $this->assertInstanceOf(JsonRpcError::class, $answer);
        $this->assertSame(-32006, $answer->code);
    }

    public function test_a_store_failure_while_saving_the_first_event_is_answered_as_a_plain_error(): void
    {
        $failure = new \RuntimeException('store down');
        $server = new TestA2AServer(new ScriptedTaskRepository(saveResults: [$failure]), new ScriptedHandler(
            fn (RequestContext $context): \Generator => yield $context->status(TaskState::WORKING)
        ));

        $answer = $server->handleRequest($this->request('SendStreamingMessage', $this->sendParams()));

        $this->assertSame(['code' => -32603, 'message' => 'Internal error'], $this->error($answer));
        $this->assertSame([$failure], $server->reported());
    }

    public function test_the_first_handler_event_is_read_before_the_stream_is_returned(): void
    {
        $read = false;
        $server = $this->server(function (RequestContext $context) use (&$read): \Generator {
            $read = true;
            yield $context->status(TaskState::COMPLETED);
        });

        $server->handleRequest($this->request('SendStreamingMessage', $this->sendParams()));

        $this->assertTrue($read);
    }

    public function test_the_script_keeps_running_once_the_stream_starts_even_if_the_client_leaves(): void
    {
        \ignore_user_abort(false);

        $stream = $this->server(fn (RequestContext $context): \Generator => yield $context->status(TaskState::COMPLETED))
            ->handleRequest($this->request('SendStreamingMessage', $this->sendParams()));

        $this->assertInstanceOf(\Generator::class, $stream);
        $this->assertSame(1, \ignore_user_abort());
    }

    public function test_a_stream_dropped_before_it_is_read_still_runs_the_handler_to_its_end(): void
    {
        $this->repository->save($this->task(TaskState::INPUT_REQUIRED));
        $stream = $this->server(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->status(TaskState::COMPLETED);
        })->handleRequest($this->request('SendStreamingMessage', $this->sendParams(['taskId' => 'task-1', 'messageId' => 'm-2'])));
        $this->assertInstanceOf(\Generator::class, $stream);

        unset($stream);

        $this->assertSame(TaskState::COMPLETED, $this->repository->find('task-1')?->status->state);
    }

    public function test_a_failure_while_finishing_a_dropped_stream_is_only_reported(): void
    {
        $failure = new \RuntimeException('store down');
        $repository = new ScriptedTaskRepository(saveResults: [true, $failure]);
        $server = new TestA2AServer($repository, new ScriptedHandler(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->status(TaskState::COMPLETED);
        }));
        $stream = $server->handleRequest($this->request('SendStreamingMessage', $this->sendParams()));
        $this->assertInstanceOf(\Generator::class, $stream);

        unset($stream);

        $this->assertSame([$failure], $server->reported());
    }

    public function test_a_failing_handler_cleanup_is_reported_and_the_stream_ends_normally(): void
    {
        $failure = new \RuntimeException('cleanup failed');
        $server = $this->server(function (RequestContext $context) use ($failure): \Generator {
            try {
                yield $context->status(TaskState::COMPLETED);
            } finally {
                throw $failure;
            }
        });

        $envelopes = $this->streamed($server->handleRequest($this->request('SendStreamingMessage', $this->sendParams())));

        $this->assertSame(['task SUBMITTED', 'statusUpdate COMPLETED'], $this->outline($envelopes));
        $this->assertSame([$failure], $server->reported());
    }

    public function test_a_handler_failure_after_the_first_event_streams_the_failed_status(): void
    {
        $server = $this->server(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            throw new \RuntimeException('internal detail');
        });

        $envelopes = $this->streamed($server->handleRequest($this->request('SendStreamingMessage', $this->sendParams())));

        $this->assertSame(['task SUBMITTED', 'statusUpdate WORKING', 'statusUpdate FAILED'], $this->outline($envelopes));
        $this->assertCount(1, $server->reported());
    }

    public function test_a_later_event_that_cannot_be_encoded_as_json_streams_the_failed_status_last(): void
    {
        $server = $this->server(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->artifact([new DataPart(\NAN)], 'a-1');
            yield $context->status(TaskState::COMPLETED);
        });

        $envelopes = $this->streamed($server->handleRequest($this->request('SendStreamingMessage', $this->sendParams())));

        $this->assertSame(['task SUBMITTED', 'statusUpdate WORKING', 'statusUpdate FAILED'], $this->outline($envelopes));
        $stored = $this->repository->find($envelopes[0]['result']['task']['id']);
        $this->assertSame(TaskState::FAILED, $stored?->status->state);
        $this->assertSame([], $stored->artifacts);
    }

    public function test_a_failure_after_the_stream_started_ends_it_with_one_error_item(): void
    {
        $failure = new \RuntimeException('store down');
        $repository = new ScriptedTaskRepository(saveResults: [true, $failure]);
        $server = new TestA2AServer($repository, new ScriptedHandler(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->status(TaskState::WORKING, 'Still working.');
            yield $context->status(TaskState::COMPLETED);
        }));

        $envelopes = $this->streamed($server->handleRequest($this->request('SendStreamingMessage', $this->sendParams())));

        $this->assertSame(['task SUBMITTED', 'statusUpdate WORKING', 'error -32603'], $this->outline($envelopes));
        $this->assertSame(['code' => -32603, 'message' => 'Internal error'], $envelopes[2]['error']);
        $this->assertSame([$failure], $server->reported());
        $this->assertCount(1, $repository->saved);
    }

    public function test_a_refused_save_streams_the_stored_status_and_stops(): void
    {
        $repository = new ScriptedTaskRepository([$this->task(TaskState::CANCELED)], [true, false]);
        $server = new TestA2AServer($repository, new ScriptedHandler(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->artifact([new TextPart('late')], 'a-1');
            yield $context->status(TaskState::COMPLETED);
        }));

        $envelopes = $this->streamed($server->handleRequest($this->request('SendStreamingMessage', $this->sendParams())));

        $this->assertSame(['task SUBMITTED', 'statusUpdate WORKING', 'statusUpdate CANCELED'], $this->outline($envelopes));
    }

    public function test_the_handler_keeps_running_and_saving_when_the_client_stops_reading(): void
    {
        $server = $this->server(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->artifact([new TextPart('result')], 'a-1');
            yield $context->status(TaskState::COMPLETED);
        });
        $stream = $server->handleRequest($this->request('SendStreamingMessage', $this->sendParams()));
        $this->assertInstanceOf(\Generator::class, $stream);

        $taskId = $stream->current()->result['task']['id'];
        unset($stream);

        $stored = $this->repository->find($taskId);
        $this->assertInstanceOf(Task::class, $stored);
        $this->assertSame(TaskState::COMPLETED, $stored->status->state);
        $this->assertCount(1, $stored->artifacts);
    }

    public function test_a_stream_follows_a_task_left_running_by_the_handler_until_it_settles(): void
    {
        $repository = new ScriptedTaskRepository([$this->task(TaskState::INPUT_REQUIRED), $this->task(TaskState::COMPLETED)]);
        $server = new TestA2AServer($repository, new ScriptedHandler(
            fn (RequestContext $context): \Generator => yield $context->status(TaskState::WORKING)
        ), pollTimeout: 60.0);

        $envelopes = $this->streamed($server->handleRequest($this->request('SendStreamingMessage', $this->sendParams())));

        $this->assertSame(['task SUBMITTED', 'statusUpdate WORKING', 'statusUpdate INPUT_REQUIRED'], $this->outline($envelopes));
    }

    public function test_a_stream_sends_a_keep_alive_for_each_read_without_change(): void
    {
        $repository = new ScriptedTaskRepository([$this->task(TaskState::WORKING), $this->task(TaskState::COMPLETED)]);
        $server = new TestA2AServer($repository, new ScriptedHandler(function (RequestContext $context): \Generator {
            $working = $context->status(TaskState::WORKING);
            $working->status->timestamp = '2026-12-10T12:00:00.000Z';
            yield $working;
        }), pollTimeout: 60.0);

        $envelopes = $this->streamed($server->handleRequest($this->request('SendStreamingMessage', $this->sendParams())));

        $this->assertSame(['task SUBMITTED', 'statusUpdate WORKING', 'keep-alive', 'statusUpdate COMPLETED'], $this->outline($envelopes));
    }

    /**
     * @param \Closure(RequestContext): iterable<mixed> $script
     */
    protected function server(\Closure $script): TestA2AServer
    {
        return new TestA2AServer($this->repository, new ScriptedHandler($script));
    }
}
