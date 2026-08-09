<?php

namespace App\Services;

use App\Exceptions\DatasetReleaseException;
use App\Models\Dataset;
use App\Models\DatasetRelease;
use App\Models\User;
use App\Support\DatasetStoragePath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Creates and builds a Dataset's numbered, checksummed release package.
 * Reuses existing services rather than building a third export system:
 * App\Services\ExportService (contracts.csv/contracts.json content),
 * App\Services\QualityReportService, App\Services\VerificationReportService,
 * App\Services\DatasetSchemaService, App\Services\DatasetDatasheetGenerator,
 * App\Services\DatasetFingerprintService. Downloading the finished package
 * is the Controller's job (streaming the file) — this service only ever
 * returns/stores a storage-relative path, never serves a response.
 */
class DatasetReleaseService
{
    private const SEMVER_PATTERN = '/^\d+\.\d+\.\d+$/';

    public function __construct(
        private readonly DatasetSchemaService $schema,
        private readonly DatasetFingerprintService $fingerprint,
        private readonly DatasetDatasheetGenerator $datasheets,
        private readonly QualityReportService $qualityReports,
        private readonly VerificationReportService $verification,
        private readonly ExportService $exports,
    ) {
    }

    /**
     * Validates the version, checks the dataset is currently exportable
     * (the same gate /export already enforces — never a looser rule for
     * releases), and creates a `draft` row with its fingerprint already
     * computed (fingerprinting is DB-only and cheap; the heavier file/ZIP
     * work happens in build(), dispatched separately — see
     * App\Jobs\BuildDatasetReleaseJob).
     */
    public function createDraft(Dataset $dataset, string $version, ?string $releaseNotes, ?User $user): DatasetRelease
    {
        $this->assertValidSemVer($version);

        if (! $this->exports->isExportable($dataset)) {
            throw new DatasetReleaseException(__('app.dataset_release_error_not_exportable'));
        }

        return DB::transaction(function () use ($dataset, $version, $releaseNotes, $user) {
            $exists = DatasetRelease::query()
                ->where('dataset_id', $dataset->id)
                ->where('version', $version)
                ->exists();

            if ($exists) {
                throw new DatasetReleaseException(__('app.dataset_release_error_duplicate_version'));
            }

            return DatasetRelease::create([
                'dataset_id' => $dataset->id,
                'version' => $version,
                'schema_version' => $this->schema->version(),
                'fingerprint_sha256' => $this->fingerprint->calculate($dataset),
                'status' => DatasetRelease::STATUS_DRAFT,
                'release_notes' => $releaseNotes,
                'contracts_count' => $dataset->contracts()->count(),
                'released_by' => $user?->id,
            ]);
        });
    }

    /**
     * Builds the full release package and finalizes the row. Never marks
     * the release `released` before: every package file is written, the
     * ZIP is created, its SHA-256 is computed, and a real test-open of the
     * finished ZIP succeeds. On any failure, status becomes `failed` (with
     * a safe generic message — real detail goes to the log only) and every
     * temporary file/directory is removed — no partial package is ever
     * left in the final `storage/app/releases` location.
     */
    public function build(DatasetRelease $release): void
    {
        $release->update(['status' => DatasetRelease::STATUS_BUILDING, 'failure_message' => null]);

        $dataset = $release->dataset;
        $stagingDir = storage_path('app/releases/tmp/release_'.$release->id.'_'.bin2hex(random_bytes(6)));
        $tmpZipPath = null;

        try {
            $folderName = 'dataset-release-v'.$release->version;
            $packageRoot = $stagingDir.'/'.$folderName;
            File::ensureDirectoryExists($packageRoot);

            $this->writePackageFiles($dataset, $release, $packageRoot);

            $finalDir = storage_path('app/releases');
            File::ensureDirectoryExists($finalDir);

            $finalFilename = sprintf('dataset_%d_v%s.zip', $dataset->id, $release->version);
            $finalPath = $finalDir.'/'.$finalFilename;
            $tmpZipPath = $finalDir.'/.tmp-'.bin2hex(random_bytes(6)).'.zip';

            $this->buildZip($packageRoot, $folderName, $tmpZipPath);

            if (! is_file($tmpZipPath)) {
                throw new RuntimeException('Release ZIP was not created.');
            }

            // Test-read before trusting the archive.
            $testZip = new ZipArchive();
            if ($testZip->open($tmpZipPath) !== true) {
                throw new RuntimeException('Release ZIP failed a test read.');
            }
            $testZip->close();

            $packageSha256 = hash_file('sha256', $tmpZipPath);

            if ($packageSha256 === false) {
                throw new RuntimeException('Could not hash the release ZIP.');
            }

            rename($tmpZipPath, $finalPath);
            $tmpZipPath = null;

            $release->update([
                'status' => DatasetRelease::STATUS_RELEASED,
                'package_path' => 'releases/'.$finalFilename,
                'package_sha256' => $packageSha256,
                'released_at' => now(),
            ]);
        } catch (Throwable $exception) {
            Log::error('DatasetReleaseService::build failed', [
                'release_id' => $release->id,
                'dataset_id' => $dataset->id,
                'error' => $exception->getMessage(),
            ]);

            $release->update([
                'status' => DatasetRelease::STATUS_FAILED,
                'failure_message' => __('app.dataset_release_build_failed_message'),
            ]);
        } finally {
            if (is_dir($stagingDir)) {
                File::deleteDirectory($stagingDir);
            }

            if ($tmpZipPath !== null && is_file($tmpZipPath)) {
                @unlink($tmpZipPath);
            }
        }
    }

    /**
     * Full filesystem path to a released package, or null if the release
     * has no package (not yet released, or failed). The Controller uses
     * this only to stream the file back — never returned to a view or
     * JSON payload.
     */
    public function packagePath(DatasetRelease $release): ?string
    {
        if ($release->package_path === null) {
            return null;
        }

        return storage_path('app/'.$release->package_path);
    }

    private function assertValidSemVer(string $version): void
    {
        if (preg_match(self::SEMVER_PATTERN, $version) !== 1) {
            throw new DatasetReleaseException(__('app.dataset_release_error_invalid_version'));
        }
    }

    private function writePackageFiles(Dataset $dataset, DatasetRelease $release, string $packageRoot): void
    {
        File::put($packageRoot.'/contracts.csv', $this->exports->buildCsvContent($dataset));
        File::put(
            $packageRoot.'/contracts.json',
            json_encode($this->exports->buildJsonPayload($dataset), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );

        $datasetPath = $this->resolveDatasetPath($dataset->id);

        if ($datasetPath !== null && is_dir($datasetPath.'/contracts')) {
            File::copyDirectory($datasetPath.'/contracts', $packageRoot.'/contracts');
        }

        File::put($packageRoot.'/datasheet.md', $this->datasheets->generate($dataset));

        File::put(
            $packageRoot.'/quality_report.json',
            json_encode($this->qualityReports->build($dataset), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );

        File::put(
            $packageRoot.'/verification_report.json',
            json_encode($this->verification->summarize($dataset->id), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );

        File::put(
            $packageRoot.'/schema.json',
            json_encode($this->schema->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );

        File::put($packageRoot.'/README.md', $this->readmeContent($dataset, $release));
        File::put($packageRoot.'/LICENSE', $this->licenseContent());

        // Manifest is written last, listing every file above by relative
        // path + checksum — it necessarily excludes itself (it does not
        // exist on disk yet when the file list below is built), which is
        // the only unavoidable exception to "checksum every file".
        File::put(
            $packageRoot.'/release_manifest.json',
            json_encode($this->buildManifest($dataset, $release, $packageRoot), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildManifest(Dataset $dataset, DatasetRelease $release, string $packageRoot): array
    {
        $now = now()->toIso8601String();
        $files = [];

        $entries = collect(File::allFiles($packageRoot))
            ->map(fn ($file) => str_replace('\\', '/', $file->getRelativePathname()))
            ->sort()
            ->values();

        foreach ($entries as $relative) {
            $absolute = $packageRoot.'/'.$relative;

            $files[] = [
                'relative_path' => $relative,
                'sha256' => hash_file('sha256', $absolute),
                'size_bytes' => filesize($absolute),
            ];
        }

        return [
            'manifest_version' => '1.0',
            'dataset_id' => $dataset->id,
            'dataset_name' => $dataset->name,
            'release_version' => $release->version,
            'schema_version' => $release->schema_version,
            'fingerprint_sha256' => $release->fingerprint_sha256,
            'contracts_count' => $release->contracts_count,
            'network' => $dataset->network,
            'generated_at_utc' => $now,
            'released_at_utc' => $now,
            'files' => $files,
        ];
    }

    private function readmeContent(Dataset $dataset, DatasetRelease $release): string
    {
        return "# {$dataset->name} — Release v{$release->version}\n\n"
            ."See datasheet.md for the full dataset documentation, schema.json for the field schema, and \n"
            ."release_manifest.json for per-file checksums. This package's own SHA-256 (of the ZIP file itself, \n"
            ."not listed inside release_manifest.json) is recorded on the release record shown on this dataset's page.\n\n"
            .'Generated by Smart Contract Collector — a university project. Idea and implementation: رنا الجهني.';
    }

    private function licenseContent(): string
    {
        return "This dataset package (compiled collection, metadata, and generated documentation) is provided for \n"
            ."research and educational use. Each individual contract's own source code license is recorded in its \n"
            ."`license` field in contracts.csv/contracts.json and schema.json, and remains governed by the terms its \n"
            ."original author chose.\n";
    }

    /**
     * Builds the ZIP at $tmpZipPath from every file under $packageRoot,
     * entries rooted at "$folderName/..." — never a raw absolute disk path,
     * never a ".." segment.
     */
    private function buildZip(string $packageRoot, string $folderName, string $tmpZipPath): void
    {
        $zip = new ZipArchive();

        if ($zip->open($tmpZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the release ZIP archive.');
        }

        foreach (File::allFiles($packageRoot) as $file) {
            $absolute = $file->getPathname();
            $relative = $folderName.'/'.str_replace('\\', '/', $file->getRelativePathname());

            if (str_contains($relative, '..')) {
                continue;
            }

            $zip->addFile($absolute, $relative);
        }

        $zip->close();
    }

    private function resolveDatasetPath(int $datasetId): ?string
    {
        try {
            return DatasetStoragePath::forId($datasetId);
        } catch (RuntimeException) {
            return null;
        }
    }
}
