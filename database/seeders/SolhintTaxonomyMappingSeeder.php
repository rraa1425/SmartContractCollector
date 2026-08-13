<?php

namespace Database\Seeders;

use App\Models\AnalysisTool;
use App\Models\TaxonomyMapping;
use Illuminate\Database\Seeder;

/**
 * Optional, conservative SWC mapping for a small subset of Solhint's own
 * security rule IDs — never run automatically (not registered in
 * DatabaseSeeder::run(); an admin runs it explicitly, e.g.
 * `php artisan db:seed --class=Database\\Seeders\\SolhintTaxonomyMappingSeeder`,
 * the same "no mapping is ever fabricated" model already documented on
 * database/migrations/2026_08_07_000000_create_taxonomy_mappings_table.php
 * and App\Services\Analysis\FindingNormalizationService — this project has
 * no pre-seeded taxonomy_mappings rows for any tool, Slither included; a
 * `raw_category` with no row here simply stays "unmapped", never guessed).
 *
 * Only rule IDs with a genuinely defensible, well-documented SWC
 * correspondence are listed — Solhint's many style/best-practice rules
 * (func-visibility, state-visibility, naming conventions, ...) are
 * deliberately left out, per this task's own instruction never to fabricate
 * an SWC category for a style-only finding; those findings still record
 * their real Solhint rule ID as category_code (see
 * FindingNormalizationService::buildRow()'s "unmapped" fallback), they are
 * simply never claimed to be a specific SWC weakness class.
 *
 * idempotent (firstOrCreate keyed on the table's own unique
 * (analysis_tool_id, raw_category, taxonomy) constraint) — safe to run more
 * than once, never duplicates or overwrites an admin's own prior edit to
 * one of these rows.
 */
class SolhintTaxonomyMappingSeeder extends Seeder
{
    /**
     * @var list<array{raw_category: string, category_code: string, category_name: string, default_severity: string}>
     */
    private const CONSERVATIVE_MAPPINGS = [
        [
            'raw_category' => 'reentrancy',
            'category_code' => 'SWC-107',
            'category_name' => 'Reentrancy',
            'default_severity' => 'high',
        ],
        [
            'raw_category' => 'avoid-tx-origin',
            'category_code' => 'SWC-115',
            'category_name' => 'Authorization through tx.origin',
            'default_severity' => 'medium',
        ],
        [
            'raw_category' => 'not-rely-on-time',
            'category_code' => 'SWC-116',
            'category_name' => 'Block values as a proxy for time',
            'default_severity' => 'low',
        ],
        [
            'raw_category' => 'not-rely-on-block-hash',
            'category_code' => 'SWC-120',
            'category_name' => 'Weak Sources of Randomness from Chain Attributes',
            'default_severity' => 'medium',
        ],
        [
            'raw_category' => 'check-send-result',
            'category_code' => 'SWC-104',
            'category_name' => 'Unchecked Call Return Value',
            'default_severity' => 'medium',
        ],
        [
            'raw_category' => 'compiler-version',
            'category_code' => 'SWC-102',
            'category_name' => 'Outdated Compiler Version',
            'default_severity' => 'low',
        ],
    ];

    public function run(): void
    {
        $tool = AnalysisTool::query()->where('key', 'solhint')->first();

        if ($tool === null) {
            // The catalogue is seeded by App\Services\Analysis\
            // AnalysisToolRegistry::ensureSeeded(), not by this class — if
            // that has never run yet, there is no analysis_tool_id to
            // attach these mappings to. Nothing to fabricate; simply skip.
            return;
        }

        foreach (self::CONSERVATIVE_MAPPINGS as $mapping) {
            TaxonomyMapping::query()->firstOrCreate(
                [
                    'analysis_tool_id' => $tool->id,
                    'raw_category' => $mapping['raw_category'],
                    'taxonomy' => 'swc',
                ],
                [
                    'category_code' => $mapping['category_code'],
                    'category_name' => $mapping['category_name'],
                    'default_severity' => $mapping['default_severity'],
                    'is_active' => true,
                ]
            );
        }
    }
}
