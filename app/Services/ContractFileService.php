<?php

namespace App\Services;

use App\Models\Contract;
use App\Support\DatasetStoragePath;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * The only place that turns a Contract row's stored source_files/abi_file/
 * bytecode_file (relative paths written by collect_etherscan.py into
 * dataset.json, then copied verbatim onto the `contracts` row by
 * ContractImportService) into an actual path on disk.
 *
 * Every lookup is re-validated here regardless of how trustworthy the
 * database value is assumed to be: the resolved path must land inside this
 * specific contract's own
 * storage/app/datasets/dataset_XXX/contracts/{address} folder (checked with
 * App\Support\DatasetStoragePath::guard(), the same traversal guard already
 * used by dataset deletion/export), and — once the file actually exists —
 * its realpath() must still resolve inside that same folder, which catches
 * a symlink pointing outside it (a string-only check cannot see that).
 * Nothing in this class ever reads or exposes a file outside that one
 * folder, and it never accepts a path built from request input directly —
 * callers only ever pass a Contract and, for source files, a numeric index
 * into that contract's own registered list.
 */
class ContractFileService
{
    private const BYTECODE_PREVIEW_LENGTH = 400;

    /**
     * Absolute, verified path to one of this contract's registered source
     * files, or null if the index is out of range or the file cannot be
     * safely resolved/found.
     */
    public function resolveSourceFile(Contract $contract, int $index): ?string
    {
        $relative = ($contract->source_files ?? [])[$index] ?? null;

        return is_string($relative) ? $this->resolveRegisteredFile($contract, $relative) : null;
    }

    public function resolveAbiFile(Contract $contract): ?string
    {
        return is_string($contract->abi_file) ? $this->resolveRegisteredFile($contract, $contract->abi_file) : null;
    }

    public function resolveBytecodeFile(Contract $contract): ?string
    {
        return is_string($contract->bytecode_file) ? $this->resolveRegisteredFile($contract, $contract->bytecode_file) : null;
    }

    /**
     * @return array{content: ?string, error: ?string}
     */
    public function readSourceFile(Contract $contract, int $index): array
    {
        $path = $this->resolveSourceFile($contract, $index);

        if ($path === null) {
            return ['content' => null, 'error' => __('app.contract_source_unavailable')];
        }

        $content = @File::get($path);

        if ($content === false) {
            return ['content' => null, 'error' => __('app.contract_source_unavailable')];
        }

        return ['content' => $content, 'error' => null];
    }

    /**
     * Never throws and never returns raw, un-decoded JSON on failure — a
     * missing or corrupted abi.json becomes a clear, safe message instead
     * of a 500 or garbled output.
     *
     * @return array{exists: bool, pretty: ?string, error: ?string}
     */
    public function readAbi(Contract $contract): array
    {
        $path = $this->resolveAbiFile($contract);

        if ($path === null) {
            return ['exists' => false, 'pretty' => null, 'error' => __('app.contract_abi_missing')];
        }

        $raw = @File::get($path);

        if ($raw === false) {
            return ['exists' => false, 'pretty' => null, 'error' => __('app.contract_abi_missing')];
        }

        $decoded = json_decode($raw);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return ['exists' => true, 'pretty' => null, 'error' => __('app.contract_abi_invalid')];
        }

        return [
            'exists' => true,
            'pretty' => json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'error' => null,
        ];
    }

    /**
     * A bounded preview only — never the full bytecode — plus its real
     * total length so the page can say "N characters total" without
     * rendering thousands of lines by default.
     *
     * @return array{exists: bool, length: ?int, preview: ?string}
     */
    public function bytecodePreview(Contract $contract, int $previewLength = self::BYTECODE_PREVIEW_LENGTH): array
    {
        $path = $this->resolveBytecodeFile($contract);

        if ($path === null) {
            return ['exists' => false, 'length' => null, 'preview' => null];
        }

        $content = @File::get($path);

        if ($content === false) {
            return ['exists' => false, 'length' => null, 'preview' => null];
        }

        $content = trim($content);

        return [
            'exists' => true,
            'length' => strlen($content),
            'preview' => substr($content, 0, $previewLength),
        ];
    }

    /**
     * Resolve $relativePath — which must be byte-identical to one of this
     * contract's own registered file fields — against this contract's
     * specific storage/app/datasets/dataset_XXX/contracts/{address} folder,
     * refusing anything that escapes it: traversal segments, absolute
     * paths, null bytes, or a symlink resolving outside it.
     */
    private function resolveRegisteredFile(Contract $contract, string $relativePath): ?string
    {
        if ($relativePath === '' || str_contains($relativePath, "\0")) {
            return null;
        }

        try {
            $datasetPath = DatasetStoragePath::forId((int) $contract->dataset_id);
        } catch (RuntimeException) {
            return null;
        }

        $address = strtolower((string) $contract->address);

        if (! preg_match('/^0x[0-9a-f]{40}$/', $address)) {
            return null;
        }

        try {
            $contractFolder = DatasetStoragePath::guard(
                $datasetPath.DIRECTORY_SEPARATOR.'contracts'.DIRECTORY_SEPARATOR.$address,
                $datasetPath
            );

            $full = $datasetPath.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

            DatasetStoragePath::guard($full, $contractFolder);
        } catch (RuntimeException) {
            return null;
        }

        if (! is_file($full)) {
            return null;
        }

        $real = realpath($full);
        $realBase = realpath($contractFolder);

        if ($real === false || $realBase === false) {
            return null;
        }

        $normalizedReal = str_replace('\\', '/', $real);
        $normalizedBase = rtrim(str_replace('\\', '/', $realBase), '/');

        if (! str_starts_with($normalizedReal.'/', $normalizedBase.'/')) {
            return null;
        }

        return $real;
    }
}
