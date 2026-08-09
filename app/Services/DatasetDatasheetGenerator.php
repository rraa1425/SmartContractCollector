<?php

namespace App\Services;

use App\Models\Dataset;

/**
 * Generates a Markdown "Datasheet for Dataset" (Gebru et al.-style
 * documentation) for one Dataset — Markdown only, generated fresh on every
 * call from the database (no per-dataset caching; see the class-level note
 * in the UI section on why "Datasheet دينامية" is never stored as multiple
 * copies). Only Phase 1 (App\Services\DatasetSchemaService,
 * App\Services\QualityReportService, App\Services\VerificationReportService,
 * App\Services\DatasetFingerprintService) is described — no claim about
 * security analysis, consensus vulnerability labels, or any Phase 2
 * capability is ever made here, because none of that exists yet.
 */
class DatasetDatasheetGenerator
{
    public function __construct(
        private readonly DatasetSchemaService $schema,
        private readonly QualityReportService $qualityReports,
        private readonly VerificationReportService $verification,
        private readonly DatasetFingerprintService $fingerprint,
    ) {
    }

    public function generate(Dataset $dataset): string
    {
        $quality = $this->qualityReports->read($dataset);
        $verificationSummary = $this->verification->summarize($dataset->id);
        $fingerprint = $this->fingerprint->calculate($dataset);

        $sections = [
            $this->summarySection($dataset, $quality),
            $this->motivationSection(),
            $this->compositionSection($quality),
            $this->collectionProcessSection($dataset),
            $this->filteringSection(),
            $this->deduplicationSection($quality),
            $this->categoriesSection($quality),
            $this->schemaSection(),
            $this->missingValuesSection($quality),
            $this->qualityChecksSection($quality),
            $this->verificationStatusSection($verificationSummary),
            $this->intendedUsesSection(),
            $this->outOfScopeSection(),
            $this->limitationsSection(),
            $this->ethicalSection(),
            $this->maintenanceSection(),
            $this->versionFingerprintSection($dataset, $fingerprint),
            $this->licenseSection(),
            $this->attributionSection(),
        ];

        return implode("\n\n", $sections)."\n";
    }

    private function summarySection(Dataset $dataset, array $quality): string
    {
        return "## 1. Dataset Summary\n\n"
            ."- **Name:** {$dataset->name}\n"
            ."- **Network:** ".($dataset->network ?? 'n/a')."\n"
            ."- **Status:** {$dataset->status}\n"
            ."- **Total contracts:** {$quality['contracts']['total']}\n"
            .'- **Completed at (UTC):** '.(optional($dataset->completed_at)->toIso8601String() ?? 'n/a');
    }

    private function motivationSection(): string
    {
        return "## 2. Motivation\n\n"
            .'This dataset was built as the Phase 1 deliverable of a university project (see docs/PROJECT_PLAN.md): '
            .'a reproducible, documented collection of verified Ethereum smart contracts spanning several functional '
            .'categories, for research and educational use — not a security research or vulnerability-detection dataset.';
    }

    private function compositionSection(array $quality): string
    {
        $c = $quality['contracts'];

        return "## 3. Composition\n\n"
            ."- Total contracts: {$c['total']}\n"
            ."- Ready (passed verification): {$c['ready']}\n"
            ."- Needs review: {$c['needs_review']}\n"
            ."- Rejected during collection: {$c['rejected']}\n"
            ."- Duplicates removed: {$c['duplicates_removed']}\n\n"
            .'Each contract instance is one verified, deployed Ethereum smart contract: its Solidity source, ABI, '
            .'deployed bytecode, and the metadata fields listed in Section 8.';
    }

    private function collectionProcessSection(Dataset $dataset): string
    {
        return "## 4. Data Collection Process\n\n"
            .'Contracts were collected from the Etherscan API (V2, chainid=1, Ethereum Mainnet) by '
            .'`collector/collect_etherscan.py`, run as a background job from this application (see '
            .'`App\\Jobs\\RunCollectorJob`). The collector scans blocks backwards from a starting point '
            .'(continue / restart / custom — see `App\\Services\\CollectorStartPointService`), reads each verified '
            .'contract\'s source, ABI, and bytecode from Etherscan, and accepts it only if the compiler is recognized '
            .'solc within a configured version range and the ABI/bytecode are present and well-formed. The pipeline is '
            .'reproducible: the same starting block and Etherscan responses yield the same accepted set, and every run '
            ."is driven by the collector's `--output`/`--count`/`--resume` arguments rather than hardcoded state.\n\n"
            .'- **Network:** '.($dataset->network ?? 'n/a')."\n"
            .'- **Requested target count:** '.($dataset->target_count ?? 'n/a');
    }

    private function filteringSection(): string
    {
        return "## 5. Filtering\n\n"
            .'A contract is accepted only if: it has a non-empty verified source, its compiler is solc within the '
            .'configured version range, its ABI parses as a non-empty JSON array, and its deployed bytecode is a '
            .'well-formed non-empty hex string. Contracts failing any of these checks are never written to the dataset.';
    }

    private function deduplicationSection(array $quality): string
    {
        return "## 6. Deduplication\n\n"
            .'Contracts are deduplicated by contract address, by canonicalized source hash (SHA-256 over normalized '
            .'source files), and by canonicalized deployed-bytecode hash (SHA-256) — both within a single collection '
            .'run and, for a merged/multi-dataset export, across every previously-collected dataset (see '
            ."`App\\Services\\MergedExportService`).\n\n"
            .'- Duplicates removed in this dataset: '.$quality['contracts']['duplicates_removed'];
    }

    private function categoriesSection(array $quality): string
    {
        $lines = ["## 7. Contract Categories\n"];
        $lines[] = 'Every accepted contract is classified into exactly one of four categories '
            .'(`collector/collect_etherscan.py::classify_contract()`): **token**, **defi**, **nft**, **utility**.';
        $lines[] = '';

        $distribution = $quality['distributions']['category'] ?? [];

        if ($distribution === []) {
            $lines[] = '_No category data available for this dataset._';
        } else {
            foreach ($distribution as $category => $count) {
                $lines[] = "- {$category}: {$count}";
            }
        }

        return implode("\n", $lines);
    }

    private function schemaSection(): string
    {
        $lines = ["## 8. Schema\n"];
        $lines[] = 'Schema version: `'.$this->schema->version().'` (see `schema.json`, downloadable from this dataset\'s page).';
        $lines[] = '';
        $lines[] = '| Field | Type | Nullable | Source | Description |';
        $lines[] = '|---|---|---|---|---|';

        foreach ($this->schema->fields() as $field) {
            $nullable = $field['nullable'] ? 'yes' : 'no';
            $lines[] = "| `{$field['name']}` | {$field['type']} | {$nullable} | {$field['source']} | {$field['description']} |";
        }

        return implode("\n", $lines);
    }

    private function missingValuesSection(array $quality): string
    {
        $lines = ["## 9. Missing Values\n"];
        $lines[] = 'Count of contracts in this dataset missing each field (never fabricated — read directly from the database):';
        $lines[] = '';

        foreach ($quality['missing_values'] as $field => $count) {
            $lines[] = "- `{$field}`: {$count}";
        }

        return implode("\n", $lines);
    }

    private function qualityChecksSection(array $quality): string
    {
        $integrity = $quality['integrity'];

        return "## 10. Quality Checks\n\n"
            .'File integrity — registered vs. actually present on disk:'."\n\n"
            ."| Group | Registered | Present | Missing |\n"
            ."|---|---|---|---|\n"
            ."| Source files | {$integrity['source_files']['registered']} | {$integrity['source_files']['present']} | {$integrity['source_files']['missing']} |\n"
            ."| ABI files | {$integrity['abi_files']['registered']} | {$integrity['abi_files']['present']} | {$integrity['abi_files']['missing']} |\n"
            ."| Bytecode files | {$integrity['bytecode_files']['registered']} | {$integrity['bytecode_files']['present']} | {$integrity['bytecode_files']['missing']} |\n\n"
            .'No vulnerability-scanning or static-analysis tool has been run against this dataset — "quality" here means '
            .'completeness and internal consistency only.';
    }

    private function verificationStatusSection(array $verificationSummary): string
    {
        $status = $verificationSummary['status_label'] ?? 'n/a';

        return "## 11. Verification Status\n\n"
            ."- **Status:** {$status}\n"
            .'- **Record count checked:** '.($verificationSummary['record_count'] ?? 'n/a')."\n\n"
            .'This is `collect_etherscan.py`\'s own completeness/duplication verdict (address, source hash, and '
            .'bytecode hash uniqueness; required files present) — not a security audit, and not a claim that any '
            .'contract is free of vulnerabilities.';
    }

    private function intendedUsesSection(): string
    {
        return "## 12. Intended Uses\n\n"
            .'Academic and research use: studying the composition of verified Ethereum smart contracts, building '
            .'downstream datasets, teaching, and reproducibility studies of the collection pipeline itself.';
    }

    private function outOfScopeSection(): string
    {
        return "## 13. Out-of-Scope Uses\n\n"
            .'This dataset must not be used as a source of security guarantees for any contract in it, as a benchmark '
            .'of vulnerability-detection accuracy (no vulnerability labels — Phase 1 only), or as investment/financial '
            .'advice regarding any listed contract.';
    }

    private function limitationsSection(): string
    {
        return "## 14. Limitations\n\n"
            .'- License metadata reflects only what Etherscan itself reports; a contract with `license = Unknown` is '
            ."not necessarily unlicensed.\n"
            .'- Category classification is heuristic (keyword/ABI-signature based), not manually verified.'."\n"
            .'- No consensus/vulnerability labels exist in Phase 1 — none are claimed.'."\n"
            .'- Collection is bounded by Etherscan API availability and rate limits at collection time.'."\n"
            .'- Proxy metadata depends on Etherscan reporting and may be unavailable.'."\n"
            .'- An implementation address is not guaranteed for every proxy.';
    }

    private function ethicalSection(): string
    {
        return "## 15. Ethical and Legal Considerations\n\n"
            .'All data is drawn from Etherscan-verified, publicly deployed smart contracts on Ethereum Mainnet — '
            .'source code the contract deployer already chose to make public via verification. No private or '
            .'off-chain personal data is collected.';
    }

    private function maintenanceSection(): string
    {
        return "## 16. Maintenance\n\n"
            .'This datasheet is generated fresh from the live database on every view/download — it is never a stale, '
            .'hand-edited document. A permanent, versioned snapshot is only taken when this dataset is published as a '
            .'numbered Release (Phase 1 batch 4 — see Section 17).';
    }

    private function versionFingerprintSection(Dataset $dataset, string $fingerprint): string
    {
        return "## 17. Version and Fingerprint\n\n"
            ."- **Schema version:** {$this->schema->version()}\n"
            ."- **Dataset id:** {$dataset->id}\n"
            ."- **Content fingerprint (SHA-256):** `{$fingerprint}`\n\n"
            .'The fingerprint is computed over every contract\'s address, source hash, bytecode hash, compiler '
            .'version, license, creation transaction hash, creation block, and creator address — sorted deterministically '
            .'— so it changes if and only if the dataset\'s actual content changes (never on regeneration timestamp alone).';
    }

    private function licenseSection(): string
    {
        return "## 18. License\n\n"
            .'This dataset (the compiled collection, metadata, and generated documentation) is provided for research '
            .'and educational use. Each individual contract\'s own source code license is recorded in its `license` '
            .'field and remains governed by the terms its original author chose — compiling it into this dataset does '
            .'not change that license.';
    }

    private function attributionSection(): string
    {
        return "## 19. Attribution\n\n"
            .'Smart Contract Collector — a university project. Idea and implementation: رنا الجهني. Source data: the '
            .'Etherscan API (Ethereum Mainnet).';
    }
}
