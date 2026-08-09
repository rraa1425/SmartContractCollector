@auth
    <div class="queue-worker-card">
        <div class="queue-worker-card-head">
            <h3>{{ __('app.queue_worker_card_title') }}</h3>
            <span class="status-badge" data-queue-worker-status="{{ $queueWorkerUiStatus['status'] }}">
                {{ $queueWorkerUiStatus['status_label'] }}
            </span>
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

        <dl class="queue-worker-card-grid">
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_os') }}</dt>
                <dd>{{ $queueWorkerUiStatus['os_label'] }}</dd>
            </div>
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_environment') }}</dt>
                <dd>{{ $queueWorkerUiStatus['environment_label'] }}</dd>
            </div>
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_mode') }}</dt>
                <dd>{{ $queueWorkerUiStatus['mode_label'] }}</dd>
            </div>
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_worker_name') }}</dt>
                <dd>{{ $queueWorkerUiStatus['worker_name'] !== '' ? $queueWorkerUiStatus['worker_name'] : '—' }}</dd>
            </div>
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_status') }}</dt>
                <dd>{{ $queueWorkerUiStatus['status_label'] }}</dd>
            </div>
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_queue_connection') }}</dt>
                <dd>{{ $queueWorkerUiStatus['queue_connection'] }}</dd>
            </div>
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_pending_jobs') }}</dt>
                <dd>{{ $queueWorkerUiStatus['pending_jobs'] }}</dd>
            </div>
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_failed_jobs') }}</dt>
                <dd>{{ $queueWorkerUiStatus['failed_jobs'] }}</dd>
            </div>
            <div class="queue-worker-card-row">
                <dt>{{ __('app.queue_worker_card_checked_at') }}</dt>
                <dd>{{ $queueWorkerUiStatus['checked_at']->format('Y-m-d H:i:s') }}</dd>
            </div>
        </dl>

        @if ($queueWorkerUiStatus['show_windows_install_button'] || $queueWorkerUiStatus['show_windows_start_button'])
            {{-- Windows + missing/stopped: a real POST to
                 /queue-worker/install or /queue-worker/start — see
                 App\Http\Controllers\QueueWorkerController / App\Services\
                 QueueWorkerUiStatusService::install()/start(). The task
                 name and every path are never taken from this form; they
                 come from config only, server-side. --}}
            <div class="queue-worker-card-action">
                @include('partials.queue-worker-start-actions')
            </div>
        @elseif ($queueWorkerUiStatus['show_linux_stopped_hint'])
            {{-- Linux + stopped: every user sees the contact-admin hint; an
                 active admin additionally sees a copyable Supervisor command
                 (display only — never executed from here). --}}
            <div class="queue-worker-card-action">
                <p class="queue-worker-hint-text">{{ __('app.queue_worker_linux_contact_admin') }}</p>

                @if (auth()->user()->isActiveAdmin())
                    <div class="queue-worker-copy-box">
                        <span class="queue-worker-copy-label">{{ __('app.queue_worker_linux_admin_command_label') }}</span>
                        <div class="queue-worker-copy-row">
                            <code id="queueWorkerSupervisorCommand">sudo supervisorctl start {{ $queueWorkerUiStatus['supervisor_name'] }}</code>
                            <button type="button" class="btn-secondary queue-worker-copy-button" data-copy-target="queueWorkerSupervisorCommand">
                                {{ __('app.queue_worker_copy_button') }}
                            </button>
                        </div>
                    </div>
                @endif
            </div>
        @elseif ($queueWorkerUiStatus['show_missing_instructions'])
            {{-- The configured task/program does not exist at all — no
                 button, since there's nothing to start; only ever a
                 contact-admin hint. --}}
            <div class="queue-worker-card-action">
                <p class="queue-worker-hint-text">{{ __('app.queue_worker_missing_contact_admin') }}</p>
            </div>
        @elseif ($queueWorkerUiStatus['show_unsupported_instructions'])
            {{-- unsupported (e.g. shared hosting): never a start button —
                 contact-hosting hint, Cron instructions, and a copyable
                 example command. --}}
            <div class="queue-worker-card-action">
                <p class="queue-worker-hint-text">{{ __('app.queue_worker_unsupported_contact_hosting') }}</p>
                <p class="queue-worker-hint-text">{{ __('app.queue_worker_unsupported_cron_instructions') }}</p>
                <div class="queue-worker-copy-box">
                    <div class="queue-worker-copy-row">
                        <code id="queueWorkerCronCommand">* * * * * php /path/to/project/artisan queue:work --stop-when-empty >> /dev/null 2>&amp;1</code>
                        <button type="button" class="btn-secondary queue-worker-copy-button" data-copy-target="queueWorkerCronCommand">
                            {{ __('app.queue_worker_unsupported_copy_instructions_button') }}
                        </button>
                    </div>
                </div>
            </div>
        @elseif ($queueWorkerUiStatus['show_unknown_hint'])
            {{-- Could not verify either way — a short, neutral message
                 only, never wording that implies the worker is stopped. --}}
            <div class="queue-worker-card-action">
                <p class="queue-worker-hint-text">{{ __('app.queue_worker_unknown_short_hint') }}</p>
            </div>
        @endif
    </div>

    <script>
        (function () {
            // The install/start button's own disable-on-submit + loading
            // label is handled by resources/views/partials/
            // queue-worker-start-actions.blade.php (included above) — it
            // binds once via delegation, correctly even if that partial is
            // included twice on the same page (banner + card, both on
            // /collect).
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
@endauth
