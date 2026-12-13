<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Support;

/**
 * Points PHP's error log at a temporary file during each test, so the test can read what error_log() wrote.
 */
trait CapturesErrorLog
{
    protected string $errorLog;

    protected string|false $previousErrorLog;

    protected function setUp(): void
    {
        $this->errorLog = (string) \tempnam(\sys_get_temp_dir(), 'a2a-error-log');
        $this->previousErrorLog = \ini_set('error_log', $this->errorLog);
    }

    protected function tearDown(): void
    {
        \ini_set('error_log', (string) $this->previousErrorLog);
        \unlink($this->errorLog);
    }
}
