<?php

namespace App\Http\Controllers;

use App\Models\AnalysisContractRun;
use App\Models\Contract;
use App\Models\NormalizedFinding;
use App\Services\Analysis\ContractAnalysisReportService;
use App\Services\Analysis\ContractAnalysisStateResolver;
use Illuminate\View\View;

/**
 * Public, read-only cross-tool report for one contract. Starting or retrying
 * analysis remains admin-only in the existing admin controllers.
 */
class ContractAnalysisReportController extends Controller
{
    public function __construct(
        private readonly ContractAnalysisReportService $reports,
    ) {}

    public function show(Contract $contract): View
    {
        $contract->loadMissing('dataset');
        $report = $this->reports->build($contract);

        $findingsQuery = NormalizedFinding::query()
            ->where('contract_id', $contract->id)
            ->whereIn('analysis_run_id', $report['current_run_ids']);

        $severityCounts = (clone $findingsQuery)
            ->selectRaw('severity, COUNT(*) as total')
            ->groupBy('severity')
            ->pluck('total', 'severity');

        $findings = $findingsQuery
            ->with(['tool:id,name', 'rawFinding:id,analysis_contract_run_id'])
            ->orderByRaw("CASE severity
                WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2
                WHEN 'low' THEN 3 WHEN 'informational' THEN 4 ELSE 5 END")
            ->orderBy('id')
            ->paginate(50, ['*'], 'findings_page')
            ->withQueryString();

        $history = AnalysisContractRun::query()
            ->where('contract_id', $contract->id)
            ->whereHas('run.tool', fn ($query) => $query->whereIn('key', ContractAnalysisStateResolver::OPERATIONAL_TOOL_KEYS))
            ->with(['run.tool'])
            ->orderByDesc('id')
            ->paginate(25, ['*'], 'history_page')
            ->withQueryString();

        return view('contract-analysis-reports.show', [
            'contract' => $contract,
            'report' => $report,
            'findings' => $findings,
            'severityCounts' => $severityCounts,
            'history' => $history,
        ]);
    }
}
