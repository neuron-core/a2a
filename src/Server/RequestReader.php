<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Server;

use NeuronCore\A2A\Exception\ContentTypeNotSupportedException;
use NeuronCore\A2A\Exception\InvalidParamsException;
use NeuronCore\A2A\Model\AgentCard\AgentCard;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Request\ListTasksRequest;
use NeuronCore\A2A\Model\Request\SendMessageRequest;
use NeuronCore\A2A\Support\ProtoJson;

/**
 * Turns the params of a request into a typed request the agent accepts, or refuses them.
 *
 * @internal
 */
class RequestReader
{
    protected const DEFAULT_PAGE_SIZE = 50;

    public function __construct(
        protected AgentCard $agentCard,
    ) {
    }

    /**
     * @param array<string, mixed> $params
     */
    public function sendMessageRequest(array $params): SendMessageRequest
    {
        $request = $this->parse(fn (): SendMessageRequest => SendMessageRequest::fromArray($params));
        $this->validateHistoryLength($request->configuration->historyLength);
        $this->assertContentTypesSupported($request->message);

        return $request;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function listTasksRequest(array $params): ListTasksRequest
    {
        $request = $this->parse(fn (): ListTasksRequest => ListTasksRequest::fromArray($params));
        $this->validateHistoryLength($request->historyLength);

        if ($request->pageSize !== null && ($request->pageSize < 1 || $request->pageSize > 100)) {
            throw new InvalidParamsException("Field 'pageSize' must be between 1 and 100.");
        }

        $request->pageSize ??= static::DEFAULT_PAGE_SIZE;

        return $request;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function taskId(array $params): string
    {
        return $this->parse(fn (): string => ProtoJson::string($params, 'id', true));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function historyLength(array $params): ?int
    {
        $historyLength = $this->parse(fn (): ?int => ProtoJson::int($params, 'historyLength'));
        $this->validateHistoryLength($historyLength);

        return $historyLength;
    }

    protected function validateHistoryLength(?int $historyLength): void
    {
        if ($historyLength !== null && $historyLength < 0) {
            throw new InvalidParamsException("Field 'historyLength' must not be negative.");
        }
    }

    /**
     * The models reject bad input with a message written for the client.
     *
     * @template T
     * @param \Closure(): T $read
     * @return T
     */
    protected function parse(\Closure $read): mixed
    {
        try {
            return $read();
        } catch (\InvalidArgumentException $exception) {
            throw new InvalidParamsException($exception->getMessage(), $exception);
        }
    }

    /**
     * A part declaring a media type must use one the agent accepts: a default input mode of the card or an
     * input mode of one of its skills. Parameters (";charset=...") and letter case do not count. Parts expose
     * their media type only through their wire form.
     */
    protected function assertContentTypesSupported(Message $message): void
    {
        $accepted = \array_map($this->baseMediaType(...), $this->inputModes());

        foreach ($message->parts as $part) {
            $mediaType = $part->toArray()['mediaType'] ?? null;

            if (\is_string($mediaType) && !\in_array($this->baseMediaType($mediaType), $accepted, true)) {
                throw new ContentTypeNotSupportedException("The media type '{$mediaType}' is not supported.");
            }
        }
    }

    /**
     * @return array<string>
     */
    protected function inputModes(): array
    {
        $modes = $this->agentCard->defaultInputModes;

        foreach ($this->agentCard->skills as $skill) {
            $modes = [...$modes, ...$skill->inputModes];
        }

        return $modes;
    }

    protected function baseMediaType(string $mediaType): string
    {
        return \strtolower(\trim(\explode(';', $mediaType)[0]));
    }
}
