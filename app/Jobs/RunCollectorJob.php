<?php

namespace App\Jobs;

use App\Models\Dataset;
use App\Services\CollectorService;
use App\Services\ContractImportService;
use App\Services\QualityReportService;
use App\Services\VerificationReportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class RunCollectorJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Do not automatically retry a failed collection run; a stuck/failed
     * run should be reviewed rather than silently re-executed.
     */
    public int $tries = 1;

    /**
     * Ceiling for the whole job (queue-worker side). The collector process
     * itself is also bounded by its own timeout passed to CollectorService
     * (see handle() below, which passes this exact same value on). Read
     * once from config('collector.process_timeout_seconds') in the
     * constructor — not a class-level literal — so raising
     * COLLECTOR_PROCESS_TIMEOUT_SECONDS in .env actually takes effect here.
     * The value is captured at construction time and survives queue
     * serialization, so the worker still honors whatever it was when the
     * job was dispatched even if the config changes later.
     */
    public int $timeout;

    /**
     * How often (seconds) to re-read state.json and update the dataset row
     * while the collector process is still running.
     */
    private const POLL_INTERVAL_SECONDS = 2;

    /**
     * Generic, safe message shown to the UI on failure. Never includes the
     * underlying exception message, exit code, command, or any path — those
     * go to Laravel's log only. Used only when the process failed before
     * ever running (e.g. PHP-side RuntimeException) or when its stderr does
     * not match any of the more specific categories in
     * classifyFailureMessage().
     */
    private const SAFE_FAILURE_MESSAGE = 'تعذّر إكمال عملية الجمع. راجع سجلات الخادم لمزيد من التفاصيل.';

    /**
     * Hard cap (characters) on any process output written to laravel.log,
     * so a runaway or noisy stderr/stdout can never bloat the log file.
     */
    private const MAX_LOGGED_OUTPUT_LENGTH = 4000;

    public function __construct(public int $datasetId)
    {
        $this->timeout = (int) config('collector.process_timeout_seconds', 3600);
    }

    /**
     * Run collector/collect_etherscan.py for this dataset, polling
     * state.json for live progress while it runs, and update the dataset's
     * status based on the actual process result. Does not parse rejected
     * candidates (the script does not persist that count anywhere) — only
     * accepted/duplicate counts are derived from quality_report.json and
     * verification_report.json once the run finishes. On success, the
     * individual contract records in dataset.json are also imported into
     * the `contracts` table via ContractImportService — without this, the
     * dataset row's counters would update but the results page (which
     * queries `contracts` directly) would stay empty.
     */
    public function handle(CollectorService $collector, ContractImportService $contracts, VerificationReportService $verification, ?QualityReportService $qualityReports = null): void
    {
        // Optional + container-resolved-if-omitted (rather than a required
        // typed param) so every existing test that calls ->handle() directly
        // with its first three fakes keeps working unchanged — Laravel's
        // own queue dispatch always resolves all four via the container
        // regardless.
        $qualityReports ??= app(QualityReportService::class);

        $dataset = Dataset::find($this->datasetId);

        if (! $dataset) {
            Log::warning('RunCollectorJob: dataset not found', ['dataset_id' => $this->datasetId]);

            return;
        }

        // The dataset may have been cancelled (or otherwise moved on)
        // between dispatch and this worker actually picking the job up —
        // e.g. the user clicked "cancel" while it was still sitting behind
        // a busy queue worker. Only a dataset that is still exactly
        // "queued" is allowed to actually start Python.
        if ($dataset->status !== Dataset::STATUS_QUEUED) {
            Log::info('RunCollectorJob: dataset is no longer queued, skipping', [
                'dataset_id' => $dataset->id,
                'status' => $dataset->status,
            ]);

            return;
        }

        // Defensive re-check: CollectorController::start() already refuses
        // to dispatch this job when settings are incomplete, but this guard
        // stays in place in case the settings changed between dispatch and
        // execution (e.g. an admin deleted the API key while a job was
        // queued behind a busy worker).
        if (! $collector->isConfigured()) {
            $dataset->update([
                'status' => Dataset::STATUS_FAILED,
                'failed_at' => now(),
                'failure_message' => $collector->missingConfigurationMessage(),
            ]);
            Log::warning('RunCollectorJob: collector not configured, refusing to run', [
                'dataset_id' => $dataset->id,
            ]);

            return;
        }

        $outputPath = storage_path('app/datasets/'.$this->datasetFolder($dataset));

        $dataset->update([
            'status' => Dataset::STATUS_COLLECTING,
            'started_at' => now(),
        ]);

        try {
            // A dataset's own state.json already existing on disk means
            // this specific dataset genuinely ran before (every dataset
            // gets its own fresh folder — see datasetFolder() — and
            // nothing ever copies another dataset's state.json into it):
            // this is a retry, so it resumes from that real state rather
            // than re-applying continue/restart/custom. A first-ever start
            // has no state.json yet, so it passes the block
            // CollectorController::start() already resolved and persisted
            // onto resolved_start_block.
            $isRetry = is_file($outputPath.'/state.json');

            $invoked = $collector->start(
                $dataset->target_count,
                $outputPath,
                resume: $isRetry,
                timeout: $this->timeout,
                startBlock: $isRetry ? null : $dataset->resolved_start_block,
            );

            $startBlock = null;

            while ($invoked->running()) {
                $this->syncProgress($dataset, $outputPath, $startBlock);
                sleep(self::POLL_INTERVAL_SECONDS);
            }

            $result = $invoked->wait();

            $this->syncProgress($dataset, $outputPath, $startBlock);

            if ($result->successful()) {
                [$acceptedCount, $duplicateCount] = $this->finalCounts($outputPath);

                $contracts->import($dataset, $outputPath);

                // The real status word ("Ready" / "Needs Review") straight
                // from verification_report.json — never assumed, and read
                // through the single service responsible for that file
                // (see VerificationReportService).
                $verificationStatus = $verification->summarize($dataset->id)['status_label'];

                $dataset->update([
                    'status' => Dataset::STATUS_COMPLETED,
                    'completed_at' => now(),
                    'contracts_count' => $acceptedCount,
                    'accepted_count' => $acceptedCount,
                    'duplicate_count' => $duplicateCount,
                    'verification_status' => $verificationStatus,
                ]);

                // The single unified quality_report.json writer (see
                // QualityReportService) — replaces collect_etherscan.py's
                // own raw-statistics report on disk so there is only ever
                // one final report shape, built from the `contracts` table
                // now that import() (above) and the dataset counters
                // (above) both reflect the finished run.
                $qualityReports->write($dataset);
            } else {
                $exitCode = $result->exitCode();
                $rawStderr = $result->errorOutput();
                $rawStdout = $result->output();
                $apiKey = $collector->apiKey();

                // Classification reads the *raw* output (before redaction
                // or truncation) so a long stderr can never hide the phrase
                // that decides the category, and so redacting the API key
                // (which never matches any of these patterns) cannot affect
                // it either.
                $failureMessage = $this->classifyFailureMessage($exitCode, $rawStderr);

                Log::error('Collector process exited with a failure code', [
                    'dataset_id' => $dataset->id,
                    'exit_code' => $exitCode,
                    // Safe by construction: the Etherscan API key is
                    // redacted if it happens to appear anywhere in the
                    // captured text, and both strings are capped at
                    // MAX_LOGGED_OUTPUT_LENGTH characters (keeping the
                    // *last* portion, since a Python traceback's most
                    // useful line — the actual exception — is always at
                    // the end). Never includes the command line, the full
                    // environment, or the API key itself.
                    'stderr' => $this->sanitizeForLog($rawStderr, $apiKey),
                    'stdout_tail' => $this->sanitizeForLog($rawStdout, $apiKey),
                ]);

                $dataset->update([
                    'status' => Dataset::STATUS_FAILED,
                    'failed_at' => now(),
                    'failure_message' => $failureMessage,
                ]);
            }
        } catch (Throwable $exception) {
            $dataset->update([
                'status' => Dataset::STATUS_FAILED,
                'failed_at' => now(),
                'failure_message' => self::SAFE_FAILURE_MESSAGE,
            ]);
            Log::error('RunCollectorJob crashed before/while running the collector', [
                'dataset_id' => $dataset->id,
                'error' => $this->sanitizeForLog($exception->getMessage(), $collector->apiKey()),
            ]);
        }
    }

    /**
     * Choose a specific, safe, translated failure_message from the
     * process's real exit code and stderr — never the raw text itself.
     * Falls back to a generic "exited with code N" message when nothing
     * more specific is recognized. This is intentionally a set of simple,
     * conservative substring checks (not a full parser) — good enough to
     * point an admin in the right direction without ever risking showing
     * unsafe internal detail.
     */
    private function classifyFailureMessage(?int $exitCode, string $stderr): string
    {
        $haystack = mb_strtolower($stderr);

        if ($haystack === '') {
            return __('app.collect_failure_exit_code', ['code' => $exitCode ?? '?']);
        }

        if (str_contains($haystack, 'modulenotfounderror') || str_contains($haystack, 'importerror')) {
            return __('app.collect_failure_dependency_missing');
        }

        if (
            str_contains($haystack, 'is not recognized as an internal or external command')
            || str_contains($haystack, 'no such file or directory')
            || str_contains($haystack, 'cannot find the file specified')
            || str_contains($haystack, 'the system cannot find the file specified')
        ) {
            // A missing *script* mentions the .py file; a missing/broken
            // Python interpreter itself does not.
            return str_contains($haystack, '.py')
                ? __('app.collect_failure_script_missing')
                : __('app.collect_failure_python_unavailable');
        }

        if (
            str_contains($haystack, 'unrecognized arguments')
            || str_contains($haystack, 'the following arguments are required')
            || str_contains($haystack, 'invalid choice')
            || str_contains($haystack, 'usage:')
        ) {
            return __('app.collect_failure_bad_arguments');
        }

        if (
            str_contains($haystack, 'etherscan')
            && (
                str_contains($haystack, 'invalid api key')
                || str_contains($haystack, 'notok')
                || str_contains($haystack, 'rate limit')
                || str_contains($haystack, 'max rate limit')
            )
        ) {
            return __('app.collect_failure_etherscan_rejected');
        }

        return __('app.collect_failure_exit_code', ['code' => $exitCode ?? '?']);
    }

    /**
     * Redact the Etherscan API key (if it happens to appear anywhere in the
     * text) and cap the result at MAX_LOGGED_OUTPUT_LENGTH characters,
     * keeping the *last* portion when truncating. Used for every piece of
     * process output or exception text before it is written to
     * laravel.log — this is the only place in this class that writes
     * process output to the log, so it is the single choke point that
     * guarantees the API key can never reach the log file.
     */
    private function sanitizeForLog(string $text, ?string $apiKey): string
    {
        if ($apiKey !== null && $apiKey !== '') {
            $text = str_replace($apiKey, '[REDACTED]', $text);
        }

        if (mb_strlen($text) > self::MAX_LOGGED_OUTPUT_LENGTH) {
            $text = '[...truncated...] '.mb_substr($text, -self::MAX_LOGGED_OUTPUT_LENGTH);
        }

        return $text;
    }

    /**
     * Called by the queue worker if the job ultimately fails (e.g. it timed
     * out at the queue level). Ensures the dataset never gets stuck showing
     * "collecting" forever.
     */
    public function failed(?Throwable $exception): void
    {
        Dataset::where('id', $this->datasetId)
            ->whereIn('status', [Dataset::STATUS_QUEUED, Dataset::STATUS_COLLECTING])
            ->update([
                'status' => Dataset::STATUS_FAILED,
                'failed_at' => now(),
                'failure_message' => self::SAFE_FAILURE_MESSAGE,
            ]);
    }

    /**
     * Read state.json (written incrementally by collect_etherscan.py) and
     * mirror the live counters onto the dataset row. Silently does nothing
     * if the file does not exist yet or cannot be parsed — this is a
     * best-effort progress mirror, never a source of truth for the final
     * result.
     */
    private function syncProgress(Dataset $dataset, string $outputPath, ?int &$startBlock): void
    {
        $statePath = $outputPath.'/state.json';

        if (! is_file($statePath)) {
            return;
        }

        $raw = @file_get_contents($statePath);

        if ($raw === false) {
            return;
        }

        $state = json_decode($raw, true);

        if (! is_array($state)) {
            return;
        }

        $nextBlock = $state['next_block'] ?? null;
        $nextBlock = is_int($nextBlock) ? $nextBlock : null;
        $recordsCount = is_array($state['records'] ?? null) ? count($state['records']) : 0;

        if ($startBlock === null && $nextBlock !== null) {
            $startBlock = $nextBlock;
        }

        $blocksScanned = ($startBlock !== null && $nextBlock !== null)
            ? max(0, $startBlock - $nextBlock)
            : $dataset->blocks_scanned;

        $dataset->update([
            'current_block' => $nextBlock,
            'blocks_scanned' => $blocksScanned,
            'contracts_count' => $recordsCount,
            'accepted_count' => $recordsCount,
        ]);
    }

    /**
     * Final, authoritative counts read once the process has exited
     * successfully: accepted contracts from quality_report.json, and
     * duplicates detected in the final accepted set from
     * verification_report.json. The collector does not persist a running
     * "rejected" total anywhere, so rejected_count is intentionally left
     * untouched here (see docs/PROGRESS_LOG.md for this known limitation).
     *
     * @return array{0: int, 1: int}
     */
    private function finalCounts(string $outputPath): array
    {
        $accepted = 0;
        $duplicates = 0;

        $qualityPath = $outputPath.'/quality_report.json';
        if (is_file($qualityPath)) {
            $quality = json_decode((string) file_get_contents($qualityPath), true);
            if (is_array($quality) && isset($quality['record_count'])) {
                $accepted = (int) $quality['record_count'];
            }
        }

        $verificationPath = $outputPath.'/verification_report.json';
        if (is_file($verificationPath)) {
            $verification = json_decode((string) file_get_contents($verificationPath), true);
            if (is_array($verification)) {
                $duplicates = max(
                    count($verification['duplicate_contract_addresses'] ?? []),
                    count($verification['duplicate_source_hashes'] ?? []),
                    count($verification['duplicate_bytecode_hashes'] ?? [])
                );
            }
        }

        return [$accepted, $duplicates];
    }

    /**
     * storage/app/datasets/dataset_XXX — zero-padded to 3 digits, matching
     * the folder naming convention documented in docs/PROJECT_PLAN.md.
     */
    private function datasetFolder(Dataset $dataset): string
    {
        return sprintf('dataset_%03d', $dataset->id);
    }
}
