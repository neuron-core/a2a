<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Enum;

use NeuronCore\A2A\Enum\TaskState;
use PHPUnit\Framework\TestCase;

class TaskStateTest extends TestCase
{
    public function test_terminal_states_are_identified_correctly(): void
    {
        $this->assertTrue(TaskState::COMPLETED->isTerminal());
        $this->assertTrue(TaskState::CANCELED->isTerminal());
        $this->assertTrue(TaskState::REJECTED->isTerminal());
        $this->assertTrue(TaskState::FAILED->isTerminal());
    }

    public function test_non_terminal_states_are_identified_correctly(): void
    {
        $this->assertFalse(TaskState::SUBMITTED->isTerminal());
        $this->assertFalse(TaskState::WORKING->isTerminal());
        $this->assertFalse(TaskState::INPUT_REQUIRED->isTerminal());
        $this->assertFalse(TaskState::AUTH_REQUIRED->isTerminal());
    }

    public function test_interrupted_states_are_the_ones_waiting_for_the_client(): void
    {
        $interrupted = \array_filter(TaskState::cases(), fn (TaskState $state): bool => $state->isInterrupted());

        $this->assertSame([TaskState::INPUT_REQUIRED, TaskState::AUTH_REQUIRED], \array_values($interrupted));
    }

    public function test_values_are_the_proto_enum_names(): void
    {
        $this->assertSame([
            'TASK_STATE_SUBMITTED',
            'TASK_STATE_WORKING',
            'TASK_STATE_INPUT_REQUIRED',
            'TASK_STATE_AUTH_REQUIRED',
            'TASK_STATE_COMPLETED',
            'TASK_STATE_CANCELED',
            'TASK_STATE_REJECTED',
            'TASK_STATE_FAILED',
        ], \array_column(TaskState::cases(), 'value'));
    }
}
