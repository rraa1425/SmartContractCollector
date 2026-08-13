<?php

namespace App\Services\Analysis;

use App\Services\SystemSettingsService;
use Illuminate\Support\Facades\Log;

/**
 * Resolves a portable HOME/USERPROFILE (and, on Windows, APPDATA and
 * LOCALAPPDATA) value for spawned analysis-tool processes (availability
 * checks, install commands, and the actual tool execution) when the
 * current process's own environment doesn't already provide one — the
 * concrete failure this exists for: a web-server service account (e.g.
 * Apache/PHP-FPM on Windows) has no usable HOME/USERPROFILE at all, so
 * Python's `Path.home()` (part of Slither's own dependency chain) raises
 * "Could not determine home directory" even though the exact same command
 * succeeds from a developer's interactive shell, where HOME/USERPROFILE
 * are always set by the OS. A second, independent Windows-only gap exists
 * even once HOME/USERPROFILE are fixed: CPython's own user-site-packages
 * resolution reads `%APPDATA%` directly (not HOME), so a `pip install
 * --user` package (installed under `%APPDATA%\Python\...`) still reports
 * "No module named '<package>'" without it — see withAppData() below.
 * LOCALAPPDATA is derived the same way, for the same reason, for tooling
 * that reads it instead (e.g. some pip/pyenv caches).
 *
 * Deliberately conservative and portable — never tied to one machine,
 * username, Python version, web server, or hosting provider:
 *   1. ANALYSIS_TOOL_HOME (config('analysis.tool_home')), when it is an
 *      absolute, existing, readable directory — an explicit admin
 *      override, always honored first.
 *   2. A caller-supplied HOME/USERPROFILE already present in the $env
 *      array passed to environmentOverrides() — never overridden by
 *      automatic detection below.
 *   3. The current process's own HOME / USERPROFILE / HOMEDRIVE+HOMEPATH
 *      environment variables, if any already point at a safe directory.
 *   4. A native account lookup with no unavailable-extension dependency:
 *      POSIX (posix_getpwuid/posix_geteuid) on Linux/macOS when the
 *      posix extension happens to be loaded; nothing further is
 *      attempted on Windows beyond step 3, since no safe, extension-free
 *      native Windows account lookup exists without shelling out or
 *      requiring COM/WMI, which this class never does.
 *   5. A bounded candidate derived from the configured tool's own
 *      executable_path — only the immediate owning-user directory
 *      (Windows: C:\Users\<user>; POSIX: /home/<user> or /Users/<user>
 *      on macOS) is ever derived, never a guessed subpath.
 *
 * Every candidate from every step is passed through isSafeDirectory()
 * before being trusted: must be an absolute path, must not be "~" or a
 * relative path, must not be a filesystem root, must not be a known
 * Windows system profile (Default/Public/systemprofile/etc.) or a
 * Windows\System32\config\ path, and must actually exist and be
 * readable — proven with is_dir()/is_readable() only, never a directory
 * listing or a recursive scan of anything.
 *
 * When nothing safe is found, this returns null and callers keep working
 * exactly as they did before this class existed (no HOME/USERPROFILE is
 * injected) — see environmentOverrides(). A single actionable warning is
 * logged the first time that happens in this process, telling the admin
 * to set ANALYSIS_TOOL_HOME.
 *
 * Cached per instance only — bound as a singleton (see
 * AppServiceProvider) so the (cheap but non-zero) filesystem/POSIX checks
 * run at most once per candidate per request/CLI invocation, never
 * persisted anywhere beyond that.
 */
class AnalysisProcessHomeResolver
{
    /** @var array<string, ?string> */
    private array $cache = [];

    private bool $failureLogged = false;

    private bool $invalidPythonUserBaseLogged = false;

    /**
     * $settings is nullable/optional (rather than a strict required
     * dependency) purely so every existing `new AnalysisProcessHomeResolver()`
     * call across this class's own test suite keeps working unchanged —
     * the real container-resolved singleton (see AppServiceProvider)
     * always supplies a real SystemSettingsService here; settings() below
     * only ever falls back to app(SystemSettingsService::class) when a
     * caller constructed this class directly without one.
     */
    public function __construct(private readonly ?SystemSettingsService $settings = null)
    {
    }

    private function settings(): SystemSettingsService
    {
        return $this->settings ?? app(SystemSettingsService::class);
    }

    /**
     * The env overrides to merge into a caller's own $env array before
     * passing it to AnalysisCommandRunnerContract::run(). Every existing
     * key in $callerEnv is always preserved as-is (this only ever adds
     * HOME/USERPROFILE, never removes or rewrites anything the caller
     * already set) — see docblock above for the full precedence order.
     *
     * $executablePathHint is optional and only used as a last-resort
     * derivation source (step 5) — pass the tool's own executable_path
     * when available (local-process driver), or null (e.g. docker
     * driver, or when no path is configured).
     *
     * @param  array<string, string>  $callerEnv
     * @return array<string, string>
     */
    public function environmentOverrides(array $callerEnv, ?string $executablePathHint = null): array
    {
        $configured = $this->configuredHome();

        if ($configured !== null) {
            // An explicit admin override always wins — this is the whole
            // point of ANALYSIS_TOOL_HOME: fixing exactly this class of
            // failure on purpose, deliberately, for this machine. The
            // derived APPDATA follows the same "always wins" rule here
            // (never deferring to whatever APPDATA the process happens to
            // already have) — an admin who explicitly overrode HOME
            // clearly wants everything derived from it, consistently.
            return $this->withPythonUserBase(
                $this->withAppData(['HOME' => $configured, 'USERPROFILE' => $configured], $configured, $callerEnv, force: true),
                $callerEnv
            );
        }

        $callerHasHome = array_key_exists('HOME', $callerEnv) && $callerEnv['HOME'] !== '';
        $callerHasProfile = array_key_exists('USERPROFILE', $callerEnv) && $callerEnv['USERPROFILE'] !== '';

        if ($callerHasHome || $callerHasProfile) {
            // The caller already made an explicit choice for this one
            // call — automatic detection never overrides it. The saved
            // PYTHONUSERBASE admin override is independent of HOME/
            // USERPROFILE resolution though (an admin may need it set even
            // when the caller already supplies its own HOME), so it is
            // still applied here.
            return $this->withPythonUserBase([], $callerEnv);
        }

        $resolved = $this->resolve($executablePathHint);

        if ($resolved === null) {
            $this->logFailureOnce();

            return $this->withPythonUserBase([], $callerEnv);
        }

        return $this->withPythonUserBase(
            $this->withAppData(['HOME' => $resolved, 'USERPROFILE' => $resolved], $resolved, $callerEnv),
            $callerEnv
        );
    }

    /**
     * Adds a `PYTHONUSERBASE` override from the admin-configurable
     * "بيئة تشغيل أدوات التحليل" setting (see App\Services\
     * SystemSettingsService::ALLOWED_KEYS and
     * Admin\AnalysisToolsController::updateEnvironment()) — the second,
     * independent gap confirmed on a real machine where HOME/USERPROFILE/
     * APPDATA/LOCALAPPDATA are already present and readable in the Apache
     * process, yet Slither (installed via `pip install --user`, which
     * itself reads PYTHONUSERBASE when set, falling back to computing it
     * from APPDATA/HOME only when it is not) still fails with
     * "ModuleNotFoundError: No module named 'slither'". Unlike HOME/
     * APPDATA/LOCALAPPDATA, this is never auto-derived — it is only ever
     * an explicit, saved admin decision, applied consistently regardless
     * of whether HOME/USERPROFILE resolution above succeeded, failed, or
     * was skipped because the caller already supplied its own.
     *
     * Never overrides a caller-supplied PYTHONUSERBASE, never invents a
     * path, and fails safe (silently omits it, after one bounded, non-
     * sensitive diagnostic log entry) when the saved value no longer
     * points at a real, readable directory at the moment a process is
     * actually about to run — e.g. removed from disk after being saved.
     * The actual path value is never logged; see logInvalidPythonUserBaseOnce().
     *
     * @param  array<string, string>  $overrides
     * @param  array<string, string>  $callerEnv
     * @return array<string, string>
     */
    private function withPythonUserBase(array $overrides, array $callerEnv): array
    {
        if (array_key_exists('PYTHONUSERBASE', $callerEnv) && $callerEnv['PYTHONUSERBASE'] !== '') {
            return $overrides;
        }

        $configured = $this->settings()->get('PYTHONUSERBASE');

        if ($configured === null || $configured === '') {
            return $overrides;
        }

        if (! $this->isSafeDirectory($configured)) {
            $this->logInvalidPythonUserBaseOnce();

            return $overrides;
        }

        $overrides['PYTHONUSERBASE'] = $configured;

        return $overrides;
    }

    /**
     * Adds `APPDATA` and `LOCALAPPDATA` overrides alongside HOME/USERPROFILE,
     * Windows only — the concrete gap that lets a pip `--user` install
     * (e.g. Slither) still fail under a web-server service account even
     * after HOME/USERPROFILE are fixed: CPython's own `site._getuserbase()`
     * on Windows reads `%APPDATA%` directly, and only falls back to
     * `expanduser('~\Python')` (i.e. *directly* under HOME, never under
     * `HOME\AppData\Roaming`) when APPDATA is entirely absent. Since
     * `pip install --user` always writes to `%APPDATA%\Python\...`, a
     * process with HOME set but no APPDATA computes a *different*, empty
     * user-site-packages directory and reports "No module named
     * '<package>'" for a package that is genuinely installed — the same
     * class of environment gap HOME/USERPROFILE exists to close, just for
     * a second, independent Windows-specific variable. LOCALAPPDATA
     * (`HOME\AppData\Local`) is derived identically, for the same reason,
     * for tooling that reads it instead of/alongside APPDATA.
     *
     * Delegates each variable to withDerivedWindowsVar() — see there for
     * the shared precedence/safety rules (never overrides a caller-
     * supplied value, never invents a path that doesn't exist, is a no-op
     * on POSIX, and $force controls whether an already-present *process*
     * value also blocks the override).
     *
     * @param  array<string, string>  $overrides
     * @param  array<string, string>  $callerEnv
     * @return array<string, string>
     */
    private function withAppData(array $overrides, string $home, array $callerEnv, bool $force = false): array
    {
        $overrides = $this->withDerivedWindowsVar($overrides, $home, $callerEnv, 'APPDATA', 'AppData\\Roaming', $force);
        $overrides = $this->withDerivedWindowsVar($overrides, $home, $callerEnv, 'LOCALAPPDATA', 'AppData\\Local', $force);

        return $overrides;
    }

    /**
     * Shared implementation behind withAppData() — derives one
     * Windows-only, HOME-relative environment variable (APPDATA or
     * LOCALAPPDATA) using identical precedence/safety rules:
     *   - no-op entirely on non-Windows hosts;
     *   - never overrides a caller-supplied value for this same variable;
     *   - when $force is false (automatic-detection branch), also defers
     *     to whatever value the *current process* already has, the same
     *     precedence discipline as HOME/USERPROFILE — Symfony Process
     *     inherits it automatically, nothing to add;
     *   - when $force is true (the explicit ANALYSIS_TOOL_HOME branch),
     *     always derives from $home instead — an admin override should
     *     not be silently defeated by whatever the service account
     *     already happens to have (quite possibly the very thing being
     *     worked around);
     *   - only ever injects the candidate when isSafeDirectory() confirms
     *     it genuinely exists and is readable — never invents a path.
     *
     * @param  array<string, string>  $overrides
     * @param  array<string, string>  $callerEnv
     * @return array<string, string>
     */
    private function withDerivedWindowsVar(array $overrides, string $home, array $callerEnv, string $varName, string $relativePath, bool $force): array
    {
        if (! $this->isWindows()) {
            return $overrides;
        }

        if (array_key_exists($varName, $callerEnv) && $callerEnv[$varName] !== '') {
            return $overrides;
        }

        if (! $force) {
            $existing = getenv($varName);

            if (is_string($existing) && $this->isSafeDirectory($existing)) {
                return $overrides;
            }
        }

        $candidate = rtrim($home, '\\/').'\\'.$relativePath;

        if ($this->isSafeDirectory($candidate)) {
            $overrides[$varName] = $candidate;
        }

        return $overrides;
    }

    /**
     * Steps 3–5 of the precedence order (process environment → native
     * account lookup → executable-path derivation). Cached per unique
     * $executablePathHint for the lifetime of this instance.
     */
    public function resolve(?string $executablePathHint = null): ?string
    {
        $key = $executablePathHint ?? '';

        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        $candidate = $this->fromProcessEnvironment()
            ?? $this->fromNativeAccountLookup()
            ?? $this->fromExecutablePath($executablePathHint);

        return $this->cache[$key] = $candidate;
    }

    private function configuredHome(): ?string
    {
        $value = config('analysis.tool_home');

        if (! is_string($value) || $value === '') {
            return null;
        }

        return $this->isSafeDirectory($value) ? $value : null;
    }

    private function fromProcessEnvironment(): ?string
    {
        $home = getenv('HOME');

        if (is_string($home) && $this->isSafeDirectory($home)) {
            return $home;
        }

        $profile = getenv('USERPROFILE');

        if (is_string($profile) && $this->isSafeDirectory($profile)) {
            return $profile;
        }

        if ($this->isWindows()) {
            $drive = getenv('HOMEDRIVE');
            $path = getenv('HOMEPATH');

            if (is_string($drive) && $drive !== '' && is_string($path) && $path !== '') {
                $combined = $drive.$path;

                if ($this->isSafeDirectory($combined)) {
                    return $combined;
                }
            }
        }

        return null;
    }

    /**
     * POSIX-only (Linux/macOS) — reads the *current effective user's own*
     * account record, never an arbitrary username, and only when the
     * posix extension happens to be loaded (never required, never a hard
     * dependency of this class or the application).
     */
    private function fromNativeAccountLookup(): ?string
    {
        if ($this->isWindows()) {
            // No safe, extension-free native Windows account/home lookup
            // exists beyond the process environment variables already
            // examined in fromProcessEnvironment() — nothing further is
            // attempted here without shelling out or requiring COM/WMI,
            // which this class deliberately never does.
            return null;
        }

        if (! function_exists('posix_getpwuid') || ! function_exists('posix_geteuid')) {
            return null;
        }

        $info = @posix_getpwuid(posix_geteuid());
        $dir = is_array($info) ? ($info['dir'] ?? null) : null;

        return is_string($dir) && $this->isSafeDirectory($dir) ? $dir : null;
    }

    /**
     * Derives only the immediate owning-user directory from the
     * configured tool's own executable_path — never a guessed subpath,
     * never a hardcoded username, never a recursive search. Deliberately
     * limited to the three patterns explicitly required: Windows
     * C:\Users\<user>\..., POSIX /home/<user>/..., and macOS
     * /Users/<user>/.... No hosting-provider-specific service-account
     * path is ever assumed here — a shared-hosting service account
     * without one of these three patterns simply falls through to null,
     * requiring ANALYSIS_TOOL_HOME to be configured explicitly instead.
     */
    private function fromExecutablePath(?string $path): ?string
    {
        $candidate = $this->candidateFromExecutablePath($path);

        return $candidate !== null && $this->isSafeDirectory($candidate) ? $candidate : null;
    }

    /**
     * Pure string-pattern extraction only — never touches the filesystem,
     * never gated by the host OS (a literal "C:\Users\bob\..." string is
     * recognized as a Windows-shaped path regardless of which OS this
     * process actually runs on, and likewise for a POSIX-shaped path).
     * Split out from fromExecutablePath() only so each of the two fixed
     * patterns can be verified directly in tests without depending on a
     * matching directory actually existing on whichever machine runs the
     * suite — the filesystem safety gate (isSafeDirectory()) is always
     * applied by the caller afterward, never skipped.
     */
    private function candidateFromExecutablePath(?string $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        if (preg_match('#^([A-Za-z]:\\\\Users\\\\[^\\\\/]+)\\\\#', $path, $matches) === 1) {
            return $matches[1];
        }

        if (preg_match('#^/(home|Users)/([^/]+)/#', $path, $matches) === 1) {
            return "/{$matches[1]}/{$matches[2]}";
        }

        return null;
    }

    /**
     * The single gate every candidate from every source above must pass.
     * Only ever calls is_dir()/is_readable() on the exact candidate
     * string itself — never scandir(), glob(), or any recursive
     * traversal, so this can never turn into an unbounded filesystem
     * search regardless of the source.
     */
    private function isSafeDirectory(?string $dir): bool
    {
        if (! is_string($dir) || $dir === '' || $dir === '~') {
            return false;
        }

        if (str_starts_with($dir, '~')) {
            return false;
        }

        if (! $this->isAbsolutePath($dir)) {
            return false;
        }

        if ($this->isFilesystemRoot($dir)) {
            return false;
        }

        if ($this->isSystemProfile($dir)) {
            return false;
        }

        return is_dir($dir) && is_readable($dir);
    }

    private function isAbsolutePath(string $path): bool
    {
        if ($this->isWindows()) {
            return preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;
        }

        return str_starts_with($path, '/');
    }

    private function isFilesystemRoot(string $path): bool
    {
        $normalized = rtrim(str_replace('\\', '/', $path), '/');

        if ($normalized === '') {
            // "/" or "C:\" both normalize to an empty string once their
            // trailing slash is trimmed away.
            return true;
        }

        // A bare drive letter with no trailing slash, e.g. "C:".
        if ($this->isWindows() && preg_match('#^[A-Za-z]:$#', $normalized) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Rejects well-known Windows system/service profiles that technically
     * exist and may even be readable, but are never a real per-user or
     * per-application home directory an admin intended — e.g. the
     * classic ASP.NET/IIS "LocalSystem" profile
     * (C:\Windows\System32\config\systemprofile) that a misconfigured
     * web-server service account can otherwise resolve to.
     */
    private function isSystemProfile(string $path): bool
    {
        $normalized = strtolower(rtrim(str_replace('\\', '/', $path), '/'));

        $deniedSuffixes = [
            '/default', '/default user', '/public', '/all users',
            '/systemprofile', '/localservice', '/networkservice',
        ];

        foreach ($deniedSuffixes as $suffix) {
            if (str_ends_with($normalized, $suffix)) {
                return true;
            }
        }

        return str_contains($normalized, '/windows/system32/config/');
    }

    private function isWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    /**
     * Logged at most once per instance (i.e. at most once per
     * request/CLI invocation, since this class is bound as a singleton)
     * — never a per-tool-call spam source. Contains no command, path
     * beyond this application's own environment variable names, secret,
     * or request data — only an actionable instruction.
     */
    private function logFailureOnce(): void
    {
        if ($this->failureLogged) {
            return;
        }

        $this->failureLogged = true;

        Log::warning(
            'AnalysisProcessHomeResolver: no safe HOME/USERPROFILE could be determined automatically. '
            .'If an analysis tool fails with a home-directory error (e.g. Python\'s '
            .'"Could not determine home directory"), set ANALYSIS_TOOL_HOME in .env to an '
            .'existing, readable directory the web server process can access, then clear config cache.'
        );
    }

    /**
     * Logged at most once per instance, same discipline as
     * logFailureOnce() — never the actual configured path, never a full
     * environment dump, only an actionable instruction pointing at the
     * admin UI where the value was saved.
     */
    private function logInvalidPythonUserBaseOnce(): void
    {
        if ($this->invalidPythonUserBaseLogged) {
            return;
        }

        $this->invalidPythonUserBaseLogged = true;

        Log::warning(
            'AnalysisProcessHomeResolver: the saved PYTHONUSERBASE setting ("بيئة تشغيل أدوات التحليل" '
            .'in /admin/analysis-tools) no longer points at an existing, readable directory and was '
            .'omitted from this process\'s environment. Update or clear it in the admin panel.'
        );
    }
}
