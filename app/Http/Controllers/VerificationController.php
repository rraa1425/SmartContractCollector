<?php

namespace App\Http\Controllers;

use App\Models\Dataset;
use App\Services\Analysis\ContractAnalysisStateResolver;
use App\Services\VerificationReportService;
use Illuminate\View\View;

/**
 * Renders /verify (a real, data-backed page — no longer a Placeholder):
 * every completed dataset alongside the verification status
 * collect_etherscan.py itself decided, read exclusively through
 * VerificationReportService so this Controller never touches
 * verification_report.json's JSON directly.
 */
class VerificationController extends Controller
{
    public function __construct(
        private readonly VerificationReportService $reports,
        private readonly ContractAnalysisStateResolver $analysisState,
    ) {
    }

    /**
     * List every completed dataset with its real verification status. A
     * completed dataset whose report is missing/unreadable is still
     * listed — flagged "report missing" — rather than hidden or assumed
     * ready. Datasets that are not completed (draft/queued/collecting/
     * failed/cancelled) never appear here at all.
     */
    public function index(): View
    {
        $datasets = Dataset::query()
            ->where('status', Dataset::STATUS_COMPLETED)
            ->latest('completed_at')
            ->get();

        $summaries = $datasets->mapWithKeys(
            fn (Dataset $dataset) => [$dataset->id => $this->reports->summarize($dataset->id)]
        );

        $lastVerificationAt = $summaries
            ->pluck('generated_at_utc')
            ->filter()
            ->sort()
            ->last();

        $stats = [
            'completed_count' => $datasets->count(),
            'ready_count' => $summaries->where('status_key', VerificationReportService::STATUS_READY)->count(),
            'needs_review_count' => $summaries->where('status_key', VerificationReportService::STATUS_NEEDS_REVIEW)->count(),
            'last_verification_at' => $lastVerificationAt,
        ];

        return view('verify.index', [
            'datasets' => $datasets,
            'summaries' => $summaries,
            'stats' => $stats,
        ]);
    }

    /**
     * The full verification_report.json detail for one dataset, plus the
     * contracts already imported for it via App\Models\Contract (never
     * reads dataset.json here or in the view — the results/import flow is
     * the single source for per-contract rows).
     */
    public function show(Dataset $dataset): View
    {
        $report = $this->reports->summarize($dataset->id);
        $contracts = $dataset->contracts()->orderBy('contract_name')->get();

        // Every contract's analysis action, resolved in one batched pass
        // (see App\Services\Analysis\ContractAnalysisStateResolver) — never
        // one query per row. Only computed for an active admin: viewing
        // results is public here, but the action buttons this powers are
        // admin-only (see partials.contract-analysis-action), so a guest
        // or member request skips the extra queries entirely.
        $isActiveAdminForAnalysis = auth()->check() && auth()->user()->isActiveAdmin();
        $analysisStates = $isActiveAdminForAnalysis ? $this->analysisState->resolveMany($contracts) : [];
        $eligibleContractCount = collect($analysisStates)->where('eligible', true)->count();

        return view('verify.show', [
            'dataset' => $dataset,
            'report' => $report,
            'contracts' => $contracts,
            'isActiveAdminForAnalysis' => $isActiveAdminForAnalysis,
            'analysisStates' => $analysisStates,
            'eligibleContractCount' => $eligibleContractCount,
        ]);
    }
}
