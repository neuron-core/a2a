<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Exception;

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
use PHPUnit\Framework\TestCase;

class A2AExceptionTest extends TestCase
{
    /**
     * @dataProvider errors
     */
    public function test_each_error_carries_its_code_message_and_reason(A2AException $exception, int $code, string $message, ?string $reason): void
    {
        $this->assertSame($code, $exception->getCode());
        $this->assertSame($message, $exception->getMessage());
        $this->assertSame($reason, $exception->reason());
    }

    /**
     * @return array<string, array{A2AException, int, string, ?string}>
     */
    public static function errors(): array
    {
        return [
            'parse error' => [new ParseErrorException(), -32700, 'Invalid JSON payload', null],
            'invalid request' => [new InvalidRequestException(), -32600, 'Request payload validation error', null],
            'method not found' => [new MethodNotFoundException(), -32601, 'Method not found', null],
            'invalid params' => [new InvalidParamsException(), -32602, 'Invalid parameters', null],
            'internal error' => [new InternalErrorException(), -32603, 'Internal error', null],
            'task not found' => [new TaskNotFoundException(), -32001, 'Task not found', 'TASK_NOT_FOUND'],
            'task not cancelable' => [new TaskNotCancelableException(), -32002, 'Task cannot be canceled', 'TASK_NOT_CANCELABLE'],
            'push notification not supported' => [new PushNotificationNotSupportedException(), -32003, 'Push notifications are not supported', 'PUSH_NOTIFICATION_NOT_SUPPORTED'],
            'unsupported operation' => [new UnsupportedOperationException(), -32004, 'This operation is not supported', 'UNSUPPORTED_OPERATION'],
            'content type not supported' => [new ContentTypeNotSupportedException(), -32005, 'Incompatible content types', 'CONTENT_TYPE_NOT_SUPPORTED'],
            'invalid agent response' => [new InvalidAgentResponseException(), -32006, 'Invalid agent response', 'INVALID_AGENT_RESPONSE'],
            'extended agent card not configured' => [new ExtendedAgentCardNotConfiguredException(), -32007, 'Extended agent card is not configured', 'EXTENDED_AGENT_CARD_NOT_CONFIGURED'],
            'extension support required' => [new ExtensionSupportRequiredException(), -32008, 'Extension support required', 'EXTENSION_SUPPORT_REQUIRED'],
            'version not supported' => [new VersionNotSupportedException(), -32009, 'Version not supported', 'VERSION_NOT_SUPPORTED'],
        ];
    }

    public function test_a_custom_message_replaces_the_default_one_and_a_previous_exception_is_kept(): void
    {
        $previous = new \RuntimeException('cause');

        $exception = new TaskNotFoundException('Task t-1 was purged.', $previous);

        $this->assertSame('Task t-1 was purged.', $exception->getMessage());
        $this->assertSame(-32001, $exception->getCode());
        $this->assertSame($previous, $exception->getPrevious());
    }
}
