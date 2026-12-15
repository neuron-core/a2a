<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server;

use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\Artifact;
use NeuronCore\A2A\Model\Event\TaskArtifactUpdateEvent;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\DataPart;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\TaskStatus;
use NeuronCore\A2A\Server\TaskUpdater;
use NeuronCore\A2A\Tests\Server\Stub\ServerRequests;
use PHPUnit\Framework\TestCase;

class TaskUpdaterTest extends TestCase
{
    use ServerRequests;

    public function test_a_new_status_moves_the_replaced_status_message_into_the_history(): void
    {
        $task = TaskUpdater::withStatus($this->task(TaskState::WORKING, statusMessage: 'Thinking...'), new TaskStatus(TaskState::COMPLETED));

        $this->assertSame(['m-0', 'm-agent'], \array_column($task->history, 'messageId'));
        $this->assertNull($task->status->message);
    }

    public function test_a_status_without_timestamp_is_stamped_and_one_with_a_timestamp_is_kept(): void
    {
        $stamped = TaskUpdater::withStatus($this->task(TaskState::WORKING), new TaskStatus(TaskState::COMPLETED));
        $kept = TaskUpdater::withStatus($this->task(TaskState::WORKING), new TaskStatus(TaskState::COMPLETED, timestamp: '2026-01-01T00:00:00.000Z'));

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', (string) $stamped->status->timestamp);
        $this->assertSame('2026-01-01T00:00:00.000Z', $kept->status->timestamp);
    }

    public function test_a_user_message_follows_the_status_message_in_the_history_and_clears_it(): void
    {
        $message = new Message('m-2', Role::USER, [new TextPart('Rome')]);

        $task = TaskUpdater::withMessage($this->task(TaskState::INPUT_REQUIRED, statusMessage: 'Which city?'), $message);

        $this->assertSame(['m-0', 'm-agent', 'm-2'], \array_column($task->history, 'messageId'));
        $this->assertNull($task->status->message);
        $this->assertSame(TaskState::INPUT_REQUIRED, $task->status->state);
        $this->assertSame('2026-12-10T12:00:00.000Z', $task->status->timestamp);
    }

    public function test_an_artifact_is_added_replaced_or_appended_to_by_its_id(): void
    {
        $task = $this->task(TaskState::WORKING);

        $task = TaskUpdater::withArtifact($task, $this->artifactEvent('a-1', 'one'));
        $task = TaskUpdater::withArtifact($task, $this->artifactEvent('a-1', 'two', append: true));
        $task = TaskUpdater::withArtifact($task, $this->artifactEvent('a-2', 'other'));
        $task = TaskUpdater::withArtifact($task, $this->artifactEvent('a-2', 'replaced'));
        $task = TaskUpdater::withArtifact($task, $this->artifactEvent('a-3', 'new', append: true));

        $this->assertSame([
            ['artifactId' => 'a-1', 'parts' => [['text' => 'onetwo']]],
            ['artifactId' => 'a-2', 'parts' => [['text' => 'replaced']]],
            ['artifactId' => 'a-3', 'parts' => [['text' => 'new']]],
        ], $task->toArray()['artifacts']);
    }

    public function test_only_text_parts_alike_are_joined_when_appended(): void
    {
        $task = TaskUpdater::withArtifact($this->task(TaskState::WORKING), $this->artifactEvent('a-1', 'Rome'));
        $chunk = new Artifact('a-1', [
            new TextPart(' is sunny'),
            new TextPart('{"temp": 20}', 'application/json'),
            new TextPart(' today', metadata: ['source' => 'weather']),
            new DataPart(['temp' => 20]),
            new TextPart('.'),
        ]);

        $task = TaskUpdater::withArtifact($task, new TaskArtifactUpdateEvent('task-1', 'context-1', $chunk, append: true));

        $this->assertSame([
            ['text' => 'Rome is sunny'],
            ['text' => '{"temp": 20}', 'mediaType' => 'application/json'],
            ['text' => ' today', 'metadata' => ['source' => 'weather']],
            ['data' => ['temp' => 20]],
            ['text' => '.'],
        ], $task->toArray()['artifacts'][0]['parts']);
    }

    public function test_the_given_task_never_changes(): void
    {
        $task = TaskUpdater::withArtifact($this->task(TaskState::WORKING), $this->artifactEvent('a-1', 'one'));
        $before = $task->toArray();

        TaskUpdater::withArtifact($task, $this->artifactEvent('a-1', 'two', append: true));
        TaskUpdater::withStatus($task, new TaskStatus(TaskState::COMPLETED));
        TaskUpdater::withMessage($task, new Message('m-2', Role::USER, [new TextPart('Rome')]));

        $this->assertSame($before, $task->toArray());
    }

    protected function artifactEvent(string $artifactId, string $text, bool $append = false): TaskArtifactUpdateEvent
    {
        return new TaskArtifactUpdateEvent('task-1', 'context-1', new Artifact($artifactId, [new TextPart($text)]), $append);
    }
}
