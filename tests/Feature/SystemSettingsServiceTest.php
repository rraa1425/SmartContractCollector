<?php

namespace Tests\Feature;

use App\Services\SystemSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Focused, direct coverage for App\Services\SystemSettingsService's
 * ALLOWED_KEYS allowlist — added specifically to prove and guard against
 * the confirmed regression: "RuntimeException: Unknown system setting
 * key: PYTHONUSERBASE", thrown from assertAllowedKey() (called by both
 * get() and set()) whenever a key is not in ALLOWED_KEYS.
 *
 * PYTHONUSERBASE is read by App\Services\Analysis\
 * AnalysisProcessHomeResolver::withPythonUserBase() (the "بيئة تشغيل
 * أدوات التحليل" admin override consumed only when launching a
 * Python-based analysis subprocess, e.g. Slither) and written by
 * Admin\AnalysisToolsController::updateEnvironment() — both already assume
 * it is a genuinely allow-listed key; this file tests SystemSettingsService
 * itself, directly, independent of either caller, so a future regression
 * here is caught at the exact layer it would reoccur in.
 *
 * assertAllowedKey()'s protection is never bypassed, caught, or weakened
 * anywhere in this project to make PYTHONUSERBASE work — it was added to
 * ALLOWED_KEYS, the single centralized list every other setting (
 * collector_python, collector_path, etherscan_api_key) already goes
 * through. This file also proves that protection remains fully active for
 * any other, genuinely unknown key.
 */
class SystemSettingsServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_pythonuserbase_is_included_in_the_centralized_allowlist(): void
    {
        $this->assertContains('PYTHONUSERBASE', SystemSettingsService::ALLOWED_KEYS);
    }

    /**
     * Neither call throws — this is the exact regression this test guards
     * against. Before the fix, both get() and set() threw "Unknown system
     * setting key: PYTHONUSERBASE" via assertAllowedKey().
     */
    public function test_pythonuserbase_is_accepted_as_a_known_setting_key(): void
    {
        $service = app(SystemSettingsService::class);

        $service->set('PYTHONUSERBASE', 'C:\\some\\test\\path');
        $value = $service->get('PYTHONUSERBASE');

        $this->assertSame('C:\\some\\test\\path', $value);
    }

    public function test_pythonuserbase_configured_value_round_trips_normally(): void
    {
        $service = app(SystemSettingsService::class);

        $this->assertNull($service->get('PYTHONUSERBASE'));
        $this->assertFalse($service->has('PYTHONUSERBASE'));

        $service->set('PYTHONUSERBASE', '/tmp/some/python/userbase');

        $this->assertTrue($service->has('PYTHONUSERBASE'));
        $this->assertSame('/tmp/some/python/userbase', $service->get('PYTHONUSERBASE'));

        // Clearing (set to null, matching a blank admin form field) removes
        // it again — never left in a half-configured state.
        $service->set('PYTHONUSERBASE', null);
        $this->assertNull($service->get('PYTHONUSERBASE'));
        $this->assertFalse($service->has('PYTHONUSERBASE'));
    }

    /**
     * PYTHONUSERBASE is never encrypted at rest (it is a local filesystem
     * path an admin configured, not a secret like etherscan_api_key) —
     * confirms it was added as a plain key, not accidentally added to
     * ENCRYPTED_KEYS too.
     */
    public function test_pythonuserbase_is_stored_unencrypted(): void
    {
        $service = app(SystemSettingsService::class);
        $service->set('PYTHONUSERBASE', 'C:\\plain\\path');

        $row = \App\Models\SystemSetting::query()->where('key', 'PYTHONUSERBASE')->first();

        $this->assertNotNull($row);
        $this->assertFalse((bool) $row->is_encrypted);
        $this->assertSame('C:\\plain\\path', $row->value);
    }

    public function test_an_unrelated_unknown_key_is_still_rejected_on_read(): void
    {
        $service = app(SystemSettingsService::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unknown system setting key: SOME_RANDOM_KEY');

        $service->get('SOME_RANDOM_KEY');
    }

    public function test_an_unrelated_unknown_key_is_still_rejected_on_write(): void
    {
        $service = app(SystemSettingsService::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unknown system setting key: ANOTHER_UNKNOWN_KEY');

        $service->set('ANOTHER_UNKNOWN_KEY', 'anything');
    }

    public function test_an_unrelated_unknown_key_is_still_rejected_on_forget(): void
    {
        $service = app(SystemSettingsService::class);

        $this->expectException(RuntimeException::class);

        $service->forget('YET_ANOTHER_UNKNOWN_KEY');
    }

    /**
     * A near-miss (wrong case, or a name that looks plausible but isn't
     * the real key) must still be rejected — proves the allowlist check is
     * an exact, case-sensitive match, never a fuzzy/prefix check.
     */
    public function test_a_lowercase_variant_of_pythonuserbase_is_not_silently_accepted(): void
    {
        $service = app(SystemSettingsService::class);

        $this->expectException(RuntimeException::class);

        $service->get('pythonuserbase');
    }

    public function test_the_other_three_pre_existing_keys_remain_unaffected(): void
    {
        $service = app(SystemSettingsService::class);

        foreach (['collector_python', 'collector_path', 'etherscan_api_key'] as $key) {
            $this->assertNull($service->get($key));
            $service->set($key, 'test-value-for-'.$key);
            $this->assertSame('test-value-for-'.$key, $service->get($key));
        }
    }
}
