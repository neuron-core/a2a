<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Exception;

class InternalErrorException extends A2AException
{
    protected const CODE = -32603;
    protected const MESSAGE = 'Internal error';
}
