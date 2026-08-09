{{--
    Shared Windows-only action button — @include-d from both the /collect
    status card and the full (non-Dashboard) banner, so "تثبيت وتشغيل Queue
    Worker" (missing) / "تشغيل Queue Worker" (stopped) never sits behind
    just a contact-admin message. At most one of the two forms below is
    ever rendered, mutually exclusive by status.

    The two buttons are wired very differently on purpose:
      - "تثبيت وتشغيل Queue Worker" (missing) still goes through the
        shared confirmation modal (resources/views/partials/
        queue-worker-modal.blade.php) — install() still creates/repairs
        the Windows Scheduled Task, a slower, more consequential action
        worth a visible progress state.
      - "تشغيل Queue Worker" (stopped) is plain AJAX with NO modal, no
        redirect, no navigation anywhere (resources/views/partials/
        queue-worker-start-inline.blade.php) — start() launches
        run-worker.bat directly and already confirms the result itself
        before responding, so there is nothing left to poll for.
--}}
@if ($queueWorkerUiStatus['show_windows_install_button'])
    <form method="POST" action="{{ route('queue-worker.install') }}" class="queue-worker-action-form">
        @csrf
        <button
            type="submit"
            id="queueWorkerInstallButton"
            class="btn-secondary queue-worker-action-button"
            data-loading-label="{{ __('app.queue_worker_install_button_loading') }}"
        >
            <span class="queue-worker-action-button-label">{{ __('app.queue_worker_install_button') }}</span>
        </button>
    </form>
@elseif ($queueWorkerUiStatus['show_windows_start_button'])
    <form method="POST" action="{{ route('queue-worker.start') }}" class="queue-worker-start-inline-form">
        @csrf
        <button
            type="submit"
            id="queueWorkerStartButton"
            class="btn-secondary queue-worker-start-inline-button"
            data-loading-label="{{ __('app.queue_worker_start_button_loading') }}"
        >
            <span class="queue-worker-action-button-label">{{ __('app.queue_worker_start_button') }}</span>
        </button>
    </form>
@endif

@include('partials.queue-worker-modal')
@include('partials.queue-worker-start-inline')
