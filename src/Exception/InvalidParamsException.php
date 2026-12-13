<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Exception;

class InvalidParamsException extends A2AException
{
    protected const CODE = -32602;
    protected const MESSAGE = 'Invalid parameters';
}
