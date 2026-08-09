<?php

namespace App\Services\Imports;

use App\Exceptions\InvalidDatasetZipException;
use Illuminate\Support\Facades\File;

/**
 * Locates the extracted archive's real root and reads the ordered list of
 * candidate contract records — from dataset.json, dataset.csv, or (when
 * neither manifest exists) by enumerating contracts/{address}/ folders
 * directly. Deterministic order (section 6): dataset.json's own array
 * order first, then dataset.csv's row order, then address-ascending as the
 * last resort — never anything as fragile as filesystem scan order alone.
 */
class ImportRecordCollector
{
    public const ORDER_SOURCE_JSON = 'dataset_json';

    public const ORDER_SOURCE_CSV = 'dataset_csv';

    public const ORDER_SOURCE_CONTRACTS_FOLDER = 'contracts_folder';

    private const ADDRESS_PATTERN = '/^0x[a-f0-9]{40}$/';

    /**
     * Handles the common case of a ZIP built from a single wrapping folder
     * (e.g. "dataset_export/dataset.json", "dataset_export/contracts/...")
     * as well as one with dataset.json/contracts at the archive root.
     */
    public function resolveRoot(string $extractedPath): string
    {
        if (
            is_file($extractedPath.'/dataset.json')
            || is_file($extractedPath.'/dataset.csv')
            || is_dir($extractedPath.'/contracts')
        ) {
            return $extractedPath;
        }

        $entries = array_values(array_diff(scandir($extractedPath) ?: [], ['.', '..']));

        if (count($entries) === 1 && is_dir($extractedPath.'/'.$entries[0])) {
            return $extractedPath.'/'.$entries[0];
        }

        return $extractedPath;
    }

    /**
     * @return array{records: list<array<string, mixed>>, order_source: string}
     */
    public function collect(string $root): array
    {
        $jsonPath = $root.'/dataset.json';
        $csvPath = $root.'/dataset.csv';
        $contractsPath = $root.'/contracts';

        // dataset.json is the reference when both it and dataset.csv exist.
        if (is_file($jsonPath)) {
            return ['records' => $this->readJsonRecords($jsonPath), 'order_source' => self::ORDER_SOURCE_JSON];
        }

        if (is_file($csvPath)) {
            return ['records' => $this->readCsvRecords($csvPath), 'order_source' => self::ORDER_SOURCE_CSV];
        }

        if (is_dir($contractsPath)) {
            return [
                'records' => $this->collectFromContractsFolder($contractsPath),
                'order_source' => self::ORDER_SOURCE_CONTRACTS_FOLDER,
            ];
        }

        throw new InvalidDatasetZipException(__('app.import_zip_no_dataset_file'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readJsonRecords(string $path): array
    {
        $raw = (string) File::get($path);

        if (! mb_check_encoding($raw, 'UTF-8')) {
            throw new InvalidDatasetZipException(__('app.import_zip_invalid_encoding'));
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            throw new InvalidDatasetZipException(__('app.import_zip_invalid_dataset_json'));
        }

        // dataset.json may be a plain list of records, or {"contracts": [...]}.
        $records = array_is_list($decoded) ? $decoded : ($decoded['contracts'] ?? []);

        if (! is_array($records)) {
            throw new InvalidDatasetZipException(__('app.import_zip_invalid_dataset_json'));
        }

        return array_values(array_filter(
            $records,
            static fn ($record) => is_array($record) && ! empty($record['address']) && is_string($record['address'])
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readCsvRecords(string $path): array
    {
        $raw = (string) File::get($path);

        if (! mb_check_encoding($raw, 'UTF-8')) {
            throw new InvalidDatasetZipException(__('app.import_zip_invalid_encoding'));
        }

        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw new InvalidDatasetZipException(__('app.import_zip_invalid_dataset_csv'));
        }

        $header = fgetcsv($handle);

        if ($header === false) {
            fclose($handle);

            return [];
        }

        $header = array_map(static fn ($column) => trim((string) $column), $header);
        $records = [];

        while (($row = fgetcsv($handle)) !== false) {
            $record = array_combine($header, array_pad($row, count($header), null));

            if (! empty($record['address'])) {
                $records[] = $record;
            }
        }

        fclose($handle);

        return $records;
    }

    /**
     * Fallback used only when neither dataset.json nor dataset.csv exists:
     * every direct subfolder of contracts/ whose name is a syntactically
     * valid Ethereum address is a candidate, address-only (no
     * contract_name/category/... metadata to draw from), sorted ascending.
     *
     * @return list<array<string, mixed>>
     */
    private function collectFromContractsFolder(string $contractsPath): array
    {
        $entries = array_values(array_diff(scandir($contractsPath) ?: [], ['.', '..']));
        $addresses = [];

        foreach ($entries as $entry) {
            $lower = strtolower($entry);

            if (is_dir($contractsPath.'/'.$entry) && preg_match(self::ADDRESS_PATTERN, $lower) === 1) {
                $addresses[] = $lower;
            }
        }

        sort($addresses);

        return array_map(static fn (string $address) => ['address' => $address], $addresses);
    }
}
