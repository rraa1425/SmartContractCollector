<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\Analysis\AnalysisRunException;
use App\Http\Controllers\Controller;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Dataset;
use App\Services\Analysis\AnalysisRunService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "التحليل الأمني" tab on a Dataset's page — admin-only (see the `admin`
 * middleware group in routes/web.php). Starting a run always targets the
 * Dataset's own `contracts` rows (never a Release package, never a draft
 * dataset) — see assertAnalyzable(). All the actual orchestration is
 * App\Services\Analysis\AnalysisRunService's job; this Controller only
 * validates the request and wires HTTP in and out.
 */
class DatasetAnalysisController extends Controller
{
    public function __construct(private readonly AnalysisRunService $runs)
    {
    }

    /**
     * Creates and dispatches one AnalysisRun per selected tool — selecting
     * every tool in a group from the checkbox list is how "Group A/B" or
     * "every available tool" selection is expressed (see
     * resources/views/partials/dataset-analysis-section.blade.php).
     */
    public function store(Request $request, Dataset $dataset): RedirectResponse
    {
        $this->assertAnalyzable($dataset);

        $validated = $request->validate([
            'tool_ids' => ['required', 'array', 'min:1'],
            'tool_ids.*' => ['integer'],
            'timeout_seconds' => ['nullable', 'integer', 'min:1', 'max:7200'],
        ]);

        $tools = AnalysisTool::query()->whereIn('id', $validated['tool_ids'])->where('is_enabled', true)->get();

        if ($tools->isEmpty()) {
            return redirect()->route('collect.show', $dataset)->withErrors(['analysis' => __('app.analysis_run_error_tool_disabled')]);
        }

        $started = 0;

        foreach ($tools as $tool) {
            try {
                $run = $this->runs->createRun($tool, AnalysisRun::TYPE_FULL_AUDIT, $dataset, null, $request->user(), $validated['timeout_seconds'] ?? null);
                $this->runs->dispatch($run);
                $started++;
            } catch (AnalysisRunException) {
                // One tool already having an active run never blocks
                // starting the others the admin selected.
                continue;
            }
        }

        if ($started === 0) {
            return redirect()->route('collect.show', $dataset)->withErrors(['analysis' => __('app.analysis_run_error_duplicate_active')]);
        }

        return redirect()->route('collect.show', $dataset)->with('status', 'analysis-run-started');
    }

    public function cancel(AnalysisRun $run): RedirectResponse
    {
        try {
            $this->runs->cancel($run);
        } catch (AnalysisRunException $exception) {
            return redirect()->route('collect.show', $run->dataset)->withErrors(['analysis' => $exception->getMessage()]);
        }

        return redirect()->route('collect.show', $run->dataset)->with('status', 'analysis-run-cancelled');
    }

    public function retry(AnalysisRun $run): RedirectResponse
    {
        try {
            $this->runs->retryFailed($run);
        } catch (AnalysisRunException $exception) {
            return redirect()->route('collect.show', $run->dataset)->withErrors(['analysis' => $exception->getMessage()]);
        }

        return redirect()->route('collect.show', $run->dataset)->with('status', 'analysis-run-retried');
    }

    public function resume(AnalysisRun $run): RedirectResponse
    {
        try {
            $this->runs->resumePending($run);
        } catch (AnalysisRunException $exception) {
            return redirect()->route('collect.show', $run->dataset)->withErrors(['analysis' => $exception->getMessage()]);
        }

        return redirect()->route('collect.show', $run->dataset)->with('status', 'analysis-run-resumed');
    }

    private function assertAnalyzable(Dataset $dataset): void
    {
        abort_if($dataset->status !== Dataset::STATUS_COMPLETED, 403, __('app.analysis_run_error_dataset_not_ready'));
        abort_if($dataset->contracts()->count() === 0, 403, __('app.analysis_run_error_dataset_not_ready'));
    }
}
