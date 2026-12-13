<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server;

use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\Request\SendMessageConfiguration;
use NeuronCore\A2A\Server\RequestContext;
use NeuronCore\A2A\Tests\Server\Stub\ServerRequests;
use PHPUnit\Framework\TestCase;

class RequestContextTest extends TestCase
{
    use ServerRequests;

    protected const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    public function test_a_status_text_becomes_an_agent_message_of_the_task(): void
    {
        $event = $this->context()->status(TaskState::INPUT_REQUIRED, 'Which city?');

        $this->assertSame('task-1', $event->taskId);
        $this->assertSame('context-1', $event->contextId);
        $this->assertNull($event->status->timestamp);
        $message = $event->status->message;
        $this->assertInstanceOf(Message::class, $message);
        $this->assertMatchesRegularExpression(static::UUID, $message->messageId);
        $this->assertSame(
            ['role' => 'ROLE_AGENT', 'parts' => [['text' => 'Which city?']], 'contextId' => 'context-1', 'taskId' => 'task-1'],
            \array_diff_key($message->toArray(), ['messageId' => true])
        );
    }

    public function test_a_status_keeps_a_given_message(): void
    {
        $message = new Message('m-9', Role::AGENT, [new TextPart('Hi')]);

        $this->assertSame($message, $this->context()->status(TaskState::WORKING, $message)->status->message);
    }

    public function test_an_artifact_gets_a_new_id_unless_one_is_given(): void
    {
        $context = $this->context();

        $generated = $context->artifact([new TextPart('a')]);
        $chunk = $context->artifact([new TextPart('b')], 'a-1', append: true, lastChunk: true);

        $this->assertMatchesRegularExpression(static::UUID, $generated->artifact->artifactId);
        $this->assertSame(
            ['taskId' => 'task-1', 'contextId' => 'context-1', 'artifact' => ['artifactId' => 'a-1', 'parts' => [['text' => 'b']]], 'append' => true, 'lastChunk' => true],
            $chunk->toArray()
        );
    }

    public function test_a_reply_is_an_agent_message_of_the_context_without_task(): void
    {
        $reply = $this->context()->reply('Hello!');

        $this->assertSame(
            ['role' => 'ROLE_AGENT', 'parts' => [['text' => 'Hello!']], 'contextId' => 'context-1'],
            \array_diff_key($reply->toArray(), ['messageId' => true])
        );
    }

    protected function context(): RequestContext
    {
        $task = $this->task(TaskState::SUBMITTED);

        return new RequestContext($task->history[0], $task, new SendMessageConfiguration());
    }
}
