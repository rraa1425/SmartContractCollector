<?php

namespace App\Services\Analysis;

/**
 * The one seam between analysis tool execution and an actual external
 * process. Production binds this to App\Services\Analysis\
 * AnalysisCommandRunner; tests bind a fake that returns canned results and
 * records every command array it was called with, so no test ever depends
 * on Slither/Mythril/etc. actually being installed.
 */
interface AnalysisCommandRunnerContract
{
    /**
     * @param  list<string>  $command  Array arguments only — never a shell
     *                                 string.
     * @param  array<string, string>  $env  An explicit whitelist only —
     *                                 never the app's own secrets (API
     *                                 keys, DB credentials).
     */
    public function run(array $command, string $workingDirectory, array $env, float $timeoutSeconds): AnalysisCommandResult;
}
