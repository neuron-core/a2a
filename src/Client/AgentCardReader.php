<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Client;

use NeuronCore\A2A\Model\AgentCard\AgentCard;
use NeuronCore\A2A\Support\Json;

/**
 * Fetches an agent's card: what the agent can do, and where and how to call it.
 */
class AgentCardReader
{
    protected const WELL_KNOWN_PATH = '/.well-known/agent-card.json';

    public function __construct(
        protected TransportInterface $transport = new StreamTransport(),
    ) {
    }

    /**
     * @param string $url The card's URL, or a base URL, to which /.well-known/agent-card.json is added.
     * @param array<string, string> $headers Added to the request, e.g. Authorization.
     * @throws TransportException When the card cannot be fetched or read.
     */
    public function read(string $url, array $headers = []): AgentCard
    {
        $protocolHeaders = ['Accept' => 'application/json', 'A2A-Version' => '1.0'];
        $headers = $protocolHeaders + \array_diff_ukey($headers, $protocolHeaders, \strcasecmp(...));
        $response = $this->transport->send('GET', $this->cardUrl($url), $headers);

        if ($response->status !== 200) {
            throw new TransportException("The agent card could not be read: HTTP status {$response->status}.", $response->status);
        }

        try {
            return AgentCard::fromArray($this->jsonObject($response->body));
        } catch (\JsonException | \InvalidArgumentException $exception) {
            throw new TransportException("The agent card is not valid: {$exception->getMessage()}", 200, $exception);
        }
    }

    /**
     * The well-known path goes before the query and the fragment of a base URL, which may carry e.g. an access key.
     */
    protected function cardUrl(string $url): string
    {
        $path = (string) \parse_url($url, \PHP_URL_PATH);
        $queryAndFragment = \strpbrk($url, '?#') ?: '';
        $base = \substr($url, 0, \strlen($url) - \strlen($queryAndFragment));

        return \str_ends_with($path, static::WELL_KNOWN_PATH) ? $url : \rtrim($base, '/') . static::WELL_KNOWN_PATH . $queryAndFragment;
    }

    /**
     * Json::decode keeps an empty object, or one keyed "0", "1", ..., as \stdClass: none of its keys is a card field,
     * so it reads as an empty card.
     *
     * @param string|iterable<string> $body
     * @return array<string, mixed>
     * @throws \JsonException
     */
    protected function jsonObject(string|iterable $body): array
    {
        $data = Json::decode(match (true) {
            \is_string($body) => $body,
            \is_array($body) => \implode('', $body),
            default => \implode('', \iterator_to_array($body, false)),
        });

        if ($data instanceof \stdClass) {
            return [];
        }

        return \is_array($data) && !\array_is_list($data) ? $data : throw new \InvalidArgumentException('It is not a JSON object.');
    }
}
