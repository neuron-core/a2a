<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Client;

/**
 * The agent could not be reached, or its answer could not be used. The code is the HTTP status of the answer:
 * 0 when none arrived, or when the agent then sent nothing for longer than the timeout or the connection was lost;
 * 200 when it arrived but is not a valid A2A reply.
 */
class TransportException extends \RuntimeException
{
}
