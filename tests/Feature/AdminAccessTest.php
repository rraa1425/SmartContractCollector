<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Models\User;
use App\Services\SystemSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_from_admin_dashboard_to_login(): void
    {
        $response = $this->get('/admin');

        $response->assertRedirect(route('login'));
    }

    public function test_guest_is_redirected_from_admin_settings_to_login(): void
    {
        $response = $this->get('/admin/settings');

        $response->assertRedirect(route('login'));
    }

    public function test_regular_authenticated_user_gets_403_on_admin_dashboard(): void
    {
        $user = User::factory()->create(['is_admin' => false]);

        $response = $this->actingAs($user)->get('/admin');

        $response->assertStatus(403);
    }

    public function test_admin_can_open_settings_page(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $response = $this->actingAs($admin)->get(route('admin.settings.edit'));

        $response->assertOk();
        $response->assertSee(__('app.admin_settings_title'));
    }

    public function test_etherscan_api_key_is_stored_encrypted_not_plaintext(): void
    {
        $service = app(SystemSettingsService::class);
        $service->set('etherscan_api_key', 'plain-secret-abcd1234');

        $row = SystemSetting::query()->where('key', 'etherscan_api_key')->first();

        $this->assertNotNull($row);
        $this->assertTrue((bool) $row->is_encrypted);
        $this->assertStringNotContainsString('plain-secret-abcd1234', (string) $row->value);
        $this->assertSame('plain-secret-abcd1234', $service->get('etherscan_api_key'));
    }

    public function test_full_api_key_never_appears_in_settings_html(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        app(SystemSettingsService::class)->set('etherscan_api_key', 'super-secret-key-99999999');

        $response = $this->actingAs($admin)->get(route('admin.settings.edit'));

        $response->assertOk();
        $response->assertDontSee('super-secret-key-99999999');
        $response->assertSee('9999');
    }

    public function test_collector_path_outside_project_collector_folder_is_rejected(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $outsideFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'evil_'.uniqid().'.py';
        file_put_contents($outsideFile, '# not the real collector script');

        $pythonPath = $this->fakePythonExecutablePath();

        $response = $this->actingAs($admin)->put(route('admin.settings.update'), [
            'collector_python' => $pythonPath,
            'collector_path' => $outsideFile,
        ]);

        $response->assertSessionHasErrors('collector_path');

        @unlink($outsideFile);
        $this->cleanupFakePythonExecutable($pythonPath);
    }

    public function test_delete_etherscan_api_key_checkbox_removes_saved_key(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        app(SystemSettingsService::class)->set('etherscan_api_key', 'to-be-deleted-1234');

        $pythonPath = $this->fakePythonExecutablePath();

        $response = $this->actingAs($admin)->put(route('admin.settings.update'), [
            'collector_python' => $pythonPath,
            'collector_path' => base_path('collector/collect_etherscan.py'),
            'delete_etherscan_api_key' => '1',
        ]);

        $response->assertRedirect(route('admin.settings.edit'));
        $this->assertNull(app(SystemSettingsService::class)->get('etherscan_api_key'));

        $this->cleanupFakePythonExecutable($pythonPath);
    }

    /**
     * Leaving collector_python/collector_path blank must succeed (not fail
     * validation) — it clears any admin-panel override so
     * App\Services\CollectorService falls back to the COLLECTOR_PYTHON/
     * COLLECTOR_SCRIPT env vars and then to runtime auto-detection. This is
     * what makes the settings page usable on a fresh deploy before anyone
     * has typed a path into it.
     */
    public function test_leaving_collector_paths_blank_is_accepted_and_clears_any_saved_override(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $pythonPath = $this->fakePythonExecutablePath();
        app(SystemSettingsService::class)->set('collector_python', $pythonPath);
        app(SystemSettingsService::class)->set('collector_path', base_path('collector/collect_etherscan.py'));

        $response = $this->actingAs($admin)->put(route('admin.settings.update'), [
            'collector_python' => '',
            'collector_path' => '',
        ]);

        $response->assertRedirect(route('admin.settings.edit'));
        $response->assertSessionDoesntHaveErrors(['collector_python', 'collector_path']);
        $this->assertNull(app(SystemSettingsService::class)->get('collector_python'));
        $this->assertNull(app(SystemSettingsService::class)->get('collector_path'));

        $this->cleanupFakePythonExecutable($pythonPath);
    }

    public function test_login_form_includes_csrf_token(): void
    {
        $response = $this->get(route('login'));

        $response->assertOk();
        $response->assertSee('_token', false);
    }

    public function test_settings_form_includes_csrf_token(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $response = $this->actingAs($admin)->get(route('admin.settings.edit'));

        $response->assertOk();
        $response->assertSee('_token', false);
    }

    /**
     * Create a throwaway file whose name satisfies the collector_python
     * validation rule (python.exe on Windows, python/python3 elsewhere) so
     * settings-update tests can pass validation without depending on a
     * real Python installation being present.
     */
    private function fakePythonExecutablePath(): string
    {
        $name = PHP_OS_FAMILY === 'Windows' ? 'python.exe' : 'python3';
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fake_python_'.uniqid();
        mkdir($dir, 0755, true);
        $path = $dir.DIRECTORY_SEPARATOR.$name;
        file_put_contents($path, '');

        return $path;
    }

    private function cleanupFakePythonExecutable(string $path): void
    {
        @unlink($path);
        @rmdir(dirname($path));
    }
}
