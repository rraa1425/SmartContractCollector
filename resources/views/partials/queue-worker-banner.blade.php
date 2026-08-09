@auth
    @if (($queueWorkerUiStatus['show_banner'] ?? false))
        @php $onDashboard = request()->routeIs('dashboard'); @endphp

        @if ($onDashboard && $queueWorkerUiStatus['status'] === 'unknown')
            {{-- On the Dashboard specifically, "unknown" is folded into the
                 compact system-status chip instead of a long banner — see
                 resources/views/dashboard/index.blade.php. Every other page
                 keeps showing the full explanation below unchanged. --}}
        @elseif ($onDashboard)
            {{-- Dashboard-only: a single short line + a link to /collect for
                 the full explanation and any real action (Windows start
                 button, Linux/hosting instructions) — those stay exactly
                 where they already are, never duplicated here. --}}
            <div class="queue-worker-banner queue-worker-banner-compact" data-queue-worker-status="{{ $queueWorkerUiStatus['status'] }}" role="status">
                <span class="queue-worker-banner-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="9"/>
                        <path d="M12 8v5"/>
                        <circle cx="12" cy="16" r="0.9" fill="currentColor" stroke="none"/>
                    </svg>
                </span>
                <p class="queue-worker-banner-text">{{ __('app.queue_worker_banner_compact_'.$queueWorkerUiStatus['status']) }}</p>
                <a href="{{ route('collect.index') }}" class="queue-worker-banner-action">{{ __('app.queue_worker_banner_action_label') }}</a>
            </div>
        @else
            <div class="queue-worker-banner" data-queue-worker-status="{{ $queueWorkerUiStatus['status'] }}" role="status">
                <span class="queue-worker-banner-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="9"/>
                        <path d="M12 8v5"/>
                        <circle cx="12" cy="16" r="0.9" fill="currentColor" stroke="none"/>
                    </svg>
                </span>

                <div class="queue-worker-banner-body">
                    @if ($queueWorkerUiStatus['status'] === 'unknown')
                        <p class="queue-worker-banner-title">{{ __('app.queue_worker_banner_unknown_title') }}</p>
                        <p class="queue-worker-banner-text">{{ __('app.queue_worker_banner_unknown') }}</p>
                        <p class="queue-worker-banner-hint">
                            @if ($queueWorkerUiStatus['os'] === 'windows')
                                {{ __('app.queue_worker_banner_unknown_hint_windows') }}
                            @elseif ($queueWorkerUiStatus['os'] === 'linux')
                                {{ __('app.queue_worker_banner_unknown_hint_linux') }}
                            @else
                                {{ __('app.queue_worker_banner_unknown_hint_unsupported') }}
                            @endif
                        </p>
                    @else
                        <p class="queue-worker-banner-text">{{ __('app.queue_worker_banner_'.$queueWorkerUiStatus['status']) }}</p>
                    @endif

                    @if ($queueWorkerUiStatus['show_windows_install_button'] || $queueWorkerUiStatus['show_windows_start_button'])
                        {{-- Real action here too, not just on /collect —
                             see resources/views/partials/
                             queue-worker-start-actions.blade.php. --}}
                        <div class="queue-worker-banner-actions">
                            @include('partials.queue-worker-start-actions')
                        </div>
                    @endif
                </div>
            </div>
        @endif
    @endif
@endauth
