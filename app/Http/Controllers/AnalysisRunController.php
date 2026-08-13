<?php

namespace App\Http\Controllers;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\NormalizedFinding;
use App\Services\QueueWorkerUiStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * One AnalysisRun's status/results page — same public access level as
 * /analysis-results and the raw-output download below (no auth required):
 * viewing results is public in this project, only *starting* a run is
 * admin-gated (see Admin\DatasetAnalysisController / Admin\
 * ContractAnalysisController, both behind the `admin` middleware group).
 * Generic across every run type (full_audit/single_contract/benchmark) and
 * every tool — never reads a Slither-specific field.
 */
class AnalysisRunController extends Controller
{
    public function __construct(private readonly QueueWorkerUiStatusService $queueWorkerStatus)
    {
    }

    /**
     * Renders the run's own status/timestamps/duration, its per-contract
     * outcome(s), and — once normalization has run (see
     * App\Jobs\Analysis\FinalizeAnalysisRunJob) — the resulting
     * NormalizedFinding rows for a Phase 1 dataset run. A benchmark run has
     * no NormalizedFinding rows by design (see App\Services\Analysis\
     * FindingNormalizationService's own docblock) and simply shows none.
     */
    public function show(AnalysisRun $run): View
    {
        $run->load(['tool', 'dataset', 'requestedBy', 'contractRuns.contract']);

        $findings = $run->dataset_id !== null
            ? NormalizedFinding::query()
                ->where('analysis_run_id', $run->id)
                ->with('contract:id,address,contract_name')
                ->orderByRaw("CASE severity
                    WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2
                    WHEN 'low' THEN 3 WHEN 'informational' THEN 4 ELSE 5 END")
                ->orderBy('id')
                ->get()
            : collect();

        $severityCounts = $findings->countBy('severity');

        return view('analysis-runs.show', [
            'run' => $run,
            'findings' => $findings,
            'severityCounts' => $severityCounts,
            'longWaitWarning' => $this->longWaitWarning($run),
        ]);
    }

    /**
     * Safe, read-only JSON snapshot polled by the show() page's own JS
     * every 3 seconds while — and only while — the run is still queued or
     * running (see resources/views/analysis-runs/show.blade.php). Never
     * mutates the run and never exposes more than the page itself already
     * shows: no raw process output, no filesystem path, no fabricated
     * numeric progress (Slither's own command has no reliable completed/
     * total signal — see App\Services\Analysis\AnalysisCommandRunner — so
     * this deliberately never returns a percent field).
     *
     * worker_status is only populated while status=queued (the one state
     * where "is the queue worker actually running" is a useful, actionable
     * signal for the page's long-wait warning) — read from
     * QueueWorkerUiStatusService::snapshot(), the exact same cached,
     * read-only detection the /collect page and Dashboard already use;
     * never a new process/command of its own.
     */
    public function status(AnalysisRun $run): JsonResponse
    {
        $run->load('tool');

        return response()->json([
            'status' => $run->status,
            'status_label' => __('app.dataset_analysis_status_'.$run->status),
            'tool_name' => $run->tool->name,
            'queued_at' => optional($run->created_at)->toIso8601String(),
            'started_at' => optional($run->started_at)->toIso8601String(),
            'completed_at' => optional($run->completed_at)->toIso8601String(),
            'updated_at' => optional($run->updated_at)->toIso8601String(),
            'long_wait_warning' => $this->longWaitWarning($run),
            'worker_status' => $run->status === AnalysisRun::STATUS_QUEUED
                ? $this->queueWorkerStatus->snapshot()['status']
                : null,
        ]);
    }

    /**
     * True only when the run is still queued and created_at (this project's
     * stand-in for a queued_at column — see analysis-runs/show.blade.php's
     * own "queued_at" field, which already renders created_at) is older
     * than config('analysis.queue_wait_warning_seconds') — a UI hint only,
     * same convention as ImportSessionController::queueWaitWarning(); never
     * changes the run's actual status.
     */
    private function longWaitWarning(AnalysisRun $run): bool
    {
        if ($run->status !== AnalysisRun::STATUS_QUEUED || $run->created_at === null) {
            return false;
        }

        $thresholdSeconds = (int) config('analysis.queue_wait_warning_seconds', 60);

        return $run->created_at->diffInSeconds(now()) > $thresholdSeconds;
    }

    /**
     * Downloads one contract-run's raw tool output verbatim. This is the
     * tool's own JSON output only (env whitelist is always empty — see
     * App\Services\Analysis\AnalysisCommandRunner — so nothing here can ever
     * contain this application's secrets), never the command that produced
     * it or an absolute server path.
     */
    public function downloadRawOutput(AnalysisContractRun $contractRun): Response
    {
        abort_if($contractRun->raw_output_path === null, 404);

        $path = storage_path('app/'.$contractRun->raw_output_path);

        abort_if(! is_file($path), 404);

        return response(
            (string) file_get_contents($path),
            200,
            [
                'Content-Type' => 'application/json',
                'Content-Disposition' => 'attachment; filename="analysis_contract_run_'.$contractRun->id.'_raw.json"',
            ]
        );
    }
}
