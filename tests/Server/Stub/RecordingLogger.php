<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server\Stub;

use Psr\Log\AbstractLogger;

/**
 * Keeps each record instead of writing it.
 */
class RecordingLogger extends AbstractLogger
{
    /**
     * @var list<array{level: mixed, message: string|\Stringable, context: array<mixed>}>
     */
    public array $records = [];

    /**
     * @param array<mixed> $context
     */
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
    }
}
