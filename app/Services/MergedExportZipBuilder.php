<?php

namespace App\Services;

use App\Support\DatasetStoragePath;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use RuntimeException;
use ZipArchive;

/**
 * Builds the merged_export_*.zip archive: merged/deduplicated dataset.csv
 * and dataset.json, export_manifest.json, verification_summary.json, and a
 * contracts/ folder containing only the kept contracts' files — never a
 * whole-dataset directory copy (mirrors App\Services\ExportService::
 * buildZipFile()'s existing allow-list approach, extended across several
 * datasets). cache/, state.json, the source ZIP, and any other file that
 * might exist in a dataset's output folder are never referenced anywhere
 * in this class, so they cannot end up in the archive.
 *
 * The temp file is written under storage/app/exports/tmp/ (not the OS temp
 * dir — see the merged-export request's section 10) and is always the
 * caller's responsibility to stream back and delete
 * (response()->download(...)->deleteFileAfterSend(true)); `php artisan
 * exports:cleanup` is the safety net for anything left behind by a request
 * that never finished.
 */
class MergedExportZipBuilder
{
    public function __construct(private readonly VerificationReportService $reports)
    {
    }

    /**
     * @param  Collection<int, \App\Models\Dataset>  $datasets
     * @param  array<string, mixed>  $plan
     * @return string  the temp file's full path
     */
    public function build(Collection $datasets, array $plan, \Generator $rows, string $policy): string
    {
        $tmpDir = storage_path('app/exports/tmp');
        File::ensureDirectoryExists($tmpDir);

        $tmpPath = tempnam($tmpDir, 'merged_export_');

        if ($tmpPath === false) {
            throw new RuntimeException('Could not allocate a temporary file for the merged export ZIP.');
        }

        $zip = new ZipArchive();

        if ($zip->open($tmpPath, ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpPath);
            throw new RuntimeException('Could not create the merged export ZIP archive.');
        }

        $csvHandle = fopen('php://temp', 'r+');
        fwrite($csvHandle, "\xEF\xBB\xBF");
        fputcsv($csvHandle, MergedExportService::CSV_COLUMNS);

        $jsonContracts = [];

        foreach ($rows as $row) {
            fputcsv($csvHandle, array_map(
                static fn (string $column) => $row[$column] ?? null,
                MergedExportService::CSV_COLUMNS
            ));

            $jsonRow = $row;
            unset($jsonRow['_zip_entry_dir']);
            $jsonContracts[] = $jsonRow;

            $this->addContractFiles($zip, (int) $row['source_dataset_id'], (string) $row['address'], (string) $row['_zip_entry_dir']);
        }

        rewind($csvHandle);
        $zip->addFromString('dataset.csv', stream_get_contents($csvHandle));
        fclose($csvHandle);

        $zip->addFromString('dataset.json', json_encode(
            $jsonContracts,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ));

        $zip->addFromString('export_manifest.json', json_encode(
            $this->manifest($datasets, $plan, $policy),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ));

        $zip->addFromString('verification_summary.json', json_encode(
            $this->verificationSummary($datasets),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ));

        $zip->close();

        return $tmpPath;
    }

    /**
     * Copies exactly one contract's files (contracts/{address}/** under its
     * source dataset's on-disk folder) into the archive at
     * contracts/{entryDir}/** — entryDir is the plain address normally, or
     * address__dataset_{id} for a kept address-conflict record, so two
     * different contracts sharing one address can never overwrite each
     * other's files in the archive. A dataset with no on-disk folder at all
     * (or no files for this specific address) simply contributes nothing —
     * never fatal, matching ExportService::buildZipFile()'s existing
     * behaviour for a dataset whose CSV/JSON data still lives safely in the
     * `contracts` table regardless of on-disk state.
     */
    private function addContractFiles(ZipArchive $zip, int $datasetId, string $address, string $entryDir): void
    {
        try {
            $datasetPath = DatasetStoragePath::forId($datasetId);
        } catch (RuntimeException) {
            return;
        }

        $sourcePath = $datasetPath.DIRECTORY_SEPARATOR.'contracts'.DIRECTORY_SEPARATOR.$address;

        if (! is_dir($sourcePath)) {
            return;
        }

        foreach (File::allFiles($sourcePath) as $file) {
            $absolute = $file->getPathname();
            $relative = 'contracts/'.$entryDir.'/'.str_replace('\\', '/', substr($absolute, strlen($sourcePath) + 1));

            if (str_contains($relative, '..')) {
                continue;
            }

            $zip->addFile($absolute, $relative);
        }
    }

    /**
     * @param  Collection<int, \App\Models\Dataset>  $datasets
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function manifest(Collection $datasets, array $plan, string $policy): array
    {
        return [
            'exported_at' => now()->toIso8601String(),
            'datasets' => $datasets->map(fn ($dataset) => [
                'id' => $dataset->id,
                'name' => $dataset->name,
            ])->values()->all(),
            'deduplication_policy' => $policy,
            'contracts_before_deduplication' => $plan['before_count'],
            'contracts_exported' => $plan['kept_count'],
            'duplicates_removed' => $plan['duplicates_removed'],
            'conflicts' => $plan['conflicts'],
        ];
    }

    /**
     * @param  Collection<int, \App\Models\Dataset>  $datasets
     * @return array<string, mixed>
     */
    private function verificationSummary(Collection $datasets): array
    {
        $readyCount = 0;
        $needsReviewCount = 0;
        $perDataset = [];
        $totalContracts = 0;

        foreach ($datasets as $dataset) {
            $summary = $this->reports->summarize($dataset->id);
            $isReady = $summary['status_key'] === VerificationReportService::STATUS_READY;
            $isReady ? $readyCount++ : $needsReviewCount++;
            $totalContracts += (int) $dataset->contracts_count;

            $perDataset[] = [
                'dataset_id' => $dataset->id,
                'dataset_name' => $dataset->name,
                'status_key' => $summary['status_key'],
                'contracts_count' => (int) $dataset->contracts_count,
            ];
        }

        return [
            'datasets_count' => $datasets->count(),
            'contracts_count' => $totalContracts,
            'ready_count' => $readyCount,
            'needs_review_count' => $needsReviewCount,
            'datasets' => $perDataset,
        ];
    }
}
