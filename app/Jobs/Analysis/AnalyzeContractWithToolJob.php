<?php

namespace App\Jobs\Analysis;

use App\Exceptions\Analysis\AnalysisContractRunNotStartableException;
use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\ToolFindingRaw;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisProcessHomeResolver;
use App\Services\Analysis\AnalysisToolRegistry;
use App\Services\Analysis\ToolRawOutputParser;
use App\Services\ContractFileService;
use App\Support\AnalysisStoragePath;
use App\Support\AtomicFile;
use App\Support\DatasetStoragePath;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Runs exactly one tool against exactly one contract (Phase 1 or
 * benchmark) — the unit of work inside App\Jobs\Analysis\
 * DispatchAnalysisRunJob's Bus::batch() (or, for a previously-stale row,
 * App\Services\Analysis\StaleAnalysisContractRunRecovery's own re-dispatch
 * through App\Services\Analysis\AnalysisRunService::resumePending() —
 * always the exact same batched pathway, never a special "recovery mode"
 * inside this job itself). Never mutates the contract's source; only ever
 * reads it. Source is never modified/rewritten (no pragma rewriting, no
 * auto-fixing) — see the class-level rule in docs/PROGRESS_LOG.md's Phase
 * 2 batch 3 entry for compiler-incompatible handling, added on top of this
 * same job.
 *
 * Lifecycle safety net (see failed() below and App\Services\Analysis\
 * StaleAnalysisContractRunRecovery for the last-resort backstop) follows
 * the exact same two-layer convention already established for D2 tool
 * installs — App\Jobs\Analysis\InstallAnalysisToolJob::failed() +
 * App\Services\Analysis\AnalysisToolInstallStateRecovery.
 */
class AnalyzeContractWithToolJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Comfortably more than 1 so a lost WithoutOverlapping lock race
     * (another execution for this exact contract-run is already in
     * flight) gets a real chance to resolve on its own instead of
     * immediately exhausting attempts — see middleware() below. This is
     * NOT an invitation to retry a genuine tool/analysis failure: every
     * real terminal path (finishAsFailed()/finishAsSkipped()/success, and
     * the catch-all below) writes a terminal status on its very first
     * attempt, so a subsequent attempt (if one still fires) finds the row
     * already terminal and exits immediately via the idempotent no-op
     * branch in handle() — never re-runs the tool a second time.
     */
    public int $tries = 3;

    /**
     * Hard ceiling on the stderr excerpt persisted to the DB row — the
     * full raw stdout is written to disk separately (unbounded, see
     * App\Support\AnalysisStoragePath), never inline here.
     */
    private const MAX_STDERR_EXCERPT_LENGTH = 4000;

    /**
     * Bounds on resolveSolFilesInDirectory()'s own manual directory walk
     * (benchmark contracts only — a Phase 1 dataset Contract always uses
     * its own trusted source_files list instead, see
     * resolveSolFilesForContract()). Comfortably above any real single
     * contract's file count/nesting depth, so this can never turn into an
     * unbounded scan regardless of what a benchmark ZIP contains.
     */
    private const MAX_SOLHINT_FILES = 200;

    private const MAX_SOLHINT_SCAN_DEPTH = 12;

    public function __construct(public int $analysisContractRunId)
    {
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('analysis-contract-run-'.$this->analysisContractRunId))
                // Finite and comfortably above the longest realistic single
                // tool invocation — never 0/forever (see config/analysis.php
                // 's own docblock for the full reasoning) — so a worker that
                // dies outright while holding this lock can never block this
                // exact contract-run beyond a bounded window.
                ->expireAfter(config('analysis.contract_run_lock_expiry_seconds'))
                // A lost lock race releases the job back to the queue with a
                // short delay instead of an immediate 0-delay release —
                // combined with $tries=3 above, this is precisely what
                // previously caused MaxAttemptsExceededException on the very
                // first attempt when $tries was 1.
                ->releaseAfter(config('analysis.contract_run_lock_release_delay_seconds')),
        ];
    }

    /**
     * Only ever applies to a genuine mid-handle() exception on an attempt
     * that still has tries remaining (see the catch-all below) — never to
     * a WithoutOverlapping lock-contention release, which uses its own
     * fixed releaseAfter() delay instead, independent of this.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 30];
    }

    public function handle(
        AnalysisToolRegistry $registry,
        AnalysisCommandRunnerContract $runner,
        ToolRawOutputParser $parser,
        AnalysisProcessHomeResolver $homeResolver,
        ContractFileService $fileService,
    ): void {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $contractRun = AnalysisContractRun::find($this->analysisContractRunId);

        if (! $contractRun) {
            Log::warning('AnalyzeContractWithToolJob: target analysis_contract_runs row is missing', [
                'analysis_contract_run_id' => $this->analysisContractRunId,
            ]);

            // Never a silent "completed successfully" for a row this job
            // cannot find at all — this is what previously let a stuck
            // recovery attempt appear as DONE while changing nothing. See
            // that exception class's own docblock for why failed() below
            // never tries to write anything back for this case (there is
            // nothing to own).
            throw new AnalysisContractRunNotStartableException(
                "analysis_contract_runs #{$this->analysisContractRunId} does not exist."
            );
        }

        if ($contractRun->status !== AnalysisContractRun::STATUS_PENDING) {
            if (in_array($contractRun->status, [
                AnalysisContractRun::STATUS_SUCCEEDED,
                AnalysisContractRun::STATUS_FAILED,
                AnalysisContractRun::STATUS_SKIPPED,
                AnalysisContractRun::STATUS_CANCELLED,
            ], true)) {
                // Already terminal — a normal, expected idempotent no-op
                // (e.g. a duplicate delivery of the same queue message; the
                // database queue driver's own retry_after can re-deliver a
                // still-processing job to a second worker if a run legiti-
                // mately takes longer than retry_after — see config/
                // queue.php). Never re-runs the tool a second time, never
                // overwrites a real result.
                return;
            }

            // Only STATUS_RUNNING can reach here — a genuinely invalid
            // starting state for THIS execution (it did not itself just
            // transition this row to running, since that transition and
            // this check are the same synchronous call). Exactly the
            // known-verified failure: a job dispatched straight at a
            // stuck/stale row. Recovering a stale row is
            // App\Services\Analysis\StaleAnalysisContractRunRecovery's job
            // — its own atomic transition puts the row back to pending
            // *before* a fresh job is ever dispatched, so a legitimately
            // recovered row always reaches this method already pending and
            // never trips this branch.
            Log::warning('AnalyzeContractWithToolJob: refusing to start from a non-pending, non-terminal state', [
                'analysis_contract_run_id' => $contractRun->id,
                'status' => $contractRun->status,
            ]);

            throw new AnalysisContractRunNotStartableException(
                "analysis_contract_runs #{$contractRun->id} is not pending (status={$contractRun->status})."
            );
        }

        $run = $contractRun->run;
        $tool = $run->tool;

        $contractRun->update(['status' => AnalysisContractRun::STATUS_RUNNING, 'started_at' => now()]);

        try {
            $this->process($contractRun, $run, $tool, $registry, $runner, $parser, $homeResolver, $fileService);
        } catch (Throwable $e) {
            Log::error('AnalyzeContractWithToolJob: unexpected failure during analysis', [
                'analysis_contract_run_id' => $contractRun->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            // A secondary failure while trying to *record* the original
            // failure must never replace/mask the original exception — see
            // this method's own catch, isolated in its own try/catch.
            $this->recordUnexpectedFailureIfOwned($contractRun->id, $e->getMessage());

            // Always rethrown, unmodified, so Laravel records the queue job
            // itself as failed (visible in failed_jobs/logs) — never
            // swallowed here.
            throw $e;
        }
    }

    /**
     * Every real terminal execution path from here on writes exactly one
     * terminal status (never falls through), exactly as before this
     * lifecycle fix — only extracted into its own method so handle() can
     * wrap it in a single catch-all for genuinely unexpected exceptions
     * (a disk error, a parser bug, a locked database, ...) that none of
     * these specific branches already turn into a normal finishAsFailed()
     * outcome.
     */
    private function process(
        AnalysisContractRun $contractRun,
        AnalysisRun $run,
        AnalysisTool $tool,
        AnalysisToolRegistry $registry,
        AnalysisCommandRunnerContract $runner,
        ToolRawOutputParser $parser,
        AnalysisProcessHomeResolver $homeResolver,
        ContractFileService $fileService,
    ): void {
        try {
            $source = $this->resolveSource($contractRun);
        } catch (Throwable) {
            $this->finishAsFailed($contractRun, AnalysisContractRun::FAILURE_MISSING_SOURCE, null, null, '');

            return;
        }

        // Compiler compatibility is checked (never "fixed") before ever
        // invoking the tool — see App\Services\Analysis\AnalysisToolRegistry
        // ::isCompilerSupported(). Source is never rewritten, no pragma is
        // ever touched, and an incompatible version is skipped, never
        // fabricated as a Finding.
        $compilerVersion = $contractRun->contract_id !== null
            ? $contractRun->contract->compiler_version
            : $contractRun->benchmarkContract->compiler_version;

        if (! $registry->isCompilerSupported($tool, $compilerVersion)) {
            $this->finishAsSkipped($contractRun, AnalysisContractRun::FAILURE_COMPILER_INCOMPATIBLE);

            return;
        }

        // Solhint (unlike Slither, which is simply pointed at the contract's
        // whole source directory with `.`) requires explicit target file
        // arguments — see resolveTargetArguments() below. A tool key with no
        // real adapter (never Solhint/Slither) still gets the original `.`
        // directory target unchanged.
        $targetArguments = $this->resolveTargetArguments($tool, $contractRun, $source, $fileService);

        if ($targetArguments === null) {
            $this->finishAsFailed($contractRun, AnalysisContractRun::FAILURE_MISSING_SOURCE, null, null, '');

            return;
        }

        try {
            // Solhint's own CLI expects its flags before the target files
            // (`solhint --formatter json file.sol ...`); every other tool
            // keeps the original `baseCommand + target + flags` order
            // (Slither's `--json -`/`--fail-none` flags trail `.` — see
            // App\Services\Analysis\AnalysisToolRegistry::additionalArguments()).
            $command = $tool->key === 'solhint'
                ? array_merge($registry->baseCommand($tool), $registry->additionalArguments($tool), $targetArguments)
                : array_merge($registry->baseCommand($tool), $targetArguments, $registry->additionalArguments($tool));
        } catch (RuntimeException) {
            $this->finishAsFailed($contractRun, AnalysisContractRun::FAILURE_TOOL_ERROR, null, null, 'Tool is not configured.');

            return;
        }

        // The HOME-derivation hint is the real, already-resolved first
        // element of $command (see App\Services\Analysis\
        // AnalysisToolRegistry::resolvedExecutablePath()) — never the raw
        // $tool->executable_path column directly, since a tool with no
        // admin-configured path (e.g. Solhint resolved from this project's
        // own node_modules/.bin) would otherwise pass null here even
        // though a real, different executable is about to run. Falls back
        // to $tool->executable_path only for the docker driver, where
        // $command[0] is "docker" itself, not a per-tool hint worth deriving
        // HOME from.
        $executableHint = $tool->execution_driver === AnalysisTool::DRIVER_DOCKER
            ? $tool->executable_path
            : ($command[0] ?? $tool->executable_path);
        $timeout = (float) ($run->config_snapshot['timeout_seconds'] ?? $tool->default_timeout_seconds);
        $result = $runner->run($command, $source, $homeResolver->environmentOverrides([], $executableHint), $timeout);

        $relativeOutputPath = $this->persistRawOutput($run->id, $contractRun, $result->output);

        if ($result->timedOut) {
            $this->finishAsFailed($contractRun, AnalysisContractRun::FAILURE_TIMEOUT, $result->exitCode, $relativeOutputPath, $result->errorOutput, $result->durationMs);

            return;
        }

        if ($result->commandNotFound) {
            $this->finishAsFailed($contractRun, AnalysisContractRun::FAILURE_TOOL_ERROR, $result->exitCode, $relativeOutputPath, $result->errorOutput, $result->durationMs);

            return;
        }

        // Slither is told to always exit 0 on a clean run regardless of
        // findings (see App\Services\Analysis\AnalysisToolRegistry::
        // additionalArguments()'s `--fail-none`), so its own JSON envelope —
        // never the process exit code — is the source of truth for whether
        // the analysis itself succeeded. Every other (future) tool keeps the
        // original exit-code-based check unchanged.
        if ($tool->key === 'slither') {
            $parsed = $parser->parseSlitherOutput($result->output);

            if (! $parsed['ok']) {
                $this->finishAsFailed($contractRun, $parsed['failureCategory'] ?? AnalysisContractRun::FAILURE_TOOL_ERROR, $result->exitCode, $relativeOutputPath, $result->errorOutput, $result->durationMs);

                return;
            }

            $findings = $parsed['findings'];
        } elseif ($tool->key === 'solhint') {
            // Solhint has no `--fail-none` equivalent (see
            // App\Services\Analysis\AnalysisToolRegistry::additionalArguments()),
            // so — exactly like Slither — the process exit code is never
            // trusted here either; only App\Services\Analysis\
            // ToolRawOutputParser::parseSolhintOutput()'s own JSON-validity
            // check decides real success/failure. A non-zero exit with a
            // well-formed findings array is a normal, successful lint run,
            // never a tool failure.
            $parsed = $parser->parseSolhintOutput($result->output);

            if (! $parsed['ok']) {
                $this->finishAsFailed($contractRun, $parsed['failureCategory'] ?? AnalysisContractRun::FAILURE_TOOL_ERROR, $result->exitCode, $relativeOutputPath, $result->errorOutput, $result->durationMs);

                return;
            }

            $findings = $parsed['findings'];
        } else {
            if (! $result->ok) {
                $this->finishAsFailed($contractRun, AnalysisContractRun::FAILURE_TOOL_ERROR, $result->exitCode, $relativeOutputPath, $result->errorOutput, $result->durationMs);

                return;
            }

            $findings = $parser->parse($result->output);
        }

        DB::transaction(function () use ($findings, $contractRun, $tool, $result, $relativeOutputPath) {
            $now = now();

            foreach (array_chunk($findings, 500) as $chunk) {
                ToolFindingRaw::insert(array_map(fn (array $finding) => [
                    'analysis_contract_run_id' => $contractRun->id,
                    'analysis_tool_id' => $tool->id,
                    'contract_id' => $contractRun->contract_id,
                    'benchmark_contract_id' => $contractRun->benchmark_contract_id,
                    'raw_finding_key' => $finding['raw_finding_key'],
                    'raw_category' => $finding['raw_category'],
                    'raw_severity' => $finding['raw_severity'],
                    'raw_message' => $finding['raw_message'],
                    'raw_location' => $finding['raw_location'] !== null ? json_encode($finding['raw_location']) : null,
                    'raw_confidence' => $finding['raw_confidence'],
                    'raw_payload' => json_encode($finding['raw_payload']),
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }

            $contractRun->update([
                'status' => AnalysisContractRun::STATUS_SUCCEEDED,
                'completed_at' => now(),
                'exit_code' => $result->exitCode,
                'duration_ms' => $result->durationMs,
                'raw_output_path' => $relativeOutputPath,
                'findings_count' => count($findings),
            ]);
        });
    }

    /**
     * Laravel calls this once this job's attempts are exhausted for any
     * reason. Runs as a freshly-deserialized instance (only
     * $analysisContractRunId survives from handle()'s own in-memory
     * state) — every decision here is made from the real, current database
     * row and the real exception object Laravel passes in, never from
     * anything set earlier in handle().
     *
     * Two cases are deliberately never written to the database here,
     * because this execution never owned the row's pending->running
     * transition in the first place:
     *  - AnalysisContractRunNotStartableException — thrown before that
     *    transition (missing row, or a status this exact execution did not
     *    itself just set) — see that exception's own docblock.
     *  - MaxAttemptsExceededException — attempts were exhausted purely via
     *    WithoutOverlapping's lock-contention release() (see middleware()
     *    above); on that final exhausting attempt, handle() itself may
     *    never even have run. Whichever execution actually holds/held the
     *    lock owns this row's outcome, not this one.
     *
     * Any other Throwable reaching here escaped from inside process() on
     * an attempt that DID perform the transition — the same catch-all in
     * handle() already tried to record this inline; this is only the
     * backstop for whenever that inline write itself never ran (e.g. the
     * worker process died before reaching it).
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('AnalyzeContractWithToolJob: job attempts exhausted', [
            'analysis_contract_run_id' => $this->analysisContractRunId,
            'exception' => $exception !== null ? $exception::class : 'unknown',
        ]);

        if ($exception instanceof AnalysisContractRunNotStartableException) {
            return;
        }

        if ($exception instanceof MaxAttemptsExceededException) {
            return;
        }

        $this->recordUnexpectedFailureIfOwned($this->analysisContractRunId, $exception?->getMessage() ?? 'unknown error');
    }

    /**
     * Concurrency-safe, conditional write shared by handle()'s own
     * catch-all and failed()'s backstop — a single atomic UPDATE ... WHERE
     * that only ever affects a row still sitting at pending or running.
     * Never overwrites a row another worker has already moved to
     * succeeded/failed/skipped/cancelled in the meantime (see requirement
     * that failed() must never clobber an already-terminal run). Wrapped
     * in its own try/catch so a database error while recording this
     * failure can never mask/replace the original exception that is about
     * to be (or already was) rethrown by the caller.
     */
    private function recordUnexpectedFailureIfOwned(int $contractRunId, string $message): void
    {
        try {
            AnalysisContractRun::query()
                ->where('id', $contractRunId)
                ->whereIn('status', [AnalysisContractRun::STATUS_PENDING, AnalysisContractRun::STATUS_RUNNING])
                ->update([
                    'status' => AnalysisContractRun::STATUS_FAILED,
                    'completed_at' => now(),
                    'failure_category' => AnalysisContractRun::FAILURE_UNEXPECTED_ERROR,
                    // This table has no separate failure-message column —
                    // stderr_excerpt is the closest existing field, reused
                    // exactly like every other failure path already does.
                    'stderr_excerpt' => $this->bounded($message),
                ]);
        } catch (Throwable $writeError) {
            Log::error('AnalyzeContractWithToolJob: could not record unexpected failure', [
                'analysis_contract_run_id' => $contractRunId,
                'exception' => $writeError::class,
            ]);
        }
    }

    /**
     * The absolute, real, already-on-disk source directory for this
     * contract run — never a user-supplied path. Throws if it does not
     * exist (caller records this as a missing_source failure).
     */
    private function resolveSource(AnalysisContractRun $contractRun): string
    {
        if ($contractRun->contract_id !== null) {
            $contract = $contractRun->contract;
            $dir = DatasetStoragePath::forId($contract->dataset_id).DIRECTORY_SEPARATOR.'contracts'.DIRECTORY_SEPARATOR.$contract->address;
        } else {
            $benchmarkContract = $contractRun->benchmarkContract;
            $dir = storage_path('app/'.$benchmarkContract->source_path);
        }

        if (! is_dir($dir)) {
            throw new RuntimeException('Contract source directory does not exist.');
        }

        return $dir;
    }

    /**
     * The command-line target arguments for $tool, appended around
     * App\Services\Analysis\AnalysisToolRegistry::additionalArguments() (see
     * process() above for the exact per-tool ordering). Every tool except
     * Solhint keeps the original, unchanged `['.']` — the whole contract
     * source directory, exactly as before this method existed. Solhint has
     * no directory-scanning mode of its own; it must be given the actual
     * `.sol` file paths, so this resolves them here instead of duplicating
     * that logic per caller. Returns null when Solhint has no `.sol` file it
     * can safely resolve for this contract run — the caller records that as
     * a missing_source failure, never an empty/successful run.
     *
     * @return ?list<string>
     */
    private function resolveTargetArguments(AnalysisTool $tool, AnalysisContractRun $contractRun, string $source, ContractFileService $fileService): ?array
    {
        if ($tool->key !== 'solhint') {
            return ['.'];
        }

        $files = $contractRun->contract_id !== null
            ? $this->resolveSolFilesForContract($contractRun->contract, $source, $fileService)
            : $this->resolveSolFilesInDirectory($source);

        return $files !== [] ? $files : null;
    }

    /**
     * Solidity source files for a Phase 1 dataset Contract — reuses
     * App\Services\ContractFileService::resolveSourceFile(), the same
     * already-existing, already-tested per-file resolver
     * resources/views/contracts/show.blade.php's own source-download action
     * uses: every path is re-validated against this exact contract's own
     * folder (traversal + symlink-escape guarded, see that class's own
     * docblock) — never a second, parallel safety implementation for
     * Solhint. Only entries in $contract->source_files ending in `.sol` are
     * ever considered (never abi.json/bytecode.hex); a registered path that
     * fails to resolve safely is silently skipped, never fatal on its own —
     * only an entirely empty result is treated as missing_source by the
     * caller.
     *
     * @return list<string>
     */
    private function resolveSolFilesForContract(Contract $contract, string $source, ContractFileService $fileService): array
    {
        $files = [];

        foreach (($contract->source_files ?? []) as $index => $relativePath) {
            if (! is_string($relativePath) || ! str_ends_with(strtolower($relativePath), '.sol')) {
                continue;
            }

            $absolute = $fileService->resolveSourceFile($contract, $index);

            if ($absolute !== null) {
                $files[] = $absolute;
            }
        }

        return $files;
    }

    /**
     * Solidity source files for a benchmark contract, which — unlike a
     * Phase 1 Contract — has no registered source_files list, only its own
     * directory ($source, already resolved by resolveSource() above). A
     * bounded (self::MAX_SOLHINT_FILES/self::MAX_SOLHINT_SCAN_DEPTH), manual
     * recursive walk that never follows a symlink (file or directory —
     * checked with is_link() before anything else) and, as a second,
     * independent guard, discards any entry whose own realpath() does not
     * still land inside $source's realpath() — the same containment check
     * App\Support\DatasetStoragePath::guard() /
     * App\Services\ContractFileService use, applied here since no
     * per-benchmark-contract file list exists to defer to instead. Never
     * touches vendor/node_modules/storage — this only ever walks $source
     * itself, the same single directory Slither's own `.` target has always
     * been scoped to.
     *
     * @return list<string>
     */
    private function resolveSolFilesInDirectory(string $source): array
    {
        $realBase = realpath($source);

        if ($realBase === false) {
            return [];
        }

        $found = [];
        $this->scanForSolFiles($source, $realBase, 0, $found);

        return $found;
    }

    /**
     * @param  list<string>  $found
     */
    private function scanForSolFiles(string $dir, string $realBase, int $depth, array &$found): void
    {
        if ($depth > self::MAX_SOLHINT_SCAN_DEPTH || count($found) >= self::MAX_SOLHINT_FILES) {
            return;
        }

        $entries = @scandir($dir);

        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            if (count($found) >= self::MAX_SOLHINT_FILES) {
                return;
            }

            $path = $dir.DIRECTORY_SEPARATOR.$entry;

            // Never follow a symlink, whether it points at a file or a
            // directory — checked before is_dir()/is_file(), both of which
            // themselves follow symlinks transparently.
            if (is_link($path)) {
                continue;
            }

            if (is_dir($path)) {
                $this->scanForSolFiles($path, $realBase, $depth + 1, $found);

                continue;
            }

            if (! is_file($path) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'sol') {
                continue;
            }

            $real = realpath($path);

            if ($real === false) {
                continue;
            }

            $normalizedReal = str_replace('\\', '/', $real);
            $normalizedBase = rtrim(str_replace('\\', '/', $realBase), '/');

            if (! str_starts_with($normalizedReal.'/', $normalizedBase.'/')) {
                continue;
            }

            $found[] = $real;
        }
    }

    /**
     * Writes the tool's full stdout to disk atomically and returns the
     * storage-relative path stored on the row — never an absolute path.
     */
    private function persistRawOutput(int $runId, AnalysisContractRun $contractRun, string $output): string
    {
        $targetContractId = $contractRun->contract_id ?? $contractRun->benchmark_contract_id;
        $relative = AnalysisStoragePath::relativeRawOutputPath($runId, $targetContractId, 'output.json');

        AtomicFile::put(storage_path('app/'.$relative), $output);

        return $relative;
    }

    private function finishAsFailed(
        AnalysisContractRun $contractRun,
        string $failureCategory,
        ?int $exitCode,
        ?string $rawOutputPath,
        string $stderr,
        ?int $durationMs = null,
    ): void {
        $contractRun->update([
            'status' => AnalysisContractRun::STATUS_FAILED,
            'completed_at' => now(),
            'exit_code' => $exitCode,
            'duration_ms' => $durationMs,
            'raw_output_path' => $rawOutputPath,
            'stderr_excerpt' => $this->bounded($stderr),
            'failure_category' => $failureCategory,
        ]);
    }

    private function finishAsSkipped(AnalysisContractRun $contractRun, string $failureCategory): void
    {
        $contractRun->update([
            'status' => AnalysisContractRun::STATUS_SKIPPED,
            'completed_at' => now(),
            'failure_category' => $failureCategory,
        ]);
    }

    private function bounded(string $text): string
    {
        return mb_strlen($text) > self::MAX_STDERR_EXCERPT_LENGTH
            ? mb_substr($text, 0, self::MAX_STDERR_EXCERPT_LENGTH).'...[truncated]'
            : $text;
    }
}
