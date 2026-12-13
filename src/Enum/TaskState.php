<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Enum;

enum TaskState: string
{
    case SUBMITTED = 'TASK_STATE_SUBMITTED';
    case WORKING = 'TASK_STATE_WORKING';
    case INPUT_REQUIRED = 'TASK_STATE_INPUT_REQUIRED';
    case AUTH_REQUIRED = 'TASK_STATE_AUTH_REQUIRED';
    case COMPLETED = 'TASK_STATE_COMPLETED';
    case CANCELED = 'TASK_STATE_CANCELED';
    case REJECTED = 'TASK_STATE_REJECTED';
    case FAILED = 'TASK_STATE_FAILED';

    public function isTerminal(): bool
    {
        return \in_array($this, [
            self::COMPLETED,
            self::CANCELED,
            self::REJECTED,
            self::FAILED,
        ], true);
    }

    /**
     * The task waits for the client.
     */
    public function isInterrupted(): bool
    {
        return \in_array($this, [self::INPUT_REQUIRED, self::AUTH_REQUIRED], true);
    }
}
