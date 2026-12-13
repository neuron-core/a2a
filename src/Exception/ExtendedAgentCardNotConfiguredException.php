<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Exception;

class ExtendedAgentCardNotConfiguredException extends A2AException
{
    protected const CODE = -32007;
    protected const MESSAGE = 'Extended agent card is not configured';
    protected const REASON = 'EXTENDED_AGENT_CARD_NOT_CONFIGURED';
}
