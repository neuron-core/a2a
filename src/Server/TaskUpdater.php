<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Server;

use NeuronCore\A2A\Model\Artifact;
use NeuronCore\A2A\Model\Event\TaskArtifactUpdateEvent;
use NeuronCore\A2A\Model\Event\TaskStatusUpdateEvent;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Model\TaskStatus;

/**
 * The one place where a task changes, so the history and timestamp rules hold everywhere.
 * It returns an updated copy and never changes the given task.
 *
 * @internal
 */
class TaskUpdater
{
    public static function withEvent(Task $task, TaskStatusUpdateEvent|TaskArtifactUpdateEvent $event): Task
    {
        return $event instanceof TaskStatusUpdateEvent
            ? static::withStatus($task, $event->status)
            : static::withArtifact($task, $event);
    }

    /**
     * The message of the replaced status moves into the history, so each finished turn is kept once.
     * A status without a timestamp is stamped with the current time.
     */
    public static function withStatus(Task $task, TaskStatus $status): Task
    {
        $status->timestamp ??= static::now();

        $task = static::withStatusMessageInHistory($task);
        $task->status = $status;

        return $task;
    }

    public static function withMessage(Task $task, Message $message): Task
    {
        $task = static::withStatusMessageInHistory($task);
        $task->status = new TaskStatus($task->status->state, timestamp: $task->status->timestamp);
        $task->history[] = $message;

        return $task;
    }

    public static function withArtifact(Task $task, TaskArtifactUpdateEvent $event): Task
    {
        $task = clone $task;

        foreach ($task->artifacts as $index => $artifact) {
            if ($artifact->artifactId === $event->artifact->artifactId) {
                $task->artifacts[$index] = $event->append ? static::appended($artifact, $event->artifact) : $event->artifact;

                return $task;
            }
        }

        $task->artifacts[] = $event->artifact;

        return $task;
    }

    /**
     * null keeps the whole history, 0 none of it, N the last N messages.
     */
    public static function withHistoryLength(Task $task, ?int $historyLength): Task
    {
        $task = clone $task;

        if ($historyLength !== null) {
            $task->history = $historyLength === 0 ? [] : \array_slice($task->history, -$historyLength);
        }

        return $task;
    }

    public static function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
    }

    protected static function withStatusMessageInHistory(Task $task): Task
    {
        $task = clone $task;

        if ($task->status->message !== null) {
            $task->history[] = $task->status->message;
        }

        return $task;
    }

    /**
     * Text streamed in chunks is stored as one text part: clients reading the task expect the whole text there.
     */
    protected static function appended(Artifact $artifact, Artifact $chunk): Artifact
    {
        $artifact = clone $artifact;

        foreach ($chunk->parts as $part) {
            $last = \end($artifact->parts);

            if ($last instanceof TextPart && $part instanceof TextPart && static::alike($last, $part)) {
                $artifact->parts[\array_key_last($artifact->parts)] = new TextPart($last->text . $part->text, $last->mediaType, $last->filename, $last->metadata);
            } else {
                $artifact->parts[] = $part;
            }
        }

        return $artifact;
    }

    protected static function alike(TextPart $part, TextPart $other): bool
    {
        return $part->mediaType === $other->mediaType && $part->filename === $other->filename && $part->metadata === $other->metadata;
    }
}
