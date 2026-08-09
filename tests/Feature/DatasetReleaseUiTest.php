<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use App\Models\DatasetRelease;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers the "الإصدارات" section on /collect/{dataset}: it renders,
 * visibility/permissions are correct, and it never leaks package_path. See
 * DatasetReleaseTest for the release-building logic itself.
 */
class DatasetReleaseUiTest extends TestCase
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

    public function test_the_section_appears_on_a_completed_dataset_page(): void
    {
        $dataset = $this->createDataset();

        $response = $this->get(route('collect.show', $dataset));

        $response->assertOk();
        $response->assertSee(__('app.dataset_release_title'));
    }

    public function test_a_guest_sees_only_released_rows_and_no_create_form(): void
    {
        $dataset = $this->createDataset();
        $this->makeRelease($dataset, DatasetRelease::STATUS_RELEASED, '1.0.0');
        $this->makeRelease($dataset, DatasetRelease::STATUS_DRAFT, '2.0.0');

        $response = $this->get(route('collect.show', $dataset));

        $response->assertOk();
        $response->assertSee('1.0.0');
        $response->assertDontSee('2.0.0');
        $response->assertDontSee(__('app.dataset_release_create_title'));
    }

    public function test_an_active_admin_sees_every_status_and_the_create_form(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $dataset = $this->createDataset();
        $this->makeRelease($dataset, DatasetRelease::STATUS_RELEASED, '1.0.0');
        $this->makeRelease($dataset, DatasetRelease::STATUS_DRAFT, '2.0.0');

        $response = $this->actingAs($admin)->get(route('collect.show', $dataset));

        $response->assertOk();
        $response->assertSee('1.0.0');
        $response->assertSee('2.0.0');
        $response->assertSee(__('app.dataset_release_create_title'));
    }

    public function test_a_regular_member_does_not_see_the_create_form(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);
        $dataset = $this->createDataset();

        $response = $this->actingAs($member)->get(route('collect.show', $dataset));

        $response->assertOk();
        $response->assertDontSee(__('app.dataset_release_create_title'));
    }

    public function test_the_page_renders_in_arabic_and_english(): void
    {
        $dataset = $this->createDataset();
        $this->makeRelease($dataset, DatasetRelease::STATUS_RELEASED, '1.0.0');

        $this->withSession(['locale' => 'ar'])
            ->get(route('collect.show', $dataset))
            ->assertOk()
            ->assertSee('الإصدارات');

        $this->withSession(['locale' => 'en'])
            ->get(route('collect.show', $dataset))
            ->assertOk()
            ->assertSee('Releases');
    }

    public function test_no_inline_styles_in_the_releases_partial(): void
    {
        $partial = file_get_contents(resource_path('views/partials/dataset-releases-section.blade.php'));

        $this->assertStringNotContainsString('style="', $partial);
    }

    public function test_package_path_is_never_rendered_on_the_page(): void
    {
        $dataset = $this->createDataset();
        $release = $this->makeRelease($dataset, DatasetRelease::STATUS_RELEASED, '1.0.0');
        $release->update(['package_path' => 'releases/dataset_'.$dataset->id.'_v1.0.0.zip']);

        $response = $this->get(route('collect.show', $dataset));

        $response->assertOk();
        $response->assertDontSee('package_path');
        $response->assertDontSee('releases/dataset_'.$dataset->id, false);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function createDataset(array $attributes = []): Dataset
    {
        $dataset = Dataset::create(array_merge([
            'name' => 'Release UI Test '.uniqid(),
            'status' => Dataset::STATUS_COMPLETED,
            'completed_at' => now(),
            'target_count' => 1,
        ], $attributes));

        if (is_dir(storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id)))) {
            $dataset->delete();

            return $this->createDataset($attributes);
        }

        $this->pathsToCleanUp[] = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));

        Contract::create([
            'dataset_id' => $dataset->id,
            'address' => '0x'.str_repeat('1', 40),
            'contract_name' => 'Fixture',
            'category' => 'token',
            'verification_status' => 'Ready',
            'source_files' => [],
            'collected_at_utc' => now(),
        ]);

        return $dataset;
    }

    private function makeRelease(Dataset $dataset, string $status, string $version): DatasetRelease
    {
        return DatasetRelease::create([
            'dataset_id' => $dataset->id,
            'version' => $version,
            'schema_version' => '1.0.0',
            'fingerprint_sha256' => str_repeat('0', 64),
            'status' => $status,
            'contracts_count' => 1,
        ]);
    }
}
