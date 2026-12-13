<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Client\Stub;

use NeuronCore\A2A\Client\TransportInterface;
use NeuronCore\A2A\Http\HttpResponse;

/**
 * Answers with what the test scripts, and keeps what was sent.
 */
class ScriptedTransport implements TransportInterface
{
    /**
     * @var list<array{method: string, url: string, headers: array<string, string>, body: string}>
     */
    public array $requests = [];

    /**
     * @param \Closure(string): HttpResponse $answer Builds the answer from the JSON-RPC id of the request ('' for a GET).
     */
    public function __construct(
        protected \Closure $answer,
    ) {
    }

    public function send(string $method, string $url, array $headers, string $body = ''): HttpResponse
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

        return ($this->answer)((string) (\json_decode($body, true)['id'] ?? ''));
    }
}
