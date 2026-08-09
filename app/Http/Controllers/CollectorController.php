<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidStartPointException;
use App\Jobs\RunCollectorJob;
use App\Models\Dataset;
use App\Services\CollectorService;
use App\Services\CollectorStartPointService;
use App\Services\QualityReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class CollectorController extends Controller
{
    public function __construct(
        private readonly CollectorService $collector,
        private readonly CollectorStartPointService $startPoints,
        private readonly QualityReportService $qualityReports,
    ) {
    }

    /**
     * Show the "start a new collection" page: the create-draft form, the
     * list of existing drafts, and — if one exists — a card for whichever
     * dataset is currently queued/collecting. A new draft may always be
     * created here regardless of an active run; only *starting* a draft is
     * blocked while another run is active (enforced in start(), not here).
     */
    public function create(): View
    {
        $drafts = Dataset::query()
            ->where('status', Dataset::STATUS_DRAFT)
            ->latest('created_at')
            ->get();

        $activeDataset = Dataset::query()
            ->genuinelyActive()
            ->latest('created_at')
            ->first();

        return view('collect.create', [
            'drafts' => $drafts,
            'activeDataset' => $activeDataset,
            'maxTargetCount' => (int) config('collector.max_target_count'),
            'continuePreview' => $this->startPoints->preview(Dataset::NETWORK_ETHEREUM_MAINNET, Dataset::START_MODE_CONTINUE, null),
            'restartPreview' => $this->startPoints->preview(Dataset::NETWORK_ETHEREUM_MAINNET, Dataset::START_MODE_RESTART, null),
        ]);
    }

    /**
     * Create a draft only. Never touches CollectorService, never dispatches
     * a job, never runs Python — a draft is just a saved name + target
     * count until the user explicitly presses "start".
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validateDatasetInput($request);

        $dataset = Dataset::create([
            'name' => $validated['name'],
            'network' => Dataset::NETWORK_ETHEREUM_MAINNET,
            'status' => Dataset::STATUS_DRAFT,
            'target_count' => $validated['target_count'],
            'start_mode' => $validated['start_mode'],
            'requested_start_block' => $validated['requested_start_block'],
        ]);

        return redirect()->route('collect.show', $dataset)->with('status', 'draft-created');
    }

    /**
     * Detail/progress page for one dataset. The view itself branches on
     * $dataset->status (draft / queued-or-collecting / completed / failed /
     * cancelled) — see resources/views/collect/show.blade.php. A still-draft
     * dataset also gets a live, read-only preview of the block its chosen
     * start mode would currently resolve to (never a network call — see
     * CollectorStartPointService::preview()).
     */
    public function show(Dataset $dataset): View
    {
        $startBlockPreview = $dataset->status === Dataset::STATUS_DRAFT
            ? $this->startPoints->preview($dataset->network, $dataset->start_mode, $dataset->requested_start_block)
            : null;

        return view('collect.show', [
            'dataset' => $dataset,
            'startBlockPreview' => $startBlockPreview,
            'qualityReport' => $dataset->status === Dataset::STATUS_COMPLETED ? $this->qualityReports->read($dataset) : null,
        ]);
    }

    /**
     * Edit form — drafts only.
     */
    public function edit(Dataset $dataset): View
    {
        if ($dataset->status !== Dataset::STATUS_DRAFT) {
            abort(403, __('app.collect_edit_forbidden'));
        }

        return view('collect.edit', [
            'dataset' => $dataset,
            'maxTargetCount' => (int) config('collector.max_target_count'),
        ]);
    }

    /**
     * Update name/target_count/start mode — drafts only, status is never
     * touched here.
     */
    public function update(Request $request, Dataset $dataset): RedirectResponse
    {
        if ($dataset->status !== Dataset::STATUS_DRAFT) {
            abort(403, __('app.collect_edit_forbidden'));
        }

        $validated = $this->validateDatasetInput($request);

        $dataset->update([
            'name' => $validated['name'],
            'target_count' => $validated['target_count'],
            'start_mode' => $validated['start_mode'],
            'requested_start_block' => $validated['requested_start_block'],
        ]);

        return redirect()->route('collect.show', $dataset)->with('status', 'draft-updated');
    }

    /**
     * Delete — drafts only. A dataset that has ever started collecting
     * (queued/collecting/completed/failed/cancelled) can never be deleted
     * here, and its output files are never touched.
     */
    public function destroy(Dataset $dataset): RedirectResponse
    {
        if ($dataset->status !== Dataset::STATUS_DRAFT) {
            abort(403, __('app.collect_delete_forbidden'));
        }

        $dataset->delete();

        return redirect()->route('collect.index')->with('status', 'draft-deleted');
    }

    /**
     * Move a draft/failed/cancelled dataset to "queued" and dispatch
     * RunCollectorJob. Guarded by a database transaction so two concurrent
     * requests cannot both start a run at once: the target row is
     * re-fetched (lockForUpdate — a no-op on SQLite's grammar, but the
     * surrounding transaction still serializes concurrent writers against
     * the single SQLite database file, which is sufficient here since this
     * project only ever runs on SQLite) and the "any active dataset?" check
     * is repeated inside the same transaction before committing.
     */
    public function start(Dataset $dataset): RedirectResponse
    {
        if (! in_array($dataset->status, Dataset::RESTARTABLE_STATUSES, true)) {
            return redirect()->route('collect.show', $dataset)
                ->withErrors(['start' => __('app.collect_start_forbidden')]);
        }

        if (! $this->collector->isConfigured()) {
            return redirect()->route('collect.show', $dataset)
                ->withErrors(['start' => $this->collector->missingConfigurationMessage()]);
        }

        // Only a dataset's very first real start resolves continue/restart/
        // custom into an actual block. A retry (resolved_start_block
        // already set from that first start) never re-applies the chosen
        // mode — it resumes from this dataset's own state.json instead,
        // entirely inside RunCollectorJob (see its is_file(state.json)
        // check), so no resolution happens here for it at all.
        $resolution = null;

        if ($dataset->resolved_start_block === null) {
            try {
                $resolution = $this->startPoints->resolve($dataset->network, $dataset->start_mode, $dataset->requested_start_block);
            } catch (InvalidStartPointException $exception) {
                return redirect()->route('collect.show', $dataset)
                    ->withErrors(['start' => $exception->getMessage()]);
            }
        }

        $started = DB::transaction(function () use ($dataset, $resolution) {
            $locked = Dataset::query()->lockForUpdate()->find($dataset->id);

            if (! $locked || ! in_array($locked->status, Dataset::RESTARTABLE_STATUSES, true)) {
                return false;
            }

            $activeExists = Dataset::query()
                ->genuinelyActive()
                ->lockForUpdate()
                ->exists();

            if ($activeExists) {
                return false;
            }

            // A restart clears every progress counter from any previous
            // attempt so the next run's live numbers cannot be confused
            // with stale ones from a prior failed/cancelled run. The real
            // on-disk state.json (if any) is never touched here — only
            // this DB mirror — so a retry's actual resume position is
            // never lost, just re-synced within moments by
            // RunCollectorJob::syncProgress() once the process starts.
            $update = [
                'status' => Dataset::STATUS_QUEUED,
                'contracts_count' => 0,
                'accepted_count' => 0,
                'rejected_count' => 0,
                'duplicate_count' => 0,
                'current_block' => null,
                'blocks_scanned' => 0,
                'started_at' => null,
                'completed_at' => null,
                'failed_at' => null,
                'failure_message' => null,
            ];

            if ($resolution !== null && $locked->resolved_start_block === null) {
                $update['resolved_start_block'] = $resolution['resolved_start_block'];
            }

            $locked->update($update);

            return true;
        });

        if (! $started) {
            return redirect()->route('collect.show', $dataset)
                ->withErrors(['start' => __('app.collect_active_exists_error')]);
        }

        RunCollectorJob::dispatch($dataset->id);

        return redirect()->route('collect.show', $dataset)->with('status', 'collection-started');
    }

    /**
     * Cancel a dataset. Only a genuinely queued (not yet started) run can
     * actually be cancelled here. A "collecting" run cannot be safely
     * killed without a tracked process id, so this deliberately does NOT
     * change its status and does NOT claim the run stopped — it only shows
     * an honest "not supported yet" message.
     */
    public function cancel(Dataset $dataset): RedirectResponse
    {
        if ($dataset->status === Dataset::STATUS_DRAFT) {
            return redirect()->route('collect.show', $dataset)
                ->withErrors(['cancel' => __('app.collect_cancel_use_delete')]);
        }

        if ($dataset->status === Dataset::STATUS_QUEUED) {
            $dataset->update(['status' => Dataset::STATUS_CANCELLED]);

            return redirect()->route('collect.show', $dataset)->with('status', 'cancelled');
        }

        if ($dataset->status === Dataset::STATUS_COLLECTING) {
            return redirect()->route('collect.show', $dataset)
                ->withErrors(['cancel' => __('app.collect_cancel_not_supported')]);
        }

        return redirect()->route('collect.show', $dataset)
            ->withErrors(['cancel' => __('app.collect_cancel_not_applicable')]);
    }

    /**
     * Safe JSON snapshot of a dataset's collection progress, polled by the
     * progress page's JavaScript every few seconds. Only whitelisted,
     * non-sensitive fields are returned — never the collector command,
     * file paths, the Etherscan API key, or raw exception text.
     */
    public function status(Dataset $dataset): JsonResponse
    {
        $targetCount = max((int) $dataset->target_count, 0);
        $contractsCount = max((int) $dataset->contracts_count, 0);
        $percent = $targetCount > 0
            ? (int) min(100, floor(($contractsCount / $targetCount) * 100))
            : 0;

        return response()->json([
            'status' => $dataset->status,
            'name' => $dataset->name,
            'target_count' => $targetCount,
            'contracts_count' => $contractsCount,
            'accepted_count' => (int) $dataset->accepted_count,
            'rejected_count' => (int) $dataset->rejected_count,
            'duplicate_count' => (int) $dataset->duplicate_count,
            'current_block' => $dataset->current_block,
            'blocks_scanned' => (int) $dataset->blocks_scanned,
            'percent' => $percent,
            'failure_message' => $dataset->status === Dataset::STATUS_FAILED ? $dataset->failure_message : null,
            'updated_at' => optional($dataset->updated_at)->toIso8601String(),
        ]);
    }

    /**
     * @return array{name: string, target_count: int, start_mode: string, requested_start_block: ?int}
     */
    private function validateDatasetInput(Request $request): array
    {
        $maxTargetCount = (int) config('collector.max_target_count');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'target_count' => ['required', 'integer', 'min:1', 'max:'.$maxTargetCount],
            'start_mode' => ['nullable', 'string', 'in:'.implode(',', Dataset::START_MODES)],
            'custom_start_block' => [
                'nullable',
                'integer',
                'min:1',
                'required_if:start_mode,'.Dataset::START_MODE_CUSTOM,
            ],
        ]);

        $startMode = $validated['start_mode'] ?? Dataset::START_MODE_CONTINUE;

        return [
            'name' => $validated['name'],
            'target_count' => $validated['target_count'],
            'start_mode' => $startMode,
            'requested_start_block' => $startMode === Dataset::START_MODE_CUSTOM
                ? (int) $validated['custom_start_block']
                : null,
        ];
    }
}
