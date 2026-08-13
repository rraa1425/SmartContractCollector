@extends('layouts.app')

@section('title', __('app.tool_validation_title'))

@section('content')
    <div class="tool-validation-page">
        <div class="page-head tool-validation-head">
            <div>
                <span class="tool-validation-eyebrow">{{ __('app.tool_validation_eyebrow') }}</span>
                <h2>{{ __('app.tool_validation_title') }}</h2>
                <p class="page-description">{{ __('app.tool_validation_description') }}</p>
            </div>
            @if (auth()->check() && auth()->user()->isActiveAdmin())
                <a href="{{ route('admin.benchmarks.index') }}" class="btn-primary">{{ __('app.tool_validation_manage_benchmarks') }}</a>
            @endif
        </div>

        <div class="tool-validation-summary-grid">
            <div class="tool-validation-summary-card"><span>{{ __('app.tool_validation_summary_benchmarks') }}</span><strong>{{ $summary['benchmarks'] }}</strong></div>
            <div class="tool-validation-summary-card"><span>{{ __('app.tool_validation_summary_contracts') }}</span><strong>{{ $summary['contracts'] }}</strong></div>
            <div class="tool-validation-summary-card"><span>{{ __('app.tool_validation_summary_labels') }}</span><strong>{{ $summary['labels'] }}</strong></div>
            <div class="tool-validation-summary-card"><span>{{ __('app.tool_validation_summary_tools') }}</span><strong>{{ $summary['tools'] }}</strong></div>
            <div class="tool-validation-summary-card"><span>{{ __('app.tool_validation_summary_reports') }}</span><strong>{{ $summary['reports'] }}</strong></div>
        </div>

        <section class="tool-validation-metrics-guide">
            <div>
                <strong>Precision</strong>
                <span>{{ __('app.tool_validation_precision_help') }}</span>
            </div>
            <div>
                <strong>Recall</strong>
                <span>{{ __('app.tool_validation_recall_help') }}</span>
            </div>
            <div>
                <strong>F1</strong>
                <span>{{ __('app.tool_validation_f1_help') }}</span>
            </div>
        </section>

        @if ($benchmarks->isEmpty())
            <section class="tool-validation-empty-state">
                <span class="tool-validation-empty-icon" aria-hidden="true">✓</span>
                <h3>{{ __('app.tool_validation_empty_title') }}</h3>
                <p>{{ __('app.tool_validation_empty_description') }}</p>

                <ol class="tool-validation-empty-steps">
                    <li><span>1</span>{{ __('app.tool_validation_empty_step_import') }}</li>
                    <li><span>2</span>{{ __('app.tool_validation_empty_step_run') }}</li>
                    <li><span>3</span>{{ __('app.tool_validation_empty_step_compare') }}</li>
                </ol>

                @if (auth()->check() && auth()->user()->isActiveAdmin())
                    <a href="{{ route('admin.benchmarks.index') }}" class="btn-primary">{{ __('app.tool_validation_import_benchmark') }}</a>
                @else
                    <p class="tool-validation-empty-note">{{ __('app.tool_validation_empty_admin_note') }}</p>
                @endif
            </section>
        @else
            <section class="table-card tool-validation-table-card">
                <div class="tool-validation-section-head">
                    <div>
                        <h3>{{ __('app.tool_validation_benchmarks_title') }}</h3>
                        <p>{{ __('app.tool_validation_benchmarks_description') }}</p>
                    </div>
                </div>

                <div class="table-scroll">
                    <table class="results-table">
                        <thead>
                            <tr>
                                <th>{{ __('app.tool_validation_col_benchmark') }}</th>
                                <th>{{ __('app.tool_validation_col_source') }}</th>
                                <th>{{ __('app.tool_validation_col_taxonomy') }}</th>
                                <th>{{ __('app.tool_validation_col_contracts') }}</th>
                                <th>{{ __('app.tool_validation_col_reports') }}</th>
                                <th>{{ __('app.analysis_results_col_status') }}</th>
                                <th>{{ __('app.analysis_results_col_actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($benchmarks as $benchmark)
                                @php $benchmarkReports = $reportsByBenchmark->get($benchmark->id, collect()); @endphp
                                <tr>
                                    <td>
                                        <strong>{{ $benchmark->name }}</strong>
                                        @if ($benchmark->version)
                                            <small class="tool-validation-secondary">v{{ $benchmark->version }}</small>
                                        @endif
                                    </td>
                                    <td>
                                        {{ $benchmark->source_name ?: '—' }}
                                        @if ($benchmark->license)
                                            <small class="tool-validation-secondary">{{ $benchmark->license }}</small>
                                        @endif
                                    </td>
                                    <td>{{ strtoupper($benchmark->taxonomy) }}</td>
                                    <td>{{ $benchmark->contracts_count }}</td>
                                    <td>{{ $benchmarkReports->count() }}</td>
                                    <td>
                                        <span class="status-badge" data-status="{{ $benchmarkReports->isEmpty() ? 'pending' : 'completed' }}">
                                            {{ $benchmarkReports->isEmpty() ? __('app.tool_validation_status_not_evaluated') : __('app.tool_validation_status_evaluated') }}
                                        </span>
                                    </td>
                                    <td><a href="{{ route('tool-validation.show', $benchmark) }}" class="btn-secondary">{{ __('app.tool_validation_view_button') }}</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="table-card tool-validation-table-card">
                <div class="tool-validation-section-head">
                    <div>
                        <h3>{{ __('app.tool_validation_comparison_title') }}</h3>
                        <p>{{ __('app.tool_validation_comparison_description') }}</p>
                    </div>
                    @if ($summary['latest_at'])
                        <span>{{ __('app.tool_validation_latest_evaluation', ['date' => $summary['latest_at']->format('Y-m-d H:i')]) }}</span>
                    @endif
                </div>

                @if ($reports->isEmpty())
                    <div class="tool-validation-no-reports">
                        <strong>{{ __('app.tool_validation_no_comparison_title') }}</strong>
                        <span>{{ __('app.tool_validation_no_comparison_description') }}</span>
                    </div>
                @else
                    <div class="table-scroll">
                        <table class="results-table tool-validation-comparison-table">
                            <thead>
                                <tr>
                                    <th>{{ __('app.tool_validation_report_tool') }}</th>
                                    <th>{{ __('app.tool_validation_col_benchmark') }}</th>
                                    <th>{{ __('app.tool_validation_col_version') }}</th>
                                    <th>{{ __('app.tool_validation_col_coverage') }}</th>
                                    <th>Precision</th>
                                    <th>Recall</th>
                                    <th>F1</th>
                                    <th>{{ __('app.tool_validation_report_generated_at') }}</th>
                                    <th>{{ __('app.analysis_results_col_actions') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($reports as $report)
                                    @php
                                        $run = $report->run;
                                        $total = (int) ($run?->contracts_total ?? 0);
                                        $succeeded = (int) ($run?->contracts_succeeded ?? 0);
                                        $coverage = $total > 0 ? round(($succeeded / $total) * 100, 1) : 0;
                                    @endphp
                                    <tr data-tool-validation-comparison>
                                        <td><strong>{{ $report->tool->name }}</strong></td>
                                        <td>{{ $report->benchmarkDataset->name }}</td>
                                        <td>{{ $run?->tool_version ?: $report->tool->last_checked_version ?: '—' }}</td>
                                        <td>
                                            <span>{{ $succeeded }}/{{ $total }}</span>
                                            <small class="tool-validation-secondary">{{ $coverage }}%</small>
                                        </td>
                                        <td>{{ $report->macro_precision !== null ? round($report->macro_precision * 100, 1).'%' : '—' }}</td>
                                        <td>{{ $report->macro_recall !== null ? round($report->macro_recall * 100, 1).'%' : '—' }}</td>
                                        <td><strong>{{ $report->macro_f1 !== null ? round($report->macro_f1 * 100, 1).'%' : '—' }}</strong></td>
                                        <td>{{ $report->generated_at->format('Y-m-d H:i') }}</td>
                                        <td><a href="{{ route('tool-validation.show', $report->benchmarkDataset) }}">{{ __('app.tool_validation_view_details') }}</a></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        @endif

        <p class="tool-validation-scope-note">{{ __('app.tool_validation_scope_note') }}</p>
    </div>
@endsection
