<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Exception;

class InvalidRequestException extends A2AException
{
    protected const CODE = -32600;
    protected const MESSAGE = 'Request payload validation error';
}
