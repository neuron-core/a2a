<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Contract;

use NeuronCore\A2A\Model\Event\TaskArtifactUpdateEvent;
use NeuronCore\A2A\Model\Event\TaskStatusUpdateEvent;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Server\RequestContext;

interface MessageHandlerInterface
{
    /**
     * Handles one message from the client by yielding what happens, in order.
     *
     * - Yield status and artifact updates of the task, built with $context->status() and $context->artifact().
     * - Or, only for a message the client sent without a taskId, yield exactly one Message built with
     *   $context->reply(): the client gets that answer, no task is created and nothing is stored. The server has
     *   already given the message a taskId by then: such a message is recognised by its task, still SUBMITTED.
     * - Finish in a final state (COMPLETED, FAILED, REJECTED, CANCELED) or in a state that waits for the
     *   client (INPUT_REQUIRED, AUTH_REQUIRED).
     * - While a follow-up is handled its task is stored as WORKING, so a second follow-up is refused. If the
     *   handler fails before its first update, the task is put back as it was.
     * - If the work goes on elsewhere (e.g. a queued job that saves the task through the repository), end with
     *   WORKING: the server then watches the store until the task finishes or waits for the client, for a
     *   limited time.
     * - The server stops reading right after a final state, or as soon as the task was canceled meanwhile,
     *   so put cleanup code in a finally block.
     * - Throwing an A2AException before the first update sends that error to the client; any other exception
     *   before the first update answers a generic internal error and is reported. Any exception thrown after
     *   the first update fails the task.
     *
     * @return iterable<Message|TaskStatusUpdateEvent|TaskArtifactUpdateEvent>
     */
    public function handle(RequestContext $context): iterable;
}
