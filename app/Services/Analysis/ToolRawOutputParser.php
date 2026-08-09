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

    private function stringOrNull(mixed $value): ?string
    {
        if ($value === null || (! is_string($value) && ! is_numeric($value))) {
            return null;
        }

        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }
}
