<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Server;

use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\Artifact;
use NeuronCore\A2A\Model\Event\TaskArtifactUpdateEvent;
use NeuronCore\A2A\Model\Event\TaskStatusUpdateEvent;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\PartInterface;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\Request\SendMessageConfiguration;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Model\TaskStatus;
use NeuronCore\A2A\Support\Uuid;

class RequestContext
{
    /**
     * @param Task $task A copy of the task the message belongs to, with the message already in its history.
     *                   For a follow-up its status is still the one the task waited in (INPUT_REQUIRED or
     *                   AUTH_REQUIRED), while the stored task is already WORKING.
     * @param array<string, mixed> $metadata The metadata of the request.
     */
    public function __construct(
        public readonly Message $message,
        public readonly Task $task,
        public readonly SendMessageConfiguration $configuration,
        public readonly array $metadata = [],
    ) {
    }

    /**
     * A text becomes an agent message of this task. The server stamps the time when it applies the update.
     */
    public function status(TaskState $state, string|Message|null $message = null): TaskStatusUpdateEvent
    {
        if (\is_string($message)) {
            $message = new Message(Uuid::v4(), Role::AGENT, [new TextPart($message)], $this->task->contextId, $this->task->id);
        }

        return new TaskStatusUpdateEvent($this->task->id, $this->task->contextId, new TaskStatus($state, $message));
    }

    /**
     * @param array<PartInterface> $parts
     */
    public function artifact(
        array $parts,
        ?string $artifactId = null,
        bool $append = false,
        bool $lastChunk = false,
    ): TaskArtifactUpdateEvent {
        return new TaskArtifactUpdateEvent(
            $this->task->id,
            $this->task->contextId,
            new Artifact($artifactId ?? Uuid::v4(), $parts),
            $append,
            $lastChunk,
        );
    }

    /**
     * A direct answer to a new conversation: no task is created for it.
     */
    public function reply(string $text): Message
    {
        return new Message(Uuid::v4(), Role::AGENT, [new TextPart($text)], $this->task->contextId);
    }
}
