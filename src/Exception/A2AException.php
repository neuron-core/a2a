<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Exception;

abstract class A2AException extends \RuntimeException
{
    protected const CODE = -32603;
    protected const MESSAGE = 'Internal error';
    protected const REASON = null;

    public function __construct(?string $message = null, ?\Throwable $previous = null)
    {
        parent::__construct($message ?? static::MESSAGE, static::CODE, $previous);
    }

    /**
     * The google.rpc.ErrorInfo reason of A2A-specific errors; null for plain JSON-RPC errors.
     */
    public function reason(): ?string
    {
        return static::REASON;
    }
}
