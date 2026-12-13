<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server;

use NeuronCore\A2A\Server\ErrorReporter;
use NeuronCore\A2A\Tests\Server\Stub\RecordingLogger;
use NeuronCore\A2A\Tests\Support\CapturesErrorLog;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

class ErrorReporterTest extends TestCase
{
    use CapturesErrorLog;

    public function test_a_failure_is_logged_as_an_error_with_the_exception_in_its_context(): void
    {
        $logger = new RecordingLogger();
        $failure = new \RuntimeException('store down');

        (new ErrorReporter($logger))->report($failure);

        $this->assertSame([['level' => LogLevel::ERROR, 'message' => 'store down', 'context' => ['exception' => $failure]]], $logger->records);
        $this->assertSame('', \file_get_contents($this->errorLog));
    }

    public function test_without_a_logger_a_failure_goes_to_the_php_error_log(): void
    {
        (new ErrorReporter(null))->report(new \RuntimeException('store down'));

        $this->assertStringContainsString('RuntimeException: store down', (string) \file_get_contents($this->errorLog));
    }
}
