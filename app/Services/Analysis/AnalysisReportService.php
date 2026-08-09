<?php

namespace App\Services\Analysis;

use App\Models\AgreementRecord;
use App\Models\AnalysisContractRun;
use App\Models\ConflictQueueItem;
use App\Models\ConsensusLabel;
use App\Models\Dataset;
use App\Models\ToolFindingRaw;
use App\Models\ToolValidationReport;
use Illuminate\Support\Facades\DB;

/**
 * Builds the four Phase 2 batch 6/7 research reports as plain,
 * JSON-serializable arrays — App\Services\Analysis\AnalysisReleaseService
 * writes each one to reports/*.json inside an analysis release package.
 * Never one Service per report format (see Phase 2 spec section 7.1: "لا
 * تنشئ Reports متعددة لكل صيغة") — every report here is data only; CSV/JSON
 * rendering of the underlying finding/label ROWS themselves (as opposed to
 * these aggregate reports) is App\Services\Analysis\
 * ConsensusDatasetExportService's job.
 */
class AnalysisReportService
{
    public function __construct(
        private readonly AgreementRecordService $agreementRecords,
        private readonly AgreementMetricService $agreementMetrics,
    ) {
    }

    /**
     * Tool Accuracy Report — never a claim of accuracy "on this dataset"
     * (Phase 1 datasets have no ground truth): the real, measured
     * Precision/Recall/F1 each tool used in this dataset's analysis
     * achieved on a benchmark, per taxonomy — see
     * App\Services\Analysis\ToolValidationMetricService, the sole producer
     * of these numbers.
     *
     * @return array<string, mixed>
     */
    public function toolAccuracyReport(Dataset $dataset): array
    {
        $toolIds = $this->agreementRecords->latestFinishedRunPerTool($dataset)->pluck('analysis_tool_id');

        $reports = ToolValidationReport::query()
            ->whereIn('analysis_tool_id', $toolIds)
            ->with(['tool', 'benchmarkDataset'])
            ->orderBy('analysis_tool_id')
            ->orderByDesc('generated_at')
            ->get()
            ->unique(fn (ToolValidationReport $report) => $report->analysis_tool_id.'|'.$report->taxonomy)
            ->values();

        return [
            'report_type' => 'tool_accuracy',
            'tools' => $reports->map(fn (ToolValidationReport $report) => [
                'tool' => $report->tool?->name,
                'tool_group' => $report->tool?->group_key,
                'benchmark' => $report->benchmarkDataset?->name,
                'taxonomy' => $report->taxonomy,
                'macro' => ['precision' => $report->macro_precision, 'recall' => $report->macro_recall, 'f1' => $report->macro_f1],
                'micro' => ['precision' => $report->micro_precision, 'recall' => $report->micro_recall, 'f1' => $report->micro_f1],
                'weighted' => $report->metrics['weighted'] ?? null,
                'per_category' => $report->metrics['per_category'] ?? [],
                'generated_at' => $report->generated_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * Disagreement Report — pairwise/group agreement, Cohen's/Fleiss'
     * kappa (App\Services\Analysis\AgreementMetricService), disagreement
     * counts by category and by tier, and the current Conflict Queue
     * breakdown.
     *
     * @return array<string, mixed>
     */
    public function disagreementReport(Dataset $dataset, string $taxonomy = 'swc'): array
    {
        $tierCounts = AgreementRecord::query()
            ->where('dataset_id', $dataset->id)->where('taxonomy', $taxonomy)
            ->select('agreement_tier', DB::raw('count(*) as total'))
            ->groupBy('agreement_tier')
            ->pluck('total', 'agreement_tier');

        $byCategory = AgreementRecord::query()
            ->where('dataset_id', $dataset->id)->where('taxonomy', $taxonomy)
            ->whereIn('agreement_tier', AgreementRecord::CONFLICT_TIERS)
            ->select('category_code', DB::raw('count(*) as total'))
            ->groupBy('category_code')
            ->orderByDesc('total')
            ->pluck('total', 'category_code');

        $queueCounts = ConflictQueueItem::query()
            ->whereHas('agreementRecord', fn ($query) => $query->where('dataset_id', $dataset->id)->where('taxonomy', $taxonomy))
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'report_type' => 'disagreement',
            'taxonomy' => $taxonomy,
            'pairwise_agreement' => $this->agreementMetrics->pairwiseAgreement($dataset, $taxonomy),
            'group_cohen_kappa' => $this->agreementMetrics->groupCohenKappa($dataset, $taxonomy),
            'fleiss_kappa' => $this->agreementMetrics->fleissKappa($dataset, $taxonomy),
            'tier_counts' => $tierCounts,
            'disagreement_by_category' => $byCategory,
            'conflict_queue_counts' => $queueCounts,
        ];
    }

    /**
     * Audit Execution Report — one row per tool's latest finished run
     * against this dataset (the same "latest run per tool" definition
     * App\Services\Analysis\AgreementRecordService itself uses, reused via
     * latestFinishedRunPerTool() rather than re-derived here).
     *
     * @return array<string, mixed>
     */
    public function auditExecutionReport(Dataset $dataset): array
    {
        $runs = $this->agreementRecords->latestFinishedRunPerTool($dataset);
        $tools = \App\Models\AnalysisTool::query()->whereIn('id', $runs->pluck('analysis_tool_id'))->get()->keyBy('id');

        $rows = $runs->map(function ($run) use ($tools) {
            $tool = $tools->get($run->analysis_tool_id);
            $durationStats = AnalysisContractRun::query()
                ->where('analysis_run_id', $run->id)
                ->whereNotNull('duration_ms')
                ->selectRaw('AVG(duration_ms) as avg_ms, SUM(duration_ms) as total_ms')
                ->first();

            $compilerIncompatible = AnalysisContractRun::query()
                ->where('analysis_run_id', $run->id)
                ->where('failure_category', AnalysisContractRun::FAILURE_COMPILER_INCOMPATIBLE)
                ->count();

            $rawFindingsTotal = ToolFindingRaw::query()
                ->whereHas('contractRun', fn ($query) => $query->where('analysis_run_id', $run->id))
                ->count();

            return [
                'tool' => $tool?->name,
                'tool_group' => $tool?->group_key,
                'tool_version' => $tool?->last_checked_version,
                'run_status' => $run->status,
                'contracts_total' => $run->contracts_total,
                'contracts_processed' => $run->contracts_processed,
                'contracts_succeeded' => $run->contracts_succeeded,
                'contracts_failed' => $run->contracts_failed,
                'contracts_skipped' => $run->contracts_processed - $run->contracts_succeeded - $run->contracts_failed,
                'compiler_incompatibilities' => $compilerIncompatible,
                'avg_duration_ms' => $durationStats?->avg_ms !== null ? (float) $durationStats->avg_ms : null,
                'total_duration_ms' => $durationStats?->total_ms !== null ? (int) $durationStats->total_ms : null,
                'raw_findings_total' => $rawFindingsTotal,
            ];
        })->values();

        return [
            'report_type' => 'audit_execution',
            'tools' => $rows->all(),
        ];
    }

    /**
     * Consensus Label Report — the final labeling outcome for this
     * dataset: how many positives/negatives/uncertain, by confidence tier,
     * how many came from an adjudicated (human) decision vs. an automatic
     * unanimous tier, and how many conflicts remain unresolved/deferred.
     *
     * @return array<string, mixed>
     */
    public function consensusLabelReport(Dataset $dataset, string $taxonomy = 'swc'): array
    {
        $labels = ConsensusLabel::query()->where('dataset_id', $dataset->id)->where('taxonomy', $taxonomy);

        $byLabel = (clone $labels)->select('label', DB::raw('count(*) as total'))->groupBy('label')->pluck('total', 'label');
        $byTier = (clone $labels)->select('confidence_tier', DB::raw('count(*) as total'))->groupBy('confidence_tier')->pluck('total', 'confidence_tier');
        $bySource = (clone $labels)->select('source', DB::raw('count(*) as total'))->groupBy('source')->pluck('total', 'source');

        $adjudicatedCount = (clone $labels)->whereIn('source', ConsensusLabel::MANUAL_SOURCES)->count();
        $automaticCount = (clone $labels)->where('source', ConsensusLabel::SOURCE_UNANIMOUS_TOOLS)->count();

        $queueCounts = ConflictQueueItem::query()
            ->whereHas('agreementRecord', fn ($query) => $query->where('dataset_id', $dataset->id)->where('taxonomy', $taxonomy))
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'report_type' => 'consensus_label',
            'taxonomy' => $taxonomy,
            'total_labels' => (clone $labels)->count(),
            'by_label' => $byLabel,
            'by_confidence_tier' => $byTier,
            'by_source' => $bySource,
            'adjudicated_count' => $adjudicatedCount,
            'automatic_count' => $automaticCount,
            'unresolved_count' => ($queueCounts[ConflictQueueItem::STATUS_OPEN] ?? 0)
                + ($queueCounts[ConflictQueueItem::STATUS_ASSIGNED] ?? 0)
                + ($queueCounts[ConflictQueueItem::STATUS_IN_REVIEW] ?? 0),
            'deferred_count' => $queueCounts[ConflictQueueItem::STATUS_DEFERRED] ?? 0,
        ];
    }
}
