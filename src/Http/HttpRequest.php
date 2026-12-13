<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Http;

class HttpRequest
{
    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $headers = [],
        public readonly array $query = [],
        public readonly string $body = '',
    ) {
    }

    /**
     * The request PHP is serving right now (php-fpm, Apache, the built-in server).
     */
    public static function fromGlobals(): self
    {
        $headers = [];

        foreach ($_SERVER as $key => $value) {
            if (\str_starts_with((string) $key, 'HTTP_')) {
                $headers[\str_replace('_', '-', \substr((string) $key, 5))] = (string) $value;
            }
        }

        return new self(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            \explode('?', (string) ($_SERVER['REQUEST_URI'] ?? '/'), 2)[0],
            $headers,
            $_GET,
            (string) \file_get_contents('php://input'),
        );
    }

    /**
     * Header names are case-insensitive.
     */
    public function header(string $name): ?string
    {
        return \array_change_key_case($this->headers)[\strtolower($name)] ?? null;
    }
}
