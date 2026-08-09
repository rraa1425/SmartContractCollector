<?php

namespace App\Jobs\Analysis;

use App\Models\AnalysisContractRun;
use App\Models\ToolFindingRaw;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisToolRegistry;
use App\Services\Analysis\ToolRawOutputParser;
use App\Support\AnalysisStoragePath;
use App\Support\AtomicFile;
use App\Support\DatasetStoragePath;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Runs exactly one tool against exactly one contract (Phase 1 or
 * benchmark) — the unit of work inside App\Jobs\Analysis\
 * DispatchAnalysisRunJob's Bus::batch(). Never mutates the contract's
 * source; only ever reads it. Source is never modified/rewritten (no
 * pragma rewriting, no auto-fixing) — see the class-level rule in
 * docs/PROGRESS_LOG.md's Phase 2 batch 3 entry for compiler-incompatible
 * handling, added on top of this same job.
 */
class AnalyzeContractWithToolJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /**
     * Hard ceiling on the stderr excerpt persisted to the DB row — the
     * full raw stdout is written to disk separately (unbounded, see
     * App\Support\AnalysisStoragePath), never inline here.
     */
    private const MAX_STDERR_EXCERPT_LENGTH = 4000;

    public function __construct(public int $analysisContractRunId)
    {
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new WithoutOverlapping('analysis-contract-run-'.$this->analysisContractRunId)];
    }

    public function handle(AnalysisToolRegistry $registry, AnalysisCommandRunnerContract $runner, ToolRawOutputParser $parser): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $contractRun = AnalysisContractRun::find($this->analysisContractRunId);

        if (! $contractRun || $contractRun->status !== AnalysisContractRun::STATUS_PENDING) {
            return;
        }

        $run = $contractRun->run;
        $tool = $run->tool;

        $contractRun->update(['status' => AnalysisContractRun::STATUS_RUNNING, 'started_at' => now()]);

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

        try {
            $command = array_merge($registry->baseCommand($tool), ['.']);
        } catch (RuntimeException) {
            $this->finishAsFailed($contractRun, AnalysisContractRun::FAILURE_TOOL_ERROR, null, null, 'Tool is not configured.');

            return;
        }

        $timeout = (float) ($run->config_snapshot['timeout_seconds'] ?? $tool->default_timeout_seconds);
        $result = $runner->run($command, $source, [], $timeout);

        $relativeOutputPath = $this->persistRawOutput($run->id, $contractRun, $result->output);

        if ($result->timedOut) {
            $this->finishAsFailed($contractRun, AnalysisContractRun::FAILURE_TIMEOUT, $result->exitCode, $relativeOutputPath, $result->errorOutput, $result->durationMs);

            return;
        }

        if ($result->commandNotFound || ! $result->ok) {
            $this->finishAsFailed($contractRun, AnalysisContractRun::FAILURE_TOOL_ERROR, $result->exitCode, $relativeOutputPath, $result->errorOutput, $result->durationMs);

            return;
        }

        $findings = $parser->parse($result->output);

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
