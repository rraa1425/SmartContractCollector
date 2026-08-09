<?php

namespace App\Support;

use RuntimeException;

/**
 * Builds the on-disk paths used for one analysis run's output:
 * storage/app/analysis/run_{id}/contracts/contract_{id}/{raw,normalized,logs}/.
 * Mirrors App\Support\DatasetStoragePath exactly — every path is built from
 * numeric IDs only, never from user-supplied strings, and is defensively
 * verified to resolve inside storage/app/analysis before being returned.
 */
class AnalysisStoragePath
{
    public static function forRun(int $runId): string
    {
        $base = storage_path('app/analysis');
        $path = $base.DIRECTORY_SEPARATOR.self::runFolderName($runId);

        return self::guard($path, $base);
    }

    public static function forContractRun(int $runId, int $contractId): string
    {
        return self::forRun($runId).DIRECTORY_SEPARATOR.'contracts'.DIRECTORY_SEPARATOR.self::contractFolderName($contractId);
    }

    public static function rawDirFor(int $runId, int $contractId): string
    {
        return self::forContractRun($runId, $contractId).DIRECTORY_SEPARATOR.'raw';
    }

    public static function normalizedDirFor(int $runId, int $contractId): string
    {
        return self::forContractRun($runId, $contractId).DIRECTORY_SEPARATOR.'normalized';
    }

    public static function logsDirFor(int $runId, int $contractId): string
    {
        return self::forContractRun($runId, $contractId).DIRECTORY_SEPARATOR.'logs';
    }

    /**
     * The relative path (relative to storage/app) stored on
     * analysis_contract_runs.raw_output_path — never an absolute path.
     */
    public static function relativeRawOutputPath(int $runId, int $contractId, string $filename): string
    {
        return sprintf('analysis/run_%d/contracts/contract_%d/raw/%s', $runId, $contractId, $filename);
    }

    public static function runFolderName(int $runId): string
    {
        return sprintf('run_%d', $runId);
    }

    public static function contractFolderName(int $contractId): string
    {
        return sprintf('contract_%d', $contractId);
    }

    /**
     * Same traversal/base-containment guard as
     * App\Support\DatasetStoragePath::guard().
     */
    public static function guard(string $path, string $base): string
    {
        $normalizedBase = rtrim(str_replace('\\', '/', $base), '/');
        $normalizedPath = str_replace('\\', '/', $path);

        if (str_contains($normalizedPath, '..')) {
            throw new RuntimeException('Refusing to use an analysis storage path containing traversal segments.');
        }

        if (! str_starts_with($normalizedPath.'/', $normalizedBase.'/')) {
            throw new RuntimeException('Refusing to use an analysis storage path outside storage/app/analysis.');
        }

        return $path;
    }
}
