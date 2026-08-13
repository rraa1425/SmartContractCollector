<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\Analysis\AnalysisRunException;
use App\Http\Controllers\Controller;
use App\Models\AnalysisBatch;
use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Services\Analysis\AnalysisBatchProgressService;
use App\Services\Analysis\AnalysisDashboardService;
use App\Services\Analysis\AnalysisRunService;
use App\Services\Analysis\ContractAnalysisStateResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * "عمليات التحليل" — a master-detail analysis dashboard: a searchable,
 * filterable, paginated Dataset table (never a large <select>, and never an
 * empty page before a Dataset is chosen — see index() below) plus, when a
 * Dataset row's "فتح المجموعة" is clicked, that Dataset's own detail
 * section on the exact same page (header, summary cards, tool selection,
 * execution-scope picker, and a paginated per-contract table) — never a
 * separate page/route for the detail view, so filters/pagination on both
 * levels stay bookmarkable query-string state on this one GET route.
 *
 * Every status shown anywhere on this page (Dataset-level and Contract-
 * level alike) is computed by App\Services\Analysis\AnalysisDashboardService
 * — never here, and never in Blade — from real analysis_contract_runs/
 * analysis_runs rows; nothing is cached or stored (see that service's own
 * docblock). Every submission still creates exactly one ordinary
 * AnalysisRun per (contract, tool) pair via the unmodified App\Services\
 * Analysis\AnalysisRunService::createRun()/dispatch() — this Controller
 * only ever decides *which* pairs to submit for a given execution scope
 * (see store() below), never how a run itself is created, queued, or
 * executed.
 *
 * Admin-only (same `admin` middleware group as every other analysis-
 * starting route). The "العمليات الجماعية"/"تفاصيل العملية" tabs
 * (batches()/batchShow()/batchStatus()) are unchanged from before this
 * dashboard existed — this rework only touches the "بدء تحليل جديد" tab
 * (index()/store()).
 */
class AnalysisOperationsController extends Controller
{
    /**
     * Dropdown/select-all cap — a defensive bound only (this project's
     * datasets are not expected to approach it); never trusted as the
     * real "how many eligible contracts exist" count, which is always
     * computed from a real query first (see eligibleContractIds()).
     */
    private const MAX_ELIGIBLE_IDS = 2000;

    /**
     * How many Datasets are ever considered for the Dataset table in one
     * request — a defensive bound, same reasoning as MAX_ELIGIBLE_IDS.
     * Filtering the table by a *derived* status (see App\Services\
     * Analysis\AnalysisDashboardService::datasetSummaries()) needs every
     * candidate Dataset's real progress computed before the status filter
     * can be applied and the result paginated — this bound keeps that
     * worst case small and predictable rather than unbounded.
     */
    private const MAX_DATASETS_CONSIDERED = 300;

    /**
     * Dataset table page size.
     */
    private const DATASETS_PER_PAGE = 20;

    /**
     * Opened-dataset contract table page size.
     */
    private const CONTRACTS_PER_PAGE = 30;

    /**
     * Batch-history list page size ("العمليات الجماعية" tab) — a real
     * paginator, never a fixed-limit-with-no-next-page list.
     */
    private const BATCHES_PER_PAGE = 20;

    /**
     * One batch's own run-list page size ("تفاصيل العملية" tab) — real
     * pagination so a large batch's runs are never loaded into memory or
     * the browser all at once.
     */
    private const BATCH_RUNS_PER_PAGE = 50;

    public function __construct(
        private readonly AnalysisRunService $runs,
        private readonly ContractAnalysisStateResolver $state,
        private readonly AnalysisBatchProgressService $batchProgress,
        private readonly AnalysisDashboardService $dashboard,
    ) {
    }

    /**
     * Renders the Dataset table (always populated — never an empty canvas
     * before a Dataset is picked) plus, when a valid `dataset_id` query
     * parameter is present, that Dataset's own detail section further down
     * the same page. Purely a read — never creates, dispatches, cancels,
     * or modifies anything, regardless of which query parameters are
     * supplied. Every query-string value that changes server-side
     * behavior is validated here first — never trusted as-is.
     */
    public function index(Request $request): View
    {
        $validated = $request->validate([
            'dataset_search' => ['nullable', 'string', 'max:100'],
            'dataset_status' => ['nullable', 'string', 'in:all,'.implode(',', AnalysisDashboardService::DATASET_STATUSES)],
            'dataset_id' => ['nullable', 'integer'],
            'contract_search' => ['nullable', 'string', 'max:100'],
            'contract_status' => ['nullable', 'string', 'in:all,'.implode(',', AnalysisDashboardService::CONTRACT_STATUSES)],
        ]);

        $datasetSearch = trim((string) ($validated['dataset_search'] ?? ''));
        $datasetStatusFilter = $validated['dataset_status'] ?? 'all';
        $contractStatusFilter = $validated['contract_status'] ?? 'all';

        $requiredTools = $this->dashboard->requiredTools();

        [$datasets, $datasetSummaries] = $this->buildDatasetTable($request, $datasetSearch, $datasetStatusFilter, $requiredTools);

        $selectedDataset = null;

        if (! empty($validated['dataset_id'])) {
            $selectedDataset = Dataset::query()
                ->where('status', Dataset::STATUS_COMPLETED)
                ->find((int) $validated['dataset_id']);
        }

        $detail = $selectedDataset !== null
            ? $this->buildDatasetDetail($request, $selectedDataset, $requiredTools, $contractStatusFilter)
            : null;

        return view('admin.analysis-operations.index', [
            'datasets' => $datasets,
            'datasetSummaries' => $datasetSummaries,
            'datasetSearch' => $datasetSearch,
            'datasetStatusFilter' => $datasetStatusFilter,
            'selectedDataset' => $selectedDataset,
            'detail' => $detail,
            'summary' => session('analysis_operations_summary'),
            'hasAnyDataset' => Dataset::query()->where('status', Dataset::STATUS_COMPLETED)->exists(),
        ]);
    }

    /**
     * The Dataset table itself: a bounded candidate set (search applied in
     * SQL, real columns only — never a full row scan beyond
     * MAX_DATASETS_CONSIDERED), each one's real progress summary computed
     * in exactly 2 queries total (see AnalysisDashboardService::
     * datasetSummaries()'s own docblock), the status filter applied over
     * that already-small in-memory candidate set, and the final result
     * paginated in memory — never a per-dataset query, and never more than
     * MAX_DATASETS_CONSIDERED Dataset rows loaded regardless of how many
     * completed Datasets exist in total.
     *
     * @param  Collection<int, AnalysisTool>  $requiredTools
     * @return array{0: LengthAwarePaginator, 1: array<int, array<string, mixed>>}
     */
    private function buildDatasetTable(Request $request, string $datasetSearch, string $datasetStatusFilter, Collection $requiredTools): array
    {
        $query = Dataset::query()->where('status', Dataset::STATUS_COMPLETED);

        if ($datasetSearch !== '') {
            $query->where(function ($inner) use ($datasetSearch) {
                $inner->where('name', 'like', '%'.$datasetSearch.'%');

                if (ctype_digit($datasetSearch)) {
                    $inner->orWhere('id', (int) $datasetSearch);
                }
            });
        }

        $candidates = $query->orderByDesc('completed_at')
            ->limit(self::MAX_DATASETS_CONSIDERED)
            ->get(['id', 'name', 'network', 'quality_status', 'target_count', 'contracts_count', 'completed_at']);

        $summaries = $this->dashboard->datasetSummaries($candidates, $requiredTools);

        $filtered = $datasetStatusFilter === 'all'
            ? $candidates
            : $candidates->filter(fn (Dataset $dataset) => ($summaries[$dataset->id]['status'] ?? 'not_started') === $datasetStatusFilter)->values();

        $page = max(1, (int) $request->integer('datasets_page', 1));

        $paginator = new LengthAwarePaginator(
            $filtered->forPage($page, self::DATASETS_PER_PAGE)->values(),
            $filtered->count(),
            self::DATASETS_PER_PAGE,
            $page,
            ['path' => $request->url(), 'pageName' => 'datasets_page'],
        );
        $paginator->appends($request->except('datasets_page'));

        return [$paginator, $summaries];
    }

    /**
     * Everything the opened-Dataset detail section needs: its own real
     * summary (header + cards), the tool catalogue with real availability
     * (never hard-coded), and its own paginated/filterable contract table
     * — one bounded query for this Dataset's ready contracts (never more
     * than AnalysisDashboardService::MAX_CONTRACTS_PER_QUERY), plus the
     * same 2-query status computation datasetSummaries() itself uses.
     *
     * @param  Collection<int, AnalysisTool>  $requiredTools
     * @return array<string, mixed>
     */
    private function buildDatasetDetail(Request $request, Dataset $dataset, Collection $requiredTools, string $contractStatusFilter): array
    {
        $datasetSummary = $this->dashboard->datasetSummary($dataset, $requiredTools);

        $contractSearch = trim((string) $request->query('contract_search', ''));

        $readyQuery = Contract::query()
            ->where('dataset_id', $dataset->id)
            ->where('verification_status', 'Ready')
            ->whereNotNull('source_files');

        if ($contractSearch !== '') {
            $readyQuery->where(function ($inner) use ($contractSearch) {
                $inner->where('contract_name', 'like', '%'.$contractSearch.'%')
                    ->orWhere('address', 'like', '%'.$contractSearch.'%');
            });
        }

        $readyContracts = $readyQuery->orderBy('id')
            ->limit(AnalysisDashboardService::MAX_CONTRACTS_PER_QUERY)
            ->get(['id', 'contract_name', 'address', 'verification_status']);

        $contractStates = $this->dashboard->contractStatuses($readyContracts, $requiredTools);

        $filteredContracts = $contractStatusFilter === 'all'
            ? $readyContracts
            : $readyContracts->filter(fn (Contract $contract) => ($contractStates[$contract->id]['status'] ?? 'not_started') === $contractStatusFilter)->values();

        $page = max(1, (int) $request->integer('contracts_page', 1));

        $contractsPaginator = new LengthAwarePaginator(
            $filteredContracts->forPage($page, self::CONTRACTS_PER_PAGE)->values(),
            $filteredContracts->count(),
            self::CONTRACTS_PER_PAGE,
            $page,
            ['path' => $request->url(), 'pageName' => 'contracts_page'],
        );
        $contractsPaginator->appends($request->except('contracts_page'));

        $tools = $this->dashboard->allOperationalTools();
        $toolUnavailableReasons = [];

        foreach ($tools as $tool) {
            $toolUnavailableReasons[$tool->id] = $this->dashboard->unavailableReason($tool);
        }

        // The "current operation" for the live progress card — this
        // Dataset's own most recent App\Models\AnalysisBatch, if any (see
        // progress()'s own docblock for why "most recent batch" is the
        // correct scope). Computed once here so the card can render its
        // initial state server-side, exactly like /collect's own progress
        // page does, rather than starting blank until the first poll.
        $latestBatch = AnalysisBatch::query()
            ->where('dataset_id', $dataset->id)
            ->latest('id')
            ->first();

        $progress = $latestBatch !== null
            ? $this->dashboard->batchProgress($latestBatch)
            : null;

        return [
            'summary' => $datasetSummary,
            'contracts' => $contractsPaginator,
            'contractStates' => $contractStates,
            'contractSearch' => $contractSearch,
            'contractStatusFilter' => $contractStatusFilter,
            'tools' => $tools,
            'toolUnavailableReasons' => $toolUnavailableReasons,
            'requiredToolsCount' => $requiredTools->count(),
            'requiredToolIds' => $requiredTools->pluck('id')->all(),
            'progress' => $progress,
        ];
    }

    /**
     * "العمليات الجماعية" — persistent, paginated batch history. Exactly
     * two queries regardless of page size: one paginate() for the batch
     * rows themselves (with their dataset/requester eager-loaded — never
     * N+1), and one aggregated GROUP BY query for every batch on this page
     * at once (see AnalysisBatchProgressService::summarizeMany()). Purely a
     * read, same as index() above. Unchanged by this dashboard rework.
     */
    public function batches(Request $request): View
    {
        $batches = AnalysisBatch::query()
            ->with(['dataset:id,name', 'requestedBy:id,name'])
            ->latest('id')
            ->paginate(self::BATCHES_PER_PAGE)
            ->withQueryString();

        $progress = $this->batchProgress->summarizeMany(collect($batches->items()));

        return view('admin.analysis-operations.batches', [
            'batches' => $batches,
            'progress' => $progress,
        ]);
    }

    /**
     * "تفاصيل العملية" — one batch's own run list, paginated (never all of
     * it loaded at once), plus its live-derived progress. Unchanged by
     * this dashboard rework.
     */
    public function batchShow(AnalysisBatch $batch): View
    {
        $batch->load(['dataset:id,name', 'requestedBy:id,name']);

        $runs = $batch->runs()
            ->with(['tool:id,name', 'contractRuns.contract:id,contract_name,address'])
            ->latest('id')
            ->paginate(self::BATCH_RUNS_PER_PAGE)
            ->withQueryString();

        return view('admin.analysis-operations.batch-details', [
            'batch' => $batch,
            'runs' => $runs,
            'progress' => $this->batchProgress->summarizeOne($batch),
        ]);
    }

    /**
     * Safe, read-only JSON snapshot polled by batchShow()'s own page JS.
     * Unchanged by this dashboard rework.
     */
    public function batchStatus(AnalysisBatch $batch): JsonResponse
    {
        $progress = $this->batchProgress->summarizeOne($batch);

        return response()->json([
            'status' => $progress['status'],
            'status_label' => __('app.dataset_analysis_status_'.$progress['status']),
            'percent' => $progress['percent'],
            'is_terminal' => $progress['is_terminal'],
            'terminal_count' => $progress['terminal_count'],
            'finished' => $progress['finished'],
            'succeeded' => $progress['succeeded'],
            'failed' => $progress['failed'],
            'running' => $progress['running'],
            'queued' => $progress['queued'],
            'runs_total' => $progress['runs_total'],
            'counts' => $progress['counts'],
        ]);
    }

    /**
     * Bounded, real-query JSON snapshot of every eligible contract id for
     * one dataset — used by the opened-dataset detail section's "تحديد كل
     * العقود الجاهزة" button so a "select all" never has to walk thousands
     * of ids through a GET URL or the DOM. Read-only. Unchanged by this
     * dashboard rework.
     */
    public function eligibleContractIds(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'dataset_id' => ['required', 'integer', 'exists:datasets,id'],
        ]);

        $query = Contract::query()
            ->where('dataset_id', $validated['dataset_id'])
            ->where('verification_status', 'Ready')
            ->whereNotNull('source_files');

        $total = (clone $query)->count();
        $ids = $query->orderBy('id')->limit(self::MAX_ELIGIBLE_IDS)->pluck('id');

        return response()->json([
            'contract_ids' => $ids,
            'count' => $ids->count(),
            'total_eligible' => $total,
            'truncated' => $total > self::MAX_ELIGIBLE_IDS,
        ]);
    }

    /**
     * Read-only progress snapshot for the "تقدم تحليل العقود" card in the
     * opened-Dataset detail section — polled by that card's own page JS
     * every few seconds while an operation is queued/running. Dataset-
     * scoped (never a batch id in the request) because the page only ever
     * knows which Dataset is open; the "current operation" is resolved
     * here as that Dataset's own most recent App\Models\AnalysisBatch —
     * every "بدء التحليل" submission and every per-row "استكمال"/"إعادة
     * المحاولة" action already creates one (see store()'s own docblock),
     * so "most recent batch for this dataset" is exactly "the operation
     * the user just started", never a combination of unrelated historical
     * runs. Purely a read: no session mutation, no cache write, no
     * database write, and never dispatches anything.
     */
    public function progress(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'dataset_id' => ['required', 'integer', 'exists:datasets,id'],
        ]);

        $batch = AnalysisBatch::query()
            ->where('dataset_id', $validated['dataset_id'])
            ->latest('id')
            ->first();

        if ($batch === null) {
            // Nothing has ever been submitted for this Dataset from this
            // page — the card itself stays hidden/compact for this case
            // (see the view), but the endpoint still answers safely rather
            // than 404ing, since the page's own polling script may still
            // be pointed at this URL from a stale tab.
            return response()->json([
                'active' => false,
                'terminal' => true,
                'status' => 'not_started',
                'status_label' => __('app.analysis_operations_progress_status_not_started'),
                'percent' => 0,
                'total' => 0,
                'processed' => 0,
                'completed' => 0,
                'queued' => 0,
                'running' => 0,
                'failed' => 0,
                'remaining' => 0,
                'current_tool' => null,
                'updated_at' => null,
            ]);
        }

        $progress = $this->dashboard->batchProgress($batch);
        $active = in_array($progress['status'], ['queued', 'running'], true);

        return response()->json([
            'active' => $active,
            'terminal' => ! $active,
            'status' => $progress['status'],
            'status_label' => __('app.analysis_operations_progress_status_'.$progress['status']),
            'percent' => $progress['percent'],
            'total' => $progress['total'],
            'processed' => $progress['processed'],
            'completed' => $progress['completed'],
            'queued' => $progress['queued'],
            'running' => $progress['running'],
            'failed' => $progress['failed'],
            'remaining' => $progress['remaining'],
            'current_tool' => $progress['current_tool'],
            'updated_at' => $progress['updated_at'],
        ]);
    }

    /**
     * Creates one AnalysisRun per (selected contract, selected tool) pair
     * — exactly App\Services\Analysis\AnalysisRunService::createRun()'s
     * existing $onlyContract path, looped, unchanged from before this
     * dashboard rework. What changed is *which* (contract, tool) pairs
     * this loop considers, controlled by `scope`:
     *
     *  - missing_only (default): every ready contract in the Dataset,
     *    every submitted tool — skips a pair whose latest status is
     *    already succeeded, and skips a pair that is already
     *    pending/running (a cheap pre-filter; App\Services\Analysis\
     *    AnalysisRunService::createRun()'s own assertNoActiveRun() is
     *    still the real, authoritative duplicate-active guard regardless
     *    of this pre-filter — see the try/catch below).
     *  - retry_failed: every ready contract in the Dataset, every
     *    submitted tool — only ever includes a pair whose latest status
     *    is genuinely status=failed (never a skipped/cancelled row — see
     *    App\Services\Analysis\AnalysisDashboardService's own docblock for
     *    why).
     *  - selected: exactly the contract_ids[] the user checked (or the
     *    real "select all eligible" set — same as before this rework),
     *    every submitted tool — still skips an already-succeeded pair
     *    when "skip_completed" is checked (default checked), preserving
     *    the original tab's own behavior.
     *  - redo_all: exactly the selected contracts, every submitted tool —
     *    never pre-filters on prior success; a secondary action that
     *    requires `confirm_redo_all` to be explicitly set, checked below
     *    before anything else happens.
     *
     * Every id is re-validated here regardless of what the form showed:
     * contract_ids are intersected against the claimed dataset's own
     * contracts (an id from another dataset is silently dropped, never
     * trusted), tool_ids are intersected against the enabled+available+
     * operational tool catalogue, and eligibility is re-checked per
     * (contract, tool) via ContractAnalysisStateResolver::eligibility() —
     * never assumed from the page having rendered it once.
     *
     * A GET to index() above can never reach this method — only an
     * explicit POST does, and only after the user submits the form.
     *
     * Every run this method creates is stamped with the same
     * analysis_batch_id once the loop below finishes — but only if at
     * least one run was actually created (never a batch with zero runs).
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'dataset_id' => ['required', 'integer', 'exists:datasets,id'],
            'scope' => ['nullable', 'string', 'in:missing_only,retry_failed,selected,redo_all'],
            'select_all_eligible' => ['nullable', 'boolean'],
            'contract_ids' => ['array'],
            'contract_ids.*' => ['integer'],
            'tool_ids' => ['required', 'array', 'min:1'],
            'tool_ids.*' => ['integer'],
        ]);

        $scope = $validated['scope'] ?? 'missing_only';
        $redirectParams = ['dataset_id' => $validated['dataset_id']] + $request->only([
            'dataset_search', 'dataset_status', 'contract_search', 'contract_status',
        ]);

        $dataset = Dataset::query()->findOrFail($validated['dataset_id']);

        if ($dataset->status !== Dataset::STATUS_COMPLETED) {
            return redirect()->route('admin.analysis-operations.index')
                ->withErrors(['analysis' => __('app.analysis_run_error_dataset_not_ready')]);
        }

        // "إعادة تحليل الجميع" force-recreates even already-succeeded pairs
        // — a secondary, explicitly-confirmed action only (see the view's
        // own required checkbox + confirm() dialog); never silently
        // allowed through just because the scope value was posted.
        if ($scope === 'redo_all' && ! $request->boolean('confirm_redo_all')) {
            return redirect()->route('admin.analysis-operations.index', $redirectParams)
                ->withErrors(['analysis' => __('app.analysis_operations_error_confirm_redo_all')]);
        }

        $droppedContractIds = 0;

        if (in_array($scope, ['missing_only', 'retry_failed'], true)) {
            // Whole-dataset scopes never depend on which checkboxes happen
            // to be ticked — the real, current ready-contract set is
            // re-queried here, from scratch, server-side.
            $contracts = Contract::query()
                ->where('dataset_id', $dataset->id)
                ->where('verification_status', 'Ready')
                ->whereNotNull('source_files')
                ->orderBy('id')
                ->limit(self::MAX_ELIGIBLE_IDS)
                ->get();
        } elseif ($request->boolean('select_all_eligible')) {
            $contracts = Contract::query()
                ->where('dataset_id', $dataset->id)
                ->where('verification_status', 'Ready')
                ->whereNotNull('source_files')
                ->orderBy('id')
                ->limit(self::MAX_ELIGIBLE_IDS)
                ->get();
        } else {
            $submittedContractIds = $validated['contract_ids'] ?? [];

            if ($submittedContractIds === []) {
                return redirect()->route('admin.analysis-operations.index', $redirectParams)
                    ->withErrors(['analysis' => __('app.analysis_operations_error_no_contracts_selected')]);
            }

            $contracts = Contract::query()
                ->where('dataset_id', $dataset->id)
                ->whereIn('id', $submittedContractIds)
                ->get();

            $droppedContractIds = count($submittedContractIds) - $contracts->count();
        }

        $tools = AnalysisTool::query()
            ->whereIn('key', ContractAnalysisStateResolver::OPERATIONAL_TOOL_KEYS)
            ->whereIn('id', $validated['tool_ids'])
            ->where('is_enabled', true)
            ->where('last_checked_status', AnalysisTool::STATUS_AVAILABLE)
            ->get();

        $droppedToolIds = count($validated['tool_ids']) - $tools->count();

        if ($contracts->isEmpty() || $tools->isEmpty()) {
            $errorKey = in_array($scope, ['missing_only', 'retry_failed'], true)
                ? 'app.analysis_operations_error_nothing_to_do'
                : 'app.analysis_operations_error_nothing_valid';

            return redirect()->route('admin.analysis-operations.index', $redirectParams)
                ->withErrors(['analysis' => __($errorKey)]);
        }

        // The view always submits this field for the "selected" scope
        // (a hidden "0" fallback plus the checkbox itself) — checked by
        // default, so an unchecked box genuinely means the user turned it
        // off, never "field absent". Irrelevant for the other 3 scopes,
        // which each have their own fixed skip rule below.
        $skipCompletedForSelected = $request->boolean('skip_completed', true);

        // One bulk lookup of every relevant pair's latest status — never
        // one query per (contract, tool). Only fetched when a scope
        // actually needs it (redo_all never skips anything, so never
        // needs this).
        $latestStatus = [];

        if ($scope !== 'redo_all') {
            $rows = $this->dashboard->latestToolRuns($tools->pluck('id')->all(), $contracts->pluck('id')->all());

            foreach ($rows as $row) {
                $latestStatus[$row->contract_id][$row->tool_id] = $row->status;
            }
        }

        $queued = 0;
        $skipped = 0;
        $rejected = 0;
        $createdRunIds = [];

        foreach ($contracts as $contract) {
            foreach ($tools as $tool) {
                $eligibility = $this->state->eligibility($contract, $tool);

                if (! $eligibility['eligible']) {
                    $rejected++;

                    continue;
                }

                $status = $latestStatus[$contract->id][$tool->id] ?? null;

                if ($scope === 'retry_failed') {
                    if ($status !== AnalysisContractRun::STATUS_FAILED) {
                        $skipped++;

                        continue;
                    }
                } elseif ($scope === 'missing_only') {
                    if ($status === AnalysisContractRun::STATUS_SUCCEEDED
                        || in_array($status, [AnalysisContractRun::STATUS_PENDING, AnalysisContractRun::STATUS_RUNNING], true)
                    ) {
                        $skipped++;

                        continue;
                    }
                } elseif ($scope === 'selected' && $skipCompletedForSelected) {
                    if ($status === AnalysisContractRun::STATUS_SUCCEEDED) {
                        $skipped++;

                        continue;
                    }
                }
                // redo_all: never skipped here — App\Services\Analysis\
                // AnalysisRunService::createRun()'s own assertNoActiveRun()
                // below is still the real guard against a genuinely active
                // duplicate.

                try {
                    $run = $this->runs->createRun(
                        $tool,
                        AnalysisRun::TYPE_SINGLE_CONTRACT,
                        $dataset,
                        null,
                        $request->user(),
                        null,
                        $contract,
                    );
                    $this->runs->dispatch($run);
                    $createdRunIds[] = $run->id;
                    $queued++;
                } catch (AnalysisRunException) {
                    // Most commonly: an active run for this exact
                    // (contract, tool) already exists — never retried or
                    // forced here, just counted as rejected.
                    $rejected++;
                }
            }
        }

        $batchId = null;

        if ($createdRunIds !== []) {
            $batchId = DB::transaction(function () use ($dataset, $request, $createdRunIds, $tools, $contracts) {
                $batch = AnalysisBatch::create([
                    'dataset_id' => $dataset->id,
                    'requested_by' => $request->user()?->id,
                    'runs_total' => count($createdRunIds),
                    'config_snapshot' => [
                        'tool_names' => $tools->pluck('name')->all(),
                        'contracts_selected' => $contracts->count(),
                    ],
                ]);

                // One bulk UPDATE, never a save() per run — the runs
                // themselves already exist (created+dispatched above via
                // the unmodified AnalysisRunService); this only ever
                // stamps the grouping id onto rows that already exist.
                AnalysisRun::query()->whereIn('id', $createdRunIds)->update(['analysis_batch_id' => $batch->id]);

                return $batch->id;
            });
        }

        return redirect()->route('admin.analysis-operations.index', $redirectParams)
            ->with('analysis_operations_summary', [
                'scope' => $scope,
                'contracts_selected' => $contracts->count(),
                'tools_selected' => $tools->pluck('name')->all(),
                'queued' => $queued,
                'skipped' => $skipped,
                'rejected' => $rejected,
                'dropped_contract_ids' => max(0, $droppedContractIds),
                'dropped_tool_ids' => max(0, $droppedToolIds),
                'created_run_ids' => $createdRunIds,
                'batch_id' => $batchId,
            ]);
    }
}
