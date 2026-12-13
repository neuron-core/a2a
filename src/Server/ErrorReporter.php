<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Server;

use NeuronCore\A2A\Exception\A2AException;
use NeuronCore\A2A\JsonRpc\JsonRpcError;
use NeuronCore\A2A\JsonRpc\JsonRpcErrorFactory;
use Psr\Log\LoggerInterface;

/**
 * Decides what a failure becomes: a log record, and the JSON-RPC error the client gets.
 *
 * @internal
 */
class ErrorReporter
{
    public function __construct(
        protected ?LoggerInterface $logger,
    ) {
    }

    /**
     * Without a logger, failures still go to PHP's error log: they are never silent.
     */
    public function report(\Throwable $exception): void
    {
        if ($this->logger === null) {
            \error_log((string) $exception);

            return;
        }

        $this->logger->error($exception->getMessage(), ['exception' => $exception]);
    }

    /**
     * For a step that runs once the answer no longer depends on it: a failure can only be reported.
     */
    public function runOrReport(\Closure $step): void
    {
        try {
            $step();
        } catch (\Throwable $exception) {
            $this->report($exception);
        }
    }

    /**
     * Only A2A errors carry their message to the client: any other message could leak internals.
     */
    public function toJsonRpcError(\Throwable $exception, string|int|null $id): JsonRpcError
    {
        if (!$exception instanceof A2AException) {
            $this->report($exception);

            return new JsonRpcError(-32603, 'Internal error', id: $id);
        }

        return JsonRpcErrorFactory::fromException($exception, $id);
    }
}
