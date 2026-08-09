<?php

namespace App\Services\Analysis;

use App\Models\AnalysisTool;
use App\Models\ConsensusLabel;
use App\Models\Dataset;
use App\Models\NormalizedFinding;
use App\Services\DatasetFingerprintService;

/**
 * A deterministic SHA-256 identity of an analysis release's actual
 * content (Phase 2 spec section 7.4) — folds together: the Phase 1
 * dataset's own content fingerprint, the version of every tool whose
 * results are included, every normalized finding, every consensus label,
 * and the taxonomy mapping version. Deliberately excludes anything
 * administrative/environment-specific: generated_at, on-disk paths,
 * reviewer display names, UI timestamps — the same discipline
 * App\Services\DatasetFingerprintService already established for Phase 1.
 */
class AnalysisReleaseFingerprintService
{
    public function __construct(
        private readonly DatasetFingerprintService $datasetFingerprint,
        private readonly AgreementRecordService $agreementRecords,
    ) {
    }

    public function calculate(Dataset $dataset, string $taxonomy = 'swc'): string
    {
        $runs = $this->agreementRecords->latestFinishedRunPerTool($dataset);
        $runIds = $runs->pluck('id');

        $toolVersions = AnalysisTool::query()
            ->whereIn('id', $runs->pluck('analysis_tool_id'))
            ->orderBy('key')
            ->get(['key', 'last_checked_version'])
            ->map(fn (AnalysisTool $tool) => ['tool' => $tool->key, 'version' => $tool->last_checked_version])
            ->values()
            ->all();

        $normalizedFindings = [];

        if ($runIds->isNotEmpty()) {
            NormalizedFinding::query()
                ->whereIn('analysis_run_id', $runIds)
                ->where('taxonomy', $taxonomy)
                ->join('contracts', 'contracts.id', '=', 'normalized_findings.contract_id')
                ->orderBy('contracts.address')
                ->orderBy('normalized_findings.category_code')
                ->select(['contracts.address as contract_address', 'normalized_findings.*'])
                ->chunk(500, function ($rows) use (&$normalizedFindings) {
                    foreach ($rows as $row) {
                        $normalizedFindings[] = [
                            'contract_address' => strtolower((string) $row->contract_address),
                            'category_code' => $row->category_code,
                            'severity' => $row->severity,
                            'file_path' => $row->file_path,
                            'line_start' => $row->line_start,
                            'line_end' => $row->line_end,
                        ];
                    }
                });
        }

        $consensusLabels = [];

        ConsensusLabel::query()
            ->where('consensus_labels.dataset_id', $dataset->id)
            ->where('consensus_labels.taxonomy', $taxonomy)
            ->join('contracts', 'contracts.id', '=', 'consensus_labels.contract_id')
            ->orderBy('contracts.address')
            ->orderBy('consensus_labels.category_code')
            ->select(['contracts.address as contract_address', 'consensus_labels.*'])
            ->chunk(500, function ($rows) use (&$consensusLabels) {
                foreach ($rows as $row) {
                    $consensusLabels[] = [
                        'contract_address' => strtolower((string) $row->contract_address),
                        'category_code' => $row->category_code,
                        'label' => $row->label,
                        'severity' => $row->severity,
                        'confidence_tier' => $row->confidence_tier,
                        'source' => $row->source,
                    ];
                }
            });

        $composite = [
            'dataset_fingerprint_sha256' => $this->datasetFingerprint->calculate($dataset),
            'taxonomy' => $taxonomy,
            'taxonomy_version' => config('analysis.taxonomy_version'),
            'tool_versions' => $toolVersions,
            'normalized_findings' => $normalizedFindings,
            'consensus_labels' => $consensusLabels,
        ];

        return hash('sha256', (string) json_encode($composite));
    }
}
