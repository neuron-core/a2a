<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Client\Stub;

use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Model\Event\TaskArtifactUpdateEvent;
use NeuronCore\A2A\Model\Event\TaskStatusUpdateEvent;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\Request\SendMessageRequest;
use NeuronCore\A2A\Model\Task;

/**
 * Builds the messages client tests send and outlines the items they get back.
 */
trait ClientRequests
{
    protected function message(string $text = 'hello', string $messageId = 'm-1', ?string $taskId = null): SendMessageRequest
    {
        return new SendMessageRequest(new Message($messageId, Role::USER, [new TextPart($text)], taskId: $taskId));
    }

    /**
     * One line per item, e.g. "task SUBMITTED", "status WORKING", "artifact You said: hello", "message Hi!".
     *
     * @param list<Task|Message|TaskStatusUpdateEvent|TaskArtifactUpdateEvent> $items
     * @return list<string>
     */
    protected function outlineItems(array $items): array
    {
        return \array_map(fn (Task|Message|TaskStatusUpdateEvent|TaskArtifactUpdateEvent $item): string => match (true) {
            $item instanceof Task => 'task ' . \str_replace('TASK_STATE_', '', $item->status->state->value),
            $item instanceof TaskStatusUpdateEvent => 'status ' . \str_replace('TASK_STATE_', '', $item->status->state->value),
            $item instanceof TaskArtifactUpdateEvent => 'artifact ' . ($item->artifact->parts[0] instanceof TextPart ? $item->artifact->parts[0]->text : ''),
            $item instanceof Message => 'message ' . ($item->parts[0] instanceof TextPart ? $item->parts[0]->text : ''),
        }, $items);
    }
}
