<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Client\Stub;

use NeuronCore\A2A\Client\TransportInterface;
use NeuronCore\A2A\Http\A2AHttpHandler;
use NeuronCore\A2A\Http\HttpRequest;
use NeuronCore\A2A\Http\HttpResponse;

/**
 * Serves each request with A2AHttpHandler in the same process, as a web server would, and keeps what was sent.
 */
class InProcessTransport implements TransportInterface
{
    /**
     * @var list<array{method: string, url: string, headers: array<string, string>, body: string}>
     */
    public array $requests = [];

    public function __construct(
        protected A2AHttpHandler $handler,
    ) {
    }

    public function send(string $method, string $url, array $headers, string $body = ''): HttpResponse
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        \parse_str((string) \parse_url($url, \PHP_URL_QUERY), $query);

        return $this->handler->handle(new HttpRequest($method, (string) \parse_url($url, \PHP_URL_PATH), $headers, $query, $body));
    }
}
