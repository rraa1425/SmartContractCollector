<?php

namespace App\Services\Imports;

use App\Exceptions\InvalidDatasetZipException;
use FilesystemIterator;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * Validates and extracts an uploaded ZIP entirely in PHP — no shell_exec,
 * no exec, no Python. Every check here runs against the ZIP's own central
 * directory (or, for symlinks/traversal, the already-decoded entry names)
 * before a single byte is ever extracted, so an unsafe archive can never
 * partially land on disk.
 *
 * Limits are deliberately split (config/imports.php): max_zip_entries
 * bounds the raw number of ZIP entries, which is NOT the same thing as the
 * number of contracts (one contract can span abi.json + bytecode.hex +
 * several .sol files) — see App\Services\Imports\ImportSessionClassifier
 * for the contract-level limit (max_import_contracts_per_batch).
 */
class DatasetZipInspector
{
    /**
     * @var list<string>
     */
    private const ALLOWED_EXTENSIONS = ['json', 'csv', 'sol', 'hex', 'txt'];

    /**
     * Validates $zipPath and extracts every entry into $destination.
     * Throws InvalidDatasetZipException (safe, translated message) on any
     * violation — size, entry count, uncompressed total, per-entry size,
     * Zip Slip, absolute paths, null bytes, symlinks, or a disallowed file
     * extension — without extracting anything at all.
     *
     * @return array{total_entries: int, uncompressed_total_bytes: int}
     */
    public function inspectAndExtract(string $zipPath, string $destination): array
    {
        // Reported distinctly from "too large" below — a missing file (the
        // stored ZIP was moved/deleted out from under a still-uploaded
        // session, or a retry points at a path that was never written) is
        // a different, more useful diagnostic than a size problem, and
        // conflating the two produced a misleading "too large" message for
        // a file that was never actually oversized (see
        // docs/PROGRESS_LOG.md for the incident this distinction fixes).
        if (! is_file($zipPath)) {
            throw new InvalidDatasetZipException(__('app.import_zip_missing'));
        }

        $maxZipSize = (int) config('imports.max_zip_size_bytes');

        if (filesize($zipPath) > $maxZipSize) {
            throw new InvalidDatasetZipException(__('app.import_zip_too_large'));
        }

        $zip = new ZipArchive();
        $opened = $zip->open($zipPath);

        if ($opened !== true) {
            throw new InvalidDatasetZipException(__('app.import_zip_invalid'));
        }

        if ($zip->numFiles === 0) {
            $zip->close();

            throw new InvalidDatasetZipException(__('app.import_zip_empty'));
        }

        if ($zip->numFiles > (int) config('imports.max_zip_entries')) {
            $zip->close();

            throw new InvalidDatasetZipException(__('app.import_zip_too_many_entries'));
        }

        $maxEntrySize = (int) config('imports.max_entry_size_bytes');
        $maxUncompressedTotal = (int) config('imports.max_uncompressed_size_bytes');
        $names = [];
        $uncompressedTotal = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);

            if ($name === false) {
                continue;
            }

            $this->assertSafeEntryName($name);

            $isDirectory = str_ends_with($name, '/');

            if (! $isDirectory) {
                $this->assertAllowedExtension($name);
            }

            $stat = $zip->statIndex($i);
            $entrySize = $stat !== false ? (int) $stat['size'] : 0;

            if ($entrySize > $maxEntrySize) {
                $zip->close();

                throw new InvalidDatasetZipException(__('app.import_zip_entry_too_large'));
            }

            $uncompressedTotal += $entrySize;

            if ($uncompressedTotal > $maxUncompressedTotal) {
                $zip->close();

                throw new InvalidDatasetZipException(__('app.import_zip_uncompressed_too_large'));
            }

            $opsys = 0;
            $attributes = 0;
            $zip->getExternalAttributesIndex($i, $opsys, $attributes);

            if ($opsys === ZipArchive::OPSYS_UNIX) {
                $unixMode = ($attributes >> 16) & 0xFFFF;

                // S_IFLNK (0120000): reject a symlink entry outright,
                // before anything is ever extracted.
                if (($unixMode & 0170000) === 0120000) {
                    $zip->close();

                    throw new InvalidDatasetZipException(__('app.import_zip_symlink_rejected'));
                }
            }

            $names[] = $name;
        }

        File::ensureDirectoryExists($destination);

        $extracted = $zip->extractTo($destination, $names);
        $totalEntries = $zip->numFiles;
        $zip->close();

        if (! $extracted) {
            throw new InvalidDatasetZipException(__('app.import_zip_extract_failed'));
        }

        // Defense in depth: confirm nothing on disk is a symlink, even
        // though every entry name was already checked above.
        $this->assertNoSymlinksOnDisk($destination);

        return [
            'total_entries' => $totalEntries,
            'uncompressed_total_bytes' => $uncompressedTotal,
        ];
    }

    private function assertSafeEntryName(string $name): void
    {
        if ($name === '' || str_contains($name, "\0")) {
            throw new InvalidDatasetZipException(__('app.import_zip_unsafe_path'));
        }

        $normalized = str_replace('\\', '/', $name);

        if (str_starts_with($normalized, '/') || preg_match('#^[A-Za-z]:#', $normalized) === 1) {
            throw new InvalidDatasetZipException(__('app.import_zip_unsafe_path'));
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '..') {
                throw new InvalidDatasetZipException(__('app.import_zip_unsafe_path'));
            }
        }
    }

    private function assertAllowedExtension(string $name): void
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if ($extension === '' || ! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            throw new InvalidDatasetZipException(__('app.import_zip_disallowed_extension'));
        }
    }

    private function assertNoSymlinksOnDisk(string $path): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isLink()) {
                throw new InvalidDatasetZipException(__('app.import_zip_symlink_rejected'));
            }
        }
    }
}
