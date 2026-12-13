<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Client;

use NeuronCore\A2A\Http\HttpResponse;

/**
 * Sends one HTTP request. Implement it to call agents through another HTTP client (Guzzle, Symfony, a framework's).
 */
interface TransportInterface
{
    /**
     * Returns every answer the agent sends, whatever its status. A text/event-stream body should be an iterable
     * of chunks yielded as they arrive, otherwise events reach the caller only when the stream ends; releasing
     * the iterable early should close the connection.
     *
     * @param array<string, string> $headers
     * @throws TransportException When no answer arrives.
     */
    public function send(string $method, string $url, array $headers, string $body = ''): HttpResponse;
}
