<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server\Stub;

use NeuronCore\A2A\Contract\CancelableHandlerInterface;
use NeuronCore\A2A\Model\Task;

class CancelableHandler extends ScriptedHandler implements CancelableHandlerInterface
{
    /**
     * @var list<Task>
     */
    public array $canceled = [];

    /**
     * @param (\Closure(Task): void)|null $onCancel
     */
    public function __construct(
        protected ?\Closure $onCancel = null,
    ) {
        parent::__construct();
    }

    public function cancel(Task $task): void
    {
        $this->canceled[] = $task;

        if ($this->onCancel !== null) {
            ($this->onCancel)($task);
        }
    }
}
