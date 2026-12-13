<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Exception;

class TaskNotCancelableException extends A2AException
{
    protected const CODE = -32002;
    protected const MESSAGE = 'Task cannot be canceled';
    protected const REASON = 'TASK_NOT_CANCELABLE';
}
