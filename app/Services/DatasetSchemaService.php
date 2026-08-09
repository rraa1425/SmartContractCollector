<?php

namespace App\Services;

/**
 * The single, central definition of the per-contract field schema — every
 * place that used to describe these fields informally in prose (the
 * Datasheet, schema.json downloads, any future documentation) reads this
 * list instead of repeating it. Intentionally limited to fields that are
 * actually persisted on `contracts` and actually appear in a real export
 * (App\Services\ExportService::buildJsonPayload()) — never a larger set
 * collect_etherscan.py happens to gather internally but that never reached
 * a column.
 *
 * optimization_used/proxy_status/implementation_address were originally
 * excluded on exactly that basis (see docs/PROGRESS_LOG.md entry #75) —
 * collected by collect_etherscan.py but not, at the time, persisted columns.
 * The batch-1 addendum documented in entry #73 closed that gap (migration
 * 2026_08_04_000002, App\Support\ContractMetadataFields, and every
 * Contract-creation/export path), so the three fields are now genuinely
 * stored and exported and belong here on the same footing as every other
 * field below.
 */
class DatasetSchemaService
{
    public const VERSION = '1.0.0';

    public function version(): string
    {
        return self::VERSION;
    }

    /**
     * @return list<array{name: string, type: string, nullable: bool, description: string, source: string, unit: ?string, exported_name: ?string}>
     */
    public function fields(): array
    {
        return [
            $this->field('address', 'string', false, 'Lowercased Ethereum contract address (0x-prefixed, 40 hex chars).', 'etherscan'),
            $this->field('contract_name', 'string', true, 'Contract name as reported by Etherscan at verification time.', 'etherscan'),
            $this->field('category', 'string', true, 'Automatic classification into one of: token, defi, nft, utility (see collector/collect_etherscan.py classify_contract()).', 'derived'),
            $this->field('network', 'string', true, 'Chain the contract was collected from. Phase 1 covers Ethereum Mainnet only.', 'etherscan'),
            $this->field('compiler_version', 'string', true, 'Solidity compiler version string as reported by Etherscan.', 'etherscan'),
            $this->field('license', 'string', true, 'SPDX license identifier as reported by Etherscan; "Unknown" when Etherscan itself has no license on record — never fabricated.', 'etherscan'),
            $this->field('source_hash', 'string', true, 'SHA-256 of the canonicalized Solidity source, used for deduplication.', 'derived'),
            $this->field('bytecode_hash', 'string', true, 'SHA-256 of the canonicalized deployed bytecode, used for deduplication.', 'derived'),
            $this->field('verification_status', 'string', true, '"Ready" or "Needs Review" — collect_etherscan.py\'s own completeness/duplication verdict for this contract (see App\\Services\\VerificationReportService). Not a security or correctness audit.', 'derived'),
            $this->field('source_files', 'array<string>', true, 'Storage-relative paths to the contract\'s .sol source file(s).', 'collector'),
            $this->field('abi_file', 'string', true, 'Storage-relative path to the contract\'s abi.json.', 'collector'),
            $this->field('bytecode_file', 'string', true, 'Storage-relative path to the contract\'s bytecode.hex.', 'collector'),
            $this->field('creation_block', 'integer', true, 'Block number the contract was deployed in.', 'etherscan'),
            $this->field('creation_tx_hash', 'string', true, 'Transaction hash that deployed the contract.', 'etherscan'),
            $this->field('creator_address', 'string', true, 'Lowercased address that deployed the contract.', 'etherscan'),
            $this->field('collected_at_utc', 'datetime', true, 'When this record was collected/imported, in UTC.', 'collector'),
            $this->field('balance_wei', 'string', true, 'Contract balance at collection time, in Wei, as a base-10 digit string (up to 78 digits — never float, never a fixed-precision DECIMAL column). ETH is derived at display time only, never stored.', 'etherscan', unit: 'wei'),
            $this->field('transaction_count', 'integer', true, 'Number of normal transactions to the contract address at collection time.', 'etherscan'),
            $this->field('creation_date_utc', 'datetime', true, 'Contract creation timestamp, in UTC.', 'etherscan'),
            $this->field('optimization_used', 'boolean', true, 'Whether Etherscan reports the contract as compiled with the Solidity optimizer enabled.', 'etherscan'),
            $this->field('proxy_status', 'boolean', true, 'Indicates whether Etherscan reports the contract as a proxy. It is metadata, not a security finding.', 'etherscan'),
            $this->field('implementation_address', 'string', true, 'Implementation contract address reported for a proxy contract, when available.', 'etherscan'),
        ];
    }

    /**
     * @return array{schema_version: string, fields: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'schema_version' => self::VERSION,
            'fields' => $this->fields(),
        ];
    }

    /**
     * @return array{name: string, type: string, nullable: bool, description: string, source: string, unit: ?string, exported_name: ?string}
     */
    private function field(
        string $name,
        string $type,
        bool $nullable,
        string $description,
        string $source,
        ?string $unit = null,
        ?string $exportedName = null,
    ): array {
        return [
            'name' => $name,
            'type' => $type,
            'nullable' => $nullable,
            'description' => $description,
            'source' => $source,
            'unit' => $unit,
            'exported_name' => $exportedName,
        ];
    }
}
