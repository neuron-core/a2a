<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server\Stub;

use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\JsonRpc\JsonRpcError;
use NeuronCore\A2A\JsonRpc\JsonRpcRequest;
use NeuronCore\A2A\JsonRpc\JsonRpcResponse;
use NeuronCore\A2A\Model\Artifact;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\Task;
use NeuronCore\A2A\Model\TaskStatus;

/**
 * Builds requests for A2AServer tests and reads their answers.
 */
trait ServerRequests
{
    /**
     * @param array<string, mixed> $params
     */
    protected function request(string $method, array $params = []): JsonRpcRequest
    {
        return new JsonRpcRequest('2.0', $method, $params, 7);
    }

    /**
     * SendMessage params carrying a user message with one text part.
     *
     * @param array<string, mixed> $message Message fields replacing or adding to the defaults.
     * @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    protected function sendParams(array $message = [], array $configuration = []): array
    {
        $params = ['message' => $message + ['messageId' => 'm-1', 'role' => 'ROLE_USER', 'parts' => [['text' => 'hello']]]];

        return $configuration === [] ? $params : $params + ['configuration' => $configuration];
    }

    protected function result(JsonRpcResponse|JsonRpcError|\Generator $answer): mixed
    {
        $this->assertInstanceOf(JsonRpcResponse::class, $answer);

        return $answer->result;
    }

    /**
     * @return array<string, mixed> The error member of the answer.
     */
    protected function error(JsonRpcResponse|JsonRpcError|\Generator $answer): array
    {
        $this->assertInstanceOf(JsonRpcError::class, $answer);

        return $answer->toArray()['error'];
    }

    /**
     * Reads the whole stream.
     *
     * @return list<array<string, mixed>|null> The envelope of each item; null for a keep-alive.
     */
    protected function streamed(JsonRpcResponse|JsonRpcError|\Generator $answer): array
    {
        $this->assertInstanceOf(\Generator::class, $answer);

        return \array_map(fn (JsonRpcResponse|JsonRpcError|null $item): ?array => $item?->toArray(), \iterator_to_array($answer, false));
    }

    /**
     * One line per streamed item, e.g. "task SUBMITTED", "artifactUpdate a-1", "statusUpdate COMPLETED", "error -32603",
     * "keep-alive".
     *
     * @param list<array<string, mixed>|null> $envelopes
     * @return list<string>
     */
    protected function outline(array $envelopes): array
    {
        return \array_map(function (?array $envelope): string {
            if ($envelope === null) {
                return 'keep-alive';
            }

            if (isset($envelope['error'])) {
                return 'error ' . $envelope['error']['code'];
            }

            $kind = (string) \array_key_first($envelope['result']);
            $item = $envelope['result'][$kind];
            $detail = $item['status']['state'] ?? $item['artifact']['artifactId'] ?? '';

            return \trim($kind . ' ' . \str_replace('TASK_STATE_', '', $detail));
        }, $envelopes);
    }

    /**
     * A stored task with one user message in its history.
     *
     * @param array<string, string> $artifacts The text of each artifact, by artifact id.
     */
    protected function task(TaskState $state, string $id = 'task-1', ?string $statusMessage = null, array $artifacts = []): Task
    {
        return new Task(
            id: $id,
            contextId: 'context-1',
            status: new TaskStatus(
                $state,
                $statusMessage === null ? null : new Message('m-agent', Role::AGENT, [new TextPart($statusMessage)], 'context-1', $id),
                '2026-12-10T12:00:00.000Z',
            ),
            history: [new Message('m-0', Role::USER, [new TextPart('first')], 'context-1', $id)],
            artifacts: \array_map(fn (string $artifactId, string $text): Artifact => new Artifact($artifactId, [new TextPart($text)]), \array_keys($artifacts), $artifacts),
        );
    }
}
