{{--
    "الإدارة → إدارة Queue Worker" — read-only diagnostics
    (App\Services\QueueWorkerUiStatusService::adminDiagnostics()) plus the
    same two actions every other Queue Worker surface already uses
    (POST /queue-worker/start, POST /queue-worker/install — see
    App\Http\Controllers\QueueWorkerController). This page never starts or
    recovers anything itself; it only displays $diagnostics and re-uses the
    existing forms + shared modal partial.
--}}
@extends('layouts.app')

@section('title', __('app.admin_queue_worker_title'))

@section('content')
    <div class="page-head">
        <div>
            <h2>{{ __('app.admin_queue_worker_title') }}</h2>
            <p class="page-description">{{ __('app.admin_queue_worker_description') }}</p>
        </div>
        <a href="{{ route('admin.queue-worker.index') }}" class="btn-secondary">
            {{ __('app.admin_queue_worker_refresh_button') }}
        </a>
    </div>

    @if (session('queue_worker_start_status'))
        @php $startResult = session('queue_worker_start_status'); @endphp
        <p class="queue-worker-toast" data-queue-worker-start-result="{{ $startResult }}">
            @if ($startResult === 'success')
                {{ __('app.queue_worker_start_success') }}
            @elseif ($startResult === 'already_running')
                {{ __('app.queue_worker_start_already_running') }}
            @elseif ($startResult === 'missing')
                {{ __('app.queue_worker_missing_contact_admin') }}
            @elseif ($startResult === 'permission_denied')
                {{ __('app.queue_worker_install_permission_denied') }}
            @elseif ($startResult === 'php_cli_not_found')
                {{ __('app.queue_worker_install_php_cli_not_found') }}
            @else
                {{ __('app.queue_worker_start_failed') }}
            @endif
        </p>
    @endif

    {{--
        "إعادة إنشاء إعدادات Queue Worker" result — App\Http\Controllers\
        Admin\QueueWorkerController::recreate() /
        App\Services\QueueWorkerUiStatusService::recreateConfiguration().
        Deliberately a plain, always-visible, server-rendered block (no
        AJAX/polling): this action never changes whether the worker
        becomes "healthy" (it only repairs/verifies the Scheduled Task's
        configuration), so the shared confirmation modal's "poll until
        healthy" assumption does not apply here. A green success message
        is shown ONLY when matches === true — never merely because the
        `schtasks /Create` command itself returned a zero exit code.
    --}}
    @if (session('queue_worker_recreate_result'))
        @php $recreateResult = session('queue_worker_recreate_result'); @endphp
        <div class="{{ $recreateResult['ok'] ? 'form-success' : 'collect-error-banner' }}" data-queue-worker-recreate-result="{{ $recreateResult['ok'] ? 'success' : 'failure' }}">
            <p>
                @if ($recreateResult['ok'])
                    {{ __('app.admin_queue_worker_recreate_success') }}
                @else
                    {{ __('app.admin_queue_worker_recreate_failed_'.($recreateResult['reason'] ?? 'command_failed')) }}
                @endif
            </p>

            <dl class="queue-worker-card-grid">
                <div class="queue-worker-card-row">
                    <dt>{{ __('app.admin_queue_worker_recreate_field_bat_path') }}</dt>
                    <dd>{{ $recreateResult['bat_path'] ?? __('app.admin_queue_worker_value_unknown') }}</dd>
                </div>
                <div class="queue-worker-card-row">
                    <dt>{{ __('app.admin_queue_worker_recreate_field_expected_action') }}</dt>
                    <dd>{{ $recreateResult['expected_action'] ?? __('app.admin_queue_worker_value_unknown') }}</dd>
                </div>
                <div class="queue-worker-card-row">
                    <dt>{{ __('app.admin_queue_worker_recreate_field_actual_action') }}</dt>
                    <dd>{{ $recreateResult['actual_action'] ?? __('app.admin_queue_worker_value_unknown') }}</dd>
                </div>
                <div class="queue-worker-card-row">
                    <dt>{{ __('app.admin_queue_worker_recreate_field_matches') }}</dt>
                    <dd>
                        @if ($recreateResult['matches'] === true)
                            {{ __('app.admin_queue_worker_value_yes') }}
                        @elseif ($recreateResult['matches'] === false)
                            {{ __('app.admin_queue_worker_recreate_value_no') }}
                        @else
                            {{ __('app.admin_queue_worker_value_unknown') }}
                        @endif
                    </dd>
                </div>
                <div class="queue-worker-card-row">
                    <dt>{{ __('app.admin_queue_worker_recreate_field_started') }}</dt>
                    <dd>{{ __('app.admin_queue_worker_recreate_value_no') }}</dd>
                </div>
            </dl>
        </div>
    @endif

    <div class="queue-worker-card">
        <div class="queue-worker-card-head">
            <h3>{{ __('app.queue_worker_card_title') }}</h3>
            <span class="status-badge" data-queue-worker-status="{{ $diagnostics['status'] }}">
                {{ $diagnostics['status_label'] }}
            </span>
        </div>

        <dl class="queue-worker-card-grid">
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_os') }}</dt>
                <dd>{{ $diagnostics['os_label'] }}</dd>
            </div>
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_environment') }}</dt>
                <dd>{{ $diagnostics['environment_label'] }}</dd>
            </div>
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_mode') }}</dt>
                <dd>{{ $diagnostics['mode_label'] }}</dd>
            </div>
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_worker_name') }}</dt>
                <dd>{{ $diagnostics['worker_name'] !== '' ? $diagnostics['worker_name'] : __('app.admin_queue_worker_not_applicable') }}</dd>
            </div>
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_queue_connection') }}</dt>
                <dd>{{ $diagnostics['queue_connection'] }}</dd>
            </div>
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_pending_jobs') }}</dt>
                <dd>{{ $diagnostics['pending_jobs'] }}</dd>
            </div>
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_failed_jobs') }}</dt>
                <dd>{{ $diagnostics['failed_jobs'] }}</dd>
            </div>
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_checked_at') }}</dt>
                <dd>{{ $diagnostics['checked_at']->format('Y-m-d H:i:s') }}</dd>
            </div>
        </dl>

        @if ($diagnostics['os'] === 'windows')
            {{-- Discovery details specific to this admin page: never shown
                 on the ordinary /collect card, since only an admin needs to
                 know the actual .bat path or the task's raw /TR. Every
                 value here comes straight from adminDiagnostics() — this
                 view never resolves a path itself. --}}
            <dl class="queue-worker-card-grid">
                <div class="queue-worker-card-row">
                    <dt>{{ __('app.admin_queue_worker_field_live_process_detected') }}</dt>
                    <dd>
                        @if ($diagnostics['live_process_detected'] === true)
                            {{ __('app.admin_queue_worker_value_yes') }}
                        @elseif ($diagnostics['live_process_detected'] === false)
                            {{ __('app.admin_queue_worker_value_no') }}
                        @else
                            {{ __('app.admin_queue_worker_value_unknown') }}
                        @endif
                    </dd>
                </div>
                <div class="queue-worker-card-row">
                    <dt>{{ __('app.admin_queue_worker_field_project_root') }}</dt>
                    <dd>{{ $diagnostics['project_root'] ?? __('app.admin_queue_worker_value_unknown') }}</dd>
                </div>
                <div class="queue-worker-card-row">
                    <dt>{{ __('app.admin_queue_worker_field_php_cli') }}</dt>
                    <dd>{{ $diagnostics['php_cli'] ?? __('app.admin_queue_worker_value_unknown') }}</dd>
                </div>
                <div class="queue-worker-card-row">
                    <dt>{{ __('app.admin_queue_worker_field_bat_path') }}</dt>
                    <dd>{{ $diagnostics['bat_path'] ?? __('app.admin_queue_worker_value_unknown') }}</dd>
                </div>
                <div class="queue-worker-card-row">
                    <dt>{{ __('app.admin_queue_worker_field_bat_exists') }}</dt>
                    <dd>
                        @if ($diagnostics['bat_exists'] === true)
                            {{ __('app.admin_queue_worker_value_yes') }}
                        @elseif ($diagnostics['bat_exists'] === false)
                            {{ __('app.admin_queue_worker_value_no') }}
                        @else
                            {{ __('app.admin_queue_worker_value_unknown') }}
                        @endif
                    </dd>
                </div>
                <div class="queue-worker-card-row">
                    <dt>{{ __('app.admin_queue_worker_field_task_to_run') }}</dt>
                    <dd>{{ $diagnostics['task_to_run'] ?? __('app.admin_queue_worker_value_unknown') }}</dd>
                </div>
                <div class="queue-worker-card-row">
                    <dt>{{ __('app.admin_queue_worker_field_tr_matches') }}</dt>
                    <dd>
                        @if ($diagnostics['tr_matches'] === true)
                            {{ __('app.admin_queue_worker_value_yes') }}
                        @elseif ($diagnostics['tr_matches'] === false)
                            {{ __('app.admin_queue_worker_value_no') }}
                        @else
                            {{ __('app.admin_queue_worker_value_unknown') }}
                        @endif
                    </dd>
                </div>
            </dl>

            <div class="queue-worker-card-action">
                {{-- Both forms reuse the SAME existing routes/controller
                     the /collect page already posts to — there is only one
                     place in the app that actually starts/recovers the
                     worker. "تشغيل Queue Worker" is a no-op when already
                     healthy (see start()); the Recovery button is
                     install(), which never stops a running worker either.

                     Wired differently on purpose, same as everywhere else
                     this pair of buttons appears: "تشغيل Queue Worker" is
                     plain AJAX with no modal (start() launches
                     run-worker.bat directly and confirms the result
                     itself — see resources/views/partials/
                     queue-worker-start-inline.blade.php); the Recovery
                     button still goes through the shared confirmation
                     modal since install() is the slower, Scheduled-Task
                     -touching action. Neither ever navigates away from
                     this page — there is nowhere further to send an
                     admin who is already here. --}}
                @if ($diagnostics['status'] !== 'healthy')
                    <form method="POST" action="{{ route('queue-worker.start') }}" class="queue-worker-start-inline-form">
                        @csrf
                        <button
                            type="submit"
                            class="btn-secondary queue-worker-start-inline-button"
                            data-loading-label="{{ __('app.queue_worker_start_button_loading') }}"
                        >
                            <span class="queue-worker-action-button-label">{{ __('app.queue_worker_start_button') }}</span>
                        </button>
                    </form>

                    {{--
                        Deliberately a PLAIN form submit (full page reload,
                        no "queue-worker-action-form" class) — unlike the
                        install()-backed forms elsewhere, this action never
                        makes the worker "healthy", so the shared modal's
                        poll-until-healthy JS (resources/views/partials/
                        queue-worker-modal.blade.php) does not apply here.
                        The result is rendered directly above from the
                        flashed session value — see
                        Admin\QueueWorkerController::recreate().
                    --}}
                    <form method="POST" action="{{ route('admin.queue-worker.recreate') }}">
                        @csrf
                        <button type="submit" class="btn-primary">
                            {{ __('app.admin_queue_worker_recover_button') }}
                        </button>
                    </form>

                    <p class="queue-worker-hint-text">{{ __('app.admin_queue_worker_recover_hint') }}</p>
                @endif
            </div>

            @include('partials.queue-worker-modal')
            @include('partials.queue-worker-start-inline')
        @elseif ($diagnostics['os'] === 'linux')
            {{-- Linux/Server: display-only. Supervisor stays the official
                 production method; nothing here executes sudo or any
                 system-level change. --}}
            <div class="queue-worker-card-action">
                <h3>{{ __('app.admin_queue_worker_linux_title') }}</h3>
                <p class="queue-worker-hint-text">{{ __('app.admin_queue_worker_linux_description') }}</p>
                <p class="queue-worker-hint-text">{{ __('app.queue_worker_linux_admin_command_label') }}</p>
                <div class="queue-worker-copy-box">
                    <div class="queue-worker-copy-row">
                        <code id="queueWorkerAdminSupervisorCommand">sudo supervisorctl restart {{ $diagnostics['supervisor_name'] }}</code>
                        <button type="button" class="btn-secondary queue-worker-copy-button" data-copy-target="queueWorkerAdminSupervisorCommand">
                            {{ __('app.queue_worker_copy_button') }}
                        </button>
                    </div>
                </div>
            </div>
        @else
            <div class="queue-worker-card-action">
                <h3>{{ __('app.admin_queue_worker_unsupported_title') }}</h3>
                <p class="queue-worker-hint-text">{{ __('app.queue_worker_unsupported_contact_hosting') }}</p>
            </div>
        @endif
    </div>

    <script>
        (function () {
            var copiedLabel = @json(__('app.queue_worker_copied_label'));

            Array.prototype.slice.call(document.querySelectorAll('.queue-worker-copy-button')).forEach(function (button) {
                button.addEventListener('click', function () {
                    var target = document.getElementById(button.getAttribute('data-copy-target'));
                    if (!target || !navigator.clipboard) {
                        return;
                    }

                    navigator.clipboard.writeText(target.textContent.trim()).then(function () {
                        var original = button.dataset.originalText || button.textContent;
                        button.dataset.originalText = original;
                        button.textContent = copiedLabel;
                        setTimeout(function () { button.textContent = original; }, 2000);
                    });
                });
            });
        })();
    </script>
@endsection
