<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Exception;

class MethodNotFoundException extends A2AException
{
    protected const CODE = -32601;
    protected const MESSAGE = 'Method not found';
}
