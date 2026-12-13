<?php

declare(strict_types=1);

namespace NeuronCore\A2A\JsonRpc;

use NeuronCore\A2A\Exception\A2AException;

/**
 * @internal
 */
class JsonRpcErrorFactory
{
    /**
     * A2A-specific errors carry their reason as a google.rpc.ErrorInfo; plain JSON-RPC errors carry no data.
     */
    public static function fromException(A2AException $exception, string|int|null $id): JsonRpcError
    {
        $reason = $exception->reason();
        $data = $reason === null ? null : [[
            '@type' => 'type.googleapis.com/google.rpc.ErrorInfo',
            'reason' => $reason,
            'domain' => 'a2a-protocol.org',
        ]];

        return new JsonRpcError($exception->getCode(), $exception->getMessage(), $data, $id);
    }
}
