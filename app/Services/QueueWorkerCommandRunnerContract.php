<?php

namespace App\Services;

/**
 * The one seam between App\Services\QueueWorkerUiStatusService and an
 * actual external process. Production binds this to
 * App\Services\QueueWorkerCommandRunner (a thin Symfony Process wrapper);
 * tests bind a fake that returns canned results and records every command
 * array it was called with — see tests/Support/FakeQueueWorkerCommandRunner.
 * php. No test in this project ever depends on a real Windows Scheduled
 * Task or a real Supervisor program existing on the machine running the
 * test suite.
 */
interface QueueWorkerCommandRunnerContract
{
    /**
     * @param  list<string>  $command  Array arguments only — never a shell
     *                                 string — so nothing here is ever
     *                                 vulnerable to shell/argument
     *                                 injection regardless of what the
     *                                 configured task/program name contains.
     */
    public function run(array $command, float $timeoutSeconds): QueueWorkerCommandResult;
}
