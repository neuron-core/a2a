<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Exception;

class TaskNotFoundException extends A2AException
{
    protected const CODE = -32001;
    protected const MESSAGE = 'Task not found';
    protected const REASON = 'TASK_NOT_FOUND';
}
