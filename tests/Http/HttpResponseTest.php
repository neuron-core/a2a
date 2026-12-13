<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Http;

use NeuronCore\A2A\Http\HttpResponse;
use PHPUnit\Framework\TestCase;

class HttpResponseTest extends TestCase
{
    /**
     * PHPUnit has already printed its own output in this process, so PHP would refuse to set a status here.
     *
     * @runInSeparateProcess
     */
    public function test_send_sets_the_status_and_echoes_a_string_body(): void
    {
        $this->expectOutputString('{"ok":true}');

        (new HttpResponse(201, ['Content-Type' => 'application/json'], '{"ok":true}'))->send();

        $this->assertSame(201, \http_response_code());
    }

    /**
     * A streamed body closes PHPUnit's output buffer too, so the response is sent by a script of its own.
     */
    public function test_send_closes_the_output_buffers_then_echoes_each_chunk_of_an_iterable_body(): void
    {
        $this->assertSame("data: 1\n\nopen output buffers: 0\nstatus: 202", $this->sendStreamedResponse());
    }

    /**
     * Some hosts compress all output; the client asks for it with Accept-Encoding, which PHP reads from $_SERVER.
     */
    public function test_an_iterable_body_is_sent_plain_when_output_compression_is_on(): void
    {
        foreach (['zlib.output_compression=On', 'output_handler=ob_gzhandler'] as $setting) {
            $output = $this->sendStreamedResponse('HTTP_ACCEPT_ENCODING=gzip', '-d ' . \escapeshellarg($setting));

            $this->assertSame("data: 1\n\nopen output buffers: 0\nstatus: 202", $output);
        }
    }

    protected function sendStreamedResponse(string $environment = '', string $options = ''): string
    {
        $script = \escapeshellarg(__DIR__ . '/Stub/send_streamed_response.php');

        return (string) \shell_exec("{$environment} " . \escapeshellarg(\PHP_BINARY) . " {$options} {$script}");
    }
}
