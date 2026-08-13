<?php

namespace App\Services\Analysis;

/**
 * Turns one tool's stdout into a list of raw finding rows
 * (App\Models\ToolFindingRaw) — no taxonomy mapping here (see Phase 2
 * batch 4's normalization pipeline for that). Expects a generic,
 * tool-agnostic JSON convention: a top-level JSON array of finding
 * objects, or {"findings": [...]}. Each object may carry id/category/
 * severity/message/location/confidence keys — every one optional, since a
 * malformed/partial entry is still recorded (raw_payload always keeps the
 * full original object) rather than dropped.
 *
 * Real tools (Slither, Mythril, ...) each have their own actual output
 * shape; per-tool adapters translating that shape into this same generic
 * convention are added incrementally as real tools are wired in (see
 * Phase 2 batch 4's docblock on why "one parser per tool, all converging
 * on one shape" is the intended pattern) — this class is the shared
 * "convert generic JSON into ToolFindingRaw rows" step every adapter
 * ultimately produces input for.
 */
class ToolRawOutputParser
{
    /**
     * @return list<array{raw_finding_key: ?string, raw_category: ?string, raw_severity: ?string, raw_message: ?string, raw_location: ?array, raw_confidence: ?string, raw_payload: array}>
     */
    public function parse(string $stdout): array
    {
        $decoded = json_decode($stdout, true);

        if (! is_array($decoded)) {
            return [];
        }

        $items = $decoded['findings'] ?? $decoded;

        if (! is_array($items) || ! array_is_list($items)) {
            return [];
        }

        $results = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $results[] = [
                'raw_finding_key' => $this->stringOrNull($item['id'] ?? null),
                'raw_category' => $this->stringOrNull($item['category'] ?? null),
                'raw_severity' => $this->stringOrNull($item['severity'] ?? null),
                'raw_message' => $this->stringOrNull($item['message'] ?? null),
                'raw_location' => is_array($item['location'] ?? null) ? $item['location'] : null,
                'raw_confidence' => $this->stringOrNull($item['confidence'] ?? null),
                'raw_payload' => $item,
            ];
        }

        return $results;
    }

    /**
     * Slither's own real JSON schema (`--json -`, see App\Services\
     * Analysis\AnalysisToolRegistry::additionalArguments()) —
     * `{"success": bool, "error": ?string, "results": {"detectors": [...]}}`
     * — entirely different from the generic flat-array convention self::
     * parse() expects, so it gets its own dedicated method rather than
     * forcing Slither's shape through the generic one (see this class's own
     * docblock: "one parser per tool, all converging on one shape"). This
     * is the one place in the whole application that understands Slither's
     * JSON structure — App\Jobs\Analysis\AnalyzeContractWithToolJob only
     * ever calls this method by tool key, never reads a Slither field
     * itself.
     *
     * Unlike self::parse(), this also reports Slither's own self-declared
     * success/failure: a clean process exit (guaranteed by `--fail-none`)
     * combined with `"success": false` still means the analysis itself
     * failed (e.g. the contract could not be compiled) and must never be
     * recorded as a successful zero-finding run.
     *
     * @return array{ok: bool, failureCategory: ?string, findings: list<array{raw_finding_key: ?string, raw_category: ?string, raw_severity: ?string, raw_message: ?string, raw_location: ?array, raw_confidence: ?string, raw_payload: array}>}
     */
    public function parseSlitherOutput(string $stdout): array
    {
        if ($this->looksTruncated($stdout)) {
            return ['ok' => false, 'failureCategory' => 'output_overflow', 'findings' => []];
        }

        $decoded = json_decode($stdout, true);

        if (! is_array($decoded)) {
            return ['ok' => false, 'failureCategory' => 'invalid_output', 'findings' => []];
        }

        $success = $decoded['success'] ?? null;

        if ($success !== true) {
            $errorText = is_string($decoded['error'] ?? null) ? $decoded['error'] : '';

            return ['ok' => false, 'failureCategory' => $this->classifySlitherError($errorText), 'findings' => []];
        }

        $detectors = $decoded['results']['detectors'] ?? [];

        if (! is_array($detectors)) {
            // "success": true but a malformed results.detectors shape —
            // still treated as a valid, findings-free success rather than a
            // failure: Slither itself reported no error.
            $detectors = [];
        }

        $findings = [];

        foreach ($detectors as $detector) {
            if (! is_array($detector)) {
                continue;
            }

            $findings[] = $this->normalizeDetector($detector);
        }

        return ['ok' => true, 'failureCategory' => null, 'findings' => $findings];
    }

    /**
     * @param  array<string, mixed>  $detector
     * @return array{raw_finding_key: ?string, raw_category: ?string, raw_severity: ?string, raw_message: ?string, raw_location: ?array, raw_confidence: ?string, raw_payload: array}
     */
    private function normalizeDetector(array $detector): array
    {
        $firstElement = is_array($detector['elements'] ?? null) ? ($detector['elements'][0] ?? null) : null;
        $sourceMapping = is_array($firstElement) ? ($firstElement['source_mapping'] ?? null) : null;

        $location = null;

        if (is_array($sourceMapping)) {
            $lines = is_array($sourceMapping['lines'] ?? null) ? array_values(array_filter($sourceMapping['lines'], 'is_int')) : [];

            $location = [
                'file_path' => $this->stringOrNull($sourceMapping['filename_relative'] ?? $sourceMapping['filename_short'] ?? null),
                'line' => $lines[0] ?? null,
                'lines' => $lines !== [] ? [$lines[0], $lines[count($lines) - 1]] : null,
                'function_name' => $this->stringOrNull($firstElement['name'] ?? null),
            ];
        }

        // Slither's own "id" is a stable content hash of the finding
        // (present on recent versions); when absent, a fingerprint is
        // derived later from the normalized fields anyway (see
        // App\Services\Analysis\FindingNormalizationService) — this raw key
        // is only ever a best-effort hint, never the sole source of
        // deduplication.
        return [
            'raw_finding_key' => $this->stringOrNull($detector['id'] ?? null),
            'raw_category' => $this->stringOrNull($detector['check'] ?? null),
            'raw_severity' => $this->stringOrNull($detector['impact'] ?? null),
            'raw_message' => $this->stringOrNull($detector['description'] ?? null),
            'raw_location' => $location,
            'raw_confidence' => $this->stringOrNull($detector['confidence'] ?? null),
            'raw_payload' => $detector,
        ];
    }

    /**
     * Best-effort classification of Slither's own free-text `error` field
     * into one of the project's existing, safe failure categories (see
     * App\Models\AnalysisContractRun) — the raw text itself is never stored
     * or shown to a user (see App\Jobs\Analysis\AnalyzeContractWithToolJob,
     * which only ever persists the returned category code).
     */
    private function classifySlitherError(string $errorText): string
    {
        $normalized = strtolower($errorText);

        if ($normalized === '') {
            return 'tool_error';
        }

        if (str_contains($normalized, 'solc') && (str_contains($normalized, 'not found') || str_contains($normalized, 'not installed') || str_contains($normalized, 'no such file'))) {
            return 'missing_compiler';
        }

        if (str_contains($normalized, 'compil')) {
            return 'compilation_failed';
        }

        return 'tool_error';
    }

    private function looksTruncated(string $stdout): bool
    {
        return str_ends_with($stdout, '...[truncated]');
    }

    private function stringOrNull(mixed $value): ?string
    {
        if ($value === null || (! is_string($value) && ! is_numeric($value))) {
            return null;
        }

        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }
}
