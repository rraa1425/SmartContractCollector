<?php

namespace App\Services\Analysis;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\BenchmarkLabel;
use App\Models\ToolFindingRaw;
use App\Models\ToolValidationReport;
use RuntimeException;

/**
 * Computes real Precision/Recall/F1 for one tool on one benchmark run,
 * against the benchmark's own ground truth (App\Models\BenchmarkLabel) —
 * never a claim about the tool "in general". A division by zero (e.g. a
 * category with no predicted positives) always yields null, never a
 * misleading 0.
 *
 * Comparison basis (documented, scoped decision — see docs/PROGRESS_LOG.md's
 * Phase 2 batch 2 entry): a tool's raw finding "counts" for a benchmark
 * category_code when its raw_category matches that code case-insensitively.
 * Full taxonomy_mappings-based normalization (Phase 2 batch 4) is a later,
 * more accurate pipeline for cross-tool agreement — this service
 * deliberately does not depend on it, since measuring a tool's *raw* output
 * against ground truth is exactly what benchmark validation is for, and
 * some tools (e.g. Mythril) already emit SWC IDs directly as their raw
 * category.
 *
 * Only contracts whose analysis_contract_runs row succeeded are included —
 * a tool that failed/timed out on a contract contributes no evidence
 * either way for that contract (never counted as a true/false negative).
 */
class ToolValidationMetricService
{
    public function compute(AnalysisRun $run): ToolValidationReport
    {
        if ($run->benchmark_dataset_id === null) {
            throw new RuntimeException('ToolValidationMetricService::compute() requires a benchmark-targeted AnalysisRun.');
        }

        $taxonomy = $run->benchmarkDataset->taxonomy;

        $succeededContractIds = AnalysisContractRun::query()
            ->where('analysis_run_id', $run->id)
            ->where('status', AnalysisContractRun::STATUS_SUCCEEDED)
            ->pluck('benchmark_contract_id')
            ->filter()
            ->values();

        $labels = BenchmarkLabel::query()
            ->whereIn('benchmark_contract_id', $succeededContractIds)
            ->where('taxonomy', $taxonomy)
            ->get();

        $foundByContractCategory = $this->foundByContractCategory($run);

        $categories = $labels->pluck('category_code')->unique()->sort()->values();

        $perCategory = [];
        $totals = ['tp' => 0, 'fp' => 0, 'fn' => 0, 'tn' => 0];
        $precisions = [];
        $recalls = [];
        $f1s = [];
        $supports = [];

        foreach ($categories as $categoryCode) {
            $counts = $this->confusionCounts($labels, $categoryCode, $foundByContractCategory);
            $metrics = $this->precisionRecallF1($counts);

            $perCategory[$categoryCode] = array_merge($counts, $metrics);

            foreach (['tp', 'fp', 'fn', 'tn'] as $key) {
                $totals[$key] += $counts[$key];
            }

            if ($metrics['precision'] !== null) {
                $precisions[] = $metrics['precision'];
            }

            if ($metrics['recall'] !== null) {
                $recalls[] = $metrics['recall'];
            }

            if ($metrics['f1'] !== null) {
                $f1s[] = $metrics['f1'];
            }

            $supports[$categoryCode] = $metrics['support'];
        }

        $macro = [
            'precision' => $this->average($precisions),
            'recall' => $this->average($recalls),
            'f1' => $this->average($f1s),
        ];

        $micro = $this->precisionRecallF1($totals);
        unset($micro['support']);

        $weighted = $this->weightedAverage($perCategory, $supports);

        $metrics = [
            'per_category' => $perCategory,
            'overall' => ['macro' => $macro, 'micro' => $micro, 'weighted' => $weighted],
            'config_snapshot' => [
                'comparison_basis' => 'raw_category_exact_match_case_insensitive',
                'taxonomy' => $taxonomy,
                'succeeded_contracts_considered' => $succeededContractIds->count(),
            ],
        ];

        return ToolValidationReport::create([
            'analysis_run_id' => $run->id,
            'benchmark_dataset_id' => $run->benchmark_dataset_id,
            'analysis_tool_id' => $run->analysis_tool_id,
            'taxonomy' => $taxonomy,
            'metrics' => $metrics,
            'macro_precision' => $macro['precision'],
            'macro_recall' => $macro['recall'],
            'macro_f1' => $macro['f1'],
            'micro_precision' => $micro['precision'],
            'micro_recall' => $micro['recall'],
            'micro_f1' => $micro['f1'],
            'generated_at' => now(),
        ]);
    }

    /**
     * @return array<int, array<string, true>> [benchmark_contract_id => [UPPER(category_code) => true]]
     */
    private function foundByContractCategory(AnalysisRun $run): array
    {
        $found = [];

        ToolFindingRaw::query()
            ->whereHas('contractRun', fn ($query) => $query->where('analysis_run_id', $run->id))
            ->where('analysis_tool_id', $run->analysis_tool_id)
            ->whereNotNull('benchmark_contract_id')
            ->whereNotNull('raw_category')
            ->select(['benchmark_contract_id', 'raw_category'])
            ->chunk(1000, function ($rows) use (&$found) {
                foreach ($rows as $row) {
                    $found[$row->benchmark_contract_id][strtoupper(trim($row->raw_category))] = true;
                }
            });

        return $found;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, BenchmarkLabel>  $labels
     * @param  array<int, array<string, true>>  $foundByContractCategory
     * @return array{tp: int, fp: int, fn: int, tn: int}
     */
    private function confusionCounts($labels, string $categoryCode, array $foundByContractCategory): array
    {
        $upperCode = strtoupper(trim($categoryCode));
        $tp = $fp = $fn = $tn = 0;
        $seenContracts = [];

        foreach ($labels->where('category_code', $categoryCode) as $label) {
            if (isset($seenContracts[$label->benchmark_contract_id])) {
                continue;
            }

            $seenContracts[$label->benchmark_contract_id] = true;

            $predicted = $foundByContractCategory[$label->benchmark_contract_id][$upperCode] ?? false;
            $actual = (bool) $label->is_positive;

            match (true) {
                $actual && $predicted => $tp++,
                $actual && ! $predicted => $fn++,
                ! $actual && $predicted => $fp++,
                default => $tn++,
            };
        }

        return ['tp' => $tp, 'fp' => $fp, 'fn' => $fn, 'tn' => $tn];
    }

    /**
     * @param  array{tp: int, fp: int, fn: int, tn: int}  $counts
     * @return array{precision: ?float, recall: ?float, f1: ?float, support: int}
     */
    private function precisionRecallF1(array $counts): array
    {
        ['tp' => $tp, 'fp' => $fp, 'fn' => $fn] = $counts;

        $precision = ($tp + $fp) > 0 ? $tp / ($tp + $fp) : null;
        $recall = ($tp + $fn) > 0 ? $tp / ($tp + $fn) : null;
        $f1 = ($precision !== null && $recall !== null && ($precision + $recall) > 0)
            ? 2 * $precision * $recall / ($precision + $recall)
            : null;

        return ['precision' => $precision, 'recall' => $recall, 'f1' => $f1, 'support' => $tp + $fn];
    }

    /**
     * @param  list<float>  $values
     */
    private function average(array $values): ?float
    {
        return $values !== [] ? array_sum($values) / count($values) : null;
    }

    /**
     * Support-weighted average across categories that have a defined
     * metric — a category with zero support never contributes (and never
     * divides by zero).
     *
     * @param  array<string, array<string, mixed>>  $perCategory
     * @param  array<string, int>  $supports
     * @return array{precision: ?float, recall: ?float, f1: ?float}
     */
    private function weightedAverage(array $perCategory, array $supports): array
    {
        $totalSupport = array_sum($supports);

        if ($totalSupport <= 0) {
            return ['precision' => null, 'recall' => null, 'f1' => null];
        }

        $weighted = ['precision' => 0.0, 'recall' => 0.0, 'f1' => 0.0];

        foreach ($perCategory as $categoryCode => $metric) {
            $weight = ($supports[$categoryCode] ?? 0) / $totalSupport;

            foreach (['precision', 'recall', 'f1'] as $key) {
                $weighted[$key] += ($metric[$key] ?? 0) * $weight;
            }
        }

        return $weighted;
    }
}
