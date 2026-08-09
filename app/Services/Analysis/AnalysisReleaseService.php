<?php

namespace App\Services\Analysis;

use App\Exceptions\Analysis\AnalysisReleaseException;
use App\Models\AnalysisRelease;
use App\Models\AnalysisRun;
use App\Models\ConflictQueueItem;
use App\Models\ConsensusLabel;
use App\Models\Dataset;
use App\Models\NormalizedFinding;
use App\Models\TaxonomyMapping;
use App\Models\User;
use App\Services\DatasetDatasheetGenerator;
use App\Services\DatasetSchemaService;
use App\Services\ExportService;
use App\Support\DatasetStoragePath;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Phase 2's own release type (section 7.3) — deliberately a separate
 * service/table from App\Services\DatasetReleaseService, but reusing every
 * Phase 1 building block it can (App\Services\ExportService,
 * DatasetDatasheetGenerator, DatasetSchemaService) rather than duplicating
 * them. Never modifies a Phase 1 dataset/release — this only ever reads
 * them and their own already-immutable package.
 */
class AnalysisReleaseService
{
    private const SEMVER_PATTERN = '/^\d+\.\d+\.\d+$/';

    public function __construct(
        private readonly ExportService $exports,
        private readonly DatasetSchemaService $schema,
        private readonly DatasetDatasheetGenerator $datasheets,
        private readonly AnalysisReportService $reports,
        private readonly ConsensusDatasetExportService $consensusExport,
        private readonly AnalysisReleaseFingerprintService $fingerprint,
        private readonly AgreementRecordService $agreementRecords,
    ) {
    }

    /**
     * Runs every Phase 2 spec section 7.5 publishability check before
     * creating the `draft` row. $allowOpenIssues is the single documented
     * escape hatch the spec allows ("لا open conflict إلا إذا سمح المستخدم
     * بإصدار Draft") — it never skips the base Phase 1 exportability gate,
     * only the Phase-2-specific open-conflict/unmapped-finding checks, and
     * the resulting release's own unresolved_conflicts_count still records
     * the real number transparently either way.
     */
    public function createDraft(Dataset $dataset, string $version, string $taxonomy, ?User $user, bool $allowOpenIssues = false, ?int $sourceDatasetReleaseId = null): AnalysisRelease
    {
        $this->assertValidSemVer($version);

        if (! $this->exports->isExportable($dataset)) {
            throw new AnalysisReleaseException(__('app.analysis_release_error_dataset_not_exportable'));
        }

        if (AnalysisRelease::query()->where('dataset_id', $dataset->id)->where('version', $version)->exists()) {
            throw new AnalysisReleaseException(__('app.analysis_release_error_duplicate_version'));
        }

        if (AnalysisRun::query()->where('dataset_id', $dataset->id)->whereIn('status', [AnalysisRun::STATUS_DRAFT, AnalysisRun::STATUS_QUEUED, AnalysisRun::STATUS_RUNNING])->exists()) {
            throw new AnalysisReleaseException(__('app.analysis_release_error_runs_in_progress'));
        }

        $unresolvedConflicts = ConflictQueueItem::query()
            ->whereHas('agreementRecord', fn ($query) => $query->where('dataset_id', $dataset->id)->where('taxonomy', $taxonomy))
            ->whereIn('status', [ConflictQueueItem::STATUS_OPEN, ConflictQueueItem::STATUS_ASSIGNED, ConflictQueueItem::STATUS_IN_REVIEW])
            ->count();

        $runIds = $this->agreementRecords->latestFinishedRunPerTool($dataset)->pluck('id');
        $unmappedFindings = $runIds->isEmpty() ? 0 : NormalizedFinding::query()
            ->whereIn('analysis_run_id', $runIds)
            ->where('taxonomy', $taxonomy)
            ->where('status', NormalizedFinding::STATUS_UNMAPPED)
            ->count();

        if (! $allowOpenIssues && ($unresolvedConflicts > 0 || $unmappedFindings > 0)) {
            throw new AnalysisReleaseException(__('app.analysis_release_error_open_issues'));
        }

        $labelsCount = ConsensusLabel::query()->where('dataset_id', $dataset->id)->where('taxonomy', $taxonomy)->count();

        return AnalysisRelease::create([
            'dataset_id' => $dataset->id,
            'source_dataset_release_id' => $sourceDatasetReleaseId,
            'version' => $version,
            'taxonomy_version' => (string) config('analysis.taxonomy_version'),
            'status' => AnalysisRelease::STATUS_DRAFT,
            'fingerprint_sha256' => $this->fingerprint->calculate($dataset, $taxonomy),
            'contracts_count' => $dataset->contracts()->count(),
            'findings_count' => $runIds->isEmpty() ? 0 : NormalizedFinding::query()->whereIn('analysis_run_id', $runIds)->where('taxonomy', $taxonomy)->count(),
            'labels_count' => $labelsCount,
            'unresolved_conflicts_count' => $unresolvedConflicts,
            'released_by' => $user?->id,
        ]);
    }

    /**
     * Builds the full package and finalizes the row — mirrors
     * App\Services\DatasetReleaseService::build() exactly: never marks
     * `released` before every file is written, the ZIP is created, its
     * SHA-256 is computed, and a real test-open succeeds; atomic rename
     * into the final location; on any failure, status becomes `failed`
     * (safe generic message only) and every temporary file is removed.
     */
    public function build(AnalysisRelease $release, string $taxonomy = 'swc'): void
    {
        $release->update(['status' => AnalysisRelease::STATUS_BUILDING, 'failure_message' => null]);

        $dataset = $release->dataset;
        $stagingDir = storage_path('app/analysis-releases/tmp/release_'.$release->id.'_'.bin2hex(random_bytes(6)));
        $tmpZipPath = null;

        try {
            $folderName = 'analysis-release-v'.$release->version;
            $packageRoot = $stagingDir.'/'.$folderName;
            File::ensureDirectoryExists($packageRoot);

            $this->writePackageFiles($dataset, $release, $packageRoot, $taxonomy);

            $finalDir = storage_path('app/analysis-releases');
            File::ensureDirectoryExists($finalDir);

            $finalFilename = sprintf('analysis_%d_v%s.zip', $dataset->id, $release->version);
            $finalPath = $finalDir.'/'.$finalFilename;
            $tmpZipPath = $finalDir.'/.tmp-'.bin2hex(random_bytes(6)).'.zip';

            $this->buildZip($packageRoot, $folderName, $tmpZipPath);

            if (! is_file($tmpZipPath)) {
                throw new RuntimeException('Analysis release ZIP was not created.');
            }

            $testZip = new ZipArchive();
            if ($testZip->open($tmpZipPath) !== true) {
                throw new RuntimeException('Analysis release ZIP failed a test read.');
            }
            $testZip->close();

            $packageSha256 = hash_file('sha256', $tmpZipPath);

            if ($packageSha256 === false) {
                throw new RuntimeException('Could not hash the analysis release ZIP.');
            }

            rename($tmpZipPath, $finalPath);
            $tmpZipPath = null;

            $release->update([
                'status' => AnalysisRelease::STATUS_RELEASED,
                'package_path' => 'analysis-releases/'.$finalFilename,
                'package_sha256' => $packageSha256,
                'released_at' => now(),
            ]);
        } catch (Throwable $exception) {
            Log::error('AnalysisReleaseService::build failed', [
                'release_id' => $release->id,
                'dataset_id' => $dataset->id,
                'error' => $exception->getMessage(),
            ]);

            $release->update([
                'status' => AnalysisRelease::STATUS_FAILED,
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

    public function packagePath(AnalysisRelease $release): ?string
    {
        if ($release->package_path === null) {
            return null;
        }

        return storage_path('app/'.$release->package_path);
    }

    private function assertValidSemVer(string $version): void
    {
        if (preg_match(self::SEMVER_PATTERN, $version) !== 1) {
            throw new AnalysisReleaseException(__('app.analysis_release_error_invalid_version'));
        }
    }

    private function writePackageFiles(Dataset $dataset, AnalysisRelease $release, string $packageRoot, string $taxonomy): void
    {
        File::ensureDirectoryExists($packageRoot.'/base_dataset');
        File::put($packageRoot.'/base_dataset/contracts.csv', $this->exports->buildCsvContent($dataset));
        File::put(
            $packageRoot.'/base_dataset/contracts.json',
            json_encode($this->exports->buildJsonPayload($dataset), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );

        $datasetPath = $this->resolveDatasetPath($dataset->id);

        if ($datasetPath !== null && is_dir($datasetPath.'/contracts')) {
            File::copyDirectory($datasetPath.'/contracts', $packageRoot.'/base_dataset/contracts');
        }

        File::ensureDirectoryExists($packageRoot.'/analysis');
        $this->writeCsvJson($packageRoot.'/analysis/tool_findings', $this->consensusExport->toolFindingRows($dataset));
        $this->writeCsvJson($packageRoot.'/analysis/normalized_findings', $this->consensusExport->normalizedFindingRows($dataset, $taxonomy));
        $this->writeCsvJson($packageRoot.'/analysis/consensus_labels', $this->consensusExport->consensusLabelRows($dataset, $taxonomy));

        File::ensureDirectoryExists($packageRoot.'/reports');
        File::put($packageRoot.'/reports/tool_accuracy_report.json', $this->encode($this->reports->toolAccuracyReport($dataset)));
        File::put($packageRoot.'/reports/disagreement_report.json', $this->encode($this->reports->disagreementReport($dataset, $taxonomy)));
        File::put($packageRoot.'/reports/audit_execution_report.json', $this->encode($this->reports->auditExecutionReport($dataset)));
        File::put($packageRoot.'/reports/consensus_label_report.json', $this->encode($this->reports->consensusLabelReport($dataset, $taxonomy)));

        File::ensureDirectoryExists($packageRoot.'/documentation');
        File::put($packageRoot.'/documentation/datasheet.md', $this->datasheets->generate($dataset));
        File::put($packageRoot.'/documentation/methodology.md', $this->methodologyContent($taxonomy));
        File::put($packageRoot.'/documentation/taxonomy_mapping.json', $this->encode($this->taxonomyMappingDocumentation($taxonomy)));
        File::put($packageRoot.'/documentation/schema.json', $this->encode($this->schema->toArray()));

        File::put($packageRoot.'/README.md', $this->readmeContent($dataset, $release));
        File::put($packageRoot.'/LICENSE', $this->licenseContent());

        File::put($packageRoot.'/release_manifest.json', $this->encode($this->buildManifest($dataset, $release, $packageRoot)));
    }

    private function writeCsvJson(string $basePath, array $rows): void
    {
        File::put($basePath.'.csv', $this->consensusExport->toCsv($rows));
        File::put($basePath.'.json', $this->encode($rows));
    }

    private function encode(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function taxonomyMappingDocumentation(string $taxonomy): array
    {
        return TaxonomyMapping::query()
            ->where('taxonomy', $taxonomy)
            ->where('is_active', true)
            ->join('analysis_tools', 'analysis_tools.id', '=', 'taxonomy_mappings.analysis_tool_id')
            ->orderBy('analysis_tools.key')
            ->orderBy('taxonomy_mappings.raw_category')
            ->select(['analysis_tools.key as tool', 'taxonomy_mappings.raw_category', 'taxonomy_mappings.category_code', 'taxonomy_mappings.category_name', 'taxonomy_mappings.default_severity'])
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    private function methodologyContent(string $taxonomy): string
    {
        $taxonomyVersion = config('analysis.taxonomy_version');

        return <<<MD
# Methodology

This document describes, at a high level, how the security-analysis results in this
package were produced. It complements documentation/datasheet.md (which describes the
underlying Phase 1 contract dataset) and never claims a contract is safe merely because
no tool reported a finding on it.

## Tool accuracy (Precision / Recall / F1)

Every number in reports/tool_accuracy_report.json is measured against a labeled
benchmark with known ground truth (never against this dataset itself, which has no
ground truth) — see App\\Services\\Analysis\\ToolValidationMetricService. Precision,
Recall and F1 are reported per category and as macro/micro/weighted averages; a metric
that would require dividing by zero is reported as null, never a misleading zero.

## Agreement and Conflict Queue

Each (contract, category) pair is classified into one of five tiers by
App\\Services\\Analysis\\AgreementRecordService: unanimous_positive, unanimous_negative
(only when every expected tool actually succeeded — a failed tool is never counted as a
negative vote), partial_agreement, inter_group_conflict, or insufficient_evidence.
Cohen's kappa (Group A vs. Group B) and Fleiss' kappa (across every tool) are computed
by App\\Services\\Analysis\\AgreementMetricService and reported in
reports/disagreement_report.json; either is reported as null with an explicit reason
when the underlying vote set has zero variance or too few raters, rather than a
fabricated number.

## Adjudication and consensus labels

Only a full-coverage unanimous tier is ever labeled automatically. Every other case
(partial agreement, inter-group conflict, or a partial-coverage negative) is queued for
manual adjudication (App\\Services\\Analysis\\AdjudicationService) and requires a
reviewer's written rationale. A final decision is never edited in place — reopening an
already-final decision requires admin permission and is always recorded as a supervisor
override, preserving a complete, immutable decision history.

## Taxonomy mapping

Every tool's raw finding category is mapped to a {$taxonomy} category via
App\\Models\\TaxonomyMapping — see documentation/taxonomy_mapping.json for this
release's exact mapping table. Taxonomy mapping version: {$taxonomyVersion}.
MD;
    }

    private function readmeContent(Dataset $dataset, AnalysisRelease $release): string
    {
        return "# {$dataset->name} — Analysis Release v{$release->version}\n\n"
            ."Security-analysis results layered on top of Phase 1 dataset \"{$dataset->name}\". See \n"
            ."documentation/methodology.md for how these results were produced, documentation/datasheet.md for the \n"
            ."underlying contract dataset, and release_manifest.json for per-file checksums. This package's own \n"
            ."SHA-256 (of the ZIP file itself) is recorded on the release record shown on this dataset's page.\n\n"
            .'Generated by Smart Contract Collector — a university project. Idea and implementation: رنا الجهني.';
    }

    private function licenseContent(): string
    {
        return "This analysis package (tool findings, normalized findings, consensus labels, and generated \n"
            ."reports/documentation) is provided for research and educational use. Findings reflect the behavior of \n"
            ."third-party security-analysis tools at the time each run was made and are not a warranty of any kind. \n"
            ."Each individual contract's own source code license is recorded in base_dataset/contracts.csv/json.\n";
    }

    /**
     * @return array<string, mixed>
     */
    private function buildManifest(Dataset $dataset, AnalysisRelease $release, string $packageRoot): array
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
            'taxonomy_version' => $release->taxonomy_version,
            'fingerprint_sha256' => $release->fingerprint_sha256,
            'contracts_count' => $release->contracts_count,
            'findings_count' => $release->findings_count,
            'labels_count' => $release->labels_count,
            'unresolved_conflicts_count' => $release->unresolved_conflicts_count,
            'generated_at_utc' => $now,
            'released_at_utc' => $now,
            'files' => $files,
        ];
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
            throw new RuntimeException('Could not create the analysis release ZIP archive.');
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
