<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SystemSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers "بيئة تشغيل أدوات التحليل" — the admin-configurable PYTHONUSERBASE
 * override on the existing "الإدارة → أدوات التحليل" page (see
 * Admin\AnalysisToolsController::updateEnvironment()). Reuses the exact
 * same SystemSettingsService/SystemSetting key-value store already covered
 * by AdminAccessTest for collector_python/collector_path/etherscan_api_key
 * — no second settings system, no new migration, so this file only adds
 * the parts specific to this one new allow-listed key: admin-only access,
 * validation (existing/readable directory only), quote/trailing-separator
 * normalization, and that the saved value round-trips onto the page.
 *
 * How PYTHONUSERBASE actually reaches an analysis subprocess (never a
 * global environment mutation) is covered separately by
 * AnalysisProcessHomeResolverTest and AnalysisCommandRunnerTest.
 */
class AnalysisToolsEnvironmentSettingTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->tempDirs) as $dir) {
            if (is_dir($dir)) {
                @rmdir($dir);
            }
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // Authorization — same conventions as the rest of this admin page
    // (see AnalysisToolUiTest::test_a_member_cannot_view_the_tools_page()).
    // ---------------------------------------------------------------

    public function test_a_guest_is_redirected_to_login(): void
    {
        // A valid CSRF token (no actingAs()) so this genuinely proves the
        // *auth* middleware redirects a guest, rather than CSRF rejecting
        // the request first for an unrelated reason — same reasoning as
        // AnalysisToolUiTest::postWithValidCsrf()'s optional $user.
        $response = $this->putWithValidCsrf(null, route('admin.analysis-tools.environment.update'), [
            'python_userbase' => '',
        ]);

        $response->assertRedirect(route('login'));
    }

    public function test_a_member_cannot_update_the_environment_setting(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);

        $response = $this->putWithValidCsrf($member, route('admin.analysis-tools.environment.update'), [
            'python_userbase' => '',
        ]);

        $response->assertForbidden();
    }

    // ---------------------------------------------------------------
    // Validation and persistence
    // ---------------------------------------------------------------

    public function test_an_admin_can_save_a_valid_directory_path(): void
    {
        $admin = $this->makeAdmin();
        $dir = $this->makeTempDir();

        $response = $this->putWithValidCsrf($admin, route('admin.analysis-tools.environment.update'), [
            'python_userbase' => $dir,
        ]);

        $response->assertRedirect(route('admin.analysis-tools.index'));
        $response->assertSessionDoesntHaveErrors('python_userbase');
        $this->assertSame($dir, app(SystemSettingsService::class)->get('PYTHONUSERBASE'));
    }

    public function test_saving_a_nonexistent_path_is_rejected_and_not_persisted(): void
    {
        $admin = $this->makeAdmin();
        $missing = rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'does-not-exist-'.uniqid();

        $response = $this->putWithValidCsrf($admin, route('admin.analysis-tools.environment.update'), [
            'python_userbase' => $missing,
        ]);

        $response->assertSessionHasErrors('python_userbase');
        $this->assertNull(app(SystemSettingsService::class)->get('PYTHONUSERBASE'));
    }

    public function test_leaving_the_field_blank_clears_any_previously_saved_value(): void
    {
        $admin = $this->makeAdmin();
        app(SystemSettingsService::class)->set('PYTHONUSERBASE', $this->makeTempDir());

        $response = $this->putWithValidCsrf($admin, route('admin.analysis-tools.environment.update'), [
            'python_userbase' => '',
        ]);

        $response->assertRedirect(route('admin.analysis-tools.index'));
        $response->assertSessionDoesntHaveErrors('python_userbase');
        $this->assertNull(app(SystemSettingsService::class)->get('PYTHONUSERBASE'));
    }

    public function test_a_path_longer_than_the_maximum_is_rejected(): void
    {
        $admin = $this->makeAdmin();

        $response = $this->putWithValidCsrf($admin, route('admin.analysis-tools.environment.update'), [
            'python_userbase' => str_repeat('a', 501),
        ]);

        $response->assertSessionHasErrors('python_userbase');
    }

    /**
     * Surrounding quotes (e.g. pasted from a Windows "Copy as path" action)
     * and a single trailing directory separator are stripped before
     * validation/storage — nothing else about the path is altered.
     */
    public function test_surrounding_quotes_and_a_trailing_separator_are_normalized(): void
    {
        $admin = $this->makeAdmin();
        $dir = $this->makeTempDir();
        $pasted = '"'.$dir.DIRECTORY_SEPARATOR.'"';

        $response = $this->putWithValidCsrf($admin, route('admin.analysis-tools.environment.update'), [
            'python_userbase' => $pasted,
        ]);

        $response->assertSessionDoesntHaveErrors('python_userbase');
        $this->assertSame($dir, app(SystemSettingsService::class)->get('PYTHONUSERBASE'));
    }

    /**
     * A valid path is never silently rewritten beyond the narrow
     * quote/trailing-separator normalization above — internal path content
     * (e.g. spaces, mixed case) is preserved exactly.
     */
    public function test_a_valid_path_with_internal_spaces_is_preserved_exactly(): void
    {
        $admin = $this->makeAdmin();
        $parent = rtrim(sys_get_temp_dir(), '\\/');
        $dir = $parent.DIRECTORY_SEPARATOR.'ahr env test '.uniqid();
        mkdir($dir);
        $this->tempDirs[] = $dir;

        $response = $this->putWithValidCsrf($admin, route('admin.analysis-tools.environment.update'), [
            'python_userbase' => $dir,
        ]);

        $response->assertSessionDoesntHaveErrors('python_userbase');
        $this->assertSame($dir, app(SystemSettingsService::class)->get('PYTHONUSERBASE'));
    }

    // ---------------------------------------------------------------
    // The saved value is reflected on the page immediately
    // ---------------------------------------------------------------

    public function test_the_saved_value_is_prefilled_on_the_analysis_tools_page(): void
    {
        $admin = $this->makeAdmin();
        $dir = $this->makeTempDir();
        app(SystemSettingsService::class)->set('PYTHONUSERBASE', $dir);

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        $response->assertSee(__('app.analysis_tools_environment_title'));
        $response->assertSee($dir);
    }

    public function test_no_value_is_prefilled_when_nothing_is_saved(): void
    {
        $admin = $this->makeAdmin();

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        $response->assertSee(__('app.analysis_tools_environment_pythonuserbase_label'));
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    }

    private function makeTempDir(): string
    {
        $dir = rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'ahr-env-test-'.uniqid();
        mkdir($dir);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    /**
     * Same established, proven pattern as AnalysisToolUiTest::
     * postWithValidCsrf() — a real session token paired with an identical
     * '_token' request field, so the project's normal CSRF middleware
     * genuinely passes rather than being bypassed, excluded, or disabled.
     */
    private function putWithValidCsrf(?User $user, string $url, array $data = [])
    {
        $token = 'test-csrf-token';

        $request = $this->withSession(['_token' => $token]);

        if ($user !== null) {
            $request = $request->actingAs($user);
        }

        return $request->put($url, array_merge($data, ['_token' => $token]));
    }
}
