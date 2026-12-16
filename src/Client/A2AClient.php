<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Client;

use NeuronCore\A2A\Exception\A2AException;
use NeuronCore\A2A\Exception\ContentTypeNotSupportedException;
use NeuronCore\A2A\Exception\ExtendedAgentCardNotConfiguredException;
use NeuronCore\A2A\Exception\ExtensionSupportRequiredException;
use NeuronCore\A2A\Exception\InternalErrorException;
use NeuronCore\A2A\Exception\InvalidAgentResponseException;
use NeuronCore\A2A\Exception\InvalidParamsException;
use NeuronCore\A2A\Exception\InvalidRequestException;
use NeuronCore\A2A\Exception\MethodNotFoundException;
use NeuronCore\A2A\Exception\ParseErrorException;
use NeuronCore\A2A\Exception\PushNotificationNotSupportedException;
use NeuronCore\A2A\Exception\TaskNotCancelableException;
use NeuronCore\A2A\Exception\TaskNotFoundException;
use NeuronCore\A2A\Exception\UnsupportedOperationException;
use NeuronCore\A2A\Exception\VersionNotSupportedException;
use NeuronCore\A2A\Http\HttpResponse;
use NeuronCore\A2A\Model\AgentCard\AgentCard;
use NeuronCore\A2A\Model\Event\TaskArtifactUpdateEvent;
use NeuronCore\A2A\Model\Event\TaskStatusUpdateEvent;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Request\ListTasksRequest;
use NeuronCore\A2A\Model\Request\SendMessageRequest;
use NeuronCore\A2A\Model\Response\ListTasksResponse;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Support\Json;
use NeuronCore\A2A\Support\ProtoJson;
use NeuronCore\A2A\Support\Uuid;

/**
 * Calls another agent over A2A 1.0 (JSON-RPC). An error the agent answers is thrown as the matching exception of
 * NeuronCore\A2A\Exception; an agent that cannot be reached, or whose answer cannot be read, as a TransportException.
 */
class A2AClient
{
    protected const ERRORS = [
        -32700 => ParseErrorException::class,
        -32600 => InvalidRequestException::class,
        -32601 => MethodNotFoundException::class,
        -32602 => InvalidParamsException::class,
        -32603 => InternalErrorException::class,
        -32001 => TaskNotFoundException::class,
        -32002 => TaskNotCancelableException::class,
        -32003 => PushNotificationNotSupportedException::class,
        -32004 => UnsupportedOperationException::class,
        -32005 => ContentTypeNotSupportedException::class,
        -32006 => InvalidAgentResponseException::class,
        -32007 => ExtendedAgentCardNotConfiguredException::class,
        -32008 => ExtensionSupportRequiredException::class,
        -32009 => VersionNotSupportedException::class,
    ];

    /**
     * @param string $url The URL of the agent's JSON-RPC interface.
     * @param array<string, string> $headers Added to every request, e.g. Authorization or A2A-Extensions.
     * @param string|null $tenant Sent in every request when the interface chosen in the agent's card sets one.
     */
    public function __construct(
        protected string $url,
        protected array $headers = [],
        protected TransportInterface $transport = new StreamTransport(),
        protected ?string $tenant = null,
    ) {
    }

    /**
     * Calls the first interface of the card that speaks JSON-RPC and A2A 1.x: the card lists its interfaces in
     * the agent's order of preference.
     *
     * @param array<string, string> $headers
     * @throws \InvalidArgumentException When the card offers no such interface.
     */
    public static function fromCard(AgentCard $card, array $headers = [], TransportInterface $transport = new StreamTransport()): self
    {
        foreach ($card->supportedInterfaces as $interface) {
            if (\strcasecmp($interface->protocolBinding, 'JSONRPC') === 0 && \explode('.', $interface->protocolVersion)[0] === '1') {
                return new self($interface->url, $headers, $transport, $interface->tenant);
            }
        }

        throw new \InvalidArgumentException('The agent offers no JSON-RPC interface for A2A 1.0.');
    }

    public function sendMessage(SendMessageRequest $request): Task|Message
    {
        return $this->call('SendMessage', $request->toArray(), fn (array $result): Task|Message => $this->oneOf($result, [
            'task' => Task::fromArray(...),
            'message' => Message::fromArray(...),
        ]));
    }

    /**
     * @return \Generator<int, Task|Message|TaskStatusUpdateEvent|TaskArtifactUpdateEvent>
     */
    public function sendStreamingMessage(SendMessageRequest $request): \Generator
    {
        return $this->stream('SendStreamingMessage', $request->toArray(), fn (array $result): Task|Message|TaskStatusUpdateEvent|TaskArtifactUpdateEvent => $this->oneOf($result, [
            'task' => Task::fromArray(...),
            'message' => Message::fromArray(...),
            'statusUpdate' => TaskStatusUpdateEvent::fromArray(...),
            'artifactUpdate' => TaskArtifactUpdateEvent::fromArray(...),
        ]));
    }

    public function getTask(string $taskId, ?int $historyLength = null): Task
    {
        $params = $historyLength === null ? ['id' => $taskId] : ['id' => $taskId, 'historyLength' => $historyLength];

        return $this->call('GetTask', $params, Task::fromArray(...));
    }

    public function listTasks(ListTasksRequest $request = new ListTasksRequest()): ListTasksResponse
    {
        return $this->call('ListTasks', $request->toArray(), ListTasksResponse::fromArray(...));
    }

    public function cancelTask(string $taskId): Task
    {
        return $this->call('CancelTask', ['id' => $taskId], Task::fromArray(...));
    }

    /**
     * @return \Generator<int, Task|TaskStatusUpdateEvent|TaskArtifactUpdateEvent>
     */
    public function subscribeToTask(string $taskId): \Generator
    {
        return $this->stream('SubscribeToTask', ['id' => $taskId], fn (array $result): Task|TaskStatusUpdateEvent|TaskArtifactUpdateEvent => $this->oneOf($result, [
            'task' => Task::fromArray(...),
            'statusUpdate' => TaskStatusUpdateEvent::fromArray(...),
            'artifactUpdate' => TaskArtifactUpdateEvent::fromArray(...),
        ]));
    }

    public function getExtendedAgentCard(): AgentCard
    {
        return $this->call('GetExtendedAgentCard', [], AgentCard::fromArray(...));
    }

    /**
     * @template T
     * @param array<string, mixed> $params
     * @param \Closure(array<string, mixed>): T $read
     * @return T
     */
    protected function call(string $method, array $params, \Closure $read): mixed
    {
        $id = Uuid::v4();
        $response = $this->post($id, $method, $params, 'application/json');

        return $this->answer($this->text($response->body), $id, $read);
    }

    /**
     * Not a generator itself: the request is sent right away, so a failure before the stream starts (an HTTP
     * error, or a JSON-RPC error that the agent answers as plain JSON) is thrown by the call, not at the first read.
     *
     * @template T
     * @param array<string, mixed> $params
     * @param \Closure(array<string, mixed>): T $read
     * @return \Generator<int, T, mixed, void>
     */
    protected function stream(string $method, array $params, \Closure $read): \Generator
    {
        $id = Uuid::v4();
        $response = $this->post($id, $method, $params, 'text/event-stream');

        if ($this->isEventStream($response)) {
            return $this->events($response->body, $id, $read);
        }

        return $this->asStream($this->answer($this->text($response->body), $id, $read));
    }

    /**
     * @template T
     * @param T $item
     * @return \Generator<int, T, mixed, void>
     */
    protected function asStream(mixed $item): \Generator
    {
        yield $item;
    }

    /**
     * The params are always a JSON object: an empty PHP array would be encoded as []. The protocol headers replace
     * the caller's headers of the same name, whatever its case, so that no request carries two of them.
     *
     * @param array<string, mixed> $params
     */
    protected function post(string $id, string $method, array $params, string $accept): HttpResponse
    {
        $request = [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => (object) ($this->tenant === null ? $params : ['tenant' => $this->tenant] + $params),
        ];
        $protocolHeaders = ['Content-Type' => 'application/json', 'Accept' => $accept, 'A2A-Version' => '1.0'];
        $headers = $protocolHeaders + \array_diff_ukey($this->headers, $protocolHeaders, \strcasecmp(...));

        $response = $this->transport->send('POST', $this->url, $headers, Json::encode($request));

        if ($response->status !== 200) {
            throw new TransportException("The agent answered with HTTP status {$response->status}.", $response->status);
        }

        return $response;
    }

    /**
     * @template T
     * @param string|iterable<string> $body
     * @param \Closure(array<string, mixed>): T $read
     * @return \Generator<int, T, mixed, void>
     */
    protected function events(string|iterable $body, string $id, \Closure $read): \Generator
    {
        foreach ($this->eventData(\is_string($body) ? [$body] : $body) as $data) {
            yield $this->answer($data, $id, $read);
        }
    }

    /**
     * The data of each event of an event stream, read by the WHATWG rules: a byte order mark starting the stream,
     * comments (keep-alives) and fields other than data are skipped, the data lines of one event are joined with
     * "\n", and an event without data, or one that the body ends before, is dropped.
     *
     * @param iterable<string> $chunks
     * @return \Generator<int, string, mixed, void>
     */
    protected function eventData(iterable $chunks): \Generator
    {
        $data = [];

        foreach ($this->lines($chunks) as $number => $line) {
            $line = $number === 0 && \str_starts_with($line, "\u{FEFF}") ? \substr($line, 3) : $line;
            [$field, $value] = \explode(':', $line, 2) + [1 => ''];

            if ($field === 'data') {
                $data[] = \str_starts_with($value, ' ') ? \substr($value, 1) : $value;
            } elseif ($line === '' && $data !== []) {
                yield \implode("\n", $data);
                $data = [];
            }
        }
    }

    /**
     * Lines end with "\n", "\r\n" or "\r", and a chunk may end between the "\r" and the "\n" of one line end.
     * The unfinished last line is dropped.
     *
     * @param iterable<string> $chunks
     * @return \Generator<int, string, mixed, void>
     */
    protected function lines(iterable $chunks): \Generator
    {
        $line = '';
        $afterCarriageReturn = false;

        foreach ($chunks as $chunk) {
            if ($chunk === '') {
                continue;
            }

            $text = $afterCarriageReturn && $chunk[0] === "\n" ? \substr($chunk, 1) : $chunk;
            $afterCarriageReturn = $chunk[-1] === "\r";
            $pieces = \explode("\n", \str_replace(["\r\n", "\r"], "\n", $text));
            $line .= \array_shift($pieces);

            foreach ($pieces as $piece) {
                yield $line;
                $line = $piece;
            }
        }
    }

    /**
     * Reads one JSON-RPC response. An error is thrown as the matching A2A exception, whatever its id; a result
     * must answer this request.
     *
     * @template T
     * @param \Closure(array<string, mixed>): T $read
     * @return T
     */
    protected function answer(string $json, string $id, \Closure $read): mixed
    {
        $response = $this->jsonRpcResponse($json);

        if (\array_key_exists('error', $response)) {
            throw $this->error($response['error']);
        }

        if (($response['id'] ?? null) !== $id) {
            throw $this->invalidReply('it answers another request.');
        }

        try {
            return $read(ProtoJson::map($response, 'result'));
        } catch (\InvalidArgumentException $exception) {
            throw $this->invalidReply($exception->getMessage(), $exception);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function jsonRpcResponse(string $json): array
    {
        try {
            $response = Json::decode($json);
        } catch (\JsonException $exception) {
            throw $this->invalidReply('it is not JSON.', $exception);
        }

        $isResponse = \is_array($response)
            && ($response['jsonrpc'] ?? null) === '2.0'
            && \array_key_exists('result', $response) !== \array_key_exists('error', $response);

        return $isResponse ? $response : throw $this->invalidReply('it is not a JSON-RPC response.');
    }

    /**
     * A code this package does not know becomes an InternalErrorException that keeps it in its message.
     */
    protected function error(mixed $error): A2AException|TransportException
    {
        $code = \is_array($error) ? $error['code'] ?? null : null;
        $message = \is_array($error) ? $error['message'] ?? null : null;

        if (!\is_int($code) || !\is_string($message)) {
            return $this->invalidReply('its error has no code or no message.');
        }

        $exception = static::ERRORS[$code] ?? null;

        return $exception === null ? new InternalErrorException("Error {$code}: {$message}") : new $exception($message);
    }

    /**
     * A protobuf oneof: exactly one of the fields is set, and is read by its reader.
     *
     * @template T
     * @param array<string, mixed> $result
     * @param array<string, \Closure(array<string, mixed>): T> $readers
     * @return T
     */
    protected function oneOf(array $result, array $readers): mixed
    {
        $field = ProtoJson::oneOf($result, \array_keys($readers));

        return $readers[$field](ProtoJson::map($result, $field));
    }

    /**
     * Every answer has the status 200 here: other statuses are refused before the answer is read.
     */
    protected function invalidReply(string $reason, ?\Throwable $previous = null): TransportException
    {
        return new TransportException("The agent's reply is not valid: {$reason}", 200, $previous);
    }

    protected function isEventStream(HttpResponse $response): bool
    {
        $contentType = \array_change_key_case($response->headers)['content-type'] ?? '';

        return \strtolower(\trim(\explode(';', $contentType)[0])) === 'text/event-stream';
    }

    /**
     * @param string|iterable<string> $body
     */
    protected function text(string|iterable $body): string
    {
        return match (true) {
            \is_string($body) => $body,
            \is_array($body) => \implode('', $body),
            default => \implode('', \iterator_to_array($body, false)),
        };
    }
}
