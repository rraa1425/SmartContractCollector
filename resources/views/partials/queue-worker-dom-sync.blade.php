{{--
    Shared, backend-driven DOM sync helpers for every Queue Worker action
    surface — @include-d by both resources/views/partials/
    queue-worker-modal.blade.php (the install()/Recovery confirmation
    modal) and resources/views/partials/queue-worker-start-inline.blade.php
    (the plain "تشغيل Queue Worker" button — no modal). Extracted here so
    neither file duplicates this logic.

    Exposes window.QueueWorkerUi = { hideActionForms, applyHealthyStatusEverywhereOnPage }.
    Both functions are called ONLY once a caller has an actual confirmed
    result from the backend (never speculatively) — there is no "fake"
    optimistic DOM update anywhere in this feature; if the backend still
    reports anything other than healthy, neither function is called and
    the page keeps its existing server-rendered state untouched.

    Wrapped in @once so it defines window.QueueWorkerUi exactly once even
    if @include-d from multiple partials on the same page.
--}}
@once
    <script>
        window.QueueWorkerUi = (function () {
            // The worker is confirmed healthy: hide every start/install
            // form on the page (banner + card + the admin page may each
            // have rendered one) so a user never presses "start" again
            // on an already-running worker. Display only — nothing here
            // touches the worker itself.
            function hideActionForms() {
                document.querySelectorAll('.queue-worker-action-form, .queue-worker-start-inline-form').forEach(function (form) {
                    form.hidden = true;
                });
            }

            // Syncs every other Queue Worker indicator already on THIS
            // page — without a reload — to a confirmed backend result
            // shaped like { status, status_label }. Every piece of text/
            // state used below comes straight from that object; nothing
            // here hardcodes a status word or re-derives a label of its
            // own. Callers only ever pass this when status is genuinely
            // 'healthy' — never called speculatively.
            function applyHealthyStatusEverywhereOnPage(data) {
                // The full warning banner (layout) and the compact
                // Dashboard banner line both disappear once healthy —
                // matching show_banner's own server-side rule
                // (status !== 'healthy').
                document.querySelectorAll('.queue-worker-banner, .queue-worker-banner-compact').forEach(function (banner) {
                    banner.hidden = true;
                });

                // The /collect status card's badge (and any other
                // .status-badge sharing this same data attribute).
                document.querySelectorAll('.status-badge[data-queue-worker-status]').forEach(function (badge) {
                    badge.setAttribute('data-queue-worker-status', data.status);
                    badge.textContent = data.status_label;
                });

                // The Dashboard's compact system-status chip + its colored
                // dot — data-service="queue_worker" is the only thing
                // used to find them (see resources/views/dashboard/
                // index.blade.php), never their translated text.
                document.querySelectorAll('[data-service="queue_worker"][data-health]').forEach(function (el) {
                    el.setAttribute('data-health', data.status);
                });
                document.querySelectorAll('.dashboard-status-chip[data-service="queue_worker"] .dashboard-status-chip-value').forEach(function (value) {
                    value.textContent = data.status_label;
                });
            }

            return {
                hideActionForms: hideActionForms,
                applyHealthyStatusEverywhereOnPage: applyHealthyStatusEverywhereOnPage,
            };
        })();
    </script>
@endonce
