<?php

namespace App\Services\Analysis;

use App\Models\AgreementRecord;
use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\ConflictQueueItem;
use App\Models\Dataset;
use App\Models\NormalizedFinding;
use App\Models\ToolValidationReport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds/refreshes App\Models\AgreementRecord rows for a dataset from its
 * normalized findings, and opens a App\Models\ConflictQueueItem for every
 * record that genuinely needs manual review. Comparison key is exactly
 * contract_id + taxonomy + category_code (never a raw finding message —
 * see Phase 2's request section 5.1).
 *
 * The category universe considered for a dataset is every category_code
 * any tool found on *any* contract in that dataset — every contract is
 * then checked against every one of those categories (not just the ones
 * that contract's own tools happened to flag), so "every tool agrees this
 * contract does NOT have category X" is reachable as
 * TIER_UNANIMOUS_NEGATIVE, not silently skipped. A category no tool ever
 * reported anywhere in the dataset gets no rows at all (an exhaustive
 * matrix against every theoretically-possible taxonomy category would be
 * combinatorially wasteful and no more informative).
 *
 * "Expected" tools are every tool with a finished (completed/
 * completed_with_failures/failed) analysis run against this dataset — the
 * most recent such run per tool, so an old superseded run is never
 * double-counted. A tool whose contract-run status is not "succeeded" is
 * never counted as tools_positive or tools_negative — only tools_expected.
 *
 * Bulk upserts throughout (never one write per contract/category pair) —
 * `status` is deliberately excluded from the upsert's update columns so a
 * record already advanced to STATUS_LABELED (Phase 2 batch 6) is never
 * silently reset back to "pending" by a later recomputation.
 */
class AgreementRecordService
{
    /**
     * @return int number of agreement_records rows written/updated
     */
    public function computeForDataset(Dataset $dataset, string $taxonomy = 'swc'): int
    {
        $latestRunPerTool = $this->latestFinishedRunPerTool($dataset);

        if ($latestRunPerTool->isEmpty()) {
            return 0;
        }

        $runIds = $latestRunPerTool->pluck('id');
        $toolsById = AnalysisTool::query()->whereIn('id', $latestRunPerTool->pluck('analysis_tool_id'))->get()->keyBy('id');
        $weights = $this->reliabilityWeights($toolsById->keys());
        $statusIndex = $this->contractRunStatusIndex($runIds);
        $positiveIndex = $this->positiveFindingsIndex($runIds, $taxonomy);

        $categories = collect($positiveIndex)
            ->flatMap(fn (array $byCategory) => array_keys($byCategory))
            ->unique()
            ->values();

        if ($categories->isEmpty()) {
            return 0;
        }

        $groupACount = $toolsById->filter(fn (AnalysisTool $tool) => $tool->group_key === AnalysisTool::GROUP_A)->count();
        $groupBCount = $toolsById->filter(fn (AnalysisTool $tool) => $tool->group_key === AnalysisTool::GROUP_B)->count();
        $toolsExpected = $latestRunPerTool->count();

        $rows = [];
        $now = now();

        foreach ($dataset->contracts()->pluck('id') as $contractId) {
            $contractStatuses = $statusIndex[$contractId] ?? [];
            $succeededToolIds = collect($contractStatuses)
                ->filter(fn ($status) => $status === AnalysisContractRun::STATUS_SUCCEEDED)
                ->keys();
            $toolsSucceeded = $succeededToolIds->count();

            foreach ($categories as $categoryCode) {
                $positiveIds = collect($positiveIndex[$contractId][$categoryCode] ?? [])->unique()->intersect($succeededToolIds);
                $toolsPositive = $positiveIds->count();
                $toolsNegative = $toolsSucceeded - $toolsPositive;

                $groupAPositive = $positiveIds->filter(fn ($id) => $toolsById->get($id)?->group_key === AnalysisTool::GROUP_A)->count();
                $groupBPositive = $positiveIds->filter(fn ($id) => $toolsById->get($id)?->group_key === AnalysisTool::GROUP_B)->count();

                $tier = $this->determineTier($toolsSucceeded, $toolsPositive, $groupAPositive, $groupBPositive, $groupACount, $groupBCount);

                $confidenceScore = null;

                if ($toolsSucceeded > 0) {
                    $weightSum = $succeededToolIds->sum(fn ($id) => $weights[$id] ?? 0.5);
                    $positiveWeightSum = $positiveIds->sum(fn ($id) => $weights[$id] ?? 0.5);
                    $confidenceScore = $weightSum > 0 ? $positiveWeightSum / $weightSum : null;
                }

                $evidence = [
                    'tool_votes' => $latestRunPerTool->keys()->mapWithKeys(function ($toolId) use ($contractStatuses, $positiveIds) {
                        $status = $contractStatuses[$toolId] ?? 'not_run';

                        if ($status !== AnalysisContractRun::STATUS_SUCCEEDED) {
                            return [$toolId => $status];
                        }

                        return [$toolId => $positiveIds->contains($toolId) ? 'positive' : 'negative'];
                    })->all(),
                ];

                $rows[] = [
                    'dataset_id' => $dataset->id,
                    'contract_id' => $contractId,
                    'taxonomy' => $taxonomy,
                    'category_code' => $categoryCode,
                    'tools_expected' => $toolsExpected,
                    'tools_succeeded' => $toolsSucceeded,
                    'tools_positive' => $toolsPositive,
                    'tools_negative' => $toolsNegative,
                    'group_a_positive' => $groupAPositive,
                    'group_b_positive' => $groupBPositive,
                    'agreement_tier' => $tier,
                    'status' => AgreementRecord::STATUS_PENDING,
                    'confidence_score' => $confidenceScore,
                    'evidence' => json_encode($evidence),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        $written = 0;

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('agreement_records')->upsert(
                $chunk,
                ['dataset_id', 'contract_id', 'taxonomy', 'category_code'],
                ['tools_expected', 'tools_succeeded', 'tools_positive', 'tools_negative', 'group_a_positive', 'group_b_positive', 'agreement_tier', 'confidence_score', 'evidence', 'updated_at']
            );
            $written += count($chunk);
        }

        $this->syncConflictQueue($dataset, $taxonomy);

        return $written;
    }

    /**
     * @return Collection<int, AnalysisRun> keyed by analysis_tool_id
     */
    public function latestFinishedRunPerTool(Dataset $dataset): Collection
    {
        return AnalysisRun::query()
            ->where('dataset_id', $dataset->id)
            ->whereIn('run_type', [AnalysisRun::TYPE_FULL_AUDIT, AnalysisRun::TYPE_RETRY_FAILED])
            ->whereIn('status', [AnalysisRun::STATUS_COMPLETED, AnalysisRun::STATUS_COMPLETED_WITH_FAILURES, AnalysisRun::STATUS_FAILED])
            ->get()
            ->groupBy('analysis_tool_id')
            ->map(fn (Collection $runs) => $runs->sortByDesc('id')->first());
    }

    /**
     * @return array<int, float>
     */
    private function reliabilityWeights(Collection $toolIds): array
    {
        $weights = [];

        foreach ($toolIds as $toolId) {
            $report = ToolValidationReport::query()
                ->where('analysis_tool_id', $toolId)
                ->latest('generated_at')
                ->first();

            $weights[$toolId] = $report?->macro_precision ?? 0.5;
        }

        return $weights;
    }

    /**
     * One bulk query — @return array<int, array<int, string>> [contract_id][tool_id] = status
     */
    private function contractRunStatusIndex(Collection $runIds): array
    {
        $index = [];

        AnalysisContractRun::query()
            ->whereIn('analysis_run_id', $runIds)
            ->whereNotNull('contract_id')
            ->join('analysis_runs', 'analysis_runs.id', '=', 'analysis_contract_runs.analysis_run_id')
            ->select(['analysis_contract_runs.contract_id', 'analysis_runs.analysis_tool_id', 'analysis_contract_runs.status'])
            ->chunk(1000, function ($rows) use (&$index) {
                foreach ($rows as $row) {
                    $index[$row->contract_id][$row->analysis_tool_id] = $row->status;
                }
            });

        return $index;
    }

    /**
     * One bulk query — @return array<int, array<string, list<int>>> [contract_id][category_code] = [tool_id, ...]
     */
    private function positiveFindingsIndex(Collection $runIds, string $taxonomy): array
    {
        $index = [];

        NormalizedFinding::query()
            ->whereIn('analysis_run_id', $runIds)
            ->where('taxonomy', $taxonomy)
            ->select(['contract_id', 'category_code', 'analysis_tool_id'])
            ->distinct()
            ->chunk(1000, function ($rows) use (&$index) {
                foreach ($rows as $row) {
                    $index[$row->contract_id][$row->category_code][] = $row->analysis_tool_id;
                }
            });

        return $index;
    }

    private function determineTier(int $toolsSucceeded, int $toolsPositive, int $groupAPositive, int $groupBPositive, int $groupACount, int $groupBCount): string
    {
        if ($toolsSucceeded === 0) {
            return AgreementRecord::TIER_INSUFFICIENT_EVIDENCE;
        }

        if ($toolsPositive === $toolsSucceeded) {
            return AgreementRecord::TIER_UNANIMOUS_POSITIVE;
        }

        if ($toolsPositive === 0) {
            return AgreementRecord::TIER_UNANIMOUS_NEGATIVE;
        }

        // A whole group (that has at least one succeeded tool) siding
        // entirely one way while the other group sides entirely the other
        // way is a stronger signal than ordinary partial disagreement.
        $groupAAllPositive = $groupACount > 0 && $groupAPositive === $groupACount;
        $groupANonePositive = $groupACount > 0 && $groupAPositive === 0;
        $groupBAllPositive = $groupBCount > 0 && $groupBPositive === $groupBCount;
        $groupBNonePositive = $groupBCount > 0 && $groupBPositive === 0;

        if (($groupAAllPositive && $groupBNonePositive) || ($groupBAllPositive && $groupANonePositive)) {
            return AgreementRecord::TIER_INTER_GROUP_CONFLICT;
        }

        return AgreementRecord::TIER_PARTIAL_AGREEMENT;
    }

    /**
     * Bulk: one query to find current conflict-tier records, one to find
     * the max relevant severity per (contract, category), one delete for
     * records no longer in conflict, and chunked upserts for the rest —
     * never one query per record.
     */
    private function syncConflictQueue(Dataset $dataset, string $taxonomy): void
    {
        $records = AgreementRecord::query()
            ->where('dataset_id', $dataset->id)
            ->where('taxonomy', $taxonomy)
            ->get(['id', 'contract_id', 'category_code', 'agreement_tier', 'tools_positive', 'tools_negative', 'group_a_positive', 'group_b_positive']);

        $conflictRecords = $records->whereIn('agreement_tier', AgreementRecord::CONFLICT_TIERS);
        $nonConflictIds = $records->whereNotIn('agreement_tier', AgreementRecord::CONFLICT_TIERS)->pluck('id');

        if ($nonConflictIds->isNotEmpty()) {
            ConflictQueueItem::query()->whereIn('agreement_record_id', $nonConflictIds)->delete();
        }

        if ($conflictRecords->isEmpty()) {
            return;
        }

        $severityIndex = NormalizedFinding::query()
            ->where('taxonomy', $taxonomy)
            ->whereIn('contract_id', $conflictRecords->pluck('contract_id')->unique())
            ->get(['contract_id', 'category_code', 'severity'])
            ->groupBy(fn ($finding) => $finding->contract_id.'|'.$finding->category_code)
            ->map(fn ($group) => $group->max(fn ($finding) => $this->severityWeight($finding->severity)));

        $now = now();
        $rows = [];

        foreach ($conflictRecords as $record) {
            $maxSeverity = $severityIndex->get($record->contract_id.'|'.$record->category_code, 0);
            $tierBonus = $record->agreement_tier === AgreementRecord::TIER_INTER_GROUP_CONFLICT ? 50 : 20;
            // Disagreement "spread" — maximized when the vote is evenly
            // split, near zero when lopsided — a documented, transparent
            // formula (never a black box).
            $spread = $record->tools_positive * $record->tools_negative;
            $priority = $tierBonus + $maxSeverity + $spread;

            $reason = $record->agreement_tier === AgreementRecord::TIER_INTER_GROUP_CONFLICT
                ? __('app.conflict_reason_inter_group', ['a' => $record->group_a_positive, 'b' => $record->group_b_positive])
                : __('app.conflict_reason_partial', ['positive' => $record->tools_positive, 'negative' => $record->tools_negative]);

            $rows[] = [
                'agreement_record_id' => $record->id,
                'priority' => $priority,
                'status' => ConflictQueueItem::STATUS_OPEN,
                'adjudication_required' => true,
                'reason' => $reason,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('conflict_queue_items')->upsert(
                $chunk,
                ['agreement_record_id'],
                ['priority', 'reason', 'updated_at']
                // status/assigned_to/adjudication_required are deliberately
                // never reset by recomputation — a queue item already
                // assigned/resolved must never silently revert to "open".
            );
        }
    }

    private function severityWeight(string $severity): int
    {
        return match ($severity) {
            NormalizedFinding::SEVERITY_CRITICAL => 30,
            NormalizedFinding::SEVERITY_HIGH => 20,
            NormalizedFinding::SEVERITY_MEDIUM => 10,
            NormalizedFinding::SEVERITY_LOW => 5,
            default => 0,
        };
    }
}
