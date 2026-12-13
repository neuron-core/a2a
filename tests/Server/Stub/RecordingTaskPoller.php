<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server\Stub;

use NeuronCore\A2A\Server\TaskPoller;

/**
 * Records how long it would wait between two reads instead of sleeping.
 */
class RecordingTaskPoller extends TaskPoller
{
    /**
     * @var list<float>
     */
    public array $waits = [];

    protected function wait(float $seconds): void
    {
        $this->waits[] = $seconds;
    }
}
