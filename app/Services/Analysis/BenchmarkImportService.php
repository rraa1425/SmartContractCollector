<?php

namespace App\Services\Analysis;

use App\Exceptions\Analysis\BenchmarkImportException;
use App\Models\BenchmarkContract;
use App\Models\BenchmarkDataset;
use App\Models\BenchmarkLabel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Imports a benchmark dataset from a local ZIP only — never downloaded
 * automatically. Expects, at the ZIP root:
 *
 *   benchmark_manifest.json  — {key, name, source_name, source_url?,
 *                                taxonomy, version?, license?, metadata?,
 *                                contracts: [{external_id, path,
 *                                address?, contract_name?,
 *                                compiler_version?, metadata?}, ...]}
 *   labels.json              — [{external_id, taxonomy, category_code,
 *                                category_name, severity?, location?,
 *                                is_positive, source_reference?}, ...]
 *   <contract paths as referenced by manifest.contracts[].path>
 *
 * One importer, no per-source adapters — every benchmark is expected to
 * already be in this one internal format (see docs/PROGRESS_LOG.md's
 * Phase 2 batch 2 entry for why per-source parsers were ruled out).
 */
class BenchmarkImportService
{
    public function importFromZip(string $zipPath): BenchmarkDataset
    {
        $zip = new ZipArchive();

        if ($zip->open($zipPath) !== true) {
            throw new BenchmarkImportException(__('app.benchmark_import_error_invalid_zip'));
        }

        $this->assertSafeEntries($zip);

        $stagingDir = storage_path('app/analysis/benchmarks/tmp/'.bin2hex(random_bytes(8)));
        File::ensureDirectoryExists($stagingDir);

        try {
            $zip->extractTo($stagingDir);
            $zip->close();

            return $this->importFromDirectory($stagingDir);
        } finally {
            if (is_dir($stagingDir)) {
                File::deleteDirectory($stagingDir);
            }
        }
    }

    /**
     * Rejects the archive outright (before any extraction) if it exceeds
     * the configured entry-count limit, or if any entry name is an
     * absolute path, a Windows drive-letter path, or contains a ".."
     * traversal segment.
     */
    private function assertSafeEntries(ZipArchive $zip): void
    {
        if ($zip->numFiles > (int) config('analysis.benchmark_max_zip_entries')) {
            throw new BenchmarkImportException(__('app.benchmark_import_error_too_many_entries'));
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);

            if ($name === false) {
                continue;
            }

            $normalized = str_replace('\\', '/', $name);

            if (
                str_contains($normalized, '..')
                || str_starts_with($normalized, '/')
                || preg_match('#^[a-zA-Z]:#', $normalized) === 1
            ) {
                throw new BenchmarkImportException(__('app.benchmark_import_error_unsafe_path'));
            }
        }
    }

    private function importFromDirectory(string $dir): BenchmarkDataset
    {
        $manifest = $this->readManifest($dir);
        $labels = $this->readLabels($dir);

        if (BenchmarkDataset::query()->where('key', $manifest['key'])->exists()) {
            throw new BenchmarkImportException(__('app.benchmark_import_error_duplicate_key'));
        }

        return DB::transaction(function () use ($manifest, $labels, $dir) {
            $dataset = BenchmarkDataset::create([
                'key' => $manifest['key'],
                'name' => $manifest['name'],
                'source_name' => $manifest['source_name'],
                'source_url' => $manifest['source_url'] ?? null,
                'taxonomy' => $manifest['taxonomy'],
                'version' => $manifest['version'] ?? null,
                'license' => $manifest['license'] ?? null,
                'status' => BenchmarkDataset::STATUS_READY,
                'metadata' => $manifest['metadata'] ?? null,
            ]);

            $this->importContracts($dataset, $manifest['contracts'], $labels, $dir);

            return $dataset->fresh();
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(string $dir): array
    {
        $path = $dir.'/benchmark_manifest.json';

        if (! is_file($path)) {
            throw new BenchmarkImportException(__('app.benchmark_import_error_missing_manifest'));
        }

        $manifest = json_decode((string) File::get($path), true);

        if (! is_array($manifest)) {
            throw new BenchmarkImportException(__('app.benchmark_import_error_invalid_manifest'));
        }

        foreach (['key', 'name', 'source_name', 'taxonomy'] as $required) {
            if (empty($manifest[$required]) || ! is_string($manifest[$required])) {
                throw new BenchmarkImportException(__('app.benchmark_import_error_invalid_manifest'));
            }
        }

        if (! in_array($manifest['taxonomy'], BenchmarkDataset::TAXONOMIES, true)) {
            throw new BenchmarkImportException(__('app.benchmark_import_error_invalid_taxonomy'));
        }

        if (! is_array($manifest['contracts'] ?? null) || $manifest['contracts'] === []) {
            throw new BenchmarkImportException(__('app.benchmark_import_error_no_contracts'));
        }

        $seenExternalIds = [];

        foreach ($manifest['contracts'] as $entry) {
            if (! is_array($entry) || empty($entry['external_id']) || empty($entry['path'])) {
                throw new BenchmarkImportException(__('app.benchmark_import_error_invalid_manifest'));
            }

            if (isset($seenExternalIds[$entry['external_id']])) {
                throw new BenchmarkImportException(__('app.benchmark_import_error_duplicate_external_id', ['id' => $entry['external_id']]));
            }

            $seenExternalIds[$entry['external_id']] = true;
        }

        return $manifest;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readLabels(string $dir): array
    {
        $path = $dir.'/labels.json';

        if (! is_file($path)) {
            return [];
        }

        $labels = json_decode((string) File::get($path), true);

        if (! is_array($labels)) {
            throw new BenchmarkImportException(__('app.benchmark_import_error_invalid_labels'));
        }

        return $labels;
    }

    /**
     * @param  list<array<string, mixed>>  $contracts
     * @param  list<array<string, mixed>>  $labels
     */
    private function importContracts(BenchmarkDataset $dataset, array $contracts, array $labels, string $stagingDir): void
    {
        $permanentBase = storage_path('app/analysis/benchmarks/'.$dataset->id.'/contracts');
        $created = 0;

        foreach ($contracts as $entry) {
            $externalId = (string) $entry['external_id'];
            $relativeSourceDir = ltrim(str_replace('\\', '/', (string) $entry['path']), '/');
            $sourceDir = $stagingDir.'/'.$relativeSourceDir;

            if (! is_dir($sourceDir) || collect(File::allFiles($sourceDir))->filter(fn ($f) => $f->getExtension() === 'sol')->isEmpty()) {
                throw new BenchmarkImportException(__('app.benchmark_import_error_missing_source', ['id' => $externalId]));
            }

            $destDir = $permanentBase.'/'.$externalId;
            File::ensureDirectoryExists($destDir);
            File::copyDirectory($sourceDir, $destDir);

            $benchmarkContract = BenchmarkContract::create([
                'benchmark_dataset_id' => $dataset->id,
                'external_id' => $externalId,
                'address' => $entry['address'] ?? null,
                'contract_name' => $entry['contract_name'] ?? null,
                'source_path' => 'analysis/benchmarks/'.$dataset->id.'/contracts/'.$externalId,
                'compiler_version' => $entry['compiler_version'] ?? null,
                'metadata' => $entry['metadata'] ?? null,
            ]);

            $created++;

            $this->importLabelsFor($benchmarkContract, $externalId, $dataset->taxonomy, $labels);
        }

        $dataset->update(['contracts_count' => $created]);
    }

    /**
     * @param  list<array<string, mixed>>  $labels
     */
    private function importLabelsFor(BenchmarkContract $contract, string $externalId, string $datasetTaxonomy, array $labels): void
    {
        foreach ($labels as $label) {
            if (! is_array($label) || ($label['external_id'] ?? null) !== $externalId) {
                continue;
            }

            if (! $this->isValidLabel($label, $datasetTaxonomy)) {
                // An individual malformed/mismatched-taxonomy label is
                // skipped, never fatal to the rest of the import.
                continue;
            }

            BenchmarkLabel::create([
                'benchmark_contract_id' => $contract->id,
                'taxonomy' => $label['taxonomy'],
                'category_code' => $label['category_code'],
                'category_name' => $label['category_name'],
                'severity' => $label['severity'] ?? null,
                'location' => $label['location'] ?? null,
                'is_positive' => (bool) $label['is_positive'],
                'source_reference' => $label['source_reference'] ?? null,
            ]);
        }
    }

    private function isValidLabel(array $label, string $datasetTaxonomy): bool
    {
        return isset($label['taxonomy'], $label['category_code'], $label['category_name'], $label['is_positive'])
            && $label['taxonomy'] === $datasetTaxonomy
            && is_string($label['category_code'])
            && is_string($label['category_name']);
    }
}
