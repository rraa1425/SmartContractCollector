<?php

namespace App\Services\Analysis;

use App\Models\AnalysisBatch;
use App\Models\AnalysisRun;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The single place that turns real analysis_runs.status rows into a
 * batch's status/progress — never a stored/cached column on
 * analysis_batches itself (see that migration's own docblock). "Progress"
 * here is a genuine discrete count (how many of this batch's real,
 * individually-tracked runs have reached a terminal state), never an
 * estimate — unlike a single AnalysisRun's own page, which deliberately
 * shows no percentage because one Slither invocation has no reliable
 * partial-completion signal (see AnalysisRunController::status()'s own
 * docblock). A batch's percentage is different in kind: it counts whole
 * runs, each of which already has an unambiguous real status.
 */
class AnalysisBatchProgressService
{
    /**
     * Statuses AnalysisRun itself already treats as terminal — reused
     * verbatim, never a second parallel status list.
     *
     * @var list<string>
     */
    private const TERMINAL_STATUSES = [
        AnalysisRun::STATUS_COMPLETED,
        AnalysisRun::STATUS_COMPLETED_WITH_FAILURES,
        AnalysisRun::STATUS_FAILED,
        AnalysisRun::STATUS_CANCELLED,
    ];

    /**
     * Batch-progress summaries for many batches at once via exactly one
     * aggregated query (GROUP BY analysis_batch_id, status) — never one
     * query per batch row, so a paginated batch-history list of N batches
     * never becomes N+1 queries.
     *
     * @param  Collection<int, AnalysisBatch>  $batches
     * @return array<int, array{status:string, percent:int, is_terminal:bool, terminal_count:int, finished:int, succeeded:int, failed:int, running:int, queued:int, runs_total:int, counts:array<string,int>}>
     */
    public function summarizeMany(Collection $batches): array
    {
        if ($batches->isEmpty()) {
            return [];
        }

        $rows = AnalysisRun::query()
            ->whereIn('analysis_batch_id', $batches->pluck('id'))
            ->select('analysis_batch_id', 'status', DB::raw('count(*) as cnt'))
            ->groupBy('analysis_batch_id', 'status')
            ->get()
            ->groupBy('analysis_batch_id');

        $summaries = [];

        foreach ($batches as $batch) {
            $counts = [];
            foreach ($rows->get($batch->id, collect()) as $row) {
                $counts[$row->status] = (int) $row->cnt;
            }

            $summaries[$batch->id] = $this->deriveFromCounts($counts, (int) $batch->runs_total);
        }

        return $summaries;
    }

    /**
     * Same derivation for a single batch (the "تفاصيل العملية" tab and its
     * JSON polling endpoint) — one aggregated query for this batch's own
     * runs only.
     *
     * @return array{status:string, percent:int, is_terminal:bool, terminal_count:int, finished:int, succeeded:int, failed:int, running:int, queued:int, runs_total:int, counts:array<string,int>}
     */
    public function summarizeOne(AnalysisBatch $batch): array
    {
        $counts = AnalysisRun::query()
            ->where('analysis_batch_id', $batch->id)
            ->select('status', DB::raw('count(*) as cnt'))
            ->groupBy('status')
            ->get()
            ->pluck('cnt', 'status')
            ->map(fn ($count) => (int) $count)
            ->all();

        return $this->deriveFromCounts($counts, (int) $batch->runs_total);
    }

    /**
     * @param  array<string,int>  $counts
     * @return array{status:string, percent:int, is_terminal:bool, terminal_count:int, finished:int, succeeded:int, failed:int, running:int, queued:int, runs_total:int, counts:array<string,int>}
     */
    private function deriveFromCounts(array $counts, int $runsTotal): array
    {
        // "Succeeded" here means "every contract in the run succeeded" —
        // STATUS_COMPLETED_WITH_FAILURES rows (a mix of outcomes within
        // one run) are terminal/finished but deliberately excluded from
        // this count, exactly like they are not counted as a plain
        // "succeeded" run anywhere else in this project.
        $succeeded = $counts[AnalysisRun::STATUS_COMPLETED] ?? 0;
        $completedWithFailures = $counts[AnalysisRun::STATUS_COMPLETED_WITH_FAILURES] ?? 0;
        $failed = $counts[AnalysisRun::STATUS_FAILED] ?? 0;
        $cancelled = $counts[AnalysisRun::STATUS_CANCELLED] ?? 0;
        $running = $counts[AnalysisRun::STATUS_RUNNING] ?? 0;
        $queued = $counts[AnalysisRun::STATUS_QUEUED] ?? 0;

        $terminalCount = 0;
        foreach (self::TERMINAL_STATUSES as $terminalStatus) {
            $terminalCount += $counts[$terminalStatus] ?? 0;
        }

        $isTerminal = $runsTotal > 0 && $terminalCount >= $runsTotal;

        // Same overall vocabulary AnalysisRun::STATUS_* already uses (and
        // the same app.dataset_analysis_status_* translations render it) —
        // a batch is never given a status word of its own.
        $status = match (true) {
            ! $isTerminal && $running > 0 => AnalysisRun::STATUS_RUNNING,
            ! $isTerminal => AnalysisRun::STATUS_QUEUED,
            $succeeded === $runsTotal => AnalysisRun::STATUS_COMPLETED,
            $failed === $runsTotal => AnalysisRun::STATUS_FAILED,
            $cancelled === $runsTotal => AnalysisRun::STATUS_CANCELLED,
            default => AnalysisRun::STATUS_COMPLETED_WITH_FAILURES,
        };

        return [
            'status' => $status,
            'percent' => $runsTotal > 0 ? (int) floor(($terminalCount / $runsTotal) * 100) : 0,
            'is_terminal' => $isTerminal,
            'terminal_count' => $terminalCount,
            // Same number as terminal_count, under the plainer name the
            // batch-details UI's live counters use — "how many of this
            // batch's runs are done, regardless of outcome".
            'finished' => $terminalCount,
            // A clean, no-failure completion only. STATUS_COMPLETED_WITH_
            // FAILURES rows (possible only for a multi-contract run type —
            // never produced by this batch feature's own single-contract
            // runs, but handled correctly if that ever changes) are
            // finished-but-not-succeeded, same as a plain failure.
            'succeeded' => $succeeded,
            'failed' => $failed + $completedWithFailures,
            'running' => $running,
            'queued' => $queued,
            'runs_total' => $runsTotal,
            'counts' => $counts,
        ];
    }
}
