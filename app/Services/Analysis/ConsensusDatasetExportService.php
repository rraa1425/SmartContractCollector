<?php

namespace App\Services\Analysis;

use App\Models\Dataset;
use App\Models\TaxonomyMapping;
use Illuminate\Support\Facades\DB;

/**
 * The Labeled Dataset Schema (Phase 2 batch 7, section 7.2) — three
 * standalone exports, never touching Phase 1's own `contracts.csv/json`
 * (App\Services\ExportService is never modified or duplicated here):
 * consensus_labels.*, tool_findings.*, normalized_findings.*.
 *
 * tool_findings/normalized_findings are deliberately scoped to the exact
 * same "latest finished run per tool" evidence set
 * App\Services\Analysis\AgreementRecordService itself uses to compute
 * agreement/consensus (via latestFinishedRunPerTool()) — a stale,
 * superseded run's findings are excluded, so an analysis release package
 * is always internally consistent: every exported finding is evidence that
 * actually backs the exported labels. This is a narrower scope than the
 * public /analysis-results page (batch 4), which intentionally shows every
 * finding ever recorded, including from a superseded run, for open browsing.
 */
class ConsensusDatasetExportService
{
    public function __construct(private readonly AgreementRecordService $agreementRecords)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function consensusLabelRows(Dataset $dataset, string $taxonomy = 'swc'): array
    {
        $categoryNames = TaxonomyMapping::query()
            ->where('taxonomy', $taxonomy)
            ->orderBy('id')
            ->pluck('category_name', 'category_code');

        return DB::table('consensus_labels')
            ->join('contracts', 'contracts.id', '=', 'consensus_labels.contract_id')
            ->leftJoin('agreement_records', function ($join) {
                $join->on('agreement_records.dataset_id', '=', 'consensus_labels.dataset_id')
                    ->on('agreement_records.contract_id', '=', 'consensus_labels.contract_id')
                    ->on('agreement_records.taxonomy', '=', 'consensus_labels.taxonomy')
                    ->on('agreement_records.category_code', '=', 'consensus_labels.category_code');
            })
            ->where('consensus_labels.dataset_id', $dataset->id)
            ->where('consensus_labels.taxonomy', $taxonomy)
            ->orderBy('contracts.address')
            ->orderBy('consensus_labels.category_code')
            ->select([
                'consensus_labels.dataset_id', 'contracts.address as contract_address', 'consensus_labels.taxonomy',
                'consensus_labels.category_code', 'consensus_labels.label', 'consensus_labels.severity',
                'consensus_labels.confidence_tier', 'consensus_labels.source', 'consensus_labels.rationale',
                'consensus_labels.finalized_at',
                'agreement_records.tools_positive', 'agreement_records.tools_negative',
                'agreement_records.group_a_positive', 'agreement_records.group_b_positive',
            ])
            ->get()
            ->map(fn ($row) => [
                'dataset_id' => $row->dataset_id,
                'contract_address' => $row->contract_address,
                'taxonomy' => $row->taxonomy,
                'category_code' => $row->category_code,
                'category_name' => $categoryNames[$row->category_code] ?? null,
                'label' => $row->label,
                'severity' => $row->severity,
                'confidence_tier' => $row->confidence_tier,
                'source' => $row->source,
                'tools_positive' => $row->tools_positive,
                'tools_negative' => $row->tools_negative,
                'group_a_position' => $row->group_a_positive,
                'group_b_position' => $row->group_b_positive,
                'rationale' => $row->rationale,
                'finalized_at' => $row->finalized_at,
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toolFindingRows(Dataset $dataset): array
    {
        $runIds = $this->agreementRecords->latestFinishedRunPerTool($dataset)->pluck('id');

        if ($runIds->isEmpty()) {
            return [];
        }

        return DB::table('tool_findings_raw')
            ->join('analysis_contract_runs', 'analysis_contract_runs.id', '=', 'tool_findings_raw.analysis_contract_run_id')
            ->join('contracts', 'contracts.id', '=', 'tool_findings_raw.contract_id')
            ->join('analysis_tools', 'analysis_tools.id', '=', 'tool_findings_raw.analysis_tool_id')
            ->whereIn('analysis_contract_runs.analysis_run_id', $runIds)
            ->orderBy('contracts.address')
            ->orderBy('analysis_tools.name')
            ->select([
                'contracts.address as contract_address', 'analysis_tools.name as tool',
                'tool_findings_raw.raw_category', 'tool_findings_raw.raw_severity', 'tool_findings_raw.raw_message',
                'tool_findings_raw.raw_confidence',
            ])
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function normalizedFindingRows(Dataset $dataset, string $taxonomy = 'swc'): array
    {
        $runIds = $this->agreementRecords->latestFinishedRunPerTool($dataset)->pluck('id');

        if ($runIds->isEmpty()) {
            return [];
        }

        return DB::table('normalized_findings')
            ->join('contracts', 'contracts.id', '=', 'normalized_findings.contract_id')
            ->join('analysis_tools', 'analysis_tools.id', '=', 'normalized_findings.analysis_tool_id')
            ->whereIn('normalized_findings.analysis_run_id', $runIds)
            ->where('normalized_findings.taxonomy', $taxonomy)
            ->orderBy('contracts.address')
            ->orderBy('analysis_tools.name')
            ->select([
                'contracts.address as contract_address', 'analysis_tools.name as tool',
                'normalized_findings.taxonomy', 'normalized_findings.category_code', 'normalized_findings.category_name',
                'normalized_findings.severity', 'normalized_findings.file_path', 'normalized_findings.line_start',
                'normalized_findings.line_end', 'normalized_findings.status',
            ])
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    public function toCsv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");

        if ($rows === []) {
            rewind($handle);
            $content = stream_get_contents($handle);
            fclose($handle);

            return $content;
        }

        fputcsv($handle, array_keys($rows[0]));

        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return $content;
    }
}
