<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Exception;

class InvalidAgentResponseException extends A2AException
{
    protected const CODE = -32006;
    protected const MESSAGE = 'Invalid agent response';
    protected const REASON = 'INVALID_AGENT_RESPONSE';
}
