<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Client;

use NeuronCore\A2A\Client\A2AClient;
use NeuronCore\A2A\Client\AgentCardReader;
use NeuronCore\A2A\Client\TransportException;
use NeuronCore\A2A\Http\A2AHttpHandler;
use NeuronCore\A2A\Http\HttpResponse;
use NeuronCore\A2A\Model\AgentCard\AgentCard;
use NeuronCore\A2A\Tests\Client\Stub\InProcessTransport;
use NeuronCore\A2A\Tests\Client\Stub\ScriptedTransport;
use NeuronCore\A2A\Tests\Server\Stub\TestA2AServer;
use PHPUnit\Framework\TestCase;

class AgentCardReaderTest extends TestCase
{
    /**
     * @dataProvider urls
     */
    public function test_reads_the_card_an_agent_serves(string $url, string $cardUrl): void
    {
        $agent = new TestA2AServer();
        $transport = new InProcessTransport(new A2AHttpHandler($agent));

        $card = (new AgentCardReader($transport))->read($url, ['Authorization' => 'Bearer token-1']);

        $this->assertEquals($agent->getAgentCard(), $card);
        $this->assertSame([[
            'method' => 'GET',
            'url' => $cardUrl,
            'headers' => ['Accept' => 'application/json', 'A2A-Version' => '1.0', 'Authorization' => 'Bearer token-1'],
            'body' => '',
        ]], $transport->requests);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function urls(): array
    {
        return [
            'base url' => ['https://agent.example.com', 'https://agent.example.com/.well-known/agent-card.json'],
            'base url with a path and a trailing slash' => ['https://agent.example.com/a2a/', 'https://agent.example.com/a2a/.well-known/agent-card.json'],
            'card url' => ['https://agent.example.com/.well-known/agent-card.json', 'https://agent.example.com/.well-known/agent-card.json'],
            'card url with a query' => ['https://agent.example.com/.well-known/agent-card.json?v=2', 'https://agent.example.com/.well-known/agent-card.json?v=2'],
            'base url with a query' => ['https://agent.example.com/a2a/?code=key-1', 'https://agent.example.com/a2a/.well-known/agent-card.json?code=key-1'],
            'base url with a fragment' => ['https://agent.example.com/a2a#card', 'https://agent.example.com/a2a/.well-known/agent-card.json#card'],
        ];
    }

    public function test_the_protocol_headers_win_over_caller_headers_whatever_the_case_of_their_names(): void
    {
        $transport = new ScriptedTransport(fn (): HttpResponse => new HttpResponse(200, [], '{"name":"Agent"}'));

        (new AgentCardReader($transport))->read('https://agent.example.com', ['accept' => 'text/html', 'a2a-version' => '0.3', 'Authorization' => 'Bearer token-1']);

        $this->assertSame(['Accept' => 'application/json', 'A2A-Version' => '1.0', 'Authorization' => 'Bearer token-1'], $transport->requests[0]['headers']);
    }

    public function test_reads_a_card_that_comes_in_chunks(): void
    {
        $body = '{"name":"Agent","supportedInterfaces":[{"url":"https://agent.example.com","protocolBinding":"JSONRPC","protocolVersion":"1.0"}]}';

        $card = $this->reader(new HttpResponse(200, [], \str_split($body, 10)))->read('https://agent.example.com');

        $this->assertSame('https://agent.example.com', $card->supportedInterfaces[0]->url);
    }

    public function test_an_empty_object_reads_as_a_card_that_offers_no_interface(): void
    {
        $card = $this->reader(new HttpResponse(200, [], '{}'))->read('https://agent.example.com');

        $this->assertEquals(AgentCard::fromArray([]), $card);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The agent offers no JSON-RPC interface for A2A 1.0.');

        A2AClient::fromCard($card);
    }

    public function test_a_status_other_than_200_fails_with_that_status(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionCode(404);
        $this->expectExceptionMessage('The agent card could not be read: HTTP status 404.');

        $this->reader(new HttpResponse(404, [], 'Not found'))->read('https://agent.example.com');
    }

    /**
     * @dataProvider invalidCards
     * @param class-string<\Throwable> $cause
     */
    public function test_a_body_that_is_not_a_card_fails_keeping_the_cause(string $body, string $cause): void
    {
        try {
            $this->reader(new HttpResponse(200, [], $body))->read('https://agent.example.com');
            $this->fail('The card should have been refused.');
        } catch (TransportException $exception) {
            $this->assertSame(200, $exception->getCode());
            $this->assertStringStartsWith('The agent card is not valid: ', $exception->getMessage());
            $this->assertInstanceOf($cause, $exception->getPrevious());
        }
    }

    /**
     * @return array<string, array{string, class-string<\Throwable>}>
     */
    public static function invalidCards(): array
    {
        return [
            'not json' => ['<html>Welcome</html>', \JsonException::class],
            'a list' => ['[{"name":"Agent"}]', \InvalidArgumentException::class],
            'a string' => ['"Agent"', \InvalidArgumentException::class],
            'a field of the wrong type' => ['{"name":"Agent","skills":"echo"}', \InvalidArgumentException::class],
        ];
    }

    protected function reader(HttpResponse $response): AgentCardReader
    {
        return new AgentCardReader(new ScriptedTransport(fn (): HttpResponse => $response));
    }
}
