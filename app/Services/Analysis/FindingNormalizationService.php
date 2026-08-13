<?php

namespace App\Services\Analysis;

use App\Models\AnalysisRun;
use App\Models\NormalizedFinding;
use App\Models\TaxonomyMapping;
use App\Models\ToolFindingRaw;
use Illuminate\Support\Collection;

/**
 * The single shared place that turns tool_findings_raw rows into
 * NormalizedFinding rows: severity normalization, location extraction, the
 * fingerprint calculation, and the taxonomy_mappings lookup all live here
 * exactly once — no per-tool "adapter" repeats any of this (see the
 * class-level rule against duplicating these four concerns).
 *
 * Scoped to Phase 1 dataset contracts only (analysis_run.dataset_id !==
 * null) — a benchmark validation run is never normalized, since
 * App\Services\Analysis\ToolValidationMetricService already measures tools
 * directly against raw_category (a documented Phase 2 batch 2 decision;
 * normalizing benchmark findings too would need a second, parallel
 * consumer of this table for no real benefit).
 *
 * A raw finding whose (tool, raw_category) has no active taxonomy_mappings
 * row is never guessed at — it is still recorded (status=unmapped, with
 * the tool's own raw_category preserved verbatim as category_code) rather
 * than silently dropped, so unmapped coverage stays visible.
 */
class FindingNormalizationService
{
    private const DEFAULT_TAXONOMY = 'swc';

    /**
     * @var array<string, string>
     */
    private const SEVERITY_MAP = [
        'critical' => NormalizedFinding::SEVERITY_CRITICAL,
        'high' => NormalizedFinding::SEVERITY_HIGH,
        'medium' => NormalizedFinding::SEVERITY_MEDIUM,
        'moderate' => NormalizedFinding::SEVERITY_MEDIUM,
        'low' => NormalizedFinding::SEVERITY_LOW,
        'informational' => NormalizedFinding::SEVERITY_INFORMATIONAL,
        'informative' => NormalizedFinding::SEVERITY_INFORMATIONAL,
        'info' => NormalizedFinding::SEVERITY_INFORMATIONAL,
        'note' => NormalizedFinding::SEVERITY_INFORMATIONAL,
        'optimization' => NormalizedFinding::SEVERITY_INFORMATIONAL,
        // Solhint's own two real severities (see App\Services\Analysis\
        // ToolRawOutputParser::parseSolhintOutput()) — a linter has no finer
        // severity scale than "error"/"warning" to report, so this is a
        // deliberately conservative two-step mapping, not a claim that every
        // Solhint "error" is independently confirmed high-impact.
        'error' => NormalizedFinding::SEVERITY_HIGH,
        'warning' => NormalizedFinding::SEVERITY_MEDIUM,
    ];

    /**
     * Normalizes every raw finding belonging to $run's Phase 1 contracts.
     * Bulk (chunked) reads and bulk (chunked) inserts only — never one
     * query/insert per finding. insertOrIgnore() makes this safe to call
     * more than once for the same run (e.g. a retry) without duplicating
     * rows, thanks to the table's unique constraint.
     *
     * @return int number of normalized_findings rows written (best effort —
     *             a row skipped by insertOrIgnore() due to an existing
     *             duplicate is still counted, since it was processed)
     */
    public function normalizeForRun(AnalysisRun $run): int
    {
        if ($run->dataset_id === null) {
            return 0;
        }

        $written = 0;

        ToolFindingRaw::query()
            ->whereHas('contractRun', fn ($query) => $query->where('analysis_run_id', $run->id))
            ->whereNotNull('contract_id')
            ->chunkById(500, function (Collection $rawFindings) use ($run, &$written) {
                $mappingsByKey = $this->mappingsFor($rawFindings->pluck('analysis_tool_id')->unique());
                $now = now();
                $rows = [];

                foreach ($rawFindings as $raw) {
                    foreach ($this->buildRowsForRawFinding($raw, $run, $mappingsByKey) as $row) {
                        $rows[] = array_merge($row, ['created_at' => $now, 'updated_at' => $now]);
                    }
                }

                foreach (array_chunk($rows, 500) as $chunk) {
                    NormalizedFinding::query()->insertOrIgnore($chunk);
                    $written += count($chunk);
                }
            });

        return $written;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildRowsForRawFinding(ToolFindingRaw $raw, AnalysisRun $run, array $mappingsByKey): array
    {
        $key = $this->mappingKey($raw->analysis_tool_id, $raw->raw_category);
        $mappings = $mappingsByKey[$key] ?? [];

        if ($mappings === []) {
            return [$this->buildRow($raw, $run, null, self::DEFAULT_TAXONOMY)];
        }

        return array_map(fn (TaxonomyMapping $mapping) => $this->buildRow($raw, $run, $mapping, $mapping->taxonomy), $mappings);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRow(ToolFindingRaw $raw, AnalysisRun $run, ?TaxonomyMapping $mapping, string $taxonomy): array
    {
        $location = $this->extractLocation($raw->raw_location);
        $severity = $this->normalizeSeverity($raw->raw_severity, $mapping?->default_severity);

        $categoryCode = $mapping->category_code ?? (string) ($raw->raw_category ?? 'unknown');
        $categoryName = $mapping->category_name ?? (string) ($raw->raw_category ?? 'Unknown');

        $fingerprint = hash('sha256', implode('|', [
            $raw->contract_id,
            $raw->analysis_tool_id,
            $taxonomy,
            $categoryCode,
            $location['file_path'] ?? '',
            $location['line_start'] ?? '',
            $location['line_end'] ?? '',
        ]));

        return [
            'tool_finding_raw_id' => $raw->id,
            'analysis_run_id' => $run->id,
            'contract_id' => $raw->contract_id,
            'analysis_tool_id' => $raw->analysis_tool_id,
            'taxonomy' => $taxonomy,
            'category_code' => $categoryCode,
            'category_name' => $categoryName,
            'severity' => $severity,
            'confidence' => $raw->raw_confidence,
            'file_path' => $location['file_path'],
            'line_start' => $location['line_start'],
            'line_end' => $location['line_end'],
            'function_name' => $location['function_name'],
            'message' => (string) ($raw->raw_message ?? ''),
            'normalized_fingerprint' => $fingerprint,
            'status' => $mapping !== null ? NormalizedFinding::STATUS_MAPPED : NormalizedFinding::STATUS_UNMAPPED,
        ];
    }

    /**
     * One bulk query for every (tool, raw_category) mapping potentially
     * needed by the current chunk — never one query per finding.
     *
     * @param  Collection<int, int>  $toolIds
     * @return array<string, list<TaxonomyMapping>>
     */
    private function mappingsFor(Collection $toolIds): array
    {
        $grouped = [];

        TaxonomyMapping::query()
            ->whereIn('analysis_tool_id', $toolIds)
            ->where('is_active', true)
            ->get()
            ->each(function (TaxonomyMapping $mapping) use (&$grouped) {
                $grouped[$this->mappingKey($mapping->analysis_tool_id, $mapping->raw_category)][] = $mapping;
            });

        return $grouped;
    }

    private function mappingKey(int $toolId, ?string $rawCategory): string
    {
        return $toolId.'|'.strtolower(trim((string) $rawCategory));
    }

    /**
     * Generic key lookup across a few common shapes a tool's raw location
     * object might use — never assumes one specific tool's exact schema.
     *
     * @return array{file_path: ?string, line_start: ?int, line_end: ?int, function_name: ?string}
     */
    private function extractLocation(?array $rawLocation): array
    {
        if ($rawLocation === null) {
            return ['file_path' => null, 'line_start' => null, 'line_end' => null, 'function_name' => null];
        }

        $filePath = $rawLocation['file_path'] ?? $rawLocation['file'] ?? $rawLocation['path'] ?? null;
        $lineStart = $rawLocation['line_start'] ?? $rawLocation['line'] ?? ($rawLocation['lines'][0] ?? null);
        $lineEnd = $rawLocation['line_end'] ?? ($rawLocation['lines'][1] ?? $lineStart);
        $functionName = $rawLocation['function_name'] ?? $rawLocation['function'] ?? null;

        return [
            'file_path' => is_string($filePath) ? $filePath : null,
            'line_start' => is_numeric($lineStart) ? (int) $lineStart : null,
            'line_end' => is_numeric($lineEnd) ? (int) $lineEnd : null,
            'function_name' => is_string($functionName) ? $functionName : null,
        ];
    }

    /**
     * A raw severity is matched against a fixed, documented lookup table
     * only — a missing/unrecognized value falls back to the taxonomy
     * mapping's own default_severity (if any), then to "unknown". Severity
     * is never algorithmically escalated.
     */
    private function normalizeSeverity(?string $rawSeverity, ?string $mappingDefaultSeverity): string
    {
        $candidate = $rawSeverity ?? $mappingDefaultSeverity;

        if ($candidate === null) {
            return NormalizedFinding::SEVERITY_UNKNOWN;
        }

        return self::SEVERITY_MAP[strtolower(trim($candidate))] ?? NormalizedFinding::SEVERITY_UNKNOWN;
    }
}
