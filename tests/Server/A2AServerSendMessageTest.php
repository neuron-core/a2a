<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server;

use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Exception\InvalidAgentResponseException;
use NeuronCore\A2A\Exception\UnsupportedOperationException;
use NeuronCore\A2A\Model\Part\DataPart;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\Request\ListTasksRequest;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Repository\InMemoryTaskRepository;
use NeuronCore\A2A\Server\RequestContext;
use NeuronCore\A2A\Tests\Server\Stub\InterleavingTaskRepository;
use NeuronCore\A2A\Tests\Server\Stub\ScriptedHandler;
use NeuronCore\A2A\Tests\Server\Stub\ScriptedTaskRepository;
use NeuronCore\A2A\Tests\Server\Stub\ServerRequests;
use NeuronCore\A2A\Tests\Server\Stub\TestA2AServer;
use PHPUnit\Framework\TestCase;

class A2AServerSendMessageTest extends TestCase
{
    use ServerRequests;

    protected InMemoryTaskRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new InMemoryTaskRepository();
    }

    public function test_a_new_message_creates_a_task_run_by_the_handler(): void
    {
        $server = $this->server(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->artifact([new TextPart('result')], 'a-1');
            yield $context->status(TaskState::COMPLETED);
        });

        $task = $this->result($server->handleRequest($this->request('SendMessage', $this->sendParams())))['task'];

        $this->assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
        $this->assertSame([['artifactId' => 'a-1', 'parts' => [['text' => 'result']]]], $task['artifacts']);
        $this->assertEquals($task, $this->repository->find($task['id'])?->toArray());
    }

    public function test_the_user_message_gets_the_ids_of_its_new_task(): void
    {
        $handler = new ScriptedHandler(fn (RequestContext $context): \Generator => yield $context->status(TaskState::COMPLETED));

        $task = $this->result((new TestA2AServer($this->repository, $handler))->handleRequest($this->request('SendMessage', $this->sendParams())))['task'];

        $this->assertSame($task['id'], $task['history'][0]['taskId']);
        $this->assertSame($task['contextId'], $task['history'][0]['contextId']);
        $this->assertSame($task['id'], $handler->contexts[0]->message->taskId);
        $this->assertSame($task['id'], $handler->contexts[0]->task->id);
    }

    public function test_a_new_task_keeps_the_context_id_sent_by_the_client(): void
    {
        $server = $this->server(fn (RequestContext $context): \Generator => yield $context->status(TaskState::COMPLETED));

        $task = $this->result($server->handleRequest($this->request('SendMessage', $this->sendParams(['context_id' => 'client-context']))))['task'];

        $this->assertSame('client-context', $task['contextId']);
    }

    public function test_a_new_task_gets_a_generated_context_id_when_the_client_sends_none(): void
    {
        $server = $this->server(fn (RequestContext $context): \Generator => yield $context->status(TaskState::COMPLETED));

        $task = $this->result($server->handleRequest($this->request('SendMessage', $this->sendParams())))['task'];

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $task['contextId']);
    }

    public function test_every_status_gets_a_server_timestamp(): void
    {
        $server = $this->server(fn (RequestContext $context): \Generator => yield $context->status(TaskState::COMPLETED));

        $task = $this->result($server->handleRequest($this->request('SendMessage', $this->sendParams())))['task'];

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $task['status']['timestamp']);
    }

    public function test_a_direct_reply_to_a_new_message_is_returned_alone_and_nothing_is_stored(): void
    {
        $readOn = false;
        $server = $this->server(function (RequestContext $context) use (&$readOn): \Generator {
            yield $context->reply('Hi!');
            $readOn = true;
            yield $context->status(TaskState::COMPLETED);
        });

        $result = $this->result($server->handleRequest($this->request('SendMessage', $this->sendParams(['contextId' => 'c-9']))));

        $this->assertSame(['message'], \array_keys($result));
        $this->assertSame('ROLE_AGENT', $result['message']['role']);
        $this->assertSame('c-9', $result['message']['contextId']);
        $this->assertArrayNotHasKey('taskId', $result['message']);
        $this->assertFalse($readOn);
        $this->assertSame([], $this->storedIds());
    }

    public function test_a_direct_reply_to_a_follow_up_is_an_invalid_agent_response(): void
    {
        $this->repository->save($this->task(TaskState::INPUT_REQUIRED));
        $server = $this->server(fn (RequestContext $context): \Generator => yield $context->reply('Hi!'));

        $error = $this->error($server->handleRequest($this->request('SendMessage', $this->sendParams(['taskId' => 'task-1']))));

        $this->assertSame(-32006, $error['code']);
    }

    public function test_a_handler_yielding_nothing_is_an_invalid_agent_response_and_nothing_is_stored(): void
    {
        $error = $this->error($this->server(fn (): array => [])->handleRequest($this->request('SendMessage', $this->sendParams())));

        $this->assertSame(-32006, $error['code']);
        $this->assertSame('INVALID_AGENT_RESPONSE', $error['data'][0]['reason']);
        $this->assertSame([], $this->storedIds());
    }

    public function test_an_event_of_another_task_is_an_invalid_agent_response(): void
    {
        $server = $this->server(function (RequestContext $context): \Generator {
            $event = $context->status(TaskState::COMPLETED);
            $event->taskId = 'another-task';
            yield $event;
        });

        $this->assertSame(-32006, $this->error($server->handleRequest($this->request('SendMessage', $this->sendParams())))['code']);
    }

    /**
     * @dataProvider itemsInvalidAfterTheFirstEvent
     *
     * @param \Closure(RequestContext): mixed $invalidItem
     */
    public function test_an_event_of_another_task_or_a_message_after_the_first_event_fails_the_task(\Closure $invalidItem): void
    {
        $server = $this->server(function (RequestContext $context) use ($invalidItem): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $invalidItem($context);
        });

        $task = $this->result($server->handleRequest($this->request('SendMessage', $this->sendParams())))['task'];

        $this->assertSame('TASK_STATE_FAILED', $task['status']['state']);
        $this->assertSame('The agent failed to process the request.', $task['status']['message']['parts'][0]['text']);
        $this->assertSame(TaskState::FAILED, $this->repository->find($task['id'])?->status->state);
        $this->assertCount(1, $server->reported());
        $this->assertInstanceOf(InvalidAgentResponseException::class, $server->reported()[0]);
    }

    /**
     * @return array<string, array{\Closure(RequestContext): mixed}>
     */
    public static function itemsInvalidAfterTheFirstEvent(): array
    {
        return [
            'an event of another task' => [function (RequestContext $context): mixed {
                $event = $context->status(TaskState::COMPLETED);
                $event->taskId = 'another-task';

                return $event;
            }],
            'a message' => [fn (RequestContext $context): mixed => $context->reply('late')],
        ];
    }

    public function test_a_first_event_that_cannot_be_encoded_as_json_is_an_invalid_agent_response_and_nothing_is_stored(): void
    {
        $server = $this->server(fn (RequestContext $context): \Generator => yield $context->artifact([new DataPart(\NAN)]));

        $error = $this->error($server->handleRequest($this->request('SendMessage', $this->sendParams())));

        $this->assertSame(-32006, $error['code']);
        $this->assertSame([], $this->storedIds());
    }

    public function test_a_rejected_first_event_releases_the_handler_before_answering_so_a_failing_cleanup_is_only_reported(): void
    {
        $cleanupFailure = new \RuntimeException('cleanup failed');
        $server = $this->server(function (RequestContext $context) use ($cleanupFailure): \Generator {
            try {
                yield $context->artifact([new DataPart(\NAN)]);
            } finally {
                throw $cleanupFailure;
            }
        });

        $error = $this->error($server->handleRequest($this->request('SendMessage', $this->sendParams())));

        $this->assertSame(-32006, $error['code']);
        $this->assertSame([$cleanupFailure], $server->reported());
        $this->assertSame([], $this->storedIds());
    }

    public function test_a_direct_reply_that_cannot_be_encoded_as_json_releases_the_handler_before_answering_so_a_failing_cleanup_is_only_reported(): void
    {
        $cleanupFailure = new \RuntimeException('cleanup failed');
        $server = $this->server(function (RequestContext $context) use ($cleanupFailure): \Generator {
            try {
                $reply = $context->reply('Hi!');
                $reply->parts[] = new DataPart(\INF);
                yield $reply;
            } finally {
                throw $cleanupFailure;
            }
        });

        $error = $this->error($server->handleRequest($this->request('SendMessage', $this->sendParams())));

        $this->assertSame(-32006, $error['code']);
        $this->assertSame([$cleanupFailure], $server->reported());
    }

    public function test_a_later_event_that_cannot_be_encoded_as_json_fails_the_task_and_is_not_stored(): void
    {
        $server = $this->server(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->artifact([new DataPart(\NAN)], 'a-1');
            yield $context->status(TaskState::COMPLETED);
        });

        $task = $this->result($server->handleRequest($this->request('SendMessage', $this->sendParams())))['task'];

        $this->assertSame('TASK_STATE_FAILED', $task['status']['state']);
        $stored = $this->repository->find($task['id']);
        $this->assertSame(TaskState::FAILED, $stored?->status->state);
        $this->assertSame([], $stored->artifacts);
        $this->assertCount(1, $server->reported());
        $this->assertInstanceOf(InvalidAgentResponseException::class, $server->reported()[0]);
        $this->assertInstanceOf(\JsonException::class, $server->reported()[0]->getPrevious());
    }

    public function test_an_a2a_exception_before_the_first_event_reaches_the_client_and_nothing_is_stored(): void
    {
        $server = $this->server(function (): \Generator {
            yield from [];
            throw new UnsupportedOperationException('Images only.');
        });

        $error = $this->error($server->handleRequest($this->request('SendMessage', $this->sendParams())));

        $this->assertSame(-32004, $error['code']);
        $this->assertSame('Images only.', $error['message']);
        $this->assertSame([], $this->storedIds());
        $this->assertSame([], $server->reported());
    }

    public function test_any_other_exception_before_the_first_event_is_reported_as_an_internal_error(): void
    {
        $failure = new \LogicException('internal detail');
        $server = $this->server(function () use ($failure): \Generator {
            yield from [];
            throw $failure;
        });

        $error = $this->error($server->handleRequest($this->request('SendMessage', $this->sendParams())));

        $this->assertSame(['code' => -32603, 'message' => 'Internal error'], $error);
        $this->assertSame([$failure], $server->reported());
        $this->assertSame([], $this->storedIds());
    }

    public function test_an_exception_after_the_first_event_fails_the_task_with_a_neutral_message(): void
    {
        $failure = new \RuntimeException('internal detail');
        $server = $this->server(function (RequestContext $context) use ($failure): \Generator {
            yield $context->status(TaskState::WORKING);
            throw $failure;
        });

        $task = $this->result($server->handleRequest($this->request('SendMessage', $this->sendParams())))['task'];

        $this->assertSame('TASK_STATE_FAILED', $task['status']['state']);
        $this->assertSame('The agent failed to process the request.', $task['status']['message']['parts'][0]['text']);
        $this->assertSame('TASK_STATE_FAILED', $this->repository->find($task['id'])?->status->state->value);
        $this->assertSame([$failure], $server->reported());
    }

    public function test_the_handler_is_not_read_after_a_final_state_and_its_cleanup_runs(): void
    {
        $steps = [];
        $server = $this->server(function (RequestContext $context) use (&$steps): \Generator {
            try {
                yield $context->status(TaskState::COMPLETED);
                $steps[] = 'read on';
            } finally {
                $steps[] = 'cleanup';
            }
        });

        $server->handleRequest($this->request('SendMessage', $this->sendParams()));

        $this->assertSame(['cleanup'], $steps);
    }

    public function test_a_failing_handler_cleanup_is_reported_and_does_not_change_the_answer(): void
    {
        $failure = new \RuntimeException('cleanup failed');
        $server = $this->server(function (RequestContext $context) use ($failure): \Generator {
            try {
                yield $context->status(TaskState::COMPLETED);
            } finally {
                throw $failure;
            }
        });

        $task = $this->result($server->handleRequest($this->request('SendMessage', $this->sendParams())))['task'];

        $this->assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
        $this->assertSame(TaskState::COMPLETED, $this->repository->find($task['id'])?->status->state);
        $this->assertSame([$failure], $server->reported());
    }

    public function test_a_failing_handler_cleanup_after_a_direct_reply_is_reported_and_the_reply_still_returned(): void
    {
        $failure = new \RuntimeException('cleanup failed');
        $server = $this->server(function (RequestContext $context) use ($failure): \Generator {
            try {
                yield $context->reply('Hi!');
            } finally {
                throw $failure;
            }
        });

        $result = $this->result($server->handleRequest($this->request('SendMessage', $this->sendParams())));

        $this->assertSame('Hi!', $result['message']['parts'][0]['text']);
        $this->assertSame([$failure], $server->reported());
    }

    public function test_a_refused_save_answers_with_the_stored_task_and_stops_reading_the_handler(): void
    {
        $canceled = $this->task(TaskState::CANCELED);
        $readOn = false;
        $server = new TestA2AServer(new ScriptedTaskRepository([$canceled], [true, false]), new ScriptedHandler(
            function (RequestContext $context) use (&$readOn): \Generator {
                yield $context->status(TaskState::WORKING);
                yield $context->artifact([new TextPart('late')]);
                $readOn = true;
                yield $context->status(TaskState::COMPLETED);
            }
        ));

        $task = $this->result($server->handleRequest($this->request('SendMessage', $this->sendParams())))['task'];

        $this->assertSame($canceled->toArray(), $task);
        $this->assertFalse($readOn);
    }

    public function test_appended_chunks_are_saved_together(): void
    {
        $repository = new ScriptedTaskRepository();
        $server = new TestA2AServer($repository, new ScriptedHandler(function (RequestContext $context): \Generator {
            yield $context->artifact([new TextPart('a')], 'a-1');
            yield $context->artifact([new TextPart('b')], 'a-1', append: true);
            yield $context->artifact([new TextPart('c')], 'a-1', append: true);
            yield $context->artifact([new TextPart('d')], 'a-1', append: true, lastChunk: true);
            yield $context->status(TaskState::COMPLETED);
        }));

        $server->handleRequest($this->request('SendMessage', $this->sendParams()));

        $this->assertCount(3, $repository->saved);
        $this->assertSame(
            [['text' => 'abcd']],
            $repository->saved[1]->artifacts[0]->toArray()['parts']
        );
    }

    public function test_pending_chunks_are_saved_when_the_handler_ends(): void
    {
        $repository = new ScriptedTaskRepository();
        $server = new TestA2AServer($repository, new ScriptedHandler(function (RequestContext $context): \Generator {
            yield $context->artifact([new TextPart('a')], 'a-1');
            yield $context->artifact([new TextPart('b')], 'a-1', append: true);
            yield $context->status(TaskState::INPUT_REQUIRED);
            yield $context->artifact([new TextPart('c')], 'a-1', append: true);
        }));

        $server->handleRequest($this->request('SendMessage', $this->sendParams()));

        $this->assertCount(3, $repository->saved);
        $this->assertSame([['text' => 'abc']], $repository->saved[2]->artifacts[0]->toArray()['parts']);
    }

    public function test_an_appended_chunk_is_saved_once_the_save_interval_has_passed(): void
    {
        $repository = new ScriptedTaskRepository();
        $server = new TestA2AServer($repository, new ScriptedHandler(function (RequestContext $context): \Generator {
            yield $context->artifact([new TextPart('a')], 'a-1');
            \usleep(350_000);
            yield $context->artifact([new TextPart('b')], 'a-1', append: true);
            yield $context->status(TaskState::COMPLETED);
        }));

        $server->handleRequest($this->request('SendMessage', $this->sendParams()));

        $this->assertCount(3, $repository->saved);
        $this->assertSame([['text' => 'ab']], $repository->saved[1]->artifacts[0]->toArray()['parts']);
    }

    public function test_a_task_left_running_by_the_handler_is_watched_until_it_settles(): void
    {
        $working = $this->task(TaskState::WORKING);
        $repository = new ScriptedTaskRepository([$working, $this->task(TaskState::COMPLETED)]);
        $server = new TestA2AServer($repository, new ScriptedHandler(
            fn (RequestContext $context): \Generator => yield $context->status(TaskState::WORKING)
        ), pollTimeout: 60.0);

        $task = $this->result($server->handleRequest($this->request('SendMessage', $this->sendParams())))['task'];

        $this->assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
    }

    public function test_a_blocking_send_waits_through_reads_without_change_and_answers_once(): void
    {
        $repository = new ScriptedTaskRepository([$this->task(TaskState::WORKING), $this->task(TaskState::COMPLETED)]);
        $server = new TestA2AServer($repository, new ScriptedHandler(function (RequestContext $context): \Generator {
            $working = $context->status(TaskState::WORKING);
            $working->status->timestamp = '2026-12-10T12:00:00.000Z';
            yield $working;
        }), pollTimeout: 60.0);

        $answer = $server->handleRequest($this->request('SendMessage', $this->sendParams()));

        $this->assertSame('TASK_STATE_COMPLETED', $this->result($answer)['task']['status']['state']);
    }

    public function test_a_non_blocking_send_answers_when_the_handler_ends_without_waiting_for_queued_work(): void
    {
        $repository = new ScriptedTaskRepository([$this->task(TaskState::COMPLETED)]);
        $server = new TestA2AServer($repository, new ScriptedHandler(
            fn (RequestContext $context): \Generator => yield $context->status(TaskState::WORKING)
        ), pollTimeout: 60.0);

        $answer = $server->handleRequest($this->request('SendMessage', $this->sendParams([], ['returnImmediately' => true])));

        $this->assertSame('TASK_STATE_WORKING', $this->result($answer)['task']['status']['state']);
    }

    public function test_a_non_blocking_send_still_runs_the_handler_to_its_end(): void
    {
        $server = $this->server(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING);
            yield $context->artifact([new TextPart('done')]);
            yield $context->status(TaskState::COMPLETED);
        });

        $answer = $server->handleRequest($this->request('SendMessage', $this->sendParams([], ['returnImmediately' => true])));

        $this->assertSame('TASK_STATE_COMPLETED', $this->result($answer)['task']['status']['state']);
    }

    /**
     * @dataProvider historyLengths
     */
    public function test_the_answer_history_keeps_the_last_messages_by_history_length(mixed $historyLength, array $expectedTexts): void
    {
        $server = $this->server(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING, 'one');
            yield $context->status(TaskState::WORKING, 'two');
            yield $context->status(TaskState::COMPLETED);
        });
        $configuration = $historyLength === null ? [] : ['historyLength' => $historyLength];

        $task = $this->result($server->handleRequest($this->request('SendMessage', $this->sendParams([], $configuration))))['task'];

        $this->assertSame($expectedTexts, \array_map(fn (array $message): string => $message['parts'][0]['text'], $task['history'] ?? []));
    }

    /**
     * @return array<string, array{mixed, list<string>}>
     */
    public static function historyLengths(): array
    {
        return [
            'absent keeps all' => [null, ['hello', 'one', 'two']],
            'zero keeps none' => [0, []],
            'one keeps the last' => [1, ['two']],
            'more than stored keeps all' => [10, ['hello', 'one', 'two']],
            'numeric string' => ['2', ['one', 'two']],
        ];
    }

    public function test_a_negative_history_length_is_invalid_params(): void
    {
        $answer = $this->server()->handleRequest($this->request('SendMessage', $this->sendParams([], ['historyLength' => -1])));

        $this->assertSame(-32602, $this->error($answer)['code']);
    }

    public function test_a_message_without_message_id_is_invalid_params(): void
    {
        $answer = $this->server()->handleRequest($this->request('SendMessage', $this->sendParams(['messageId' => ''])));

        $this->assertSame(-32602, $this->error($answer)['code']);
    }

    public function test_an_unsupported_media_type_is_refused_before_the_handler_runs(): void
    {
        $handler = new ScriptedHandler();
        $params = $this->sendParams(['parts' => [['raw' => 'dGNr', 'mediaType' => 'application/x-unsupported-tck-type']]]);

        $error = $this->error((new TestA2AServer($this->repository, $handler))->handleRequest($this->request('SendMessage', $params)));

        $this->assertSame(-32005, $error['code']);
        $this->assertSame('CONTENT_TYPE_NOT_SUPPORTED', $error['data'][0]['reason']);
        $this->assertSame([], $handler->contexts);
    }

    public function test_a_follow_up_with_an_unsupported_media_type_leaves_the_task_unchanged(): void
    {
        $task = $this->task(TaskState::INPUT_REQUIRED, statusMessage: 'Which city?');
        $this->repository->save($task);
        $params = $this->sendParams(['taskId' => 'task-1', 'parts' => [['raw' => 'dGNr', 'mediaType' => 'application/x-unsupported-tck-type']]]);

        $error = $this->error($this->server()->handleRequest($this->request('SendMessage', $params)));

        $this->assertSame(-32005, $error['code']);
        $this->assertSame($task->toArray(), $this->repository->find('task-1')?->toArray());
    }

    public function test_media_types_of_the_card_or_of_a_skill_are_accepted_whatever_their_case_and_parameters(): void
    {
        $params = $this->sendParams(['parts' => [
            ['text' => 'hi', 'mediaType' => 'Text/Plain; charset=utf-8'],
            ['raw' => 'dGNr', 'mediaType' => 'image/png'],
            ['text' => 'no media type'],
        ]]);

        $answer = $this->server(fn (RequestContext $context): \Generator => yield $context->status(TaskState::COMPLETED))
            ->handleRequest($this->request('SendMessage', $params));

        $this->assertSame('TASK_STATE_COMPLETED', $this->result($answer)['task']['status']['state']);
    }

    public function test_a_follow_up_to_an_unknown_task_is_task_not_found(): void
    {
        $answer = $this->server()->handleRequest($this->request('SendMessage', $this->sendParams(['taskId' => 'unknown'])));

        $this->assertSame(-32001, $this->error($answer)['code']);
    }

    /**
     * @dataProvider statesRefusingMessages
     */
    public function test_only_a_task_waiting_for_the_client_accepts_a_follow_up(TaskState $state): void
    {
        $this->repository->save($this->task($state));

        $answer = $this->server()->handleRequest($this->request('SendMessage', $this->sendParams(['taskId' => 'task-1'])));

        $this->assertSame(-32004, $this->error($answer)['code']);
    }

    /**
     * @return array<string, array{TaskState}>
     */
    public static function statesRefusingMessages(): array
    {
        return [
            'submitted' => [TaskState::SUBMITTED],
            'working' => [TaskState::WORKING],
            'completed' => [TaskState::COMPLETED],
            'canceled' => [TaskState::CANCELED],
            'rejected' => [TaskState::REJECTED],
            'failed' => [TaskState::FAILED],
        ];
    }

    public function test_the_task_state_is_checked_before_the_context_id(): void
    {
        $this->repository->save($this->task(TaskState::COMPLETED));

        $answer = $this->server()->handleRequest($this->request('SendMessage', $this->sendParams(['taskId' => 'task-1', 'contextId' => 'other'])));

        $this->assertSame(-32004, $this->error($answer)['code']);
    }

    public function test_a_follow_up_with_another_context_id_is_invalid_params(): void
    {
        $this->repository->save($this->task(TaskState::INPUT_REQUIRED));

        $answer = $this->server()->handleRequest($this->request('SendMessage', $this->sendParams(['taskId' => 'task-1', 'contextId' => 'other'])));

        $this->assertSame(-32602, $this->error($answer)['code']);
    }

    public function test_a_follow_up_resumes_a_task_waiting_for_input(): void
    {
        $this->repository->save($this->task(TaskState::AUTH_REQUIRED, statusMessage: 'Please sign in.'));
        $handler = new ScriptedHandler(fn (RequestContext $context): \Generator => yield $context->status(TaskState::COMPLETED, 'Done.'));

        $answer = (new TestA2AServer($this->repository, $handler))
            ->handleRequest($this->request('SendMessage', $this->sendParams(['task_id' => 'task-1', 'messageId' => 'm-2'])));

        $task = $this->result($answer)['task'];
        $this->assertSame('TASK_STATE_COMPLETED', $task['status']['state']);
        $this->assertSame(['m-0', 'm-agent', 'm-2'], \array_column($task['history'], 'messageId'));
        $this->assertSame('context-1', $handler->contexts[0]->message->contextId);
        $this->assertSame('m-2', $handler->contexts[0]->task->history[2]->messageId);
        $this->assertSame(TaskState::AUTH_REQUIRED, $handler->contexts[0]->task->status->state);
    }

    public function test_a_follow_up_to_a_task_finished_meanwhile_is_unsupported_operation_and_the_handler_does_not_run(): void
    {
        $handler = new ScriptedHandler();
        $server = new TestA2AServer(new ScriptedTaskRepository([$this->task(TaskState::INPUT_REQUIRED)], [false]), $handler);

        $error = $this->error($server->handleRequest($this->request('SendMessage', $this->sendParams(['taskId' => 'task-1']))));

        $this->assertSame(-32004, $error['code']);
        $this->assertSame('UNSUPPORTED_OPERATION', $error['data'][0]['reason']);
        $this->assertSame([], $handler->contexts);
    }

    public function test_a_follow_up_claims_the_task_as_working_while_the_handler_runs(): void
    {
        $this->repository->save($this->task(TaskState::INPUT_REQUIRED, statusMessage: 'Which city?'));
        $server = null;
        $storedMeanwhile = null;
        $secondFollowUp = null;
        $server = $this->server(function (RequestContext $context) use (&$server, &$storedMeanwhile, &$secondFollowUp): \Generator {
            $storedMeanwhile = $this->repository->find('task-1');
            $secondFollowUp = $server->handleRequest($this->request('SendMessage', $this->sendParams(['taskId' => 'task-1', 'messageId' => 'm-3'])));
            yield $context->status(TaskState::COMPLETED);
        });

        $server->handleRequest($this->request('SendMessage', $this->sendParams(['taskId' => 'task-1', 'messageId' => 'm-2'])));

        $this->assertInstanceOf(Task::class, $storedMeanwhile);
        $this->assertSame(TaskState::WORKING, $storedMeanwhile->status->state);
        $this->assertNotSame('2026-12-10T12:00:00.000Z', $storedMeanwhile->status->timestamp);
        $this->assertNull($storedMeanwhile->status->message);
        $this->assertSame(['m-0', 'm-agent', 'm-2'], \array_column($storedMeanwhile->history, 'messageId'));
        $this->assertSame(-32004, $this->error($secondFollowUp)['code']);
    }

    public function test_of_two_follow_ups_read_at_the_same_moment_only_the_first_to_claim_the_task_runs(): void
    {
        $repository = new InterleavingTaskRepository();
        $repository->save($this->task(TaskState::INPUT_REQUIRED, statusMessage: 'Which city?'));
        $handler = new ScriptedHandler(fn (RequestContext $context): \Generator => yield $context->status(TaskState::WORKING));
        $server = new TestA2AServer($repository, $handler);
        $otherFollowUp = null;
        $repository->afterNextFind(function () use ($server, &$otherFollowUp): void {
            $otherFollowUp = $server->handleRequest($this->request('SendMessage', $this->sendParams(['taskId' => 'task-1', 'messageId' => 'm-3'])));
        });

        $followUp = $server->handleRequest($this->request('SendMessage', $this->sendParams(['taskId' => 'task-1', 'messageId' => 'm-2'])));

        $this->assertSame('TASK_STATE_WORKING', $this->result($otherFollowUp)['task']['status']['state']);
        $this->assertSame(-32004, $this->error($followUp)['code']);
        $this->assertCount(1, $handler->contexts);
        $this->assertSame(['m-0', 'm-agent', 'm-3'], \array_column($repository->find('task-1')?->toArray()['history'] ?? [], 'messageId'));
    }

    public function test_a_follow_up_read_before_another_whole_round_does_not_run(): void
    {
        $repository = new InterleavingTaskRepository();
        $repository->save($this->task(TaskState::INPUT_REQUIRED, statusMessage: 'Which city?'));
        $handler = new ScriptedHandler(fn (RequestContext $context): \Generator => yield $context->status(TaskState::INPUT_REQUIRED, 'How many people?'));
        $server = new TestA2AServer($repository, $handler);
        $repository->afterNextFind(function () use ($server): void {
            $server->handleRequest($this->request('SendMessage', $this->sendParams(['taskId' => 'task-1', 'messageId' => 'm-3'])));
        });

        $followUp = $server->handleRequest($this->request('SendMessage', $this->sendParams(['taskId' => 'task-1', 'messageId' => 'm-2'])));

        $this->assertSame(-32004, $this->error($followUp)['code']);
        $this->assertCount(1, $handler->contexts);
        $this->assertSame(['m-0', 'm-agent', 'm-3'], \array_column($repository->find('task-1')?->toArray()['history'] ?? [], 'messageId'));
    }

    /**
     * @dataProvider earlyFollowUpFailures
     *
     * @param \Closure(RequestContext): iterable<mixed> $script
     */
    public function test_a_follow_up_failing_before_its_first_event_leaves_the_task_as_it_was(\Closure $script, int $code): void
    {
        $task = $this->task(TaskState::INPUT_REQUIRED, statusMessage: 'Which city?');
        $this->repository->save($task);

        $answer = $this->server($script)->handleRequest($this->request('SendMessage', $this->sendParams(['taskId' => 'task-1', 'messageId' => 'm-2'])));

        $this->assertSame($code, $this->error($answer)['code']);
        $this->assertSame($task->toArray(), $this->repository->find('task-1')?->toArray());
    }

    /**
     * @return array<string, array{\Closure(RequestContext): iterable<mixed>, int}>
     */
    public static function earlyFollowUpFailures(): array
    {
        return [
            'handle() throws' => [function (): never {
                throw new \RuntimeException('down');
            }, -32603],
            'the first item throws' => [function (): \Generator {
                yield from [];
                throw new \RuntimeException('down');
            }, -32603],
            'an invalid first item' => [fn (): \Generator => yield 'not an event', -32006],
            'a direct reply' => [fn (RequestContext $context): \Generator => yield $context->reply('Hi!'), -32006],
            'an empty handler' => [fn (): array => [], -32006],
        ];
    }

    public function test_a_refused_restore_still_answers_the_original_error(): void
    {
        $repository = new ScriptedTaskRepository([$this->task(TaskState::INPUT_REQUIRED)], [true, false]);
        $server = new TestA2AServer($repository, new ScriptedHandler(fn (): array => []));

        $answer = $server->handleRequest($this->request('SendMessage', $this->sendParams(['taskId' => 'task-1', 'messageId' => 'm-2'])));

        $this->assertSame(-32006, $this->error($answer)['code']);
        $this->assertSame([TaskState::WORKING, TaskState::INPUT_REQUIRED], \array_map(fn (Task $task): TaskState => $task->status->state, $repository->saved));
        $this->assertSame([], $server->reported());
    }

    public function test_a_superseded_status_message_moves_into_the_history(): void
    {
        $server = $this->server(function (RequestContext $context): \Generator {
            yield $context->status(TaskState::WORKING, 'Thinking...');
            yield $context->status(TaskState::COMPLETED, 'Done.');
        });

        $task = $this->result($server->handleRequest($this->request('SendMessage', $this->sendParams())))['task'];

        $this->assertSame(['hello', 'Thinking...'], \array_map(fn (array $message): string => $message['parts'][0]['text'], $task['history']));
        $this->assertSame('Done.', $task['status']['message']['parts'][0]['text']);
    }

    /**
     * @param (\Closure(RequestContext): iterable<mixed>)|null $script
     */
    protected function server(?\Closure $script = null): TestA2AServer
    {
        return new TestA2AServer($this->repository, new ScriptedHandler($script));
    }

    /**
     * @return list<string>
     */
    protected function storedIds(): array
    {
        return \array_column($this->repository->list(new ListTasksRequest())->tasks, 'id');
    }
}
