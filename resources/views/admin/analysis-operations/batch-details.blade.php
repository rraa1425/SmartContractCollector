@extends('layouts.app')

@section('title', __('app.analysis_operations_batch_details_title', ['id' => $batch->id]))

@section('content')

    <div class="page-head">
        <div>
            <h2>{{ __('app.analysis_operations_batch_details_title', ['id' => $batch->id]) }}</h2>
            <p class="page-description">
                <a href="{{ route('admin.analysis-operations.batches.index') }}">&larr; {{ __('app.analysis_operations_tab_batches') }}</a>
            </p>
        </div>
        <span id="analysisBatchStatusBadge" class="status-badge" data-status="{{ $progress['status'] }}" aria-live="polite">
            {{ __('app.dataset_analysis_status_'.$progress['status']) }}
        </span>
    </div>

    @include('admin.analysis-operations.partials.tabs', ['activeTab' => 'batch-details'])

    <div class="summary-card">
        <h3>{{ __('app.analysis_operations_batch_details_title', ['id' => $batch->id]) }}</h3>
        <ul class="summary-list">
            <li>
                <span>{{ __('app.analysis_run_field_dataset') }}</span>
                <span>
                    @if ($batch->dataset)
                        <a href="{{ route('collect.show', $batch->dataset) }}">{{ $batch->dataset->name }} (#{{ $batch->dataset->id }})</a>
                    @else
                        —
                    @endif
                </span>
            </li>
            <li>
                <span>{{ __('app.analysis_operations_summary_tools') }}</span>
                <span>{{ implode('، ', $batch->config_snapshot['tool_names'] ?? []) ?: '—' }}</span>
            </li>
            @if ($batch->requestedBy)
                <li>
                    <span>{{ __('app.analysis_run_field_requested_by') }}</span>
                    <span>{{ $batch->requestedBy->name }}</span>
                </li>
            @endif
            <li>
                <span>{{ __('app.analysis_operations_batch_summary_created_at') }}</span>
                <span>{{ $batch->created_at?->format('Y-m-d H:i:s') ?? '—' }}</span>
            </li>
            <li>
                <span>{{ __('app.analysis_operations_batch_summary_runs_total') }}</span>
                <span id="analysisBatchRunsTotal">{{ $progress['runs_total'] }}</span>
            </li>
        </ul>

        {{-- A real, discrete count of whole runs reaching a terminal state
        — never an estimate of progress within one still-running tool
        invocation (see AnalysisBatchProgressService's own docblock for why
        that distinction matters and why a single AnalysisRun's own page
        deliberately shows no percentage at all). --}}
        <p id="analysisBatchProgressLabel" aria-live="polite">
            {{ __('app.analysis_operations_batch_progress_label', [
                'terminal' => $progress['terminal_count'],
                'total' => $progress['runs_total'],
                'percent' => $progress['percent'],
            ]) }}
        </p>
        <div class="progress-bar-track-batch">
            <div id="analysisBatchProgressFill" class="progress-bar-fill-batch" style="width: {{ $progress['percent'] }}%;"></div>
        </div>

        {{-- Live counters — each server-rendered from the same $progress
        array the page itself was built from, then kept in sync every 3
        seconds by the polling script below (never a second, independent
        computation in JS). --}}
        <ul class="summary-list">
            <li>
                <span>{{ __('app.analysis_operations_batch_counter_finished') }}</span>
                <span id="analysisBatchCounterFinished">{{ $progress['finished'] }}</span>
            </li>
            <li>
                <span>{{ __('app.analysis_operations_batch_counter_succeeded') }}</span>
                <span id="analysisBatchCounterSucceeded">{{ $progress['succeeded'] }}</span>
            </li>
            <li>
                <span>{{ __('app.analysis_operations_batch_counter_failed') }}</span>
                <span id="analysisBatchCounterFailed">{{ $progress['failed'] }}</span>
            </li>
            <li>
                <span>{{ __('app.analysis_operations_batch_counter_running') }}</span>
                <span id="analysisBatchCounterRunning">{{ $progress['running'] }}</span>
            </li>
            <li>
                <span>{{ __('app.analysis_operations_batch_counter_queued') }}</span>
                <span id="analysisBatchCounterQueued">{{ $progress['queued'] }}</span>
            </li>
        </ul>

        @unless ($progress['is_terminal'])
            <p class="cell-muted">{{ __('app.analysis_run_auto_refresh_notice') }}</p>
            <div class="import-poll-error" id="analysisBatchPollErrorNotice" hidden>{{ __('app.analysis_run_poll_error_notice') }}</div>
            <div id="analysisBatchPolling"
                 data-status-url="{{ route('admin.analysis-operations.batches.status', $batch) }}"
                 data-is-terminal="{{ $progress['is_terminal'] ? '1' : '0' }}"
                 data-initial-finished="{{ $progress['finished'] }}"
                 hidden></div>
        @endunless
    </div>

    <div class="table-card">
        <h3>{{ __('app.analysis_operations_batch_runs_title') }}</h3>

        <div class="table-scroll">
            <table class="results-table">
                <thead>
                    <tr>
                        <th>{{ __('app.analysis_operations_col_run_contract') }}</th>
                        <th>{{ __('app.analysis_operations_col_run_tool') }}</th>
                        <th>{{ __('app.analysis_operations_col_run_status') }}</th>
                        <th>{{ __('app.analysis_run_field_queued_at') }}</th>
                        <th>{{ __('app.analysis_operations_col_run_action') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($runs as $run)
                        @php
                            $firstContract = $run->contractRuns->first()?->contract;
                        @endphp
                        <tr>
                            <td>
                                @if ($firstContract)
                                    <a href="{{ route('contracts.show', $firstContract) }}">{{ $firstContract->contract_name ?: $firstContract->address }}</a>
                                @else
                                    —
                                @endif
                            </td>
                            <td>{{ $run->tool->name ?? '—' }}</td>
                            <td><span class="status-badge" data-status="{{ $run->status }}">{{ __('app.dataset_analysis_status_'.$run->status) }}</span></td>
                            <td>{{ $run->created_at?->format('Y-m-d H:i:s') ?? '—' }}</td>
                            <td>
                                <a href="{{ route('analysis-runs.show', $run) }}" class="btn-secondary">{{ __('app.analysis_operations_action_open') }}</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{ $runs->links() }}
    </div>

    @unless ($progress['is_terminal'])
        <script>
            (function () {
                var container = document.getElementById('analysisBatchPolling');
                if (!container) {
                    return;
                }

                var statusUrl = container.getAttribute('data-status-url');
                var badge = document.getElementById('analysisBatchStatusBadge');
                var progressLabelEl = document.getElementById('analysisBatchProgressLabel');
                var progressFillEl = document.getElementById('analysisBatchProgressFill');
                var runsTotalEl = document.getElementById('analysisBatchRunsTotal');
                var errorNoticeEl = document.getElementById('analysisBatchPollErrorNotice');
                var counterEls = {
                    finished: document.getElementById('analysisBatchCounterFinished'),
                    succeeded: document.getElementById('analysisBatchCounterSucceeded'),
                    failed: document.getElementById('analysisBatchCounterFailed'),
                    running: document.getElementById('analysisBatchCounterRunning'),
                    queued: document.getElementById('analysisBatchCounterQueued')
                };

                @php
                    $progressLabelTemplateText = __('app.analysis_operations_batch_progress_label', ['terminal' => ':terminal', 'total' => ':total', 'percent' => ':percent']);
                @endphp
                var progressLabelTemplate = @json($progressLabelTemplateText);

                var stopped = false;
                var inFlight = false;
                var consecutiveErrors = 0;
                var pollTimer = null;
                // Read once at page load — a real change from this exact
                // value (never re-baselined mid-poll) is what triggers the
                // one-time reload below, so the visible run rows/badges
                // (which this lightweight endpoint deliberately never
                // returns — see AnalysisOperationsController::batchStatus()'s
                // own docblock) stay accurate without ever loading all of
                // this batch's runs into the browser.
                var lastKnownFinished = parseInt(container.getAttribute('data-initial-finished'), 10) || 0;

                function updateCounters(data) {
                    if (counterEls.finished) counterEls.finished.textContent = data.finished;
                    if (counterEls.succeeded) counterEls.succeeded.textContent = data.succeeded;
                    if (counterEls.failed) counterEls.failed.textContent = data.failed;
                    if (counterEls.running) counterEls.running.textContent = data.running;
                    if (counterEls.queued) counterEls.queued.textContent = data.queued;
                }

                function render(data) {
                    if (badge && data.status_label) {
                        badge.textContent = data.status_label;
                        badge.dataset.status = data.status;
                    }

                    if (progressFillEl) {
                        progressFillEl.style.width = data.percent + '%';
                    }

                    if (progressLabelEl) {
                        progressLabelEl.textContent = progressLabelTemplate
                            .replace(':terminal', data.terminal_count)
                            .replace(':total', data.runs_total)
                            .replace(':percent', data.percent);
                    }

                    if (runsTotalEl) {
                        runsTotalEl.textContent = data.runs_total;
                    }

                    updateCounters(data);

                    if (data.is_terminal) {
                        // Every run in this batch has reached a terminal
                        // state — one final reload is the only way the runs
                        // table below re-renders each row's real final
                        // status, same convention as analysis-runs/
                        // show.blade.php's own polling.
                        window.location.reload();

                        return;
                    }

                    if (data.finished !== lastKnownFinished) {
                        // At least one more run finished since this page was
                        // rendered/last reloaded — the paginated runs table
                        // below can't safely be patched from this lightweight
                        // aggregate-only endpoint (it never returns individual
                        // rows, to avoid loading hundreds of runs into the
                        // browser), so a single reload re-syncs it. Bounded to
                        // at most once per 3-second poll — never a tight loop
                        // — and lastKnownFinished only ever moves forward via
                        // a fresh page load, which re-reads it from the
                        // server-rendered value again.
                        window.location.reload();

                        return;
                    }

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
                            // A redirect to the login page (expired session)
                            // still resolves with response.ok = true — only
                            // trust a genuine JSON payload, never assume a
                            // 200 status alone means success.
                            var contentType = response.headers.get('content-type') || '';
                            if (!response.ok || contentType.indexOf('application/json') === -1) {
                                throw new Error('batch status poll failed');
                            }
                            return response.json();
                        })
                        .then(function (data) {
                            inFlight = false;
                            consecutiveErrors = 0;
                            if (errorNoticeEl) {
                                errorNoticeEl.hidden = true;
                            }
                            render(data);
                        })
                        .catch(function () {
                            inFlight = false;
                            consecutiveErrors++;
                            if (errorNoticeEl) {
                                errorNoticeEl.hidden = false;
                            }
                            // Keep the last known counters visible; simple
                            // capped backoff, same convention as analysis-runs/
                            // show.blade.php's own poll error handling.
                            var delay = Math.min(30000, 3000 * Math.pow(2, consecutiveErrors));
                            scheduleNextPoll(delay);
                        });
                }

                window.addEventListener('pagehide', function () {
                    stopped = true;
                    if (pollTimer) {
                        clearTimeout(pollTimer);
                        pollTimer = null;
                    }
                });

                scheduleNextPoll(3000);
            })();
        </script>
    @endunless

@endsection
