<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Client;

use NeuronCore\A2A\Client\StreamTransport;
use NeuronCore\A2A\Client\TransportException;
use NeuronCore\A2A\Http\HttpResponse;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real PHP built-in server (tests/Client/Stub/router.php) on a free port.
 */
class StreamTransportTest extends TestCase
{
    protected string $url;

    /**
     * @var list<resource>
     */
    protected array $servers = [];

    protected function setUp(): void
    {
        $this->url = $this->startServer(fn (string $address): array => [\PHP_BINARY, '-S', $address, __DIR__ . '/Stub/router.php']);
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            \proc_terminate($server);
            \proc_close($server);
        }
    }

    public function test_passes_the_status_and_the_headers_through_keeping_their_case_and_joining_repeated_ones(): void
    {
        $response = (new StreamTransport())->send('GET', "{$this->url}/echo", []);

        $this->assertSame(201, $response->status);
        $this->assertSame('Echo', $response->headers['X-Agent-Name']);
        $this->assertSame('first, second', $response->headers['X-Repeated']);
        $this->assertSame('application/json', $response->headers['Content-Type']);
    }

    public function test_sends_the_method_headers_and_body_over_http_1_1_without_asking_for_compression(): void
    {
        $headers = ['Content-Type' => 'application/json', 'Authorization' => 'Bearer token-1'];

        $received = $this->json((new StreamTransport())->send('POST', "{$this->url}/echo", $headers, '{"jsonrpc":"2.0"}'));

        $this->assertSame('POST', $received['method']);
        $this->assertSame('HTTP/1.1', $received['protocol']);
        $this->assertSame('{"jsonrpc":"2.0"}', $received['body']);
        $this->assertSame('application/json', $received['headers']['Content-Type']);
        $this->assertSame('Bearer token-1', $received['headers']['Authorization']);
        $this->assertArrayNotHasKey('Accept-Encoding', $received['headers']);
    }

    public function test_returns_an_error_answer_with_its_body_instead_of_failing(): void
    {
        $response = (new StreamTransport())->send('GET', "{$this->url}/missing", []);

        $this->assertSame(404, $response->status);
        $this->assertSame('No agent here.', $this->body($response));
    }

    public function test_does_not_follow_redirects(): void
    {
        $response = (new StreamTransport())->send('POST', "{$this->url}/redirect", [], '{}');

        $this->assertSame(302, $response->status);
        $this->assertSame('/echo', $response->headers['Location']);
        $this->assertArrayNotHasKey('X-Agent-Name', $response->headers);
        $this->assertSame('', $this->body($response));
    }

    public function test_closes_the_connection_once_the_body_is_read(): void
    {
        $openStreams = \count(\get_resources('stream'));

        $this->body((new StreamTransport())->send('GET', "{$this->url}/echo", []));

        $this->assertCount($openStreams, \get_resources('stream'));
    }

    /**
     * @dataProvider framings
     */
    public function test_delivers_each_event_as_soon_as_it_arrives(string $query): void
    {
        $response = (new StreamTransport())->send('GET', "{$this->url}/events{$query}", []);
        $this->assertIsNotString($response->body);

        $chunks = [];
        $arrivals = [];
        foreach ($response->body as $chunk) {
            $chunks[] = $chunk;
            $arrivals[] = \hrtime(true) / 1e9;
        }

        $this->assertSame(["data: 1\n\n", "data: 2\n\n", "data: 3\n\n"], $chunks);
        $this->assertGreaterThan(0.25, $arrivals[1] - $arrivals[0]);
        $this->assertGreaterThan(0.25, $arrivals[2] - $arrivals[1]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function framings(): array
    {
        return [
            'until the connection closes' => [''],
            'chunked transfer encoding' => ['?chunked'],
        ];
    }

    public function test_closes_the_connection_when_the_reader_stops_early(): void
    {
        $openStreams = \count(\get_resources('stream'));
        $response = (new StreamTransport())->send('GET', "{$this->url}/events", []);
        $this->assertIsNotString($response->body);

        foreach ($response->body as $chunk) {
            break;
        }
        unset($response);

        $this->assertCount($openStreams, \get_resources('stream'));
    }

    public function test_a_refused_connection_fails_with_status_0_and_the_reason(): void
    {
        try {
            (new StreamTransport())->send('GET', 'http://127.0.0.1:' . $this->freePort() . '/', []);
            $this->fail('The request should have failed.');
        } catch (TransportException $exception) {
            $this->assertSame(0, $exception->getCode());
            $this->assertStringContainsString('Connection refused', $exception->getMessage());
            $this->assertStringStartsNotWith('The agent sent nothing', $exception->getMessage());
        }
    }

    public function test_an_answer_that_does_not_start_in_time_fails_saying_so_and_keeping_the_reason(): void
    {
        try {
            (new StreamTransport(0.5))->send('GET', "{$this->url}/slow-headers", []);
            $this->fail('The request should have timed out.');
        } catch (TransportException $exception) {
            $this->assertSame(0, $exception->getCode());
            $this->assertStringStartsWith('The agent sent nothing for 0.5 seconds: ', $exception->getMessage());
            $this->assertStringContainsString('Failed to open stream', $exception->getMessage());
        }
    }

    public function test_a_stream_that_stays_silent_too_long_fails(): void
    {
        $response = (new StreamTransport(0.5))->send('GET', "{$this->url}/slow-events", []);
        $this->assertIsNotString($response->body);
        $chunks = [];

        try {
            foreach ($response->body as $chunk) {
                $chunks[] = $chunk;
            }
            $this->fail('The read should have timed out.');
        } catch (TransportException $exception) {
            $this->assertSame(0, $exception->getCode());
            $this->assertSame('The agent sent nothing for 0.5 seconds.', $exception->getMessage());
            $this->assertSame(["data: 1\n\n"], $chunks);
        }
    }

    public function test_a_stream_cut_by_a_connection_reset_while_the_reader_is_busy_fails_with_status_0(): void
    {
        $url = $this->startServer(fn (string $address): array => [\PHP_BINARY, __DIR__ . '/Stub/reset_server.php', $address]);
        $response = (new StreamTransport())->send('GET', "{$url}/events", []);
        $this->assertIsNotString($response->body);
        $chunks = [];

        try {
            foreach ($response->body as $chunk) {
                $chunks[] = $chunk;
                \usleep(400_000);
            }
            $this->fail('The lost connection should have been reported.');
        } catch (TransportException $exception) {
            $this->assertSame(0, $exception->getCode());
            $this->assertStringStartsWith('The connection to the agent was lost.', $exception->getMessage());
            $this->assertSame(["data: 1\n\n"], $chunks);
        }
    }

    public function test_a_plain_answer_cut_by_a_connection_reset_fails_with_status_0(): void
    {
        $url = $this->startServer(fn (string $address): array => [\PHP_BINARY, __DIR__ . '/Stub/reset_server.php', $address]);

        $this->expectException(TransportException::class);
        $this->expectExceptionCode(0);
        $this->expectExceptionMessage('The connection to the agent was lost.');

        $this->body((new StreamTransport())->send('GET', "{$url}/answer", []));
    }

    public function test_a_complete_answer_followed_by_a_connection_reset_keeps_its_status_and_body(): void
    {
        $url = $this->startServer(fn (string $address): array => [\PHP_BINARY, __DIR__ . '/Stub/reset_server.php', $address]);

        $response = (new StreamTransport())->send('POST', "{$url}/refused", ['Content-Type' => 'application/json'], \str_repeat('x', 100_000));

        $this->assertSame(401, $response->status);
        $this->assertSame('{"message":"Unauthenticated."}', $this->body($response));
    }

    public function test_refuses_urls_that_are_not_http_or_https(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Only http and https URLs can be called, not file://' . __FILE__ . '.');

        (new StreamTransport())->send('POST', 'file://' . __FILE__, [], '{}');
    }

    /**
     * @return array<string, mixed>
     */
    protected function json(HttpResponse $response): array
    {
        return \json_decode($this->body($response), true, 512, \JSON_THROW_ON_ERROR);
    }

    protected function body(HttpResponse $response): string
    {
        $this->assertIsIterable($response->body);

        return \implode('', \iterator_to_array($response->body, false));
    }

    /**
     * @param \Closure(string): list<string> $command The command that starts a server on the given address.
     * @return string The server's URL.
     */
    protected function startServer(\Closure $command): string
    {
        $port = $this->freePort();
        $this->servers[] = \proc_open($command("127.0.0.1:{$port}"), [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        $this->waitUntilListening($port);

        return "http://127.0.0.1:{$port}";
    }

    protected function freePort(): int
    {
        $socket = \stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket);
        $port = (int) \parse_url('tcp://' . \stream_socket_get_name($socket, false), \PHP_URL_PORT);
        \fclose($socket);

        return $port;
    }

    protected function waitUntilListening(int $port): void
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $connection = @\stream_socket_client("tcp://127.0.0.1:{$port}", $errorCode, $errorMessage, 0.1);

            if ($connection !== false) {
                \fclose($connection);

                return;
            }

            \usleep(20_000);
        }

        $this->fail("The test server did not start on port {$port}.");
    }
}
