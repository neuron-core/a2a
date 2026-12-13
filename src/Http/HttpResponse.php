<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Http;

class HttpResponse
{
    /**
     * @param array<string, string> $headers
     * @param string|iterable<string> $body An iterable body is streamed chunk by chunk and can be read only once.
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string|iterable $body,
    ) {
    }

    /**
     * Sends the response with plain PHP. A streamed body closes the output buffers first,
     * so each chunk reaches the client as soon as it is flushed. Output compression is turned off before:
     * closing its buffer would announce a gzip body that the following chunks, sent plain, are not.
     */
    public function send(): void
    {
        \http_response_code($this->status);

        foreach ($this->headers as $name => $value) {
            \header("{$name}: {$value}");
        }

        if (\is_string($this->body)) {
            echo $this->body;

            return;
        }

        \ini_set('zlib.output_compression', '0');

        while (\ob_get_level() > 0 && \ob_end_flush()) {
        }

        foreach ($this->body as $chunk) {
            echo $chunk;
            \flush();
        }
    }
}
