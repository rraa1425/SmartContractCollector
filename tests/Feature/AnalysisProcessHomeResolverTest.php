<?php

namespace Tests\Feature;

use App\Models\AnalysisTool;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisProcessHomeResolver;
use App\Services\Analysis\AnalysisToolRegistry;
use App\Services\SystemSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Mockery;
use ReflectionClass;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers App\Services\Analysis\AnalysisProcessHomeResolver — the portable
 * HOME/USERPROFILE fallback that fixes a real, confirmed failure: a
 * web-server service account (e.g. Apache/PHP-FPM) with no usable
 * HOME/USERPROFILE causes Python-based tools (Slither) to raise
 * "Could not determine home directory" only through the web UI, never
 * from an interactive shell where HOME/USERPROFILE are always set.
 *
 * Every test restores the real HOME/USERPROFILE/HOMEDRIVE/HOMEPATH
 * process environment variables in tearDown() — this class reads them
 * via getenv(), so a test that changes them via putenv() must never leak
 * into another test or the actual environment the suite continues to run
 * in. No test here ever asserts a specific machine's real username/path;
 * every real directory used is created fresh under sys_get_temp_dir()
 * and removed again afterward.
 *
 * PHP_OS_FAMILY is a fixed runtime constant — this suite genuinely runs
 * on one OS at a time, so a handful of tests below use Reflection to call
 * private, filesystem-free pattern-matching methods directly so both the
 * Windows and the POSIX executable-path patterns are verified regardless
 * of which OS actually runs the suite. Every other test exercises the
 * real, unconditional code path (HOME/USERPROFILE/ANALYSIS_TOOL_HOME
 * resolution is never OS-gated) against a genuinely existing, readable
 * directory.
 */
class AnalysisProcessHomeResolverTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private const ENV_KEYS = ['HOME', 'USERPROFILE', 'HOMEDRIVE', 'HOMEPATH', 'APPDATA', 'LOCALAPPDATA', 'PYTHONNOUSERSITE'];

    /** @var array<string, string|false> */
    private array $originalEnv = [];

    /** @var list<string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::ENV_KEYS as $key) {
            $this->originalEnv[$key] = getenv($key);
        }

        // No test relies on this project's own .env ANALYSIS_TOOL_HOME
        // (there isn't one) — explicitly nulled so every test starts from
        // the same "not configured" baseline regardless of the machine's
        // real .env file.
        Config::set('analysis.tool_home', null);
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv("{$key}={$value}");
            }
        }

        // Reverse order: nested directories (e.g. a manually registered
        // \AppData\Roaming under a makeTempDir() home) must be removed
        // before their still-tracked parent, or the parent's rmdir() would
        // fail silently on a non-empty directory and leak temp folders.
        foreach (array_reverse($this->tempDirs) as $dir) {
            if (is_dir($dir)) {
                @rmdir($dir);
            }
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // 1. Explicit ANALYSIS_TOOL_HOME precedence
    // ---------------------------------------------------------------

    public function test_configured_analysis_tool_home_takes_precedence_over_everything(): void
    {
        $configured = $this->makeTempDir();
        $callerHome = $this->makeTempDir();

        Config::set('analysis.tool_home', $configured);
        $this->clearProcessEnv();

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides(['HOME' => $callerHome]);

        $this->assertSame($configured, $overrides['HOME']);
        $this->assertSame($configured, $overrides['USERPROFILE']);
    }

    public function test_configured_analysis_tool_home_is_ignored_when_it_does_not_exist(): void
    {
        // Not asserted as a total [] result: on a POSIX host with a
        // working account lookup, automatic detection (step 4) may
        // legitimately still find a real, valid home directory once the
        // bad config is discarded — that is correct fallback behavior,
        // not a bug. What must never happen is the invalid configured
        // path itself being used.
        $invalid = $this->nonExistentPath();
        Config::set('analysis.tool_home', $invalid);
        $this->clearProcessEnv();

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertNotSame($invalid, $overrides['HOME'] ?? null);
    }

    public function test_configured_analysis_tool_home_rejects_a_relative_path(): void
    {
        Config::set('analysis.tool_home', 'relative/path');
        $this->clearProcessEnv();

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertNotSame('relative/path', $overrides['HOME'] ?? null);
    }

    // ---------------------------------------------------------------
    // 2. Process-environment resolution (HOME / USERPROFILE / HOMEDRIVE+
    // HOMEPATH) — this code path is identical regardless of host OS
    // (only the HOMEDRIVE+HOMEPATH combination is Windows-only), so the
    // same test mechanism genuinely proves both the "Windows environment
    // resolution" and "POSIX/Linux HOME resolution" requirements: HOME is
    // checked first, on every OS, before any Windows-only fallback.
    // ---------------------------------------------------------------

    public function test_resolves_from_the_home_environment_variable(): void
    {
        $dir = $this->makeTempDir();
        $this->clearProcessEnv();
        putenv("HOME={$dir}");

        $this->assertSame($dir, (new AnalysisProcessHomeResolver())->resolve());
    }

    public function test_resolves_from_the_userprofile_environment_variable_when_home_is_absent(): void
    {
        $dir = $this->makeTempDir();
        $this->clearProcessEnv();
        putenv("USERPROFILE={$dir}");

        $this->assertSame($dir, (new AnalysisProcessHomeResolver())->resolve());
    }

    public function test_windows_homedrive_and_homepath_are_combined_when_home_and_userprofile_are_absent(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('HOMEDRIVE+HOMEPATH is a Windows-only fallback.');
        }

        $dir = $this->makeTempDir();
        $this->clearProcessEnv();

        // Split the real, freshly created temp dir back into its
        // drive/path components — never a hardcoded drive letter or
        // username.
        $drive = substr($dir, 0, 2);
        $path = substr($dir, 2);

        putenv("HOMEDRIVE={$drive}");
        putenv("HOMEPATH={$path}");

        $this->assertSame($dir, (new AnalysisProcessHomeResolver())->resolve());
    }

    public function test_an_unsafe_home_environment_value_is_rejected_and_falls_through(): void
    {
        $this->skipIfNativeAccountLookupWouldSucceed();
        $this->clearProcessEnv();
        putenv('HOME=~');

        $this->assertNull((new AnalysisProcessHomeResolver())->resolve());
    }

    // ---------------------------------------------------------------
    // 3. Executable-path derivation — Windows and POSIX patterns, tested
    // as pure pattern-matching via Reflection so both are verified
    // regardless of the host OS actually running this suite.
    // ---------------------------------------------------------------

    public function test_windows_executable_path_derivation_pattern(): void
    {
        $candidate = $this->invokeCandidateFromExecutablePath(
            'C:\\Users\\service-account\\AppData\\Roaming\\Python\\Python313\\Scripts\\slither.exe'
        );

        $this->assertSame('C:\\Users\\service-account', $candidate);
    }

    public function test_linux_executable_path_derivation_pattern(): void
    {
        $candidate = $this->invokeCandidateFromExecutablePath('/home/deploy/.local/bin/slither');

        $this->assertSame('/home/deploy', $candidate);
    }

    public function test_macos_executable_path_derivation_pattern(): void
    {
        $candidate = $this->invokeCandidateFromExecutablePath('/Users/deploy/Library/Python/3.11/bin/slither');

        $this->assertSame('/Users/deploy', $candidate);
    }

    public function test_an_unrecognized_executable_path_shape_derives_no_candidate(): void
    {
        $this->assertNull($this->invokeCandidateFromExecutablePath('\\\\fileserver\\share\\tools\\slither.exe'));
        $this->assertNull($this->invokeCandidateFromExecutablePath('slither'));
        $this->assertNull($this->invokeCandidateFromExecutablePath(null));
    }

    public function test_executable_path_derivation_on_this_host_os_end_to_end(): void
    {
        // Proves the FULL derive-then-safety-gate path (fromExecutablePath(),
        // not just the pure pattern match above) for whichever OS actually
        // runs this suite, without hardcoding a username. The pattern only
        // ever captures the top-level "C:\Users\<user>" segment (never a
        // deeper subpath), so the expected value is derived the same way
        // the resolver itself derives it — via the real, already-existing
        // sys_get_temp_dir() — rather than assumed.
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('POSIX end-to-end derivation requires a real /home or /Users directory.');
        }

        $temp = rtrim(sys_get_temp_dir(), '\\/');

        if (preg_match('#^([A-Za-z]:\\\\Users\\\\[^\\\\/]+)\\\\#', $temp.'\\', $matches) !== 1) {
            $this->markTestSkipped('This host\'s temp directory is not under a \\Users\\<user>\\ path.');
        }

        $expectedHome = $matches[1];
        $this->clearProcessEnv();

        $hint = $temp.'\\Scripts\\slither.exe';

        $this->assertSame($expectedHome, (new AnalysisProcessHomeResolver())->resolve($hint));
    }

    // ---------------------------------------------------------------
    // 4. Web-server / service-account behavior (the confirmed failure)
    // ---------------------------------------------------------------

    public function test_no_candidate_and_no_exception_when_the_process_has_no_home_at_all(): void
    {
        $this->skipIfNativeAccountLookupWouldSucceed();

        // Simulates exactly the confirmed failure: a web-server service
        // account with no HOME/USERPROFILE, no configured
        // ANALYSIS_TOOL_HOME, and no derivable executable-path hint.
        $this->clearProcessEnv();

        $resolver = new AnalysisProcessHomeResolver();

        $this->assertNull($resolver->resolve());
        $this->assertSame([], $resolver->environmentOverrides([]));
    }

    public function test_an_actionable_warning_is_logged_when_resolution_fails(): void
    {
        $this->skipIfNativeAccountLookupWouldSucceed();
        $this->clearProcessEnv();

        Log::shouldReceive('warning')
            ->once()
            ->with(Mockery::on(fn ($message) => str_contains($message, 'ANALYSIS_TOOL_HOME')));

        (new AnalysisProcessHomeResolver())->environmentOverrides([]);
    }

    public function test_the_failure_warning_is_logged_at_most_once_per_instance(): void
    {
        $this->skipIfNativeAccountLookupWouldSucceed();
        $this->clearProcessEnv();

        Log::shouldReceive('warning')->once();

        $resolver = new AnalysisProcessHomeResolver();
        $resolver->environmentOverrides([]);
        $resolver->environmentOverrides([]);
        $resolver->environmentOverrides([], 'C:\\nope\\slither.exe');
    }

    public function test_missing_posix_functions_never_throw_and_resolution_still_completes_safely(): void
    {
        // On Windows, fromNativeAccountLookup() never calls a posix_*
        // function at all (short-circuits immediately) — this proves
        // resolve() completes safely without one regardless of whether
        // the posix extension happens to be loaded on this machine.
        // Skipped on a POSIX host with a working lookup for the same
        // reason as the tests above: that is an intentional additional
        // fallback, not something to disable for this test.
        $this->skipIfNativeAccountLookupWouldSucceed();
        $this->clearProcessEnv();

        $this->assertNull((new AnalysisProcessHomeResolver())->resolve());
    }

    // ---------------------------------------------------------------
    // 4b. APPDATA derivation (Windows only) — the second, independent gap
    // that keeps a genuinely `pip install --user`-installed tool (e.g.
    // Slither) unusable under a web-server service account even after
    // HOME/USERPROFILE are fixed: CPython's own user-site-packages lookup
    // reads %APPDATA% directly, not HOME, and only falls back to a path
    // directly under HOME (never under HOME\AppData\Roaming, where `pip
    // install --user` actually writes) when APPDATA is entirely absent.
    // ---------------------------------------------------------------

    public function test_appdata_is_derived_alongside_home_when_absent_on_windows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('APPDATA derivation is a Windows-only concern.');
        }

        $home = $this->makeTempDir();
        $appData = $home.'\\AppData\\Roaming';
        mkdir($appData, 0777, true);
        $this->tempDirs[] = $home.'\\AppData';
        $this->tempDirs[] = $appData;

        $this->clearProcessEnv();
        putenv("HOME={$home}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertSame($home, $overrides['HOME']);
        $this->assertSame($appData, $overrides['APPDATA']);
    }

    public function test_appdata_is_not_set_when_no_appdata_roaming_directory_exists_under_the_resolved_home(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('APPDATA derivation is a Windows-only concern.');
        }

        // A real, safe HOME with no \AppData\Roaming child at all — the
        // resolver must never invent a path that doesn't exist.
        $home = $this->makeTempDir();
        $this->clearProcessEnv();
        putenv("HOME={$home}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertSame($home, $overrides['HOME']);
        $this->assertArrayNotHasKey('APPDATA', $overrides);
    }

    public function test_appdata_is_not_overridden_when_the_process_already_has_a_safe_one(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('APPDATA derivation is a Windows-only concern.');
        }

        $home = $this->makeTempDir();
        $realAppData = $this->makeTempDir();

        $this->clearProcessEnv();
        putenv("HOME={$home}");
        putenv("APPDATA={$realAppData}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        // The process's own real APPDATA is left alone (Symfony Process
        // inherits it automatically) — never overwritten with a derived
        // guess, and never even present in the override array.
        $this->assertArrayNotHasKey('APPDATA', $overrides);
    }

    public function test_caller_supplied_appdata_is_never_overridden(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('APPDATA derivation is a Windows-only concern.');
        }

        $home = $this->makeTempDir();
        $appData = $home.'\\AppData\\Roaming';
        mkdir($appData, 0777, true);
        $this->tempDirs[] = $home.'\\AppData';
        $this->tempDirs[] = $appData;

        $this->clearProcessEnv();
        putenv("HOME={$home}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides(['APPDATA' => 'C:\\caller-chosen']);

        $this->assertArrayNotHasKey('APPDATA', $overrides);
    }

    public function test_appdata_is_also_derived_for_an_explicitly_configured_analysis_tool_home(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('APPDATA derivation is a Windows-only concern.');
        }

        $configured = $this->makeTempDir();
        $appData = $configured.'\\AppData\\Roaming';
        mkdir($appData, 0777, true);
        $this->tempDirs[] = $configured.'\\AppData';
        $this->tempDirs[] = $appData;

        Config::set('analysis.tool_home', $configured);
        $this->clearProcessEnv();

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertSame($configured, $overrides['HOME']);
        $this->assertSame($appData, $overrides['APPDATA']);
    }

    public function test_appdata_is_never_set_on_posix(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('This proves the POSIX no-op branch specifically.');
        }

        $home = $this->makeTempDir();
        mkdir($home.'/AppData/Roaming', 0777, true);
        $this->tempDirs[] = $home.'/AppData';
        $this->tempDirs[] = $home.'/AppData/Roaming';

        $this->clearProcessEnv();
        putenv("HOME={$home}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertArrayNotHasKey('APPDATA', $overrides);
    }

    // ---------------------------------------------------------------
    // 4c. LOCALAPPDATA derivation (Windows only) — identical rules to
    // APPDATA above (§4b), derived independently since some tooling reads
    // LOCALAPPDATA instead of/alongside APPDATA.
    // ---------------------------------------------------------------

    public function test_localappdata_is_derived_alongside_home_when_absent_on_windows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('LOCALAPPDATA derivation is a Windows-only concern.');
        }

        $home = $this->makeTempDir();
        $localAppData = $home.'\\AppData\\Local';
        mkdir($localAppData, 0777, true);
        $this->tempDirs[] = $home.'\\AppData';
        $this->tempDirs[] = $localAppData;

        $this->clearProcessEnv();
        putenv("HOME={$home}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertSame($home, $overrides['HOME']);
        $this->assertSame($localAppData, $overrides['LOCALAPPDATA']);
    }

    public function test_localappdata_is_not_set_when_no_appdata_local_directory_exists_under_the_resolved_home(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('LOCALAPPDATA derivation is a Windows-only concern.');
        }

        $home = $this->makeTempDir();
        $this->clearProcessEnv();
        putenv("HOME={$home}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertArrayNotHasKey('LOCALAPPDATA', $overrides);
    }

    public function test_localappdata_is_not_overridden_when_the_process_already_has_a_safe_one(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('LOCALAPPDATA derivation is a Windows-only concern.');
        }

        $home = $this->makeTempDir();
        $realLocalAppData = $this->makeTempDir();

        $this->clearProcessEnv();
        putenv("HOME={$home}");
        putenv("LOCALAPPDATA={$realLocalAppData}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertArrayNotHasKey('LOCALAPPDATA', $overrides);
    }

    public function test_caller_supplied_localappdata_is_never_overridden(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('LOCALAPPDATA derivation is a Windows-only concern.');
        }

        $home = $this->makeTempDir();
        $localAppData = $home.'\\AppData\\Local';
        mkdir($localAppData, 0777, true);
        $this->tempDirs[] = $home.'\\AppData';
        $this->tempDirs[] = $localAppData;

        $this->clearProcessEnv();
        putenv("HOME={$home}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides(['LOCALAPPDATA' => 'C:\\caller-chosen']);

        $this->assertArrayNotHasKey('LOCALAPPDATA', $overrides);
    }

    public function test_appdata_and_localappdata_are_both_derived_together_when_both_exist(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('APPDATA/LOCALAPPDATA derivation is a Windows-only concern.');
        }

        $home = $this->makeTempDir();
        $appData = $home.'\\AppData\\Roaming';
        $localAppData = $home.'\\AppData\\Local';
        mkdir($appData, 0777, true);
        mkdir($localAppData, 0777, true);
        $this->tempDirs[] = $home.'\\AppData';
        $this->tempDirs[] = $appData;
        $this->tempDirs[] = $localAppData;

        $this->clearProcessEnv();
        putenv("HOME={$home}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertSame($appData, $overrides['APPDATA']);
        $this->assertSame($localAppData, $overrides['LOCALAPPDATA']);
    }

    public function test_localappdata_is_never_set_on_posix(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('This proves the POSIX no-op branch specifically.');
        }

        $home = $this->makeTempDir();
        mkdir($home.'/AppData/Local', 0777, true);
        $this->tempDirs[] = $home.'/AppData';
        $this->tempDirs[] = $home.'/AppData/Local';

        $this->clearProcessEnv();
        putenv("HOME={$home}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertArrayNotHasKey('LOCALAPPDATA', $overrides);
    }

    // ---------------------------------------------------------------
    // 4d. PYTHONNOUSERSITE — the resolver never sets, reads, or overrides
    // it (task requirement: "do not blindly override it"). Diagnosing
    // whether it contributes to the confirmed failure is handled entirely
    // by AnalysisCommandRunner's bounded diagnostics (see
    // AnalysisCommandRunnerTest), not by this resolver.
    // ---------------------------------------------------------------

    public function test_pythonnousersite_is_never_touched_by_the_resolver(): void
    {
        $home = $this->makeTempDir();
        $this->clearProcessEnv();
        putenv("HOME={$home}");
        putenv('PYTHONNOUSERSITE=1');

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertArrayNotHasKey('PYTHONNOUSERSITE', $overrides);
    }

    // ---------------------------------------------------------------
    // 4e. PYTHONUSERBASE — the admin-configurable "بيئة تشغيل أدوات
    // التحليل" override (see App\Services\SystemSettingsService and
    // Admin\AnalysisToolsController::updateEnvironment()). Confirmed on a
    // real machine where HOME/USERPROFILE/APPDATA/LOCALAPPDATA were
    // already present and readable in the Apache process yet Slither
    // still failed with "ModuleNotFoundError: No module named 'slither'"
    // — unlike HOME/APPDATA/LOCALAPPDATA this is never auto-derived, only
    // ever an explicit saved admin decision, cross-platform (not
    // Windows-only) since PYTHONUSERBASE is read by CPython on every OS.
    // ---------------------------------------------------------------

    public function test_no_pythonuserbase_key_is_added_when_no_setting_is_saved(): void
    {
        $home = $this->makeTempDir();
        $this->clearProcessEnv();
        putenv("HOME={$home}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertArrayNotHasKey('PYTHONUSERBASE', $overrides);
    }

    /**
     * A setting explicitly saved as blank ('') is indistinguishable from
     * "never saved" — SystemSettingsService::set() already stores blank as
     * null (see its own $value === '' => null branch) — so this proves
     * the resolver's fallback (no PYTHONUSERBASE key added at all) applies
     * identically to both the "missing" and "blank" cases, matching the
     * confirmed regression's fix requirement precisely.
     */
    public function test_an_explicitly_blank_saved_pythonuserbase_is_treated_the_same_as_missing(): void
    {
        $home = $this->makeTempDir();
        app(SystemSettingsService::class)->set('PYTHONUSERBASE', '');

        $this->clearProcessEnv();
        putenv("HOME={$home}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertArrayNotHasKey('PYTHONUSERBASE', $overrides);
        $this->assertSame($home, $overrides['HOME']);
    }

    public function test_a_valid_saved_pythonuserbase_is_added(): void
    {
        $home = $this->makeTempDir();
        $userBase = $this->makeTempDir();
        app(SystemSettingsService::class)->set('PYTHONUSERBASE', $userBase);

        $this->clearProcessEnv();
        putenv("HOME={$home}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertSame($userBase, $overrides['PYTHONUSERBASE']);
    }

    public function test_a_saved_pythonuserbase_is_applied_even_when_the_caller_already_supplies_home(): void
    {
        $userBase = $this->makeTempDir();
        app(SystemSettingsService::class)->set('PYTHONUSERBASE', $userBase);

        $callerHome = $this->makeTempDir();

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides(['HOME' => $callerHome]);

        $this->assertSame($userBase, $overrides['PYTHONUSERBASE']);
        // The caller's own HOME is still never overridden — only
        // PYTHONUSERBASE is independently added.
        $this->assertArrayNotHasKey('HOME', $overrides);
    }

    public function test_a_saved_pythonuserbase_is_applied_even_when_home_resolution_fails(): void
    {
        $this->skipIfNativeAccountLookupWouldSucceed();

        $userBase = $this->makeTempDir();
        app(SystemSettingsService::class)->set('PYTHONUSERBASE', $userBase);

        $this->clearProcessEnv();

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertSame($userBase, $overrides['PYTHONUSERBASE']);
        $this->assertArrayNotHasKey('HOME', $overrides);
    }

    public function test_an_invalid_saved_pythonuserbase_is_rejected_and_never_logs_the_actual_path(): void
    {
        $home = $this->makeTempDir();
        $missing = $this->nonExistentPath();
        app(SystemSettingsService::class)->set('PYTHONUSERBASE', $missing);

        $this->clearProcessEnv();
        putenv("HOME={$home}");

        Log::shouldReceive('warning')
            ->once()
            ->with(Mockery::on(function ($message) use ($missing) {
                return str_contains($message, 'PYTHONUSERBASE') && ! str_contains($message, $missing);
            }));

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertArrayNotHasKey('PYTHONUSERBASE', $overrides);
    }

    public function test_caller_supplied_pythonuserbase_is_never_overridden(): void
    {
        $home = $this->makeTempDir();
        $userBase = $this->makeTempDir();
        app(SystemSettingsService::class)->set('PYTHONUSERBASE', $userBase);

        $this->clearProcessEnv();
        putenv("HOME={$home}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides(['PYTHONUSERBASE' => 'C:\\caller-chosen']);

        $this->assertArrayNotHasKey('PYTHONUSERBASE', $overrides);
    }

    /**
     * Regression proof for §"Existing HOME, USERPROFILE, APPDATA,
     * LOCALAPPDATA, and PYTHONNOUSERSITE behavior remains unchanged" —
     * a saved PYTHONUSERBASE setting is purely additive and never changes
     * how HOME/USERPROFILE/APPDATA/LOCALAPPDATA are computed.
     */
    public function test_pythonuserbase_does_not_affect_home_userprofile_appdata_localappdata_computation(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('APPDATA/LOCALAPPDATA derivation is a Windows-only concern.');
        }

        $home = $this->makeTempDir();
        $appData = $home.'\\AppData\\Roaming';
        $localAppData = $home.'\\AppData\\Local';
        mkdir($appData, 0777, true);
        mkdir($localAppData, 0777, true);
        $this->tempDirs[] = $home.'\\AppData';
        $this->tempDirs[] = $appData;
        $this->tempDirs[] = $localAppData;

        $userBase = $this->makeTempDir();
        app(SystemSettingsService::class)->set('PYTHONUSERBASE', $userBase);

        $this->clearProcessEnv();
        putenv("HOME={$home}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides([]);

        $this->assertSame($home, $overrides['HOME']);
        $this->assertSame($home, $overrides['USERPROFILE']);
        $this->assertSame($appData, $overrides['APPDATA']);
        $this->assertSame($localAppData, $overrides['LOCALAPPDATA']);
        $this->assertSame($userBase, $overrides['PYTHONUSERBASE']);
    }

    public function test_availability_checks_pass_the_saved_pythonuserbase_through_to_the_command_runner(): void
    {
        $userBase = $this->makeTempDir();
        app(SystemSettingsService::class)->set('PYTHONUSERBASE', $userBase);

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok("v1.0\n"));

        $tool = AnalysisTool::create([
            'key' => 'home-resolver-pythonuserbase-wiring-tool', 'name' => 'PythonUserBase Wiring Tool', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/pythonuserbase-wiring-tool', 'version_command' => '--version', 'is_enabled' => true,
        ]);

        app(AnalysisToolRegistry::class)->checkAvailability($tool);

        $this->assertSame($userBase, $runner->calls[0]['env']['PYTHONUSERBASE']);
    }

    // ---------------------------------------------------------------
    // 5. Caller-supplied environment preservation and precedence
    // ---------------------------------------------------------------

    public function test_caller_supplied_home_takes_precedence_over_automatic_detection(): void
    {
        $wouldBeAutoDetected = $this->makeTempDir();
        $this->clearProcessEnv();
        putenv("HOME={$wouldBeAutoDetected}");

        $callerHome = $this->makeTempDir();

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides(['HOME' => $callerHome]);

        // Nothing is added — the caller already made an explicit choice,
        // so automatic detection is never consulted at all.
        $this->assertSame([], $overrides);
    }

    public function test_caller_supplied_userprofile_takes_precedence_over_automatic_detection(): void
    {
        $wouldBeAutoDetected = $this->makeTempDir();
        $this->clearProcessEnv();
        putenv("HOME={$wouldBeAutoDetected}");

        $overrides = (new AnalysisProcessHomeResolver())->environmentOverrides(['USERPROFILE' => 'C:\\whatever']);

        $this->assertSame([], $overrides);
    }

    // ---------------------------------------------------------------
    // 6. Rejection of unsafe/ambiguous candidates
    // ---------------------------------------------------------------

    public function test_rejects_tilde(): void
    {
        $this->assertFalse($this->invokeIsSafeDirectory('~'));
    }

    public function test_rejects_a_relative_path(): void
    {
        $this->assertFalse($this->invokeIsSafeDirectory('relative/dir'));
        $this->assertFalse($this->invokeIsSafeDirectory('..\\relative'));
    }

    public function test_rejects_filesystem_roots(): void
    {
        $this->assertFalse($this->invokeIsSafeDirectory('/'));

        if (PHP_OS_FAMILY === 'Windows') {
            $this->assertFalse($this->invokeIsSafeDirectory('C:\\'));
            $this->assertFalse($this->invokeIsSafeDirectory('C:'));
        }
    }

    public function test_rejects_a_nonexistent_directory(): void
    {
        $this->assertFalse($this->invokeIsSafeDirectory($this->nonExistentPath()));
    }

    public function test_rejects_known_windows_system_profiles(): void
    {
        $this->assertFalse($this->invokeIsSafeDirectory('C:\\Windows\\System32\\config\\systemprofile'));
        $this->assertFalse($this->invokeIsSafeDirectory('C:\\Users\\Default'));
        $this->assertFalse($this->invokeIsSafeDirectory('C:\\Users\\Public'));
        $this->assertFalse($this->invokeIsSafeDirectory('C:\\Users\\All Users'));
    }

    public function test_accepts_a_real_existing_readable_directory(): void
    {
        $dir = $this->makeTempDir();

        $this->assertTrue($this->invokeIsSafeDirectory($dir));
    }

    // ---------------------------------------------------------------
    // 7. No recursive or unbounded filesystem search
    // ---------------------------------------------------------------

    public function test_an_unmatched_executable_path_never_derives_a_candidate_regardless_of_depth(): void
    {
        // A long, unrelated path with no recognized pattern anywhere in
        // it — proves this only ever pattern-matches the fixed prefixes,
        // never walks/searches the path or the filesystem looking for
        // one.
        $deepUnrelatedPath = '/opt/some/deeply/nested/unrelated/vendor/tooling/bin/slither';

        $this->assertNull($this->invokeCandidateFromExecutablePath($deepUnrelatedPath));
    }

    // ---------------------------------------------------------------
    // 8. Central wiring — proves the resolver is actually applied where
    // §"Environment behavior" item 1 requires it (availability checks),
    // not just implemented in isolation.
    // ---------------------------------------------------------------

    public function test_availability_checks_pass_the_resolved_home_through_to_the_command_runner(): void
    {
        $configured = $this->makeTempDir();
        Config::set('analysis.tool_home', $configured);

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok("v1.0\n"));

        $tool = AnalysisTool::create([
            'key' => 'home-resolver-wiring-tool', 'name' => 'Wiring Tool', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/wiring-tool', 'version_command' => '--version', 'is_enabled' => true,
        ]);

        app(AnalysisToolRegistry::class)->checkAvailability($tool);

        $this->assertSame($configured, $runner->calls[0]['env']['HOME']);
        $this->assertSame($configured, $runner->calls[0]['env']['USERPROFILE']);
    }

    public function test_availability_checks_pass_the_resolved_appdata_through_to_the_command_runner_on_windows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('APPDATA derivation is a Windows-only concern.');
        }

        $configured = $this->makeTempDir();
        $appData = $configured.'\\AppData\\Roaming';
        mkdir($appData, 0777, true);
        $this->tempDirs[] = $configured.'\\AppData';
        $this->tempDirs[] = $appData;

        Config::set('analysis.tool_home', $configured);

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok("v1.0\n"));

        $tool = AnalysisTool::create([
            'key' => 'home-resolver-appdata-wiring-tool', 'name' => 'AppData Wiring Tool', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/appdata-wiring-tool', 'version_command' => '--version', 'is_enabled' => true,
        ]);

        app(AnalysisToolRegistry::class)->checkAvailability($tool);

        $this->assertSame($appData, $runner->calls[0]['env']['APPDATA']);
    }

    public function test_availability_checks_pass_the_resolved_localappdata_through_to_the_command_runner_on_windows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('LOCALAPPDATA derivation is a Windows-only concern.');
        }

        $configured = $this->makeTempDir();
        $localAppData = $configured.'\\AppData\\Local';
        mkdir($localAppData, 0777, true);
        $this->tempDirs[] = $configured.'\\AppData';
        $this->tempDirs[] = $localAppData;

        Config::set('analysis.tool_home', $configured);

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok("v1.0\n"));

        $tool = AnalysisTool::create([
            'key' => 'home-resolver-localappdata-wiring-tool', 'name' => 'LocalAppData Wiring Tool', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/localappdata-wiring-tool', 'version_command' => '--version', 'is_enabled' => true,
        ]);

        app(AnalysisToolRegistry::class)->checkAvailability($tool);

        $this->assertSame($localAppData, $runner->calls[0]['env']['LOCALAPPDATA']);
    }

    public function test_no_home_or_userprofile_is_injected_when_resolution_fails_for_a_real_availability_check(): void
    {
        $this->skipIfNativeAccountLookupWouldSucceed();
        $this->clearProcessEnv();

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok("v1.0\n"));

        $tool = AnalysisTool::create([
            'key' => 'home-resolver-no-home-tool', 'name' => 'No Home Tool', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/no-home-tool', 'version_command' => '--version', 'is_enabled' => true,
        ]);

        app(AnalysisToolRegistry::class)->checkAvailability($tool);

        $this->assertSame([], $runner->calls[0]['env']);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * A handful of "total resolution failure" tests simulate a
     * web-server service account by clearing HOME/USERPROFILE — accurate
     * on Windows, where nothing else is ever tried. On a POSIX host with
     * a working posix extension, fromNativeAccountLookup() is an
     * intentional additional fallback that may still legitimately find
     * the real effective user's own home directory even with
     * HOME/USERPROFILE cleared — that is correct behavior, not a bug, so
     * those specific tests self-skip here rather than risk a false
     * failure on such a host.
     */
    private function skipIfNativeAccountLookupWouldSucceed(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }

        if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $this->markTestSkipped(
                'This host has a working POSIX account lookup, an intentional additional '
                .'fallback — total resolution failure is not reproducible here.'
            );
        }
    }

    private function clearProcessEnv(): void
    {
        foreach (self::ENV_KEYS as $key) {
            putenv($key);
        }
    }

    private function makeTempDir(): string
    {
        $dir = rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'ahr-test-'.uniqid();
        mkdir($dir);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function nonExistentPath(): string
    {
        return rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'ahr-does-not-exist-'.uniqid();
    }

    private function invokeIsSafeDirectory(?string $dir): bool
    {
        $method = (new ReflectionClass(AnalysisProcessHomeResolver::class))->getMethod('isSafeDirectory');
        $method->setAccessible(true);

        return $method->invoke(new AnalysisProcessHomeResolver(), $dir);
    }

    private function invokeCandidateFromExecutablePath(?string $path): ?string
    {
        $method = (new ReflectionClass(AnalysisProcessHomeResolver::class))->getMethod('candidateFromExecutablePath');
        $method->setAccessible(true);

        return $method->invoke(new AnalysisProcessHomeResolver(), $path);
    }
}
