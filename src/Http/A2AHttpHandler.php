<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Http;

use NeuronCore\A2A\Exception\A2AException;
use NeuronCore\A2A\Exception\InvalidRequestException;
use NeuronCore\A2A\Exception\ParseErrorException;
use NeuronCore\A2A\Exception\VersionNotSupportedException;
use NeuronCore\A2A\JsonRpc\JsonRpcError;
use NeuronCore\A2A\JsonRpc\JsonRpcErrorFactory;
use NeuronCore\A2A\JsonRpc\JsonRpcRequest;
use NeuronCore\A2A\JsonRpc\JsonRpcResponse;
use NeuronCore\A2A\Server\A2AServer;
use NeuronCore\A2A\Support\Json;

/**
 * Serves an agent over HTTP: its card on GET, JSON-RPC on POST.
 */
class A2AHttpHandler
{
    public function __construct(
        protected A2AServer $server,
    ) {
    }

    /**
     * Every JSON-RPC answer, errors included, is sent with HTTP 200.
     */
    public function handle(HttpRequest $request): HttpResponse
    {
        if (
            \in_array($request->method, ['GET', 'HEAD'], true)
            && \str_ends_with($request->path, '/.well-known/agent-card.json')
        ) {
            return $this->agentCard($request);
        }

        if ($request->method !== 'POST') {
            return new HttpResponse(405, ['Allow' => 'POST'], '');
        }

        $answer = $this->answer($request);

        if ($answer instanceof \Generator) {
            $headers = ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-cache', 'X-Accel-Buffering' => 'no'];

            return new HttpResponse(200, $headers, $this->events($answer));
        }

        return new HttpResponse(200, ['Content-Type' => 'application/json'], Json::encode($answer->toArray()));
    }

    /**
     * The card is never version-gated. Clients cache it and revalidate it with its ETag.
     * A HEAD gets the same answer: PHP (or Symfony, under Laravel) drops the body.
     */
    protected function agentCard(HttpRequest $request): HttpResponse
    {
        $body = Json::encode($this->server->getAgentCard()->toArray());
        $headers = ['Cache-Control' => 'public, max-age=3600', 'ETag' => '"' . \md5($body) . '"'];

        if ($this->isCached($request, $headers['ETag'])) {
            return new HttpResponse(304, $headers, '');
        }

        return new HttpResponse(200, ['Content-Type' => 'application/json'] + $headers, $body);
    }

    /**
     * If-None-Match may list several tags, weak ones (W/"...") included.
     */
    protected function isCached(HttpRequest $request, string $etag): bool
    {
        $tags = \explode(',', \str_replace('W/', '', $request->header('If-None-Match') ?? ''));

        return \in_array($etag, \array_map(\trim(...), $tags), true);
    }

    /**
     * Once the body is a JSON object, its id is echoed in the error when it is a string or an integer,
     * even if the rest of the envelope is invalid.
     *
     * @return JsonRpcResponse|JsonRpcError|\Generator<int, JsonRpcResponse|JsonRpcError|null, mixed, void>
     */
    protected function answer(HttpRequest $request): JsonRpcResponse|JsonRpcError|\Generator
    {
        try {
            $data = Json::decode($request->body);
        } catch (\JsonException) {
            return JsonRpcErrorFactory::fromException(new ParseErrorException(), null);
        }

        if (!\is_array($data) || \array_is_list($data)) {
            return JsonRpcErrorFactory::fromException(new InvalidRequestException(), null);
        }

        try {
            $rpcRequest = JsonRpcRequest::fromArray($data);
            $this->assertVersionSupported($request);
        } catch (A2AException $exception) {
            return JsonRpcErrorFactory::fromException($exception, $this->id($data));
        }

        return $this->server->handleRequest($rpcRequest);
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function id(array $data): string|int|null
    {
        $id = $data['id'] ?? null;

        return \is_string($id) || \is_int($id) ? $id : null;
    }

    /**
     * A client that sends no version speaks 0.3, which this server does not. Only major.minor counts.
     */
    protected function assertVersionSupported(HttpRequest $request): void
    {
        $version = $request->header('A2A-Version') ?? $request->query['A2A-Version'] ?? '';

        if (!\is_string($version) || \array_slice(\explode('.', \trim($version)), 0, 2) !== ['1', '0']) {
            throw new VersionNotSupportedException('This agent supports A2A version 1.0 only.');
        }
    }

    /**
     * One server-sent event per item, its whole JSON-RPC envelope on a single data line. A null item, sent
     * while nothing changes, becomes a comment line: PHP only notices a client that left when a write fails,
     * and proxies cut streams that stay silent.
     *
     * @param \Generator<int, JsonRpcResponse|JsonRpcError|null, mixed, void> $items
     * @return \Generator<int, string, mixed, void>
     */
    protected function events(\Generator $items): \Generator
    {
        foreach ($items as $item) {
            yield $item === null ? ": keep-alive\n\n" : 'data: ' . Json::encode($item->toArray()) . "\n\n";
        }
    }
}
