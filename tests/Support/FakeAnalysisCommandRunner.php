<?php

namespace Tests\Support;

use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisCommandResult;

/**
 * Test double for App\Services\Analysis\AnalysisCommandRunnerContract — no
 * test in Phase 2 ever depends on Slither/Mythril/etc. actually being
 * installed. Every call is recorded (command array, working directory,
 * env, timeout) so tests can assert exactly what would have been run.
 */
class FakeAnalysisCommandRunner implements AnalysisCommandRunnerContract
{
    /** @var list<array{command: list<string>, workingDirectory: string, env: array<string,string>, timeout: float}> */
    public array $calls = [];

    /** @var list<AnalysisCommandResult> */
    private array $queue = [];

    public function queueResult(AnalysisCommandResult $result): static
    {
        $this->queue[] = $result;

        return $this;
    }

    public function run(array $command, string $workingDirectory, array $env, float $timeoutSeconds): AnalysisCommandResult
    {
        $this->calls[] = ['command' => $command, 'workingDirectory' => $workingDirectory, 'env' => $env, 'timeout' => $timeoutSeconds];

        return array_shift($this->queue) ?? new AnalysisCommandResult(true, 0, '', '', false, false, 5);
    }

    public static function ok(string $output = '', int $exitCode = 0, int $durationMs = 5): AnalysisCommandResult
    {
        return new AnalysisCommandResult(true, $exitCode, $output, '', false, false, $durationMs);
    }

    public static function failed(string $output = '', string $errorOutput = '', int $exitCode = 1): AnalysisCommandResult
    {
        return new AnalysisCommandResult(false, $exitCode, $output, $errorOutput, false, false, 5);
    }

    public static function timedOut(): AnalysisCommandResult
    {
        return new AnalysisCommandResult(false, -1, '', '', true, false, 0);
    }

    public static function commandNotFound(): AnalysisCommandResult
    {
        return new AnalysisCommandResult(false, 127, '', '', false, true, 0);
    }
}
