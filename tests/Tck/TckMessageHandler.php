<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Tck;

use NeuronCore\A2A\Contract\MessageHandlerInterface;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\Event\TaskArtifactUpdateEvent;
use NeuronCore\A2A\Model\Event\TaskStatusUpdateEvent;
use NeuronCore\A2A\Model\File\FileInterface;
use NeuronCore\A2A\Model\File\FileWithBytes;
use NeuronCore\A2A\Model\File\FileWithUri;
use NeuronCore\A2A\Model\Part\DataPart;
use NeuronCore\A2A\Model\Part\FilePart;
use NeuronCore\A2A\Model\Part\PartInterface;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Server\RequestContext;
use NeuronCore\A2A\Support\Uuid;

/**
 * The agent the TCK expects: it picks what to do from the prefix of the messageId (see the TCK's
 * scenarios/*.feature). The TCK appends suffixes to the prefixes, so a longer prefix wins over a shorter one.
 */
class TckMessageHandler implements MessageHandlerInterface
{
    protected const PREFIXES = [
        'tck-complete-task',
        'tck-artifact-text',
        'tck-artifact-file',
        'tck-artifact-file-url',
        'tck-artifact-data',
        'tck-message-response',
        'tck-input-required',
        'tck-reject-task',
        'tck-stream-001',
        'tck-stream-002',
        'tck-stream-003',
        'tck-stream-ordering-001',
        'tck-stream-artifact-text',
        'tck-stream-artifact-file',
        'tck-stream-artifact-chunked',
        'test-resubscribe-message-id',
    ];

    /**
     * Base64 of "tck".
     */
    protected const FILE_BYTES = 'dGNr';

    public function handle(RequestContext $context): iterable
    {
        $messageId = $context->message->messageId;

        return match ($this->prefixOf($messageId)) {
            'tck-complete-task' => [$context->status(TaskState::COMPLETED, 'Hello from TCK')],
            'tck-artifact-text' => $this->completedWith($context, new TextPart('Generated text content')),
            'tck-artifact-file' => $this->completedWith($context, $this->filePart(new FileWithBytes(static::FILE_BYTES))),
            'tck-artifact-file-url' => $this->completedWith($context, $this->filePart(new FileWithUri('https://example.com/output.txt'))),
            'tck-artifact-data' => $this->completedWith($context, new DataPart(['key' => 'value', 'count' => 42])),
            'tck-message-response' => [$context->reply('Direct message response')],
            'tck-input-required' => [$context->status(TaskState::INPUT_REQUIRED)],
            'tck-reject-task' => throw new \RuntimeException('rejected'),
            'tck-stream-001' => $this->streamed($context, new TextPart('Stream hello from TCK')),
            'tck-stream-002' => [$context->status(TaskState::COMPLETED)],
            'tck-stream-003' => $this->streamed($context, new TextPart('Stream task lifecycle')),
            'tck-stream-ordering-001' => $this->streamed($context, new TextPart('Ordered output')),
            'tck-stream-artifact-text' => $this->streamed($context, new TextPart('Streamed text content')),
            'tck-stream-artifact-file' => $this->streamed($context, $this->filePart(new FileWithBytes(static::FILE_BYTES))),
            'tck-stream-artifact-chunked' => $this->chunked($context),
            'test-resubscribe-message-id' => $this->completedLater($context),
            default => [$context->status(TaskState::COMPLETED, "Unhandled messageId prefix: {$messageId}")],
        };
    }

    protected function prefixOf(string $messageId): ?string
    {
        $prefixes = static::PREFIXES;
        \usort($prefixes, fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

        foreach ($prefixes as $prefix) {
            if (\str_starts_with($messageId, $prefix)) {
                return $prefix;
            }
        }

        return null;
    }

    protected function filePart(FileInterface $file): FilePart
    {
        return new FilePart($file, 'text/plain', 'output.txt');
    }

    /**
     * @return list<TaskStatusUpdateEvent|TaskArtifactUpdateEvent>
     */
    protected function completedWith(RequestContext $context, PartInterface $part): array
    {
        return [$context->artifact([$part]), $context->status(TaskState::COMPLETED)];
    }

    /**
     * @return list<TaskStatusUpdateEvent|TaskArtifactUpdateEvent>
     */
    protected function streamed(RequestContext $context, PartInterface $part): array
    {
        return [$context->status(TaskState::WORKING), ...$this->completedWith($context, $part)];
    }

    /**
     * @return list<TaskStatusUpdateEvent|TaskArtifactUpdateEvent>
     */
    protected function chunked(RequestContext $context): array
    {
        $artifactId = Uuid::v4();

        return [
            $context->status(TaskState::WORKING),
            $context->artifact([new TextPart('chunk-1 ')], $artifactId),
            $context->artifact([new TextPart('chunk-2')], $artifactId, append: true, lastChunk: true),
            $context->status(TaskState::COMPLETED),
        ];
    }

    /**
     * A long-running task, for resubscribing while it works.
     *
     * @return \Generator<int, TaskStatusUpdateEvent, mixed, void>
     */
    protected function completedLater(RequestContext $context): \Generator
    {
        yield $context->status(TaskState::WORKING);
        \sleep(4);
        yield $context->status(TaskState::COMPLETED);
    }
}
