@extends('layouts.app')

@section('title', __('app.analysis_run_show_title'))

@section('content')

    @php
        $singleContractRun = $run->contractRuns->count() === 1 ? $run->contractRuns->first() : null;
        $singleContract = $singleContractRun?->contract;
        $isSlither = $run->tool?->key === 'slither';
    @endphp

    <div class="page-head">
        <div>
            <h2>{{ __('app.analysis_run_show_title') }} #{{ $run->id }}</h2>
            <p class="page-description">
                <a href="{{ route('analysis-results.index') }}">&larr; {{ __('app.analysis_run_back_to_results') }}</a>
            </p>
        </div>
        <span id="analysisRunStatusBadge" class="status-badge" data-status="{{ $run->status }}" aria-live="polite">
            {{ __('app.dataset_analysis_status_'.$run->status) }}
        </span>
    </div>

    @if (session('status') === 'contract-analysis-queued')
        <p class="form-success">{{ __('app.contract_analysis_queued_flash') }}</p>
    @endif

    @if (in_array($run->status, ['queued', 'running']))
        <div class="summary-card" id="analysisRunLiveStatusCard">
            <div class="progress-bar-head">
                <span class="progress-bar-title">
                    <span id="analysisRunSpinner" class="progress-spinner"></span>
                    <span id="analysisRunStatusMessage" aria-live="polite">
                        {{ $run->status === 'running'
                            ? __('app.analysis_run_status_running_message', ['tool' => $run->tool->name])
                            : __('app.analysis_run_status_queued_message') }}
                    </span>
                </span>
            </div>

            <div class="progress-bar-track">
                <div class="progress-bar-fill is-indeterminate"></div>
            </div>

            <p id="analysisRunTimerLabel" class="progress-of-label" aria-live="polite"></p>
            <p id="analysisRunLastUpdatedLabel" class="import-eta-label"></p>
            <p class="cell-muted">{{ __('app.analysis_run_auto_refresh_notice') }}</p>

            <div class="collect-error-banner" id="analysisRunLongWaitBanner" @unless ($longWaitWarning) hidden @endunless>
                {{ __('app.analysis_run_long_wait_warning') }}
                <span id="analysisRunWorkerHint"></span>
            </div>

            <div class="import-poll-error" id="analysisRunPollErrorNotice" hidden>{{ __('app.analysis_run_poll_error_notice') }}</div>
        </div>

        <div id="analysisRunPolling"
             data-status-url="{{ route('analysis-runs.status', $run) }}"
             data-status="{{ $run->status }}"
             data-queued-at="{{ optional($run->created_at)->toIso8601String() }}"
             data-started-at="{{ optional($run->started_at)->toIso8601String() }}"
             data-tool-name="{{ $run->tool->name }}"
             data-long-wait-warning="{{ $longWaitWarning ? '1' : '0' }}"
             hidden></div>
    @endif

    <div class="summary-card">
        <h3>{{ __('app.analysis_run_field_status') }}</h3>
        <ul class="summary-list">
            @if ($singleContract)
                <li>
                    <span>{{ __('app.analysis_run_field_contract') }}</span>
                    <span>
                        <a href="{{ route('contracts.show', $singleContract) }}">{{ $singleContract->contract_name ?: $singleContract->address }}</a>
                        @if ($singleContract->contract_name)
                            <span class="cell-address">{{ $singleContract->address }}</span>
                        @endif
                    </span>
                </li>
                <li>
                    <span>{{ __('app.analysis_run_field_fingerprint') }}</span>
                    <span class="cell-address">{{ $singleContractRun->source_fingerprint ?? $singleContract->source_hash ?? '—' }}</span>
                </li>
            @endif
            @if ($run->dataset)
                <li>
                    <span>{{ __('app.analysis_run_field_dataset') }}</span>
                    <span><a href="{{ route('collect.show', $run->dataset) }}">{{ $run->dataset->name }} (#{{ $run->dataset->id }})</a></span>
                </li>
            @endif
            <li>
                <span>{{ __('app.analysis_run_field_tool') }}</span>
                <span>{{ $run->tool->name }}</span>
            </li>
            <li>
                <span>{{ __('app.analysis_run_field_tool_version') }}</span>
                <span>{{ $run->tool_version ?? $run->tool->last_checked_version ?? '—' }}</span>
            </li>
            <li>
                <span>{{ __('app.analysis_run_field_type') }}</span>
                <span>{{ __('app.analysis_run_type_'.$run->run_type) }}</span>
            </li>
            @if ($run->requestedBy)
                <li>
                    <span>{{ __('app.analysis_run_field_requested_by') }}</span>
                    <span>{{ $run->requestedBy->name }}</span>
                </li>
            @endif
            <li>
                <span>{{ __('app.analysis_run_field_queued_at') }}</span>
                <span>{{ $run->created_at?->format('Y-m-d H:i:s') ?? '—' }}</span>
            </li>
            <li>
                <span>{{ __('app.analysis_run_field_started_at') }}</span>
                <span>{{ $run->started_at?->format('Y-m-d H:i:s') ?? '—' }}</span>
            </li>
            <li>
                <span>{{ __('app.analysis_run_field_completed_at') }}</span>
                <span>{{ $run->completed_at?->format('Y-m-d H:i:s') ?? '—' }}</span>
            </li>
            <li>
                <span>{{ __('app.analysis_run_field_duration') }}</span>
                <span>
                    @if ($run->started_at && $run->completed_at)
                        {{ $run->started_at->diffInSeconds($run->completed_at) }}s
                    @else
                        —
                    @endif
                </span>
            </li>
        </ul>

        @if (in_array($run->status, ['queued', 'running']))
            <button type="button" class="btn-secondary" onclick="window.location.reload()">
                {{ __('app.analysis_run_refresh_button') }}
            </button>
        @endif
    </div>

    @if ($run->status === 'failed' && $singleContractRun && $singleContractRun->failure_category)
        <div class="summary-card">
            <h3>{{ __('app.analysis_run_failure_title') }}</h3>
            @php
                $knownFailureCategories = [
                    'missing_source', 'compiler_incompatible', 'invalid_output', 'tool_error',
                    'timeout', 'compilation_failed', 'missing_compiler', 'output_overflow',
                ];
                $failureKey = in_array($singleContractRun->failure_category, $knownFailureCategories, true)
                    ? $singleContractRun->failure_category
                    : 'generic';
            @endphp
            <p>{{ __('app.analysis_run_failure_category_'.$failureKey) }}</p>
        </div>
    @endif

    @if (in_array($run->status, ['completed', 'completed_with_failures']))
        <div class="summary-card">
            <h3>{{ __('app.analysis_run_severity_summary_title') }}</h3>
            @if ($findings->isEmpty())
                <p>{{ $isSlither ? __('app.analysis_run_empty_success_slither') : __('app.analysis_run_empty_success') }}</p>
            @else
                <ul class="summary-list">
                    @foreach (['critical', 'high', 'medium', 'low', 'informational', 'unknown'] as $severity)
                        @if (($severityCounts[$severity] ?? 0) > 0)
                            <li>
                                <span class="status-badge" data-status="{{ $severity }}">{{ __('app.analysis_results_severity_'.$severity) }}</span>
                                <span>{{ $severityCounts[$severity] }}</span>
                            </li>
                        @endif
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    @if ($findings->isNotEmpty())
        <div class="table-card">
            <h3>{{ __('app.analysis_run_findings_title') }}</h3>
            <div class="table-scroll">
                <table class="results-table">
                    <thead>
                        <tr>
                            <th>{{ __('app.analysis_results_col_category') }}</th>
                            <th>{{ __('app.analysis_results_col_severity') }}</th>
                            <th>{{ __('app.analysis_results_col_location') }}</th>
                            <th>{{ __('app.analysis_results_col_status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($findings as $finding)
                            <tr>
                                <td>{{ $finding->category_name }}</td>
                                <td><span class="status-badge" data-status="{{ $finding->severity }}">{{ __('app.analysis_results_severity_'.$finding->severity) }}</span></td>
                                <td>{{ $finding->file_path ? basename($finding->file_path).':'.$finding->line_start : '—' }}</td>
                                <td><span class="status-badge" data-status="{{ $finding->status }}">{{ __('app.analysis_results_status_'.$finding->status) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @elseif ($run->dataset_id === null)
        <p class="contract-empty-note">{{ __('app.analysis_run_no_findings_table') }}</p>
    @endif

    @if (in_array($run->status, ['queued', 'running']))
        <script>
            (function () {
                var container = document.getElementById('analysisRunPolling');
                if (!container) {
                    return;
                }

                var statusUrl = container.getAttribute('data-status-url');
                var currentStatus = container.getAttribute('data-status');
                var toolName = container.getAttribute('data-tool-name');
                var queuedAt = container.getAttribute('data-queued-at') ? new Date(container.getAttribute('data-queued-at')) : null;
                var startedAt = container.getAttribute('data-started-at') ? new Date(container.getAttribute('data-started-at')) : null;

                // Statuses that end polling for good (see App\Models\AnalysisRun's
                // STATUS_* constants) — the page is reloaded once on reaching one
                // of these so the existing findings/failure components render
                // from a normal server response, never rebuilt client-side.
                var terminalStatuses = ['completed', 'completed_with_failures', 'failed', 'cancelled'];

                var badge = document.getElementById('analysisRunStatusBadge');
                var statusMessageEl = document.getElementById('analysisRunStatusMessage');
                var timerLabelEl = document.getElementById('analysisRunTimerLabel');
                var lastUpdatedEl = document.getElementById('analysisRunLastUpdatedLabel');
                var longWaitBanner = document.getElementById('analysisRunLongWaitBanner');
                var workerHintEl = document.getElementById('analysisRunWorkerHint');
                var pollErrorNotice = document.getElementById('analysisRunPollErrorNotice');

                var queuedMessage = @json(__('app.analysis_run_status_queued_message'));
                var runningMessageTemplate = @json(__('app.analysis_run_status_running_message', ['tool' => ':tool']));
                var queuedTimerTemplate = @json(__('app.analysis_run_queued_timer_label', ['duration' => ':duration']));
                var runningTimerTemplate = @json(__('app.analysis_run_running_timer_label', ['duration' => ':duration']));
                var lastUpdatedTemplate = @json(__('app.analysis_run_last_updated_ago', ['duration' => ':duration']));
                var workerRunningHint = @json(__('app.analysis_run_worker_running_hint'));
                var workerStoppedHint = @json(__('app.analysis_run_worker_stopped_hint'));

                var stopped = false;
                var inFlight = false;
                var consecutiveErrors = 0;
                var pollTimer = null;
                var tickTimer = null;
                var lastPollAt = new Date();
                var longWaitWarningActive = container.getAttribute('data-long-wait-warning') === '1';

                function pad(n) {
                    return n < 10 ? '0' + n : '' + n;
                }

                // Deliberately digits-only (mm:ss / h:mm:ss) rather than a
                // pluralized "X seconds/minutes" string — avoids Arabic plural
                // -form bugs for a value that changes every second, exactly like
                // the "Xs" duration already shown on this same page for a
                // completed run.
                function formatDuration(totalSeconds) {
                    var seconds = Math.max(0, Math.floor(totalSeconds));
                    var hours = Math.floor(seconds / 3600);
                    var minutes = Math.floor((seconds % 3600) / 60);
                    var secs = seconds % 60;

                    if (hours > 0) {
                        return hours + ':' + pad(minutes) + ':' + pad(secs);
                    }

                    return pad(minutes) + ':' + pad(secs);
                }

                function tick() {
                    var now = new Date();

                    if (timerLabelEl) {
                        if (currentStatus === 'queued' && queuedAt) {
                            timerLabelEl.textContent = queuedTimerTemplate.replace(':duration', formatDuration((now - queuedAt) / 1000));
                        } else if (currentStatus === 'running' && startedAt) {
                            timerLabelEl.textContent = runningTimerTemplate.replace(':duration', formatDuration((now - startedAt) / 1000));
                        } else {
                            timerLabelEl.textContent = '';
                        }
                    }

                    if (lastUpdatedEl) {
                        lastUpdatedEl.textContent = lastUpdatedTemplate.replace(':duration', formatDuration((now - lastPollAt) / 1000));
                    }
                }

                function applyLongWaitWarning(longWaitWarning, workerStatus) {
                    longWaitWarningActive = !!longWaitWarning;

                    if (longWaitBanner) {
                        longWaitBanner.hidden = !longWaitWarningActive;
                    }

                    if (workerHintEl) {
                        if (longWaitWarningActive && workerStatus === 'healthy') {
                            workerHintEl.textContent = ' ' + workerRunningHint;
                        } else if (longWaitWarningActive && workerStatus === 'stopped') {
                            workerHintEl.textContent = ' ' + workerStoppedHint;
                        } else {
                            workerHintEl.textContent = '';
                        }
                    }
                }

                function render(data) {
                    lastPollAt = new Date();

                    if (badge && data.status_label) {
                        badge.textContent = data.status_label;
                        badge.dataset.status = data.status;
                    }

                    if (terminalStatuses.indexOf(data.status) !== -1) {
                        // A one-time reload — the only way this page's existing
                        // findings/failure components render, and the same
                        // pattern already used elsewhere on this status/reload
                        // architecture (see import-sessions/show.blade.php).
                        window.location.reload();

                        return;
                    }

                    if (data.status === 'running' && currentStatus !== 'running') {
                        startedAt = data.started_at ? new Date(data.started_at) : new Date();
                        if (statusMessageEl) {
                            statusMessageEl.textContent = runningMessageTemplate.replace(':tool', toolName);
                        }
                    } else if (data.status === 'queued' && statusMessageEl) {
                        statusMessageEl.textContent = queuedMessage;
                    }

                    currentStatus = data.status;

                    applyLongWaitWarning(data.long_wait_warning, data.worker_status);

                    tick();

                    if (!stopped) {
                        scheduleNextPoll(3000);
                    }
                }

                function scheduleNextPoll(delay) {
                    if (stopped) {
                        return;
                    }

                    if (pollTimer) {
                        clearTimeout(pollTimer);
                    }

                    pollTimer = setTimeout(poll, delay);
                }

                function poll() {
                    if (stopped || inFlight) {
                        return;
                    }

                    inFlight = true;

                    fetch(statusUrl, { headers: { Accept: 'application/json' } })
                        .then(function (response) {
                            if (!response.ok) {
                                throw new Error('status poll failed');
                            }

                            return response.json();
                        })
                        .then(function (data) {
                            inFlight = false;
                            consecutiveErrors = 0;
                            if (pollErrorNotice) {
                                pollErrorNotice.hidden = true;
                            }
                            // Polling never changes the analysis status itself —
                            // this only ever re-renders from what the read-only
                            // endpoint just reported.
                            render(data);
                        })
                        .catch(function () {
                            inFlight = false;
                            consecutiveErrors++;
                            if (pollErrorNotice) {
                                pollErrorNotice.hidden = false;
                            }
                            // Keep the last known status visible; simple capped
                            // backoff, same convention as import-sessions/
                            // show.blade.php's own poll error handling.
                            var delay = Math.min(30000, 3000 * Math.pow(2, consecutiveErrors));
                            scheduleNextPoll(delay);
                        });
                }

                function stopAll() {
                    stopped = true;
                    if (pollTimer) {
                        clearTimeout(pollTimer);
                        pollTimer = null;
                    }
                    if (tickTimer) {
                        clearInterval(tickTimer);
                        tickTimer = null;
                    }
                }

                window.addEventListener('pagehide', stopAll);

                tick();
                tickTimer = setInterval(tick, 1000);
                scheduleNextPoll(3000);
            })();
        </script>
    @endif

@endsection
