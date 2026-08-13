<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\Analysis\AnalysisRunException;
use App\Http\Controllers\Controller;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Services\Analysis\AnalysisRunService;
use App\Services\Analysis\ContractAnalysisStateResolver;
use App\Services\QueueWorkerUiStatusService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "تحليل العقد" — starts one AnalysisRun scoped to exactly one contract
 * (see App\Services\Analysis\AnalysisRunService::createRun()'s
 * $onlyContract parameter), reusing the exact same AnalysisRun/
 * AnalysisContractRun/AnalyzeContractWithToolJob/FinalizeAnalysisRunJob
 * pipeline Admin\DatasetAnalysisController already uses for a whole
 * dataset — this Controller only adds the single-contract entry point, it
 * never builds a command, reads a Slither executable path, or parses tool
 * output itself. Admin-only, same as every other analysis-run-starting
 * route (see the `admin` middleware group in routes/web.php).
 */
class ContractAnalysisController extends Controller
{
    public function __construct(
        private readonly AnalysisRunService $runs,
        private readonly ContractAnalysisStateResolver $state,
    ) {
    }

    /**
     * The "بدء التحليل الأمني" screen for one contract — lists tools this
     * application actually knows how to run against Solidity source (right
     * now: Slither only), each with its cached readiness state (never a
     * live version check triggered by this page load — see
     * App\Services\Analysis\AnalysisToolRegistry::checkAvailability(),
     * which only ever runs from the existing admin "فحص التوفر" button).
     */
    public function create(Contract $contract): View
    {
        $eligibility = $this->eligibility($contract);
        $tools = $this->compatibleTools();

        $activeRun = null;
        $latestRun = null;

        if ($eligibility['tool'] !== null) {
            $activeRun = $this->runs->activeRunForContract($eligibility['tool'], $contract);
            $latestRun = $this->runs->latestRunForContract($eligibility['tool'], $contract);
        }

        return view('admin.contract-analysis.create', [
            'contract' => $contract,
            'eligibility' => $eligibility,
            'tools' => $tools,
            'activeRun' => $activeRun,
            'latestRun' => $latestRun,
            'workerStatus' => app(QueueWorkerUiStatusService::class)->snapshot()['status'] ?? 'unknown',
        ]);
    }

    /**
     * Creates and dispatches the run — accepts nothing from the request
     * except which *registered* tool to use (validated against the trusted
     * catalogue below, never a raw command/path/adapter); every other value
     * a run needs (contract, dataset, tool version, timeout) is resolved
     * server-side.
     *
     * Re-asserts the exact same eligibility() rules create() uses to decide
     * whether to even show "بدء التحليل الأمني" — never trusted from the
     * page having been rendered once (the client only ever sends
     * `tool_key`). Before this check existed here, an unverified contract,
     * a contract with no usable source, or a Slither install that was
     * enabled but never confirmed available (`last_checked_status` not
     * `STATUS_AVAILABLE`) could still reach AnalysisRunService::createRun()
     * and dispatch a real AnalyzeContractWithToolJob — createRun() itself
     * has no opinion on contract/tool *readiness*, only on run-target shape
     * and duplicate-active-run prevention, so this Controller is the one
     * place that must enforce it.
     */
    public function store(Request $request, Contract $contract): RedirectResponse
    {
        $request->validate([
            'tool_key' => ['required', 'string', 'in:slither'],
        ]);

        $eligibility = $this->eligibility($contract);

        if (! $eligibility['eligible']) {
            return redirect()
                ->route('admin.contract-analysis.create', $contract)
                ->withErrors(['analysis' => match ($eligibility['reason']) {
                    'not_verified' => __('app.contract_analysis_ineligible_not_verified'),
                    'no_source' => __('app.contract_analysis_ineligible_no_source'),
                    'tool_not_ready' => __('app.contract_analysis_ineligible_tool_not_ready'),
                    default => __('app.contract_analysis_ineligible_tool_disabled'),
                }]);
        }

        $tool = $eligibility['tool'];

        try {
            $run = $this->runs->createRun(
                $tool,
                AnalysisRun::TYPE_SINGLE_CONTRACT,
                $contract->dataset,
                null,
                $request->user(),
                null,
                $contract,
            );
            $this->runs->dispatch($run);
        } catch (AnalysisRunException $exception) {
            return redirect()
                ->route('admin.contract-analysis.create', $contract)
                ->withErrors(['analysis' => $exception->getMessage()]);
        }

        return redirect()
            ->route('analysis-runs.show', $run)
            ->with('status', 'contract-analysis-queued');
    }

    /**
     * @return array{eligible: bool, reason: ?string, tool: ?AnalysisTool}
     */
    private function eligibility(Contract $contract): array
    {
        // Delegates to App\Services\Analysis\ContractAnalysisStateResolver
        // — the same eligibility rule the verification report, the
        // contract page, and the central "عمليات التحليل" page now all
        // share, rather than each keeping its own copy.
        return $this->state->eligibility($contract);
    }

    /**
     * @return \Illuminate\Support\Collection<int, AnalysisTool>
     */
    private function compatibleTools()
    {
        // Only Slither is an operational adapter today (see
        // App\Services\Analysis\ToolRawOutputParser::parseSlitherOutput()
        // and AnalysisToolRegistry::additionalArguments()) — the trusted
        // key list itself lives on ContractAnalysisStateResolver so the
        // central "عمليات التحليل" page's own tool list can never drift
        // out of sync with this one.
        return AnalysisTool::query()->whereIn('key', ContractAnalysisStateResolver::OPERATIONAL_TOOL_KEYS)->orderBy('name')->get();
    }
}
