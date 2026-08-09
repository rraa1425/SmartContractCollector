<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use App\Models\User;
use App\Services\ContractFileService;
use App\Support\DatasetStoragePath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers /contracts/{contract} — the real contract-details page every
 * "View" button on the results and verification pages now links to — plus
 * its three file-download routes (source/abi/bytecode). Every dataset and
 * contract used here is a throwaway row created by this file's own helpers
 * against the in-memory SQLite database (see phpunit.xml: DB_DATABASE=
 * :memory:, reset per test via RefreshDatabase); any on-disk folder a test
 * writes under storage/app/datasets/ is removed again in tearDown().
 * No test in this file references the real Dataset #7.
 */
class ContractDetailsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private array $pathsToCleanUp = [];

    protected function tearDown(): void
    {
        foreach ($this->pathsToCleanUp as $path) {
            if (is_dir($path)) {
                File::deleteDirectory($path);
            }
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // 1. Page loads
    // ---------------------------------------------------------------

    public function test_contract_details_page_loads_successfully(): void
    {
        [, $contract] = $this->createDatasetWithContract();

        $response = $this->get(route('contracts.show', $contract));

        $response->assertOk();
    }

    // ---------------------------------------------------------------
    // 2. Basic fields
    // ---------------------------------------------------------------

    public function test_it_displays_the_basic_contract_fields(): void
    {
        [, $contract] = $this->createDatasetWithContract([], [
            'contract_name' => 'SampleToken',
            'network' => 'Ethereum Mainnet',
            'category' => 'token',
            'compiler_version' => 'v0.8.20+commit.a1b79de6',
            'license' => 'MIT',
            'creation_block' => 25656247,
            'creator_address' => '0x'.str_repeat('d', 40),
            'creation_tx_hash' => '0x'.str_repeat('c', 64),
        ]);

        $response = $this->get(route('contracts.show', $contract));

        $response->assertOk();
        $response->assertSee('SampleToken');
        $response->assertSee('Ethereum Mainnet');
        $response->assertSee('token');
        $response->assertSee('v0.8.20+commit.a1b79de6');
        $response->assertSee('MIT');
        $response->assertSee('25656247');
        $response->assertSee('0x'.str_repeat('d', 40));
        $response->assertSee('0x'.str_repeat('c', 64));
    }

    // ---------------------------------------------------------------
    // 3. Related dataset
    // ---------------------------------------------------------------

    public function test_it_displays_the_related_dataset_with_a_link(): void
    {
        [$dataset, $contract] = $this->createDatasetWithContract(['name' => 'ParentRun']);

        $response = $this->get(route('contracts.show', $contract));

        $response->assertOk();
        $response->assertSee('ParentRun');
        $response->assertSee(route('collect.show', $dataset), false);
    }

    // ---------------------------------------------------------------
    // 4. Registered Solidity source file
    // ---------------------------------------------------------------

    public function test_it_displays_the_registered_solidity_source_file_content(): void
    {
        [, $contract] = $this->createDatasetWithContract();

        $response = $this->get(route('contracts.show', $contract));

        $response->assertOk();
        $response->assertSee('Sample.sol');
        $response->assertSee('contract Sample');
    }

    // ---------------------------------------------------------------
    // 5. Valid ABI
    // ---------------------------------------------------------------

    public function test_a_valid_abi_is_displayed_as_pretty_json(): void
    {
        [, $contract] = $this->createDatasetWithContract();

        $response = $this->get(route('contracts.show', $contract));

        $response->assertOk();
        $response->assertSee('&quot;sample&quot;', false);
    }

    // ---------------------------------------------------------------
    // 6. Corrupted ABI does not 500
    // ---------------------------------------------------------------

    public function test_a_corrupted_abi_file_does_not_cause_a_server_error(): void
    {
        [$dataset, $contract] = $this->createDatasetWithContract();
        $contractFolder = DatasetStoragePath::forId($dataset->id).'/contracts/'.$contract->address;
        File::put($contractFolder.'/abi.json', '{not valid json,,,');

        $response = $this->get(route('contracts.show', $contract));

        $response->assertOk();
        $response->assertSee(__('app.contract_abi_invalid'));
    }

    // ---------------------------------------------------------------
    // 7. Missing bytecode does not 500
    // ---------------------------------------------------------------

    public function test_a_missing_bytecode_file_does_not_cause_a_server_error(): void
    {
        [, $contract] = $this->createDatasetWithContract([], ['bytecode_file' => 'contracts/does-not-exist/bytecode.hex']);

        $response = $this->get(route('contracts.show', $contract));

        $response->assertOk();
        $response->assertSee(__('app.contract_bytecode_missing'));
    }

    // ---------------------------------------------------------------
    // 8-10. Downloads succeed
    // ---------------------------------------------------------------

    public function test_downloading_a_registered_source_file_succeeds(): void
    {
        [, $contract] = $this->createDatasetWithContract();

        $response = $this->get(route('contracts.source.download', ['contract' => $contract, 'index' => 0]));

        $response->assertOk();
        $response->assertHeader('content-disposition');
    }

    public function test_downloading_the_abi_file_succeeds(): void
    {
        [, $contract] = $this->createDatasetWithContract();

        $response = $this->get(route('contracts.abi.download', $contract));

        $response->assertOk();
        $response->assertHeader('content-disposition');
    }

    public function test_downloading_the_bytecode_file_succeeds(): void
    {
        [, $contract] = $this->createDatasetWithContract();

        $response = $this->get(route('contracts.bytecode.download', $contract));

        $response->assertOk();
        $response->assertHeader('content-disposition');
    }

    // ---------------------------------------------------------------
    // 11. Path traversal rejected
    // ---------------------------------------------------------------

    public function test_path_traversal_attempt_is_rejected(): void
    {
        [, $contract] = $this->createDatasetWithContract();
        $contract->update(['source_files' => ['../../../../etc/passwd']]);

        $service = app(ContractFileService::class);
        $this->assertNull($service->resolveSourceFile($contract->fresh(), 0));

        $response = $this->get(route('contracts.source.download', ['contract' => $contract, 'index' => 0]));
        $response->assertStatus(404);
    }

    // ---------------------------------------------------------------
    // 12. Unregistered file cannot be downloaded
    // ---------------------------------------------------------------

    public function test_downloading_an_unregistered_file_is_rejected(): void
    {
        [, $contract] = $this->createDatasetWithContract();

        // Index 5 does not exist in this contract's own source_files list.
        $response = $this->get(route('contracts.source.download', ['contract' => $contract, 'index' => 5]));

        $response->assertStatus(404);
    }

    // ---------------------------------------------------------------
    // 13. No storage path leaks
    // ---------------------------------------------------------------

    public function test_the_page_never_leaks_the_storage_filesystem_path(): void
    {
        [$dataset, $contract] = $this->createDatasetWithContract();

        $response = $this->get(route('contracts.show', $contract));

        $response->assertOk();
        $response->assertDontSee(storage_path('app/datasets'), false);
        $response->assertDontSee(sprintf('dataset_%03d', $dataset->id));
    }

    // ---------------------------------------------------------------
    // 14-15. "View" buttons link to the contract page
    // ---------------------------------------------------------------

    public function test_the_results_page_view_button_links_to_the_contract_page(): void
    {
        [, $contract] = $this->createDatasetWithContract();

        $response = $this->get(route('results.index'));

        $response->assertOk();
        $response->assertSee(route('contracts.show', $contract), false);
        $response->assertDontSee(route('collect.show', $contract->dataset_id), false);
    }

    public function test_the_verification_page_view_button_links_to_the_contract_page(): void
    {
        [$dataset, $contract] = $this->createDatasetWithContract(['status' => Dataset::STATUS_COMPLETED]);

        $response = $this->get(route('verify.show', $dataset));

        $response->assertOk();
        $response->assertSee(route('contracts.show', $contract), false);
    }

    // ---------------------------------------------------------------
    // 16. A contract cannot reach another dataset's files
    // ---------------------------------------------------------------

    public function test_a_contract_cannot_access_another_datasets_files(): void
    {
        [$datasetA, $contractA] = $this->createDatasetWithContract();
        [, $contractB] = $this->createDatasetWithContract();

        // Simulate a corrupted/malicious source_files entry on contract B
        // that tries to reach into dataset A's folder via a traversal
        // segment — must be rejected even though dataset A's file is real.
        $maliciousRelative = '../'.basename(DatasetStoragePath::forId($datasetA->id)).'/'.$contractA->source_files[0];
        $contractB->update(['source_files' => [$maliciousRelative]]);

        $service = app(ContractFileService::class);
        $this->assertNull($service->resolveSourceFile($contractB->fresh(), 0));

        $response = $this->get(route('contracts.source.download', ['contract' => $contractB, 'index' => 0]));
        $response->assertStatus(404);
    }

    // ---------------------------------------------------------------
    // 17. Current permission model: page is public (matches the results
    // page, which has no auth middleware today) for guest/member/viewer
    // alike.
    // ---------------------------------------------------------------

    public function test_guest_member_and_viewer_can_all_view_the_contract_page(): void
    {
        [, $contract] = $this->createDatasetWithContract();

        $guestResponse = $this->get(route('contracts.show', $contract));
        $guestResponse->assertOk();

        $member = User::factory()->create(['role' => User::ROLE_MEMBER]);
        $this->actingAs($member)->get(route('contracts.show', $contract))->assertOk();

        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);
        $this->actingAs($viewer)->get(route('contracts.show', $contract))->assertOk();
    }

    // ---------------------------------------------------------------
    // 18. The real Dataset #7 is never touched by this suite
    // ---------------------------------------------------------------

    public function test_this_suite_never_touches_the_real_dataset_seven(): void
    {
        $this->assertDatabaseMissing('datasets', ['id' => 7]);

        [$dataset] = $this->createDatasetWithContract();

        $this->assertNotSame(7, $dataset->id);
        $this->assertDatabaseMissing('datasets', ['id' => 7]);
    }

    // ---------------------------------------------------------------
    // Bonus: bytecode preview is bounded, never the full payload
    // ---------------------------------------------------------------

    public function test_the_bytecode_preview_is_limited_to_a_bounded_length(): void
    {
        [, $contract] = $this->createDatasetWithContract();

        $response = $this->get(route('contracts.show', $contract));

        $response->assertOk();
        $response->assertSee('600'); // full length (chars) shown in the summary list
        $response->assertDontSee(str_repeat('ab', 300)); // full hex string never rendered inline
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function createDataset(array $attributes = []): Dataset
    {
        return Dataset::create(array_merge([
            'name' => 'Contract Test Dataset '.uniqid(),
            'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1,
        ], $attributes));
    }

    private function outputPathFor(Dataset $dataset): string
    {
        $path = DatasetStoragePath::forId($dataset->id);
        $this->pathsToCleanUp[] = $path;

        return $path;
    }

    /**
     * Creates a Dataset plus one Contract row, with real source/abi/
     * bytecode files written to that dataset's own on-disk folder using
     * exactly the relative-path convention collect_etherscan.py itself
     * produces ("contracts/{address}/sources/...", "contracts/{address}/
     * bytecode.hex", "contracts/{address}/abi.json").
     *
     * @return array{0: Dataset, 1: Contract}
     */
    private function createDatasetWithContract(array $datasetOverrides = [], array $contractOverrides = []): array
    {
        $dataset = $this->createDataset($datasetOverrides);
        $outputPath = $this->outputPathFor($dataset);

        $address = strtolower($contractOverrides['address'] ?? ('0x'.substr(sha1(uniqid('', true)), 0, 40)));

        $contractFolder = $outputPath.'/contracts/'.$address;
        File::ensureDirectoryExists($contractFolder.'/sources');
        File::put($contractFolder.'/sources/Sample.sol', "// SPDX-License-Identifier: MIT\npragma solidity ^0.8.20;\n\ncontract Sample {}\n");
        File::put($contractFolder.'/bytecode.hex', str_repeat('ab', 300)); // 600 chars
        File::put($contractFolder.'/abi.json', json_encode([['type' => 'function', 'name' => 'sample', 'inputs' => []]]));

        $defaults = [
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'SampleContract',
            'category' => 'token',
            'network' => 'Ethereum Mainnet',
            'compiler_version' => 'v0.8.20+commit.a1b79de6',
            'license' => 'MIT',
            'source_hash' => str_repeat('a', 64),
            'bytecode_hash' => str_repeat('b', 64),
            'verification_status' => 'Ready',
            'source_files' => ['contracts/'.$address.'/sources/Sample.sol'],
            'bytecode_file' => 'contracts/'.$address.'/bytecode.hex',
            'abi_file' => 'contracts/'.$address.'/abi.json',
            'creation_block' => 12345,
            'creation_tx_hash' => '0x'.str_repeat('c', 64),
            'creator_address' => '0x'.str_repeat('d', 40),
            'collected_at_utc' => now(),
        ];

        $contract = Contract::create(array_merge($defaults, $contractOverrides));

        return [$dataset, $contract];
    }
}
