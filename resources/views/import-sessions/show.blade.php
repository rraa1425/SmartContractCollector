@extends('layouts.app')

@section('title', $session->name)

@section('content')

    @if ($errors->any())
        <div class="collect-error-banner">
            @foreach ($errors->all() as $message)
                <p>{{ $message }}</p>
            @endforeach
        </div>
    @endif

    @if (session('status') === 'session-created')
        <p class="form-success">{{ __('app.import_session_flash_created') }}</p>
    @elseif (session('status') === 'session-created-duplicate-zip')
        <p class="form-success">{{ __('app.import_session_flash_created') }}</p>
        <p class="form-hint">{{ __('app.import_session_flash_duplicate_zip_notice') }}</p>
    @elseif (session('status') === 'batch-started')
        <p class="form-success">{{ __('app.import_session_flash_batch_started') }}</p>
    @elseif (session('status') === 'all-batches-started')
        <p class="form-success">{{ __('app.import_session_flash_all_started') }}</p>
    @elseif (session('status') === 'retry-started')
        <p class="form-success">{{ __('app.import_session_flash_retry') }}</p>
    @elseif (session('status') === 'session-cancelled')
        <p class="form-success">{{ __('app.import_session_flash_cancelled') }}</p>
    @elseif (session('status') === 'preview-resent')
        <p class="form-success">{{ __('app.import_session_flash_preview_resent') }}</p>
    @endif

    <div class="page-head">
        <div>
            <h2>{{ $session->name }}</h2>
            <p class="page-description">{{ $session->original_filename }}</p>
        </div>
        <span id="importStatusBadge" class="status-badge" data-status="{{ $session->status }}">{{ $progress['status_label'] }}</span>
    </div>

    <div class="collect-error-banner" id="queueWaitWarningBanner" @unless ($queueWaitWarning) hidden @endunless>
        {{ __('app.import_session_queue_wait_warning') }}
    </div>

    @if ($session->status === 'failed' && $session->failure_message)
        <div class="collect-error-banner">{{ $session->failure_message }}</div>
    @endif

    {{-- ==================== Live progress card ==================== --}}
    <div class="progress-card" id="importProgressCard">
        <div class="progress-bar-head">
            <span class="progress-bar-title import-phase-message">
                <span id="importPhaseSpinner" class="progress-spinner" @unless ($progress['progress_indeterminate']) hidden @endunless></span>
                <span id="importPhaseMessage">{{ $progress['message'] }}</span>
            </span>
            <span id="importPercentLabel" class="progress-percent-label" @if ($progress['progress_indeterminate']) hidden @endif>
                {{ $progress['progress_percent'] }}%
            </span>
        </div>

        <div class="progress-bar-track">
            <div id="importProgressBarFill"
                 class="progress-bar-fill @if ($progress['progress_indeterminate']) is-indeterminate @endif"
                 style="width: {{ $progress['progress_indeterminate'] ? 0 : $progress['progress_percent'] }}%"></div>
        </div>

        <p id="importOfLabel" class="progress-of-label">
            @if (in_array($session->status, ['importing', 'paused', 'completed']))
                {{ (int) $session->imported_count }} / {{ (int) $session->valid_contracts_count }}
            @endif
        </p>

        <p id="importEtaLabel" class="import-eta-label" @unless ($progress['eta']['available'] || $session->status === 'importing') hidden @endunless>
            {{ $progress['eta']['label'] }}
        </p>

        <div id="importPollErrorNotice" class="import-poll-error" hidden>{{ __('app.import_session_poll_error_notice') }}</div>
    </div>

    {{-- ==================== Timeline ==================== --}}
    <div class="table-card">
        <div class="import-timeline" id="importTimeline">
            @foreach ($progress['timeline'] as $step)
                <div class="import-timeline-step" data-step="{{ $step['step'] }}" data-state="{{ $step['state'] }}">
                    <span class="import-timeline-icon">
                        @if ($step['state'] === 'completed') &#10003;
                        @elseif ($step['state'] === 'failed') &times;
                        @elseif ($step['state'] === 'current') &hellip;
                        @else &middot;
                        @endif
                    </span>
                    <span class="import-timeline-label">{{ $step['label'] }}</span>
                </div>
            @endforeach
        </div>
    </div>

    {{-- ==================== Live stats ==================== --}}
    <div class="stats-grid">
        <div class="stat-card">
            <span class="stat-label">{{ __('app.import_session_stat_zip_sha256') }}</span>
            <span class="stat-value">{{ substr($session->zip_sha256, 0, 12) }}&hellip;</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('app.import_session_stat_total_entries') }}</span>
            <span id="statTotalEntries" class="stat-value">{{ $session->total_entries ?? __('app.collect_value_not_available') }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('app.import_session_stat_candidate') }}</span>
            <span id="statCandidate" class="stat-value">{{ $session->candidate_contracts_count ?? __('app.collect_value_not_available') }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('app.import_session_stat_valid') }}</span>
            <span id="statValid" class="stat-value">{{ $session->valid_contracts_count ?? __('app.collect_value_not_available') }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('app.import_session_stat_duplicate') }}</span>
            <span id="statDuplicate" class="stat-value">{{ (int) $session->duplicate_count }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('app.import_session_stat_rejected') }}</span>
            <span id="statRejected" class="stat-value">{{ (int) $session->rejected_count }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('app.import_session_stat_pending') }}</span>
            <span id="statPending" class="stat-value">{{ (int) $session->pending_count }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('app.import_session_stat_imported') }}</span>
            <span id="statImported" class="stat-value">{{ (int) $session->imported_count }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('app.import_session_stat_batches') }}</span>
            <span id="statBatches" class="stat-value">{{ (int) $session->batches_count }}</span>
        </div>
    </div>

    {{-- ==================== Success card (only when completed) ==================== --}}
    <div class="placeholder-card import-success-card" id="importSuccessCard"@unless ($session->status === 'completed') hidden @endunless>
        <div class="import-success-icon">&#10003;</div>
        <h3>{{ __('app.import_session_success_title') }}</h3>
        <div class="active-collection-row">
            <span>{{ __('app.import_session_success_total_label') }}</span>
            <span id="successTotalLabel">{{ (int) $session->imported_count }}</span>
        </div>
        <div class="active-collection-row">
            <span>{{ __('app.import_session_success_batches_label') }}</span>
            <span id="successBatchesLabel">{{ (int) $session->batches_count }}</span>
        </div>
        <div class="active-collection-row">
            <span>{{ __('app.import_session_success_duration_label') }}</span>
            <span id="successDurationLabel">
                @if ($session->started_at && $session->completed_at)
                    {{ $session->started_at->diffForHumans($session->completed_at, true) }}
                @else
                    &mdash;
                @endif
            </span>
        </div>

        <div class="import-success-actions">
            <a href="{{ route('results.index') }}" class="btn-primary">{{ __('app.import_session_view_results_button') }}</a>
            <a href="{{ route('verify.index') }}" class="btn-secondary">{{ __('app.import_session_view_verification_button') }}</a>
            @if ($canExportAllBatches)
                <a href="{{ route('export.index') }}?{{ collect($exportAllBatchesIds)->map(fn ($id) => 'dataset_ids[]='.$id)->implode('&') }}" class="btn-secondary">
                    {{ __('app.import_session_export_all_batches_button') }}
                </a>
            @endif
            <a href="{{ route('collect.index') }}" class="btn-secondary">{{ __('app.import_session_new_session_button') }}</a>
        </div>
    </div>

    {{-- ==================== Actions ==================== --}}
    <div class="placeholder-card active-collection-card" id="importActionsCard">
        <div class="draft-detail-actions">
            @if (in_array($session->status, ['ready', 'paused']))
                <form method="POST" action="{{ route('import-sessions.batches.next', $session) }}" class="import-action-form">
                    @csrf
                    <button type="submit" class="btn-primary">{{ __('app.import_session_next_batch_button') }}</button>
                </form>
                <form method="POST" action="{{ route('import-sessions.batches.all', $session) }}" class="import-action-form">
                    @csrf
                    <button type="submit" class="btn-primary">{{ __('app.import_session_all_batches_button') }}</button>
                </form>
            @endif

            @if ($session->status === 'failed')
                <form method="POST" action="{{ route('import-sessions.retry', $session) }}" class="import-action-form">
                    @csrf
                    <button type="submit" class="btn-primary">{{ __('app.collect_retry_button') }}</button>
                </form>
            @endif

            @if (in_array($session->status, ['uploaded', 'ready', 'paused', 'failed']))
                <form method="POST" action="{{ route('import-sessions.cancel', $session) }}" class="import-action-form"
                      data-confirm="{{ __('app.import_session_cancel_confirm') }}">
                    @csrf
                    <button type="submit" class="btn-secondary">{{ __('app.import_session_cancel_button') }}</button>
                </form>
            @endif

            @if (auth()->check() && auth()->user()->isActiveAdmin() && $canResendPreview)
                <form method="POST" action="{{ route('admin.import-sessions.resend-preview', $session) }}" class="import-action-form"
                      data-confirm="{{ __('app.import_session_resend_confirm') }}">
                    @csrf
                    <button type="submit" class="btn-secondary">{{ __('app.import_session_resend_button') }}</button>
                </form>
            @endif

            @if (auth()->check() && auth()->user()->isActiveAdmin() && ! in_array($session->status, ['uploaded', 'previewing', 'importing']))
                <form method="POST" action="{{ route('admin.import-sessions.destroy', $session) }}"
                      data-confirm="{{ __('app.import_session_delete_confirm') }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn-danger">{{ __('app.import_session_delete_button') }}</button>
                </form>
            @endif
        </div>
    </div>

    {{-- ==================== Batches table (Datasets الناتجة) ==================== --}}
    <div class="table-card">
        <h3>{{ __('app.import_session_datasets_title') }}</h3>

        <div id="importBatchesWrap">
            @if (empty($progress['batches']))
                <p class="cell-muted" id="importBatchesEmpty">{{ __('app.import_session_no_datasets_yet') }}</p>
            @else
                <div class="table-scroll">
                    <table class="results-table">
                        <thead>
                            <tr>
                                <th>{{ __('app.import_session_batch_col_number') }}</th>
                                <th>{{ __('app.logs_col_name') }}</th>
                                <th>{{ __('app.logs_col_target') }}</th>
                                <th>{{ __('app.import_session_batch_col_progress') }}</th>
                                <th>{{ __('app.import_session_batch_col_started') }}</th>
                                <th>{{ __('app.import_session_batch_col_completed') }}</th>
                                <th>{{ __('app.col_actions') }}</th>
                            </tr>
                        </thead>
                        <tbody id="importBatchesBody">
                            @foreach ($progress['batches'] as $batch)
                                <tr>
                                    <td>{{ $batch['batch_number'] }}</td>
                                    <td>{{ $batch['name'] }}</td>
                                    <td>{{ $batch['target_count'] }}</td>
                                    <td>
                                        <div class="batch-mini-progress">
                                            @if ($batch['progress_indeterminate'])
                                                <span class="progress-spinner"></span>
                                                <span class="batch-mini-progress-label">{{ __('app.import_session_batch_running_label') }}</span>
                                            @else
                                                <span class="batch-mini-progress-track">
                                                    <span class="batch-mini-progress-fill" style="width: {{ $batch['progress_percent'] }}%"></span>
                                                </span>
                                                <span class="batch-mini-progress-label">{{ $batch['progress_percent'] }}%</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td>{{ $batch['started_at'] ? \Illuminate\Support\Carbon::parse($batch['started_at'])->format('Y-m-d H:i') : '—' }}</td>
                                    <td>{{ $batch['completed_at'] ? \Illuminate\Support\Carbon::parse($batch['completed_at'])->format('Y-m-d H:i') : '—' }}</td>
                                    <td>
                                        <a href="{{ $batch['show_url'] }}" class="btn-secondary">{{ __('app.logs_action_view') }}</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    {{-- ==================== Event log ==================== --}}
    <div class="table-card">
        <h3>{{ __('app.import_session_events_title') }}</h3>
        <ul class="import-events-list" id="importEventsList">
            @forelse ($progress['events'] as $event)
                <li class="import-event-row">
                    <span class="import-event-time">{{ \Illuminate\Support\Carbon::parse($event['created_at'])->format('H:i:s') }}</span>
                    <span class="import-event-message">{{ $event['message'] }}</span>
                </li>
            @empty
                <li class="cell-muted" id="importEventsEmpty">{{ __('app.import_session_events_empty') }}</li>
            @endforelse
        </ul>
    </div>

    <p class="cell-muted">
        {{ __('app.import_session_last_updated_label') }}:
        <span id="importSessionLastUpdated">{{ optional($session->updated_at)->format('Y-m-d H:i:s') }}</span>
    </p>

    <div id="importSessionPolling" data-status-url="{{ route('import-sessions.status', $session) }}"
         data-session-status="{{ $session->status }}"></div>

    @php
        $importStatusLabels = [
            'uploaded' => __('app.import_session_status_uploaded'),
            'previewing' => __('app.import_session_status_previewing'),
            'ready' => __('app.import_session_status_ready'),
            'importing' => __('app.import_session_status_importing'),
            'paused' => __('app.import_session_status_paused'),
            'completed' => __('app.import_session_status_completed'),
            'failed' => __('app.import_session_status_failed'),
            'cancelled' => __('app.import_session_status_cancelled'),
        ];
    @endphp

    <script>
        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (!form.matches('form[data-confirm], .import-action-form')) {
                return;
            }
            if (form.hasAttribute('data-confirm') && !window.confirm(form.getAttribute('data-confirm'))) {
                event.preventDefault();
                return;
            }
            var button = form.querySelector('button[type="submit"]');
            if (button && !button.disabled) {
                button.disabled = true;
                button.dataset.originalText = button.textContent;
                button.textContent = @json(__('app.import_session_starting_label'));
            }
        });

        (function () {
            var container = document.getElementById('importSessionPolling');
            if (!container) {
                return;
            }

            var url = container.getAttribute('data-status-url');
            var currentStatus = container.getAttribute('data-session-status');
            // 'paused' is deliberately excluded: unlike 'uploaded'/'previewing'/
            // 'importing', nothing ever transitions a session out of 'paused'
            // automatically — no job is queued or running while a session sits
            // there (see App\Jobs\ImportDatasetBatchJob::handle(), only ever
            // dispatched by an explicit "Import next batch"/"Import all batches"
            // click, which itself sets status=importing before any work starts).
            // 'paused' is exactly as idle as 'ready' (already excluded here,
            // and grouped with it in ImportSession::BATCH_STARTABLE_STATUSES and
            // in this view's own action-button condition) — both wait
            // indefinitely for a manual click, so polling would just re-fetch
            // the same unchanged snapshot every 3 seconds for nothing.
            var runningStatuses = ['uploaded', 'previewing', 'importing'];

            var statusLabels = @json($importStatusLabels);

            var badge = document.getElementById('importStatusBadge');
            var phaseSpinner = document.getElementById('importPhaseSpinner');
            var phaseMessage = document.getElementById('importPhaseMessage');
            var percentLabel = document.getElementById('importPercentLabel');
            var barFill = document.getElementById('importProgressBarFill');
            var ofLabel = document.getElementById('importOfLabel');
            var etaLabel = document.getElementById('importEtaLabel');
            var pollErrorNotice = document.getElementById('importPollErrorNotice');
            var lastUpdatedEl = document.getElementById('importSessionLastUpdated');
            var warningBanner = document.getElementById('queueWaitWarningBanner');
            var timelineEl = document.getElementById('importTimeline');
            var batchesWrap = document.getElementById('importBatchesWrap');
            var eventsList = document.getElementById('importEventsList');

            var statValues = {
                total_entries: document.getElementById('statTotalEntries'),
                candidate_contracts_count: document.getElementById('statCandidate'),
                valid_contracts_count: document.getElementById('statValid'),
                duplicate_count: document.getElementById('statDuplicate'),
                rejected_count: document.getElementById('statRejected'),
                pending_count: document.getElementById('statPending'),
                imported_count: document.getElementById('statImported'),
                batches_count: document.getElementById('statBatches')
            };

            var naLabel = @json(__('app.collect_value_not_available'));
            var runningLabel = @json(__('app.import_session_batch_running_label'));
            var consecutiveErrors = 0;

            function escapeHtml(value) {
                return String(value).replace(/[&<>"']/g, function (c) {
                    return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
                });
            }

            function formatDateTime(iso, withSeconds) {
                if (!iso) return '—';
                var date = new Date(iso);
                if (isNaN(date.getTime())) return '—';
                function pad(n) { return n < 10 ? '0' + n : '' + n; }
                var out = date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate())
                    + ' ' + pad(date.getHours()) + ':' + pad(date.getMinutes());
                if (withSeconds) out += ':' + pad(date.getSeconds());
                return out;
            }

            function renderTimeline(steps) {
                if (!timelineEl || !steps) return;
                var html = '';
                steps.forEach(function (step) {
                    var icon = step.state === 'completed' ? '&#10003;' : step.state === 'failed' ? '&times;' : step.state === 'current' ? '&hellip;' : '&middot;';
                    html += '<div class="import-timeline-step" data-step="' + step.step + '" data-state="' + step.state + '">'
                        + '<span class="import-timeline-icon">' + icon + '</span>'
                        + '<span class="import-timeline-label">' + escapeHtml(step.label) + '</span>'
                        + '</div>';
                });
                timelineEl.innerHTML = html;
            }

            function renderBatches(batches) {
                if (!batchesWrap) return;
                if (!batches || batches.length === 0) {
                    batchesWrap.innerHTML = '<p class="cell-muted">' + escapeHtml(@json(__('app.import_session_no_datasets_yet'))) + '</p>';
                    return;
                }

                var rows = batches.map(function (batch) {
                    var progressCell;
                    if (batch.progress_indeterminate) {
                        progressCell = '<span class="progress-spinner"></span> <span class="batch-mini-progress-label">' + escapeHtml(runningLabel) + '</span>';
                    } else {
                        progressCell = '<span class="batch-mini-progress-track"><span class="batch-mini-progress-fill" style="width:' + batch.progress_percent + '%"></span></span>'
                            + '<span class="batch-mini-progress-label">' + batch.progress_percent + '%</span>';
                    }

                    return '<tr>'
                        + '<td>' + batch.batch_number + '</td>'
                        + '<td>' + escapeHtml(batch.name) + '</td>'
                        + '<td>' + batch.target_count + '</td>'
                        + '<td><div class="batch-mini-progress">' + progressCell + '</div></td>'
                        + '<td>' + formatDateTime(batch.started_at) + '</td>'
                        + '<td>' + formatDateTime(batch.completed_at) + '</td>'
                        + '<td><a href="' + batch.show_url + '" class="btn-secondary">' + escapeHtml(@json(__('app.logs_action_view'))) + '</a></td>'
                        + '</tr>';
                }).join('');

                batchesWrap.innerHTML = '<div class="table-scroll"><table class="results-table"><thead><tr>'
                    + '<th>' + escapeHtml(@json(__('app.import_session_batch_col_number'))) + '</th>'
                    + '<th>' + escapeHtml(@json(__('app.logs_col_name'))) + '</th>'
                    + '<th>' + escapeHtml(@json(__('app.logs_col_target'))) + '</th>'
                    + '<th>' + escapeHtml(@json(__('app.import_session_batch_col_progress'))) + '</th>'
                    + '<th>' + escapeHtml(@json(__('app.import_session_batch_col_started'))) + '</th>'
                    + '<th>' + escapeHtml(@json(__('app.import_session_batch_col_completed'))) + '</th>'
                    + '<th>' + escapeHtml(@json(__('app.col_actions'))) + '</th>'
                    + '</tr></thead><tbody>' + rows + '</tbody></table></div>';
            }

            function renderEvents(events) {
                if (!eventsList) return;
                if (!events || events.length === 0) {
                    eventsList.innerHTML = '<li class="cell-muted">' + escapeHtml(@json(__('app.import_session_events_empty'))) + '</li>';
                    return;
                }

                eventsList.innerHTML = events.map(function (event) {
                    return '<li class="import-event-row">'
                        + '<span class="import-event-time">' + formatDateTime(event.created_at, true).split(' ')[1] + '</span>'
                        + '<span class="import-event-message">' + escapeHtml(event.message) + '</span>'
                        + '</li>';
                }).join('');
            }

            function render(data) {
                if (lastUpdatedEl && data.updated_at) {
                    lastUpdatedEl.textContent = formatDateTime(data.updated_at, true);
                }

                if (warningBanner) {
                    warningBanner.hidden = !data.queue_wait_warning;
                }

                if (badge) {
                    badge.textContent = data.status_label || statusLabels[data.status] || data.status;
                    badge.dataset.status = data.status;
                }

                if (phaseMessage) phaseMessage.textContent = data.message || '';
                if (phaseSpinner) phaseSpinner.hidden = !data.progress_indeterminate;

                if (data.progress_indeterminate) {
                    if (percentLabel) percentLabel.hidden = true;
                    if (barFill) {
                        barFill.classList.add('is-indeterminate');
                        barFill.style.width = '';
                    }
                } else {
                    var percent = Math.max(0, Math.min(100, parseInt(data.progress_percent, 10) || 0));
                    if (percentLabel) { percentLabel.hidden = false; percentLabel.textContent = percent + '%'; }
                    if (barFill) {
                        barFill.classList.remove('is-indeterminate');
                        barFill.style.width = percent + '%';
                    }
                }

                if (ofLabel) {
                    ofLabel.textContent = ['importing', 'paused', 'completed'].indexOf(data.status) !== -1
                        ? (data.imported_count + ' / ' + data.valid_contracts_count)
                        : '';
                }

                if (etaLabel) {
                    if (data.eta && (data.eta.available || data.status === 'importing')) {
                        etaLabel.hidden = false;
                        etaLabel.textContent = data.eta.label;
                    } else {
                        etaLabel.hidden = true;
                    }
                }

                Object.keys(statValues).forEach(function (key) {
                    var el = statValues[key];
                    if (!el) return;
                    var value = data[key];
                    el.textContent = (value === null || value === undefined) ? naLabel : value;
                });

                renderTimeline(data.timeline);
                renderBatches(data.batches);
                renderEvents(data.events);

                if (data.status !== currentStatus) {
                    currentStatus = data.status;
                    window.location.reload();

                    return;
                }

                if (runningStatuses.indexOf(currentStatus) !== -1) {
                    setTimeout(poll, 3000);
                }
            }

            function poll() {
                fetch(url, { headers: { Accept: 'application/json' } })
                    .then(function (response) { return response.json(); })
                    .then(function (data) {
                        consecutiveErrors = 0;
                        if (pollErrorNotice) pollErrorNotice.hidden = true;
                        render(data);
                    })
                    .catch(function () {
                        consecutiveErrors++;
                        if (pollErrorNotice) pollErrorNotice.hidden = false;
                        // Simple backoff: wait longer after each consecutive failure, capped at 30s.
                        var delay = Math.min(30000, 3000 * Math.pow(2, consecutiveErrors));
                        setTimeout(poll, delay);
                    });
            }

            if (runningStatuses.indexOf(currentStatus) !== -1) {
                setTimeout(poll, 3000);
            }
        })();
    </script>

@endsection
