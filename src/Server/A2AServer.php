<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Server;

use NeuronCore\A2A\Contract\MessageHandlerInterface;
use NeuronCore\A2A\Contract\TaskRepositoryInterface;
use NeuronCore\A2A\Exception\MethodNotFoundException;
use NeuronCore\A2A\Exception\PushNotificationNotSupportedException;
use NeuronCore\A2A\Exception\UnsupportedOperationException;
use NeuronCore\A2A\JsonRpc\JsonRpcError;
use NeuronCore\A2A\JsonRpc\JsonRpcRequest;
use NeuronCore\A2A\JsonRpc\JsonRpcResponse;
use NeuronCore\A2A\Model\AgentCard\AgentCard;
use Psr\Log\LoggerInterface;

class A2AServer
{
    protected const PUSH_NOTIFICATION_METHODS = [
        'CreateTaskPushNotificationConfig',
        'GetTaskPushNotificationConfig',
        'ListTaskPushNotificationConfigs',
        'DeleteTaskPushNotificationConfig',
    ];

    protected const STREAMING_METHODS = ['SendStreamingMessage', 'SubscribeToTask'];

    protected ErrorReporter $errors;

    protected RequestReader $reader;

    protected MessageOperations $messages;

    protected TaskOperations $tasks;

    /**
     * @param float $pollTimeout Seconds a watch (a subscription, or a send waiting for work done elsewhere)
     *                           stays open at most, since each open watch holds a PHP worker.
     */
    public function __construct(
        protected AgentCard $agentCard,
        TaskRepositoryInterface $taskRepository,
        MessageHandlerInterface $messageHandler,
        ?LoggerInterface $logger = null,
        float $pollTimeout = 300.0,
    ) {
        $this->errors = new ErrorReporter($logger);
        $this->reader = new RequestReader($agentCard);
        $poller = $this->poller($taskRepository, $pollTimeout);
        $stream = new ResponseStream($this->errors);
        $this->messages = new MessageOperations($taskRepository, $messageHandler, $poller, $stream, $this->errors);
        $this->tasks = new TaskOperations($taskRepository, $messageHandler, $poller, $stream, $this->errors);
    }

    public function getAgentCard(): AgentCard
    {
        return $this->agentCard;
    }

    /**
     * SendStreamingMessage and SubscribeToTask answer with a generator of items to stream. Anything failing
     * before the stream starts is still answered with a plain error.
     *
     * A null item means nothing changed yet. Write something to the client anyway (A2AHttpHandler sends an SSE
     * comment): PHP only notices a client that left when a write fails, and proxies cut streams that stay silent.
     *
     * @return JsonRpcResponse|JsonRpcError|\Generator<int, JsonRpcResponse|JsonRpcError|null, mixed, void>
     */
    public function handleRequest(JsonRpcRequest $request): JsonRpcResponse|JsonRpcError|\Generator
    {
        try {
            $result = $this->dispatch($request);
        } catch (\Throwable $exception) {
            return $this->errors->toJsonRpcError($exception, $request->id);
        }

        return $result instanceof \Generator ? $result : new JsonRpcResponse($result, $request->id);
    }

    /**
     * @internal Tests swap in a poller that records its waits instead of sleeping.
     */
    protected function poller(TaskRepositoryInterface $repository, float $timeout): TaskPoller
    {
        return new TaskPoller($repository, $timeout);
    }

    /**
     * Capabilities are checked before the params are read. Unknown methods pass the checks untouched
     * and end in "method not found"; push notification methods are known but always refused.
     *
     * @return array<string, mixed>|\Generator<int, JsonRpcResponse|JsonRpcError|null, mixed, void>
     */
    protected function dispatch(JsonRpcRequest $request): array|\Generator
    {
        $this->assertCapabilities($request->method);
        $params = $request->params;

        return match ($request->method) {
            'SendMessage' => $this->messages->sendMessage($this->reader->sendMessageRequest($params)),
            'SendStreamingMessage' => $this->messages->sendStreamingMessage($this->reader->sendMessageRequest($params), $request->id),
            'GetTask' => $this->tasks->getTask($this->reader->taskId($params), $this->reader->historyLength($params)),
            'ListTasks' => $this->tasks->listTasks($this->reader->listTasksRequest($params)),
            'CancelTask' => $this->tasks->cancelTask($this->reader->taskId($params)),
            'SubscribeToTask' => $this->tasks->subscribeToTask($this->reader->taskId($params), $request->id),
            'GetExtendedAgentCard' => $this->agentCard->toArray(),
            default => throw new MethodNotFoundException(),
        };
    }

    protected function assertCapabilities(string $method): void
    {
        if (\in_array($method, static::PUSH_NOTIFICATION_METHODS, true)) {
            throw new PushNotificationNotSupportedException();
        }

        $capabilities = $this->agentCard->capabilities;

        if ($method === 'GetExtendedAgentCard' && !$capabilities->extendedAgentCard) {
            throw new UnsupportedOperationException('The agent has no extended agent card.');
        }

        if (\in_array($method, static::STREAMING_METHODS, true) && !$capabilities->streaming) {
            throw new UnsupportedOperationException('The agent does not support streaming.');
        }
    }
}
