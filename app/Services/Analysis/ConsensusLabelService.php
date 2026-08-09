<?php

namespace App\Services\Analysis;

use App\Models\AgreementRecord;
use App\Models\ConsensusLabel;
use App\Models\Dataset;
use App\Models\NormalizedFinding;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Automatically produces/refreshes only the two consensus labels Phase 2
 * batch 6's workflow rules 1-2 allow without any human review: a category
 * every succeeded tool agreed is present (unanimous_positive), and a
 * category every EXPECTED tool (not merely every succeeded one — rule 5
 * "Failed tools: insufficient evidence, not negative") confirmed is absent
 * (unanimous_negative with full coverage). Every other tier
 * (partial_agreement, inter_group_conflict, insufficient_evidence, or a
 * partial-coverage unanimous_negative) is deliberately left unlabeled here
 * — it either needs more tool coverage or a human decision via
 * App\Services\Analysis\AdjudicationService, never a fabricated automatic
 * label.
 *
 * Never touches a row whose source is already manual_adjudication/
 * supervisor_decision (App\Models\ConsensusLabel::MANUAL_SOURCES) — a
 * human decision is never silently overwritten by this recomputation.
 */
class ConsensusLabelService
{
    /**
     * @return int number of automatic consensus_labels rows written
     */
    public function syncAutomaticForDataset(Dataset $dataset, string $taxonomy = 'swc'): int
    {
        $manualKeys = ConsensusLabel::query()
            ->where('dataset_id', $dataset->id)
            ->where('taxonomy', $taxonomy)
            ->whereIn('source', ConsensusLabel::MANUAL_SOURCES)
            ->get(['contract_id', 'category_code'])
            ->map(fn ($row) => $row->contract_id.'|'.$row->category_code)
            ->all();

        $eligibleRecords = AgreementRecord::query()
            ->where('dataset_id', $dataset->id)
            ->where('taxonomy', $taxonomy)
            ->where(function ($query) {
                $query->where('agreement_tier', AgreementRecord::TIER_UNANIMOUS_POSITIVE)
                    ->orWhere(function ($query) {
                        $query->where('agreement_tier', AgreementRecord::TIER_UNANIMOUS_NEGATIVE)
                            ->whereColumn('tools_succeeded', 'tools_expected');
                    });
            })
            ->get(['id', 'contract_id', 'category_code', 'agreement_tier'])
            ->reject(fn ($record) => in_array($record->contract_id.'|'.$record->category_code, $manualKeys, true))
            ->values();

        $this->removeStaleAutomaticLabels($dataset, $taxonomy, $eligibleRecords);

        if ($eligibleRecords->isEmpty()) {
            return 0;
        }

        $positiveContractIds = $eligibleRecords
            ->where('agreement_tier', AgreementRecord::TIER_UNANIMOUS_POSITIVE)
            ->pluck('contract_id')
            ->unique();

        $severityIndex = $this->severityIndex($taxonomy, $positiveContractIds);

        $now = now();
        $rows = [];

        foreach ($eligibleRecords as $record) {
            $isPositive = $record->agreement_tier === AgreementRecord::TIER_UNANIMOUS_POSITIVE;

            $rows[] = [
                'dataset_id' => $dataset->id,
                'contract_id' => $record->contract_id,
                'taxonomy' => $taxonomy,
                'category_code' => $record->category_code,
                'label' => $isPositive ? ConsensusLabel::LABEL_POSITIVE : ConsensusLabel::LABEL_NEGATIVE,
                'severity' => $isPositive ? ($severityIndex[$record->contract_id.'|'.$record->category_code] ?? null) : null,
                'confidence_tier' => ConsensusLabel::TIER_HIGH,
                'source' => ConsensusLabel::SOURCE_UNANIMOUS_TOOLS,
                'rationale' => null,
                'adjudicated_by' => null,
                'finalized_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $written = 0;

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('consensus_labels')->upsert(
                $chunk,
                ['dataset_id', 'contract_id', 'taxonomy', 'category_code'],
                ['label', 'severity', 'confidence_tier', 'source', 'finalized_at', 'updated_at']
            );
            $written += count($chunk);
        }

        AgreementRecord::query()
            ->whereIn('id', $eligibleRecords->pluck('id'))
            ->where('status', AgreementRecord::STATUS_PENDING)
            ->update(['status' => AgreementRecord::STATUS_LABELED]);

        return $written;
    }

    /**
     * A previously auto-labeled (contract, category) pair that no longer
     * qualifies (new tool evidence changed its tier) has its automatic
     * label removed and its AgreementRecord reset to "pending" — it was
     * never a human-reviewed decision, so nothing here needs a documented
     * "reopening".
     *
     * @param  Collection<int, AgreementRecord>  $eligibleRecords
     */
    private function removeStaleAutomaticLabels(Dataset $dataset, string $taxonomy, Collection $eligibleRecords): void
    {
        $eligibleKeys = $eligibleRecords->map(fn ($record) => $record->contract_id.'|'.$record->category_code)->all();

        $existingAutomatic = DB::table('consensus_labels')
            ->where('dataset_id', $dataset->id)
            ->where('taxonomy', $taxonomy)
            ->where('source', ConsensusLabel::SOURCE_UNANIMOUS_TOOLS)
            ->get(['id', 'contract_id', 'category_code']);

        $staleIds = $existingAutomatic
            ->reject(fn ($row) => in_array($row->contract_id.'|'.$row->category_code, $eligibleKeys, true))
            ->pluck('id');

        if ($staleIds->isEmpty()) {
            return;
        }

        $staleContractIds = DB::table('consensus_labels')->whereIn('id', $staleIds)->pluck('contract_id')->unique();

        DB::table('consensus_labels')->whereIn('id', $staleIds)->delete();

        AgreementRecord::query()
            ->where('dataset_id', $dataset->id)
            ->where('taxonomy', $taxonomy)
            ->whereIn('contract_id', $staleContractIds)
            ->where('status', AgreementRecord::STATUS_LABELED)
            ->update(['status' => AgreementRecord::STATUS_PENDING]);
    }

    /**
     * One bulk query — highest-severity finding string per (contract,
     * category) among the given contracts, for labeling a unanimous
     * positive consensus label.
     *
     * @return array<string, string>
     */
    private function severityIndex(string $taxonomy, Collection $contractIds): array
    {
        if ($contractIds->isEmpty()) {
            return [];
        }

        return NormalizedFinding::query()
            ->where('taxonomy', $taxonomy)
            ->whereIn('contract_id', $contractIds)
            ->get(['contract_id', 'category_code', 'severity'])
            ->groupBy(fn ($finding) => $finding->contract_id.'|'.$finding->category_code)
            ->map(fn ($group) => $group->sortByDesc(fn ($finding) => $this->severityWeight($finding->severity))->first()->severity)
            ->all();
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
