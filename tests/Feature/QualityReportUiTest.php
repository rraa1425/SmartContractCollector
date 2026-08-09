<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers the "جودة البيانات" section on /collect/{dataset} for completed
 * datasets: it renders, the download link works for anyone, and only an
 * active admin can regenerate the report. See QualityReportTest for the
 * report-building logic itself.
 */
class QualityReportUiTest extends TestCase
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
        $this->makeContract($dataset);

        $response = $this->get(route('collect.show', $dataset));

        $response->assertOk();
        $response->assertSee(__('app.quality_report_title'));
        $response->assertSee(__('app.quality_report_download_button'));
    }

    public function test_the_section_does_not_appear_on_a_draft_dataset_page(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_DRAFT, 'completed_at' => null]);

        $response = $this->get(route('collect.show', $dataset));

        $response->assertOk();
        $response->assertDontSee(__('app.quality_report_title'));
    }

    public function test_downloading_the_report_works_for_a_guest(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset);

        $response = $this->get(route('quality-report.download', $dataset));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/json');
        $payload = json_decode($response->getContent(), true);
        $this->assertSame('1.0', $payload['schema_version']);
    }

    public function test_an_admin_can_regenerate_the_report(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $dataset = $this->createDataset();
        $this->makeContract($dataset);

        $response = $this->actingAs($admin)->post(route('admin.datasets.quality-report.regenerate', $dataset));

        $response->assertRedirect(route('collect.show', $dataset));
        $response->assertSessionHas('status', 'quality-report-regenerated');
    }

    public function test_a_regular_member_cannot_regenerate_the_report(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);
        $dataset = $this->createDataset();
        $this->makeContract($dataset);

        $response = $this->actingAs($member)->post(route('admin.datasets.quality-report.regenerate', $dataset));

        $response->assertForbidden();
    }

    public function test_a_guest_cannot_regenerate_the_report(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset);

        $response = $this->post(route('admin.datasets.quality-report.regenerate', $dataset));

        $response->assertRedirect(route('login'));
    }

    public function test_the_page_renders_in_arabic_and_english(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset);

        $this->withSession(['locale' => 'ar'])
            ->get(route('collect.show', $dataset))
            ->assertOk()
            ->assertSee('جودة البيانات');

        $this->withSession(['locale' => 'en'])
            ->get(route('collect.show', $dataset))
            ->assertOk()
            ->assertSee('Data Quality');
    }

    public function test_the_quality_report_section_has_no_inline_styles(): void
    {
        $partial = file_get_contents(resource_path('views/partials/quality-report-section.blade.php'));

        $this->assertStringNotContainsString('style="', $partial);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function createDataset(array $attributes = []): Dataset
    {
        $dataset = Dataset::create(array_merge([
            'name' => 'Quality UI Test '.uniqid(),
            'status' => Dataset::STATUS_COMPLETED,
            'completed_at' => now(),
            'target_count' => 1,
        ], $attributes));

        if (is_dir(storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id)))) {
            $dataset->delete();

            return $this->createDataset($attributes);
        }

        $this->pathsToCleanUp[] = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));

        return $dataset;
    }

    private function makeContract(Dataset $dataset): Contract
    {
        return Contract::create([
            'dataset_id' => $dataset->id,
            'address' => '0x'.str_repeat('1', 40),
            'contract_name' => 'Fixture',
            'category' => 'token',
            'verification_status' => 'Ready',
            'source_files' => [],
            'collected_at_utc' => now(),
        ]);
    }
}
