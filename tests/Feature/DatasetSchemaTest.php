<?php

namespace Tests\Feature;

use App\Services\DatasetSchemaService;
use Tests\TestCase;

/**
 * Covers Phase 1 batch 3: App\Services\DatasetSchemaService — the single
 * central definition of the per-contract field schema.
 */
class DatasetSchemaTest extends TestCase
{
    public function test_the_version_is_correct(): void
    {
        $this->assertSame('1.0.0', app(DatasetSchemaService::class)->version());
    }

    public function test_every_field_actually_exported_by_export_service_is_documented(): void
    {
        $fieldNames = collect(app(DatasetSchemaService::class)->fields())->pluck('name')->all();

        foreach (['address', 'contract_name', 'category', 'network', 'compiler_version', 'license', 'source_hash', 'bytecode_hash', 'verification_status', 'creation_block', 'creation_tx_hash', 'creator_address', 'collected_at_utc', 'balance_wei', 'transaction_count', 'creation_date_utc', 'optimization_used', 'proxy_status', 'implementation_address'] as $expected) {
            $this->assertContains($expected, $fieldNames, "Field {$expected} should be documented in the schema.");
        }
    }

    public function test_the_batch_one_addendum_fields_are_documented_with_the_exact_required_text(): void
    {
        // Batch-1 addendum (docs/PROGRESS_LOG.md entry #73, section 6).
        $fields = collect(app(DatasetSchemaService::class)->fields())->keyBy('name');

        $this->assertSame('boolean', $fields['optimization_used']['type']);
        $this->assertTrue($fields['optimization_used']['nullable']);
        $this->assertSame('etherscan', $fields['optimization_used']['source']);

        $this->assertSame('boolean', $fields['proxy_status']['type']);
        $this->assertTrue($fields['proxy_status']['nullable']);
        $this->assertSame('etherscan', $fields['proxy_status']['source']);
        $this->assertSame(
            'Indicates whether Etherscan reports the contract as a proxy. It is metadata, not a security finding.',
            $fields['proxy_status']['description']
        );

        $this->assertSame('string', $fields['implementation_address']['type']);
        $this->assertTrue($fields['implementation_address']['nullable']);
        $this->assertSame('etherscan', $fields['implementation_address']['source']);
        $this->assertSame(
            'Implementation contract address reported for a proxy contract, when available.',
            $fields['implementation_address']['description']
        );
    }

    public function test_there_are_no_duplicate_field_names(): void
    {
        $fieldNames = collect(app(DatasetSchemaService::class)->fields())->pluck('name');

        $this->assertSame($fieldNames->count(), $fieldNames->unique()->count());
    }

    public function test_every_field_has_a_type_and_a_nullable_flag(): void
    {
        foreach (app(DatasetSchemaService::class)->fields() as $field) {
            $this->assertIsString($field['type']);
            $this->assertNotSame('', $field['type']);
            $this->assertIsBool($field['nullable']);
        }
    }

    public function test_to_array_produces_valid_json(): void
    {
        $encoded = json_encode(app(DatasetSchemaService::class)->toArray());

        $this->assertNotFalse($encoded);
        $decoded = json_decode($encoded, true);

        $this->assertSame('1.0.0', $decoded['schema_version']);
        $this->assertIsArray($decoded['fields']);
        $this->assertNotEmpty($decoded['fields']);
    }

    public function test_balance_wei_is_never_typed_as_a_numeric_integer(): void
    {
        $fields = collect(app(DatasetSchemaService::class)->fields())->keyBy('name');

        $this->assertSame('string', $fields['balance_wei']['type']);
        $this->assertSame('wei', $fields['balance_wei']['unit']);
    }
}
