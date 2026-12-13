<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Http;

use NeuronCore\A2A\Http\HttpRequest;
use PHPUnit\Framework\TestCase;

class HttpRequestTest extends TestCase
{
    /**
     * @var array<mixed>
     */
    protected array $server;

    /**
     * @var array<mixed>
     */
    protected array $get;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->get = $_GET;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_GET = $this->get;
    }

    public function test_from_globals_reads_the_request_php_is_serving(): void
    {
        $_SERVER = [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/a2a/agent?A2A-Version=1.0',
            'HTTP_A2A_VERSION' => '1.0',
            'HTTP_IF_NONE_MATCH' => '"tag"',
        ];
        $_GET = ['A2A-Version' => '1.0'];

        $request = HttpRequest::fromGlobals();

        $this->assertSame('POST', $request->method);
        $this->assertSame('/a2a/agent', $request->path);
        $this->assertSame(['A2A-VERSION' => '1.0', 'IF-NONE-MATCH' => '"tag"'], $request->headers);
        $this->assertSame(['A2A-Version' => '1.0'], $request->query);
        $this->assertSame('', $request->body);
    }

    public function test_header_names_are_case_insensitive(): void
    {
        $request = new HttpRequest('GET', '/', ['Content-Type' => 'application/json']);

        $this->assertSame('application/json', $request->header('content-type'));
        $this->assertSame('application/json', $request->header('CONTENT-TYPE'));
        $this->assertNull($request->header('Accept'));
    }
}
