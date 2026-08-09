{{--
    The plain "تشغيل Queue Worker" button (status = stopped): AJAX-only,
    no modal, no redirect, never navigates to the admin page — see
    App\Services\QueueWorkerUiStatusService::start(), which now launches
    run-worker.bat directly (`cmd.exe /c start "" <bat>`, never through
    the Windows Scheduled Task) and already waits + confirms the live
    process itself before responding. Because start()'s own JSON response
    is already the confirmed outcome, this script never needs a polling
    loop the way resources/views/partials/queue-worker-modal.blade.php
    (install()/Recovery only, now) still does.

    Any form with class="queue-worker-start-inline-form" is picked up
    automatically via the delegated `submit` listener below — deliberately
    a DIFFERENT class from "queue-worker-action-form" so this button is
    never caught by the modal's own delegated listener and never opens it.

    Wrapped in @once so it binds exactly once even if @include-d more than
    once on the same page (e.g. banner + card both on /collect).
--}}
@once
    @include('partials.queue-worker-dom-sync')

    <script>
        (function () {
            var healthyStatusLabel = @json(__('app.queue_worker_status_healthy'));

            function csrfToken(form) {
                var input = form.querySelector('input[name="_token"]');

                return input ? input.value : '';
            }

            function setButtonState(button, disabled, label) {
                if (!button) {
                    return;
                }

                button.disabled = disabled;

                var labelEl = button.querySelector('.queue-worker-action-button-label');
                if (labelEl && label) {
                    labelEl.textContent = label;
                }
            }

            document.addEventListener('submit', function (event) {
                var form = event.target;
                if (!form.classList || !form.classList.contains('queue-worker-start-inline-form')) {
                    return;
                }

                // Always intercept — a real page submit/redirect is
                // exactly what this button must never do.
                event.preventDefault();

                var button = form.querySelector('.queue-worker-start-inline-button');
                if (button && button.disabled) {
                    return;
                }

                var originalLabelEl = button ? button.querySelector('.queue-worker-action-button-label') : null;
                var originalLabel = originalLabelEl ? originalLabelEl.textContent : '';
                var loadingLabel = button ? button.getAttribute('data-loading-label') : '';

                setButtonState(button, true, loadingLabel);

                fetch(form.getAttribute('action'), {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken(form),
                        Accept: 'application/json',
                    },
                })
                    .then(function (response) {
                        if (!response.ok) {
                            throw new Error('start_request_failed');
                        }

                        return response.json();
                    })
                    .then(function (data) {
                        // start() itself already waited and confirmed the
                        // live process before responding — 'success' means
                        // it just launched it, 'already_running' means it
                        // found it already healthy. Either way the worker
                        // is confirmed healthy right now; anything else
                        // means it genuinely is not, and the DOM is never
                        // touched speculatively.
                        if (data.reason === 'success' || data.reason === 'already_running') {
                            window.QueueWorkerUi.hideActionForms();
                            window.QueueWorkerUi.applyHealthyStatusEverywhereOnPage({
                                status: 'healthy',
                                status_label: healthyStatusLabel,
                            });

                            return;
                        }

                        setButtonState(button, false, originalLabel);
                    })
                    .catch(function () {
                        setButtonState(button, false, originalLabel);
                    });
            });
        })();
    </script>
@endonce
