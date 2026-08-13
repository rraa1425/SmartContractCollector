@extends('layouts.app')

@section('title', __('contract_analysis_report.title'))

@section('content')
    <div class="page-head">
        <div>
            <h2>{{ __('contract_analysis_report.title') }}</h2>
            <p class="page-description">{{ __('contract_analysis_report.description') }}</p>
            <p class="page-description">
                <a href="{{ route('contracts.show', $contract) }}">&larr; {{ __('contract_analysis_report.back_to_contract') }}</a>
            </p>
        </div>
        <span class="status-badge" data-analysis-status="{{ $report['overall_status'] }}">
            {{ __('contract_analysis_report.overall_'.$report['overall_status']) }}
        </span>
    </div>

    <div class="summary-card">
        <h3>{{ __('contract_analysis_report.overview') }}</h3>
        <ul class="summary-list">
            <li>
                <span>{{ __('contract_analysis_report.contract') }}</span>
                <span>{{ $contract->contract_name ?: $contract->address }}</span>
            </li>
            <li>
                <span>{{ __('contract_analysis_report.dataset') }}</span>
                <span>
                    <a href="{{ route('collect.show', $contract->dataset) }}">
                        {{ $contract->dataset->name }} (#{{ $contract->dataset->id }})
                    </a>
                </span>
            </li>
            <li>
                <span>{{ __('contract_analysis_report.source_fingerprint') }}</span>
                <span class="cell-address">{{ $contract->source_hash ?: '—' }}</span>
            </li>
        </ul>
    </div>

    <div class="stats-grid">
        <div class="stat-card">
            <span class="stat-label">{{ __('contract_analysis_report.tools_completed') }}</span>
            <strong class="stat-value">{{ $report['tools_completed'] }}/{{ $report['tools_total'] }}</strong>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('contract_analysis_report.tools_active') }}</span>
            <strong class="stat-value">{{ $report['tools_active'] }}</strong>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('contract_analysis_report.tools_failed') }}</span>
            <strong class="stat-value">{{ $report['tools_failed'] }}</strong>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('contract_analysis_report.tools_not_started') }}</span>
            <strong class="stat-value">{{ $report['tools_not_started'] }}</strong>
        </div>
    </div>

    <div class="table-card">
        <h3>{{ __('contract_analysis_report.tools_section') }}</h3>
        @if ($report['tools']->isEmpty())
            <p class="contract-empty-note">{{ __('contract_analysis_report.no_tools') }}</p>
        @else
            <div class="table-scroll">
                <table class="results-table">
                    <thead>
                        <tr>
                            <th>{{ __('contract_analysis_report.tool') }}</th>
                            <th>{{ __('contract_analysis_report.status') }}</th>
                            <th>{{ __('contract_analysis_report.findings') }}</th>
                            <th>{{ __('contract_analysis_report.version') }}</th>
                            <th>{{ __('contract_analysis_report.completed_at') }}</th>
                            <th>{{ __('contract_analysis_report.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report['tools'] as $toolResult)
                            @php
                                $statusAppearance = match ($toolResult['status']) {
                                    'succeeded' => 'completed',
                                    'pending' => 'queued',
                                    'running' => 'running',
                                    'not_started' => 'not_started',
                                    default => 'failed',
                                };
                                $attempt = $toolResult['latest_attempt'];
                                $lastSuccess = $toolResult['latest_success'];
                            @endphp
                            <tr>
                                <td>{{ $toolResult['tool']->name }}</td>
                                <td>
                                    <span class="status-badge" data-analysis-status="{{ $statusAppearance }}">
                                        {{ __('contract_analysis_report.status_'.$toolResult['status']) }}
                                    </span>
                                </td>
                                <td>{{ $attempt?->findings_count ?? '—' }}</td>
                                <td>{{ $toolResult['version'] ?: '—' }}</td>
                                <td>{{ $attempt?->completed_at?->format('Y-m-d H:i:s') ?? '—' }}</td>
                                <td>
                                    <div class="analysis-action-group">
                                        @if ($attempt)
                                            <a href="{{ route('analysis-runs.show', $attempt->run) }}" class="btn-secondary">
                                                {{ __('contract_analysis_report.view_attempt') }} #{{ $attempt->run->id }}
                                            </a>
                                        @endif
                                        @if ($lastSuccess && (! $attempt || $lastSuccess->id !== $attempt->id))
                                            <a href="{{ route('analysis-runs.show', $lastSuccess->run) }}">
                                                {{ __('contract_analysis_report.view_last_success') }} #{{ $lastSuccess->run->id }}
                                            </a>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="table-card">
        <h3>{{ __('contract_analysis_report.unified_findings') }}</h3>
        <p class="page-description">{{ __('contract_analysis_report.unified_findings_description') }}</p>

        @if ($findings->isEmpty())
            <p class="contract-empty-note">{{ __('contract_analysis_report.no_findings') }}</p>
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

            <div class="table-scroll">
                <table class="results-table">
                    <thead>
                        <tr>
                            <th>{{ __('contract_analysis_report.tool') }}</th>
                            <th>{{ __('contract_analysis_report.category') }}</th>
                            <th>{{ __('contract_analysis_report.severity') }}</th>
                            <th>{{ __('contract_analysis_report.message') }}</th>
                            <th>{{ __('contract_analysis_report.location') }}</th>
                            <th>{{ __('contract_analysis_report.mapping_status') }}</th>
                            <th>{{ __('contract_analysis_report.raw_output') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($findings as $finding)
                            <tr>
                                <td>{{ $finding->tool?->name ?: '—' }}</td>
                                <td>{{ $finding->category_name }}</td>
                                <td><span class="status-badge" data-status="{{ $finding->severity }}">{{ __('app.analysis_results_severity_'.$finding->severity) }}</span></td>
                                <td>{{ $finding->message }}</td>
                                <td>{{ $finding->file_path ? basename($finding->file_path).':'.$finding->line_start : '—' }}</td>
                                <td><span class="status-badge" data-status="{{ $finding->status }}">{{ __('app.analysis_results_status_'.$finding->status) }}</span></td>
                                <td>
                                    @if ($finding->rawFinding)
                                        <a href="{{ route('analysis-contract-runs.download-raw', $finding->rawFinding->analysis_contract_run_id) }}">
                                            {{ __('contract_analysis_report.raw_output') }}
                                        </a>
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{ $findings->links() }}
        @endif
    </div>

    <div class="table-card">
        <h3>{{ __('contract_analysis_report.history') }}</h3>
        <div class="table-scroll">
            <table class="results-table">
                <thead>
                    <tr>
                        <th>{{ __('contract_analysis_report.run') }}</th>
                        <th>{{ __('contract_analysis_report.tool') }}</th>
                        <th>{{ __('contract_analysis_report.status') }}</th>
                        <th>{{ __('contract_analysis_report.run_type') }}</th>
                        <th>{{ __('contract_analysis_report.version') }}</th>
                        <th>{{ __('contract_analysis_report.source_version') }}</th>
                        <th>{{ __('contract_analysis_report.queued_at') }}</th>
                        <th>{{ __('contract_analysis_report.findings') }}</th>
                        <th>{{ __('contract_analysis_report.actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($history as $historyRow)
                        @php
                            $historyAppearance = match ($historyRow->status) {
                                'succeeded' => 'completed',
                                'pending' => 'queued',
                                'running' => 'running',
                                default => 'failed',
                            };
                            $sourceVersion = match (true) {
                                $historyRow->source_fingerprint === null => 'legacy',
                                $historyRow->source_fingerprint === $contract->source_hash => 'current',
                                default => 'previous',
                            };
                        @endphp
                        <tr>
                            <td>#{{ $historyRow->run->id }}</td>
                            <td>{{ $historyRow->run->tool->name }}</td>
                            <td>
                                <span class="status-badge" data-analysis-status="{{ $historyAppearance }}">
                                    {{ __('contract_analysis_report.status_'.$historyRow->status) }}
                                </span>
                            </td>
                            <td>{{ __('app.analysis_run_type_'.$historyRow->run->run_type) }}</td>
                            <td>{{ $historyRow->run->tool_version ?? $historyRow->run->tool->last_checked_version ?? '—' }}</td>
                            <td>{{ __('contract_analysis_report.source_'.$sourceVersion) }}</td>
                            <td>{{ $historyRow->created_at?->format('Y-m-d H:i:s') ?? '—' }}</td>
                            <td>{{ $historyRow->findings_count }}</td>
                            <td>
                                <div class="analysis-action-group">
                                    <a href="{{ route('analysis-runs.show', $historyRow->run) }}">{{ __('contract_analysis_report.view_attempt') }}</a>
                                    @if ($historyRow->raw_output_path)
                                        <a href="{{ route('analysis-contract-runs.download-raw', $historyRow) }}">{{ __('contract_analysis_report.raw_output') }}</a>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{ $history->links() }}
    </div>
@endsection
