<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SystemSettingsService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function __construct(private readonly SystemSettingsService $settings)
    {
    }

    /**
     * Show the settings form. Python/collector paths are pre-filled (they
     * are not secret) but the API key field is always left blank — only a
     * masked tail of the currently saved key, if any, is shown next to it.
     * Both path fields may legitimately be blank here — that means the
     * project is currently relying on auto-detection (see
     * App\Services\CollectorService) rather than an explicit override, not
     * that anything is broken; php artisan collector:doctor is the
     * authoritative readiness check either way.
     */
    public function edit(): View
    {
        return view('admin.settings.edit', [
            'collectorPython' => $this->settings->get('collector_python') ?? (string) config('services.collector.python'),
            'collectorPath' => $this->settings->get('collector_path') ?? (string) config('services.collector.path'),
            'etherscanKeyMasked' => $this->settings->maskedTail('etherscan_api_key'),
        ]);
    }

    /**
     * Validate and persist the three allow-listed settings only. Never
     * writes to .env, never mass-assigns request input directly — each
     * value is passed to SystemSettingsService::set() individually and by
     * name.
     *
     * collector_python/collector_path are intentionally optional: leaving
     * either blank clears the admin-panel override (SystemSettingsService::
     * set() treats an empty string as "clear") and falls back to the
     * COLLECTOR_PYTHON/COLLECTOR_SCRIPT env vars and then to runtime
     * auto-detection — this is what makes the project portable between a
     * Windows dev machine and an Ubuntu server without anyone being forced
     * to type a path here first. A *non-blank* value is still validated
     * exactly as strictly as before (must exist on disk, correct filename/
     * extension, script must live under collector/).
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = Validator::make($request->all(), [
            'collector_python' => ['nullable', 'string', 'max:500', $this->pythonExecutableRule()],
            'collector_path' => ['nullable', 'string', 'max:500', $this->collectorScriptRule()],
            'etherscan_api_key' => ['nullable', 'string', 'max:255'],
            'delete_etherscan_api_key' => ['nullable', 'boolean'],
        ])->validate();

        $changedKeys = [];

        if ($this->settings->get('collector_python') !== $validated['collector_python']) {
            $changedKeys[] = 'collector_python';
        }
        $this->settings->set('collector_python', $validated['collector_python']);

        if ($this->settings->get('collector_path') !== $validated['collector_path']) {
            $changedKeys[] = 'collector_path';
        }
        $this->settings->set('collector_path', $validated['collector_path']);

        if ($request->boolean('delete_etherscan_api_key')) {
            if ($this->settings->has('etherscan_api_key')) {
                $this->settings->forget('etherscan_api_key');
                $changedKeys[] = 'etherscan_api_key';
            }
        } elseif (! empty($validated['etherscan_api_key'])) {
            $this->settings->set('etherscan_api_key', $validated['etherscan_api_key']);
            $changedKeys[] = 'etherscan_api_key';
        }

        if ($changedKeys !== []) {
            // Intentionally logs only key names, the admin's id, and the
            // time — never the values themselves.
            Log::info('System settings updated', [
                'admin_user_id' => $request->user()?->id,
                'changed_keys' => $changedKeys,
                'at' => now()->toIso8601String(),
            ]);
        }

        return redirect()
            ->route('admin.settings.edit')
            ->with('status', 'settings-updated');
    }

    private function pythonExecutableRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! is_file($value)) {
                $fail(__('app.admin_settings_error_python_missing'));

                return;
            }

            $basename = strtolower(basename($value));
            $isWindows = PHP_OS_FAMILY === 'Windows';

            if ($isWindows && $basename !== 'python.exe') {
                $fail(__('app.admin_settings_error_python_name'));

                return;
            }

            if (! $isWindows && ! in_array($basename, ['python', 'python3'], true)) {
                $fail(__('app.admin_settings_error_python_name'));
            }
        };
    }

    private function collectorScriptRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || str_contains($value, '..')) {
                $fail(__('app.admin_settings_error_path_traversal'));

                return;
            }

            if (! is_file($value)) {
                $fail(__('app.admin_settings_error_collector_missing'));

                return;
            }

            if (strtolower(pathinfo($value, PATHINFO_EXTENSION)) !== 'py') {
                $fail(__('app.admin_settings_error_collector_extension'));

                return;
            }

            $collectorDir = realpath(base_path('collector'));
            $real = realpath($value);

            if (! $collectorDir || ! $real || ! str_starts_with($real, $collectorDir.DIRECTORY_SEPARATOR)) {
                $fail(__('app.admin_settings_error_collector_outside'));
            }
        };
    }
}
