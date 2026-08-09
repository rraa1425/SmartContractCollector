<?php

namespace Tests\Support;

use App\Services\QueueWorkerCommandRunnerContract;
use App\Services\QueueWorkerCommandResult;

/**
 * Test double for App\Services\QueueWorkerCommandRunnerContract — bound in
 * the container instead of the real Symfony-Process-backed implementation
 * (see AppServiceProvider::register()) so QueueWorkerUiTest never depends
 * on a real Windows Scheduled Task or Linux Supervisor program existing on
 * the machine running the test suite. Every call is recorded (command
 * array + timeout) so tests can assert exactly what would have been run,
 * without ever actually running it.
 */
class FakeQueueWorkerCommandRunner implements QueueWorkerCommandRunnerContract
{
    /** @var list<array{command: list<string>, timeout: float}> */
    public array $calls = [];

    /** @var list<QueueWorkerCommandResult> */
    private array $queue = [];

    public function queueResult(QueueWorkerCommandResult $result): static
    {
        $this->queue[] = $result;

        return $this;
    }

    public function run(array $command, float $timeoutSeconds): QueueWorkerCommandResult
    {
        $this->calls[] = ['command' => $command, 'timeout' => $timeoutSeconds];

        return array_shift($this->queue) ?? new QueueWorkerCommandResult(true, 0, '', '', false, false);
    }

    public static function ok(string $output = '', int $exitCode = 0): QueueWorkerCommandResult
    {
        return new QueueWorkerCommandResult(true, $exitCode, $output, '', false, false);
    }

    public static function failed(string $output = '', string $errorOutput = '', int $exitCode = 1): QueueWorkerCommandResult
    {
        return new QueueWorkerCommandResult(false, $exitCode, $output, $errorOutput, false, false);
    }

    public static function timedOut(): QueueWorkerCommandResult
    {
        return new QueueWorkerCommandResult(false, -1, '', '', true, false);
    }

    public static function commandNotFound(): QueueWorkerCommandResult
    {
        return new QueueWorkerCommandResult(false, 127, '', '', false, true);
    }
}
