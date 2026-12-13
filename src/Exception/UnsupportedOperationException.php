<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Exception;

class UnsupportedOperationException extends A2AException
{
    protected const CODE = -32004;
    protected const MESSAGE = 'This operation is not supported';
    protected const REASON = 'UNSUPPORTED_OPERATION';
}
