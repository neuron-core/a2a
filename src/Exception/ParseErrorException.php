<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Exception;

class ParseErrorException extends A2AException
{
    protected const CODE = -32700;
    protected const MESSAGE = 'Invalid JSON payload';
}
