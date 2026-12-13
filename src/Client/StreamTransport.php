<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Client;

use NeuronCore\A2A\Http\HttpResponse;

/**
 * Sends requests with PHP's own http and https stream wrappers: no extension is needed, except ext-openssl for
 * https. Like those wrappers, it ignores the http_proxy environment variables.
 */
class StreamTransport implements TransportInterface
{
    /**
     * @param float $timeout Seconds without data before the request fails. Just above the 300 seconds an agent
     *                       served by this package waits, by default, before it answers a blocking SendMessage.
     */
    public function __construct(
        protected float $timeout = 330.0,
    ) {
    }

    /**
     * Only http and https URLs are opened: the URL may come from another party's agent card, and PHP would open
     * a local file just as well.
     */
    public function send(string $method, string $url, array $headers, string $body = ''): HttpResponse
    {
        if (!\in_array(\strtolower((string) \parse_url($url, \PHP_URL_SCHEME)), ['http', 'https'], true)) {
            throw new TransportException("Only http and https URLs can be called, not {$url}.");
        }

        $stream = $this->open($url, $this->context($method, $headers, $body));
        $head = \stream_get_meta_data($stream)['wrapper_data'];
        $status = (int) (\explode(' ', (string) \array_shift($head))[1] ?? 0);
        $responseHeaders = $this->headers($head);
        $length = \array_change_key_case($responseHeaders)['content-length'] ?? null;

        return new HttpResponse($status, $responseHeaders, $this->chunks($stream, $length === null ? null : (int) $length));
    }

    /**
     * Redirects are not followed: PHP would send a redirected POST again as a GET, without its body.
     *
     * @param array<string, string> $headers
     * @return resource
     */
    protected function context(string $method, array $headers, string $body): mixed
    {
        return \stream_context_create(['http' => [
            'method' => $method,
            'header' => \array_map(fn (string $name, string $value): string => "{$name}: {$value}", \array_keys($headers), $headers),
            'content' => $body,
            'timeout' => $this->timeout,
            'ignore_errors' => true,
            'follow_location' => 0,
            'protocol_version' => 1.1,
        ]]);
    }

    /**
     * When the answer does not start in time, PHP says only "HTTP request failed!", as for a connection closed at
     * once: the time taken tells the two apart.
     *
     * @param resource $context
     * @return resource
     */
    protected function open(string $url, mixed $context): mixed
    {
        $started = \hrtime(true) / 1e9;
        [$stream, $warnings] = $this->capturingWarnings(fn (): mixed => \fopen($url, 'r', false, $context));

        if ($stream !== false) {
            return $stream;
        }

        $reason = \implode('; ', $warnings);

        throw new TransportException(\hrtime(true) / 1e9 - $started >= $this->timeout ? "The agent sent nothing for {$this->timeout} seconds: {$reason}" : $reason);
    }

    /**
     * PHP tells why a request failed (DNS, refused connection, TLS, reset connection) only through warnings.
     *
     * @template T
     * @param \Closure(): T $call
     * @return array{T, list<string>} What the call returned, and PHP's warnings.
     */
    protected function capturingWarnings(\Closure $call): array
    {
        $warnings = [];
        \set_error_handler(function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            return [$call(), $warnings];
        } finally {
            \restore_error_handler();
        }
    }

    /**
     * Repeated headers are joined into one value, as HttpResponse holds one string per header.
     *
     * @param array<string> $lines
     * @return array<string, string>
     */
    protected function headers(array $lines): array
    {
        $headers = [];

        foreach ($lines as $line) {
            [$name, $value] = \array_map(\trim(...), \explode(':', $line, 2) + [1 => '']);
            $headers[$name] = isset($headers[$name]) ? "{$headers[$name]}, {$value}" : $value;
        }

        return $headers;
    }

    /**
     * Yields the body as it arrives, and closes the connection at its end or as soon as the reader lets go.
     * An empty read is the end: read() throws when the agent goes silent or the connection is lost, which feof()
     * would take for a normal end. A body with a Content-Length ends after that many bytes: PHP would read on until
     * the connection closes, and an agent that resets it after a complete answer (one that refused the request
     * without reading it) would make that answer look lost.
     *
     * @param resource $stream
     * @return \Generator<int, string, mixed, void>
     */
    protected function chunks(mixed $stream, ?int $length): \Generator
    {
        try {
            $received = 0;

            while (($length === null || $received < $length) && ($chunk = $this->read($stream)) !== '') {
                $received += \strlen($chunk);

                yield $chunk;
            }
        } finally {
            \fclose($stream);
        }
    }

    /**
     * Waits for data, then takes all that has arrived. A single fread() of many bytes would wait until it has
     * them all when PHP decodes a chunked body, holding back events that already arrived.
     *
     * @param resource $stream
     */
    protected function read(mixed $stream): string
    {
        [$data, $warnings] = $this->capturingWarnings(fn (): string|false => \fread($stream, 1));

        if (\stream_get_meta_data($stream)['timed_out']) {
            throw new TransportException("The agent sent nothing for {$this->timeout} seconds.");
        }

        if ($data === false || $warnings !== []) {
            throw new TransportException(\rtrim('The connection to the agent was lost. ' . \implode('; ', $warnings)));
        }

        $buffered = \stream_get_meta_data($stream)['unread_bytes'];

        return $buffered > 0 ? $data . \fread($stream, $buffered) : $data;
    }
}
