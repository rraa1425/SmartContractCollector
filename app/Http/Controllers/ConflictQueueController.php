<?php

namespace App\Http\Controllers;

use App\Exceptions\Analysis\AdjudicationException;
use App\Models\Adjudication;
use App\Models\AnalysisTool;
use App\Models\ConflictQueueItem;
use App\Models\ConsensusLabel;
use App\Models\NormalizedFinding;
use App\Models\ToolValidationReport;
use App\Models\User;
use App\Services\Analysis\AdjudicationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Phase 2 batch 6, section 6.4 — the Conflict Queue: every
 * App\Models\ConflictQueueItem built by App\Services\Analysis\
 * AgreementRecordService (batch 5), plus the manual decision form driven
 * by App\Services\Analysis\AdjudicationService. Read access is public (same
 * level as /tool-validation, /analysis-results); assign/adjudicate are
 * gated per-request via App\Models\User::canManageAdjudicationWorkflow()/
 * canAdjudicate() — never by hiding the button alone.
 */
class ConflictQueueController extends Controller
{
    public function __construct(private readonly AdjudicationService $adjudications) {}

    public function index(Request $request): View
    {
        $unresolvedStatuses = [
            ConflictQueueItem::STATUS_OPEN,
            ConflictQueueItem::STATUS_ASSIGNED,
            ConflictQueueItem::STATUS_IN_REVIEW,
        ];
        $statusCounts = ConflictQueueItem::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total);

        $query = ConflictQueueItem::query()
            ->with(['agreementRecord.dataset', 'agreementRecord.contract', 'assignedTo'])
            ->orderByDesc('priority');

        $status = $request->query('status');
        $validStatuses = [
            ConflictQueueItem::STATUS_OPEN, ConflictQueueItem::STATUS_ASSIGNED, ConflictQueueItem::STATUS_IN_REVIEW,
            ConflictQueueItem::STATUS_RESOLVED, ConflictQueueItem::STATUS_DEFERRED,
        ];

        if (is_string($status) && in_array($status, $validStatuses, true)) {
            $query->where('status', $status);
        } else {
            // Default view: unresolved items only, so a reviewer is never
            // handed the entire history to page through by default.
            $query->whereIn('status', $unresolvedStatuses);
        }

        $tier = $request->query('tier');

        if (is_string($tier) && $tier !== '') {
            $query->whereHas('agreementRecord', fn ($q) => $q->where('agreement_tier', $tier));
        }

        // Pagination + filters only — never all items on one page (Phase 2
        // spec section 6.4: "لا تعرض 1000 Contract في صفحة واحدة").
        $items = $query->paginate(25)->withQueryString();

        return view('conflict-queue.index', [
            'items' => $items,
            'filters' => ['status' => $status, 'tier' => $tier],
            'summary' => [
                'total' => $statusCounts->sum(),
                'unresolved' => $statusCounts->only($unresolvedStatuses)->sum(),
                'unassigned' => ConflictQueueItem::query()->whereIn('status', $unresolvedStatuses)->whereNull('assigned_to')->count(),
                'in_progress' => $statusCounts->only([ConflictQueueItem::STATUS_ASSIGNED, ConflictQueueItem::STATUS_IN_REVIEW])->sum(),
                'resolved' => $statusCounts->get(ConflictQueueItem::STATUS_RESOLVED, 0),
            ],
        ]);
    }

    public function show(ConflictQueueItem $conflictQueueItem): View
    {
        $conflictQueueItem->load(['agreementRecord.dataset', 'agreementRecord.contract', 'assignedTo', 'adjudications.reviewer']);

        $record = $conflictQueueItem->agreementRecord;
        $toolVotes = collect($record->evidence['tool_votes'] ?? []);
        $tools = AnalysisTool::query()->whereIn('id', $toolVotes->keys())->get()->keyBy('id');

        $voteRows = $toolVotes->map(fn ($vote, $toolId) => [
            'tool' => $tools->get((int) $toolId),
            'vote' => $vote,
        ])->values();

        $validationReports = ToolValidationReport::query()
            ->whereIn('analysis_tool_id', $tools->keys())
            ->where('taxonomy', $record->taxonomy)
            ->latest('generated_at')
            ->get()
            ->unique('analysis_tool_id');

        $reviewers = User::query()
            ->where('is_active', true)
            ->where(function ($query) {
                $query->where('role', User::ROLE_ADMIN)
                    ->orWhere(function ($query) {
                        $query->where('role', User::ROLE_MEMBER)->where('is_reviewer', true);
                    });
            })
            ->orderBy('name')
            ->get();

        return view('conflict-queue.show', [
            'item' => $conflictQueueItem,
            'voteRows' => $voteRows,
            'validationReports' => $validationReports,
            'reviewers' => $reviewers,
            'decisions' => Adjudication::DECISIONS,
            'severities' => NormalizedFinding::SEVERITIES,
            'confidenceTiers' => ConsensusLabel::TIERS,
        ]);
    }

    public function assign(Request $request, ConflictQueueItem $conflictQueueItem): RedirectResponse
    {
        abort_unless($request->user()->canManageAdjudicationWorkflow(), 403);

        $validated = $request->validate(['assigned_to' => ['required', 'integer', 'exists:users,id']]);
        $assignee = User::query()->findOrFail($validated['assigned_to']);
        abort_unless($assignee->canAdjudicate(), 422);

        $this->adjudications->assign($conflictQueueItem, $assignee);

        return redirect()->route('conflict-queue.show', $conflictQueueItem)->with('status', 'conflict-assigned');
    }

    public function adjudicate(Request $request, ConflictQueueItem $conflictQueueItem): RedirectResponse
    {
        abort_unless($request->user()->canAdjudicate(), 403);

        $validated = $request->validate([
            'decision' => ['required', Rule::in(Adjudication::DECISIONS)],
            'rationale' => ['required', 'string', 'min:5', 'max:2000'],
            'final_severity' => ['nullable', 'string', Rule::in(NormalizedFinding::SEVERITIES)],
            'confidence_tier' => ['nullable', 'string', Rule::in(ConsensusLabel::TIERS)],
            // unanimous_tools/supervisor_decision are never user-selectable
            // — the former is automatic-only, the latter is forced by the
            // service itself exclusively for a genuine reopening.
            'source' => ['nullable', 'string', Rule::in([ConsensusLabel::SOURCE_MANUAL_ADJUDICATION, ConsensusLabel::SOURCE_WEIGHTED_AGREEMENT])],
        ]);

        try {
            $this->adjudications->finalize(
                $conflictQueueItem,
                $request->user(),
                $validated['decision'],
                $validated['rationale'],
                $validated['final_severity'] ?? null,
                $validated['confidence_tier'] ?? ConsensusLabel::TIER_MEDIUM,
                $validated['source'] ?? ConsensusLabel::SOURCE_MANUAL_ADJUDICATION,
            );
        } catch (AdjudicationException $exception) {
            return redirect()->route('conflict-queue.show', $conflictQueueItem)->withErrors(['adjudication' => $exception->getMessage()]);
        }

        return redirect()->route('conflict-queue.index')->with('status', 'conflict-adjudicated');
    }
}
