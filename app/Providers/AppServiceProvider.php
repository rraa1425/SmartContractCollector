<?php

namespace App\Providers;

use App\Services\Analysis\AnalysisCommandRunner;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisProcessHomeResolver;
use App\Services\Analysis\AnalysisToolInstaller;
use App\Services\Analysis\AnalysisToolInstallerContract;
use App\Services\QueueWorkerCommandRunner;
use App\Services\QueueWorkerCommandRunnerContract;
use App\Services\QueueWorkerUiStatusService;
use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The only seam between QueueWorkerUiStatusService and a real
        // external process — tests bind a fake here instead (see
        // tests/Support/FakeQueueWorkerCommandRunner.php) so no test ever
        // depends on a real Scheduled Task/Supervisor program existing on
        // the machine running the suite.
        $this->app->bind(QueueWorkerCommandRunnerContract::class, QueueWorkerCommandRunner::class);

        // Same seam, for Phase 2 analysis tool execution — see
        // App\Services\Analysis\AnalysisCommandRunner's docblock for why
        // this is a sibling of QueueWorkerCommandRunner rather than a
        // literal reuse of it.
        $this->app->bind(AnalysisCommandRunnerContract::class, AnalysisCommandRunner::class);

        // D2's "one-click install" seam (Slither only for now). Most
        // tests exercise the real AnalysisToolInstaller against the
        // already-faked AnalysisCommandRunnerContract (see
        // tests/TestCase.php), so no real process ever runs; job-level
        // tests that want to isolate orchestration from install detail
        // may additionally bind tests/Support/FakeAnalysisToolInstaller.php.
        $this->app->bind(AnalysisToolInstallerContract::class, AnalysisToolInstaller::class);

        // Singleton so its small internal per-candidate cache (see the
        // class docblock) genuinely lasts only for the current PHP
        // process/request/CLI invocation — never persisted anywhere
        // beyond that, and never shared across requests since each gets
        // its own container instance.
        $this->app->singleton(AnalysisProcessHomeResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Login attempts: 5 per minute, keyed by email + IP so a single
        // attacker cannot lock out a legitimate admin by spraying attempts,
        // while still throttling brute-force attempts against one account.
        RateLimiter::for('login', function (Request $request) {
            $key = Str::lower((string) $request->input('email')).'|'.$request->ip();

            return Limit::perMinute(5)->by($key);
        });

        // Team join-link page (GET) and submissions (POST): keyed by IP
        // only, since there is no account yet to key by. Applies to both
        // verbs, per the requirement to rate-limit viewing and submitting
        // alike.
        RateLimiter::for('join', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        // ZIP dataset-import uploads: each one triggers real disk I/O and a
        // queued extraction/preview job, so it is throttled like the other
        // unauthenticated-writable endpoints above — keyed by IP only.
        RateLimiter::for('import-session-upload', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        // Merged export downloads (CSV/JSON/ZIP combining several
        // datasets): each request streams/merges real contract data and,
        // for ZIP, writes a temp file — throttled more tightly than a
        // plain page view, keyed by IP only (same access level as the
        // rest of /export, no auth required).
        RateLimiter::for('merged-export', function (Request $request) {
            return Limit::perMinute(6)->by($request->ip());
        });

        // Queue Worker "Start" (POST /queue-worker/start, Windows only):
        // each request spawns a real (short-timeout) system process, keyed
        // by user id so one account cannot be locked out by another's
        // attempts.
        RateLimiter::for('queue-worker-start', function (Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?: $request->ip());
        });

        // Queue Worker "Install and start" (POST /queue-worker/install,
        // Windows only): heavier than a plain start — writes a local .bat
        // file and registers a new Scheduled Task — so it gets its own
        // limiter, keyed the same way (per user id, falling back to IP).
        RateLimiter::for('queue-worker-install', function (Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?: $request->ip());
        });

        // Admin-only "إعادة إنشاء إعدادات Queue Worker" (POST
        // /admin/queue-worker/recreate, Windows only): same shape as
        // queue-worker-install above — writes a local .bat file and
        // replaces the Scheduled Task's registration — kept as its own
        // limiter since it is a distinct route/action from install().
        RateLimiter::for('queue-worker-recreate', function (Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?: $request->ip());
        });

        // Explicit quality_report.json regeneration (admin-only): each
        // request runs a bounded DB aggregate + filesystem scan and an
        // atomic file write — keyed by user id so one admin cannot be
        // locked out by another's attempts.
        RateLimiter::for('quality-report-regenerate', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
        });

        // Benchmark ZIP import (admin-only): real disk I/O + DB writes.
        RateLimiter::for('benchmark-import', function (Request $request) {
            return Limit::perMinute(6)->by($request->user()?->id ?: $request->ip());
        });

        // Starting/retrying/cancelling an analysis run (admin-only): each
        // dispatches a real queue batch.
        RateLimiter::for('analysis-run-start', function (Request $request) {
            return Limit::perMinute(15)->by($request->user()?->id ?: $request->ip());
        });

        // Analysis tool version-check (admin-only): each request spawns a
        // real (short-timeout) subprocess/docker command, keyed by user id.
        RateLimiter::for('analysis-tool-check', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
        });

        // D2 one-click install (admin-only): each request queues a real
        // background install job (pip install), keyed by user id.
        RateLimiter::for('analysis-tool-install', function (Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?: $request->ip());
        });

        // Dataset Release create/build/retry (admin-only): each request
        // dispatches a real build (file I/O + ZIP), keyed by user id.
        RateLimiter::for('dataset-release-build', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
        });

        // Conflict Queue assign/adjudicate (Phase 2 batch 6, admin or a
        // granted reviewer): each request writes a real audit-trail row.
        RateLimiter::for('conflict-queue-adjudicate', function (Request $request) {
            return Limit::perMinute(20)->by($request->user()?->id ?: $request->ip());
        });

        // Send an already-authenticated user straight to the Dashboard
        // ("الرئيسية") instead of the default "/" fallback.
        RedirectIfAuthenticated::redirectUsing(fn () => route('dashboard'));

        // Queue worker status banner (shared layout) + status card
        // (/collect page) — see App\Services\QueueWorkerUiStatusService's
        // docblock: a real, cached, read-only detection (Windows Scheduled
        // Task / Linux Supervisor). A single composer keeps both views
        // reading the exact same snapshot rather than computing it twice.
        View::composer(['layouts.app', 'collect.create'], function ($view) {
            $view->with('queueWorkerUiStatus', app(QueueWorkerUiStatusService::class)->snapshot());
        });
    }
}
