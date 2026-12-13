<?php

declare(strict_types=1);

namespace NeuronCore\A2A\JsonRpc;

use NeuronCore\A2A\Exception\InvalidRequestException;
use NeuronCore\A2A\Support\ProtoJson;

class JsonRpcRequest
{
    /**
     * @param array<string, mixed> $params
     */
    public function __construct(
        public string $jsonrpc,
        public string $method,
        public array $params,
        public string|int|null $id = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @throws InvalidRequestException
     */
    public static function fromArray(array $data): self
    {
        if (($data['jsonrpc'] ?? null) !== '2.0') {
            throw new InvalidRequestException('The "jsonrpc" member must be exactly "2.0".');
        }

        $method = $data['method'] ?? null;
        if (!\is_string($method) || $method === '') {
            throw new InvalidRequestException('The "method" member must be a non-empty string.');
        }

        $id = $data['id'] ?? null;
        if ($id !== null && !\is_string($id) && !\is_int($id)) {
            throw new InvalidRequestException('The "id" member must be a string, an integer or null.');
        }

        return new self('2.0', $method, static::params($data), $id);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws InvalidRequestException
     */
    protected static function params(array $data): array
    {
        if (!\array_key_exists('params', $data)) {
            return [];
        }

        try {
            return ProtoJson::toMap($data['params'], 'params');
        } catch (\InvalidArgumentException) {
            throw new InvalidRequestException('The "params" member must be an object.');
        }
    }
}
