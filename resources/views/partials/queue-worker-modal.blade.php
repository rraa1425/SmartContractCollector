{{--
    Shared confirmation modal for every Queue Worker start/install action —
    used by resources/views/partials/queue-worker-start-actions.blade.php
    (the /collect banner + status card) and resources/views/admin/
    queue-worker/index.blade.php (the admin "إدارة Queue Worker" page).
    Extracted into its own partial specifically so both places @include
    the exact same modal instead of each building their own — per the
    project's own rule of never duplicating a working UI element.

    Reuses the existing generic .modal-overlay/.modal-card/.modal-actions
    styling (see resources/css/app.css, already used by the account
    email-confirmation modal) — no new CSS.

    Any form on the page with class="queue-worker-action-form" (a
    standard POST @csrf form whose action is one of the existing
    App\Http\Controllers\QueueWorkerController routes) is automatically
    picked up via delegated `submit` listener below — a page including
    this partial does not need any extra wiring per button, only the
    matching class/data-loading-label attribute (see the two existing
    call sites for the exact shape).

    Wrapped in @once so it still renders/binds exactly one time even if
    @include-d more than once on the same page (e.g. banner + card both
    on /collect). Only ever used by install()/Recovery now — the plain
    "تشغيل Queue Worker" button never opens this (see resources/views/
    partials/queue-worker-start-inline.blade.php instead), since start()
    launches directly and confirms synchronously without needing a
    polling loop.
--}}
@once
    @include('partials.queue-worker-dom-sync')

    <div class="modal-overlay" id="queueWorkerModal" role="dialog" aria-modal="true" aria-labelledby="queueWorkerModalTitle" hidden>
        <div class="modal-card">
            <h3 id="queueWorkerModalTitle">{{ __('app.queue_worker_card_title') }}</h3>
            <p id="queueWorkerModalMessage" aria-live="polite"></p>
            <div class="modal-actions">
                <a href="{{ route('admin.queue-worker.index') }}" class="btn-secondary" id="queueWorkerModalManageLink" hidden>{{ __('app.queue_worker_manage_link') }}</a>
                <button type="button" class="btn-primary" id="queueWorkerModalClose">{{ __('app.queue_worker_modal_close_button') }}</button>
            </div>
        </div>
    </div>

    <script>
        (function () {
            var statusUrl = @json(route('queue-worker.status'));
            var labels = {
                checking: @json(__('app.queue_worker_modal_checking_status')),
                confirmedRunning: @json(__('app.queue_worker_modal_confirmed_running')),
                stillStopped: @json(__('app.queue_worker_modal_still_stopped')),
                error: @json(__('app.queue_worker_modal_error')),
            };

            var POLL_INTERVAL_MS = 1500;
            var MAX_POLL_ATTEMPTS = 4;

            var modal = document.getElementById('queueWorkerModal');
            var messageEl = document.getElementById('queueWorkerModalMessage');
            var manageLink = document.getElementById('queueWorkerModalManageLink');
            var closeButton = document.getElementById('queueWorkerModalClose');
            var pendingTimer = null;

            if (!modal || !messageEl || !manageLink || !closeButton) {
                return;
            }

            function stopPending() {
                if (pendingTimer) {
                    clearTimeout(pendingTimer);
                    pendingTimer = null;
                }
            }

            // Opens immediately with the starting label — called
            // synchronously from the submit handler below, before the
            // fetch() even goes out, so there is never a page reload or
            // any delay before the modal appears.
            function openModal(message) {
                manageLink.hidden = true;
                messageEl.textContent = message;
                modal.hidden = false;
            }

            function closeModal() {
                stopPending();
                modal.hidden = true;
            }

            function setActionButtonsDisabled(disabled) {
                document.querySelectorAll('.queue-worker-action-form').forEach(function (form) {
                    var button = form.querySelector('.queue-worker-action-button');
                    if (button) {
                        button.disabled = disabled;
                    }
                });
            }

            function csrfToken() {
                var input = document.querySelector('.queue-worker-action-form input[name="_token"]');

                return input ? input.value : '';
            }

            function pollStatus(attempt) {
                fetch(statusUrl, { headers: { Accept: 'application/json' } })
                    .then(function (response) {
                        if (!response.ok) {
                            throw new Error('status_request_failed');
                        }

                        return response.json();
                    })
                    .then(function (data) {
                        if (data.status === 'healthy') {
                            window.QueueWorkerUi.hideActionForms();
                            window.QueueWorkerUi.applyHealthyStatusEverywhereOnPage(data);
                            manageLink.hidden = true;
                            messageEl.textContent = labels.confirmedRunning;
                            // Auto-close shortly after success — the user
                            // can also close it immediately themselves.
                            pendingTimer = setTimeout(closeModal, 2500);

                            return;
                        }

                        if (attempt >= MAX_POLL_ATTEMPTS) {
                            // Still not running after every attempt: the
                            // modal stays open with a clear message and a
                            // link to the admin recovery page — never a
                            // complex inline fix here (see App\Http\
                            // Controllers\Admin\QueueWorkerController).
                            setActionButtonsDisabled(false);
                            messageEl.textContent = labels.stillStopped;
                            manageLink.hidden = false;

                            return;
                        }

                        pendingTimer = setTimeout(function () {
                            pollStatus(attempt + 1);
                        }, POLL_INTERVAL_MS);
                    })
                    .catch(function () {
                        setActionButtonsDisabled(false);
                        messageEl.textContent = labels.error;
                        manageLink.hidden = true;
                    });
            }

            function runAction(url, startingLabel) {
                stopPending();
                setActionButtonsDisabled(true);
                openModal(startingLabel || labels.checking);

                fetch(url, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken(),
                        Accept: 'application/json',
                    },
                })
                    .then(function (response) {
                        if (!response.ok) {
                            throw new Error('action_request_failed');
                        }

                        return response.json();
                    })
                    .then(function () {
                        messageEl.textContent = labels.checking;
                        pendingTimer = setTimeout(function () {
                            pollStatus(1);
                        }, POLL_INTERVAL_MS);
                    })
                    .catch(function () {
                        setActionButtonsDisabled(false);
                        messageEl.textContent = labels.error;
                        manageLink.hidden = true;
                    });
            }

            document.addEventListener('submit', function (event) {
                var form = event.target;
                if (!form.classList || !form.classList.contains('queue-worker-action-form')) {
                    return;
                }

                // Always intercept — a real page submit is what closed/
                // reloaded the page before the real result was ever
                // visible.
                event.preventDefault();

                var button = form.querySelector('.queue-worker-action-button');
                if (button && button.disabled) {
                    return;
                }

                var startingLabel = button ? button.getAttribute('data-loading-label') : '';
                runAction(form.getAttribute('action'), startingLabel);
            });

            closeButton.addEventListener('click', closeModal);

            modal.addEventListener('click', function (event) {
                if (event.target === modal) {
                    closeModal();
                }
            });
        })();
    </script>
@endonce
