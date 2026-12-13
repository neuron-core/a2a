<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Contract;

use NeuronCore\A2A\Model\Task;

interface CancelableHandlerInterface
{
    /**
     * Called after the task was stored as CANCELED, to stop work still running for it elsewhere
     * (e.g. a queued job). Exceptions are reported and do not change the answer to the client.
     */
    public function cancel(Task $task): void;
}
