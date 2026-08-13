@extends('layouts.app')

@section('title', __('app.analysis_results_title'))

@section('content')
    <div class="analysis-results-page">
        <div class="page-head analysis-results-head">
            <div>
                <span class="analysis-results-eyebrow">{{ __('app.analysis_results_eyebrow') }}</span>
                <h2>{{ __('app.analysis_results_title') }}</h2>
                <p class="page-description">{{ __('app.analysis_results_description') }}</p>
            </div>
            <div class="analysis-results-head-stat">
                <strong>{{ $summary['tool_results_completed'] }}</strong>
                <span>{{ __('app.analysis_results_summary_tool_results') }}</span>
            </div>
        </div>

        <div class="analysis-results-summary-grid">
            <div class="analysis-results-summary-card">
                <span>{{ __('app.analysis_results_summary_contracts') }}</span>
                <strong>{{ $summary['contracts_total'] }}</strong>
            </div>
            <div class="analysis-results-summary-card">
                <span>{{ __('app.analysis_results_summary_analyzed') }}</span>
                <strong>{{ $summary['contracts_analyzed'] }}</strong>
            </div>
            <div class="analysis-results-summary-card">
                <span>{{ __('app.analysis_results_summary_with_findings') }}</span>
                <strong>{{ $summary['contracts_with_findings'] }}</strong>
            </div>
            <div class="analysis-results-summary-card">
                <span>{{ __('app.analysis_results_summary_partial') }}</span>
                <strong>{{ $summary['contracts_partially_completed'] }}</strong>
            </div>
            <div class="analysis-results-summary-card">
                <span>{{ __('app.analysis_results_summary_failed') }}</span>
                <strong>{{ $summary['contracts_failed'] }}</strong>
            </div>
        </div>

        <nav class="analysis-results-tabs" aria-label="{{ __('app.analysis_results_tabs_label') }}">
            <a href="{{ route('analysis-results.index', ['view' => 'contracts']) }}"
               class="analysis-results-tab {{ $tab === 'contracts' ? 'active' : '' }}"
               @if ($tab === 'contracts') aria-current="page" @endif>
                <span>{{ __('app.analysis_results_tab_contracts') }}</span>
                <small>{{ __('app.analysis_results_tab_contracts_hint') }}</small>
            </a>
            <a href="{{ route('analysis-results.index', ['view' => 'findings']) }}"
               class="analysis-results-tab {{ $tab === 'findings' ? 'active' : '' }}"
               @if ($tab === 'findings') aria-current="page" @endif>
                <span>{{ __('app.analysis_results_tab_findings') }}</span>
                <small>{{ __('app.analysis_results_tab_findings_hint') }}</small>
            </a>
        </nav>

        @if ($tab === 'contracts')
            <section class="analysis-results-filter-card">
                <form method="GET" action="{{ route('analysis-results.index') }}" class="analysis-results-filter-grid">
                    <input type="hidden" name="view" value="contracts">

                    <label class="analysis-results-filter-search">
                        <span>{{ __('app.analysis_results_filter_search') }}</span>
                        <input type="search" name="q" value="{{ $contractFilters['q'] ?? '' }}" placeholder="{{ __('app.analysis_results_filter_search_placeholder') }}">
                    </label>

                    <label>
                        <span>{{ __('app.analysis_results_filter_dataset') }}</span>
                        <select name="dataset_id">
                            <option value="">{{ __('app.analysis_results_filter_all') }}</option>
                            @foreach ($datasets as $dataset)
                                <option value="{{ $dataset->id }}" @selected((string) ($contractFilters['dataset_id'] ?? '') === (string) $dataset->id)>
                                    #{{ $dataset->id }} — {{ $dataset->name }}
                                </option>
                            @endforeach
                        </select>
                    </label>

                    <label>
                        <span>{{ __('app.analysis_results_filter_tool') }}</span>
                        <select name="tool_key">
                            <option value="">{{ __('app.analysis_results_filter_all') }}</option>
                            @foreach ($overviewTools as $tool)
                                <option value="{{ $tool->key }}" @selected(($contractFilters['tool_key'] ?? '') === $tool->key)>{{ $tool->name }}</option>
                            @endforeach
                        </select>
                    </label>

                    <label>
                        <span>{{ __('app.analysis_results_filter_analysis_status') }}</span>
                        <select name="analysis_status">
                            <option value="">{{ __('app.analysis_results_filter_all') }}</option>
                            @foreach (['completed_with_findings', 'completed_no_findings', 'partially_completed', 'running', 'failed', 'needs_reanalysis', 'not_started'] as $status)
                                <option value="{{ $status }}" @selected(($contractFilters['analysis_status'] ?? '') === $status)>
                                    {{ __('app.analysis_results_contract_status_'.$status) }}
                                </option>
                            @endforeach
                        </select>
                    </label>

                    <label>
                        <span>{{ __('app.analysis_results_col_severity') }}</span>
                        <select name="severity">
                            <option value="">{{ __('app.analysis_results_filter_all') }}</option>
                            @foreach (['critical', 'high', 'medium', 'low', 'informational', 'unknown'] as $severity)
                                <option value="{{ $severity }}" @selected(($contractFilters['severity'] ?? '') === $severity)>
                                    {{ __('app.analysis_results_severity_'.$severity) }}
                                </option>
                            @endforeach
                        </select>
                    </label>

                    <div class="analysis-results-filter-actions">
                        <button type="submit" class="btn-primary">{{ __('app.analysis_results_filter_apply') }}</button>
                        <a href="{{ route('analysis-results.index', ['view' => 'contracts']) }}" class="btn-secondary">{{ __('app.analysis_results_filter_clear') }}</a>
                    </div>
                </form>
            </section>

            <div class="analysis-results-evidence-note">
                <span class="analysis-results-note-icon" aria-hidden="true">i</span>
                <p>{{ __('app.analysis_results_current_evidence_note') }}</p>
            </div>

            @if ($contracts->isEmpty())
                <div class="analysis-results-empty-state">
                    <h3>{{ __('app.analysis_results_no_contracts_title') }}</h3>
                    <p>{{ __('app.analysis_results_no_contracts_description') }}</p>
                    <a href="{{ route('analysis-results.index', ['view' => 'contracts']) }}" class="btn-secondary">{{ __('app.analysis_results_filter_clear') }}</a>
                </div>
            @else
                <div class="table-card analysis-results-table-card">
                    <div class="analysis-results-table-head">
                        <div>
                            <h3>{{ __('app.analysis_results_contracts_table_title') }}</h3>
                            <p>{{ __('app.analysis_results_contracts_table_description') }}</p>
                        </div>
                        <span>{{ __('app.analysis_results_matching_count', ['count' => $contracts->total()]) }}</span>
                    </div>

                    <div class="table-scroll">
                        <table class="results-table analysis-results-contract-table">
                            <thead>
                                <tr>
                                    <th>{{ __('app.analysis_results_col_contract') }}</th>
                                    <th>{{ __('app.analysis_results_col_dataset') }}</th>
                                    <th>{{ __('app.analysis_results_col_tools') }}</th>
                                    <th>{{ __('app.analysis_results_col_coverage') }}</th>
                                    <th>{{ __('app.analysis_results_col_findings') }}</th>
                                    <th>{{ __('app.analysis_results_col_highest_severity') }}</th>
                                    <th>{{ __('app.analysis_results_col_status') }}</th>
                                    <th>{{ __('app.analysis_results_col_actions') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($contracts as $row)
                                    <tr>
                                        <td>
                                            <a href="{{ route('contracts.show', $row['contract']) }}" class="analysis-results-contract-name">
                                                {{ $row['contract']->contract_name ?: $row['contract']->address }}
                                            </a>
                                            <span class="analysis-results-address">{{ $row['contract']->address }}</span>
                                        </td>
                                        <td>
                                            @if ($row['contract']->dataset)
                                                <a href="{{ route('collect.show', $row['contract']->dataset) }}">
                                                    {{ $row['contract']->dataset->name }} <span>#{{ $row['contract']->dataset->id }}</span>
                                                </a>
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td>
                                            <div class="analysis-results-tool-list">
                                                @foreach ($row['tools'] as $toolRow)
                                                    <span class="analysis-results-tool-chip" data-tool-status="{{ $toolRow['status'] }}" title="{{ __('app.analysis_results_tool_status_'.$toolRow['status']) }}">
                                                        <span aria-hidden="true"></span>{{ $toolRow['tool']->name }}
                                                    </span>
                                                @endforeach
                                            </div>
                                        </td>
                                        <td>
                                            <strong>{{ $row['tools_completed'] }}/{{ $row['tools_total'] }}</strong>
                                        </td>
                                        <td>
                                            <strong>{{ $row['findings_count'] }}</strong>
                                            @if ($row['findings_count'] > $row['normalized_findings_count'])
                                                <small class="analysis-results-mapping-note">
                                                    {{ __('app.analysis_results_normalized_count', ['count' => $row['normalized_findings_count']]) }}
                                                </small>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($row['highest_severity'])
                                                <span class="status-badge" data-status="{{ $row['highest_severity'] }}">
                                                    {{ __('app.analysis_results_severity_'.$row['highest_severity']) }}
                                                </span>
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td>
                                            <span class="analysis-results-contract-status" data-contract-status="{{ $row['status'] }}">
                                                {{ __('app.analysis_results_contract_status_'.$row['status']) }}
                                            </span>
                                        </td>
                                        <td>
                                            <a href="{{ route('contract-analysis-reports.show', $row['contract']) }}" class="btn-secondary">
                                                {{ __('app.analysis_results_view_unified_report') }}
                                            </a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    {{ $contracts->links() }}
                </div>
            @endif
        @else
            <section class="analysis-results-filter-card">
                <form method="GET" action="{{ route('analysis-results.index') }}" class="analysis-results-filter-grid analysis-results-findings-filters">
                    <input type="hidden" name="view" value="findings">

                    <label class="analysis-results-filter-search">
                        <span>{{ __('app.analysis_results_filter_search') }}</span>
                        <input type="search" name="q" value="{{ $findingFilters['q'] ?? '' }}" placeholder="{{ __('app.analysis_results_filter_search_placeholder') }}">
                    </label>

                    <label>
                        <span>{{ __('app.analysis_results_filter_dataset') }}</span>
                        <select name="dataset_id">
                            <option value="">{{ __('app.analysis_results_filter_all') }}</option>
                            @foreach ($datasets as $dataset)
                                <option value="{{ $dataset->id }}" @selected((string) ($findingFilters['dataset_id'] ?? '') === (string) $dataset->id)>
                                    #{{ $dataset->id }} — {{ $dataset->name }}
                                </option>
                            @endforeach
                        </select>
                    </label>

                    <label>
                        <span>{{ __('app.analysis_results_col_tool') }}</span>
                        <select name="analysis_tool_id">
                            <option value="">{{ __('app.analysis_results_filter_all') }}</option>
                            @foreach ($findingTools as $tool)
                                <option value="{{ $tool->id }}" @selected((string) ($findingFilters['analysis_tool_id'] ?? '') === (string) $tool->id)>{{ $tool->name }}</option>
                            @endforeach
                        </select>
                    </label>

                    <label>
                        <span>{{ __('app.analysis_results_col_taxonomy') }}</span>
                        <select name="taxonomy">
                            <option value="">{{ __('app.analysis_results_filter_all') }}</option>
                            @foreach ($taxonomies as $taxonomy)
                                <option value="{{ $taxonomy }}" @selected(($findingFilters['taxonomy'] ?? '') === $taxonomy)>{{ strtoupper($taxonomy) }}</option>
                            @endforeach
                        </select>
                    </label>

                    <label>
                        <span>{{ __('app.analysis_results_col_category') }}</span>
                        <input type="text" name="category_code" value="{{ $findingFilters['category_code'] ?? '' }}" placeholder="SWC-107">
                    </label>

                    <label>
                        <span>{{ __('app.analysis_results_col_severity') }}</span>
                        <select name="severity">
                            <option value="">{{ __('app.analysis_results_filter_all') }}</option>
                            @foreach (['critical', 'high', 'medium', 'low', 'informational', 'unknown'] as $severity)
                                <option value="{{ $severity }}" @selected(($findingFilters['severity'] ?? '') === $severity)>
                                    {{ __('app.analysis_results_severity_'.$severity) }}
                                </option>
                            @endforeach
                        </select>
                    </label>

                    <label>
                        <span>{{ __('app.analysis_results_col_status') }}</span>
                        <select name="status">
                            <option value="">{{ __('app.analysis_results_filter_all') }}</option>
                            @foreach (['mapped', 'unmapped', 'needs_review', 'ignored'] as $status)
                                <option value="{{ $status }}" @selected(($findingFilters['status'] ?? '') === $status)>
                                    {{ __('app.analysis_results_status_'.$status) }}
                                </option>
                            @endforeach
                        </select>
                    </label>

                    <div class="analysis-results-filter-actions">
                        <button type="submit" class="btn-primary">{{ __('app.analysis_results_filter_apply') }}</button>
                        <a href="{{ route('analysis-results.index', ['view' => 'findings']) }}" class="btn-secondary">{{ __('app.analysis_results_filter_clear') }}</a>
                    </div>
                </form>

                <div class="analysis-results-export-actions">
                    <span>{{ __('app.analysis_results_export_current_note') }}</span>
                    <a href="{{ route('analysis-results.export-csv', $findingFilters) }}" class="btn-secondary">{{ __('app.analysis_results_export_csv') }}</a>
                    <a href="{{ route('analysis-results.export-json', $findingFilters) }}" class="btn-secondary">{{ __('app.analysis_results_export_json') }}</a>
                </div>
            </section>

            @if ($findings->isEmpty())
                <div class="analysis-results-empty-state analysis-results-findings-empty">
                    <span class="analysis-results-empty-icon" aria-hidden="true">✓</span>
                    @if ($summary['tool_results_completed'] > 0)
                        <h3>{{ __('app.analysis_results_no_current_findings_title') }}</h3>
                        <p>{{ __('app.analysis_results_no_current_findings_description', ['count' => $summary['tool_results_completed']]) }}</p>
                        <p class="analysis-results-safety-note">{{ __('app.analysis_results_no_findings_caveat') }}</p>
                    @else
                        <h3>{{ __('app.analysis_results_no_findings') }}</h3>
                    @endif
                    <a href="{{ route('analysis-results.index', ['view' => 'contracts']) }}" class="btn-primary">{{ __('app.analysis_results_view_contract_summary') }}</a>
                </div>
            @else
                <div class="table-card analysis-results-table-card">
                    <div class="analysis-results-table-head">
                        <div>
                            <h3>{{ __('app.analysis_results_findings_table_title') }}</h3>
                            <p>{{ __('app.analysis_results_findings_table_description') }}</p>
                        </div>
                        <span>{{ __('app.analysis_results_matching_count', ['count' => $findings->total()]) }}</span>
                    </div>

                    <div class="table-scroll">
                        <table class="results-table">
                            <thead>
                                <tr>
                                    <th>{{ __('app.analysis_results_col_contract') }}</th>
                                    <th>{{ __('app.analysis_results_col_dataset') }}</th>
                                    <th>{{ __('app.analysis_results_col_tool') }}</th>
                                    <th>{{ __('app.analysis_results_col_taxonomy') }}</th>
                                    <th>{{ __('app.analysis_results_col_category') }}</th>
                                    <th>{{ __('app.analysis_results_col_severity') }}</th>
                                    <th>{{ __('app.analysis_results_col_location') }}</th>
                                    <th>{{ __('app.analysis_results_col_status') }}</th>
                                    <th>{{ __('app.analysis_results_col_actions') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($findings as $finding)
                                    <tr>
                                        <td>
                                            @if ($finding->contract)
                                                <a href="{{ route('contracts.show', $finding->contract) }}">{{ $finding->contract->contract_name ?: $finding->contract->address }}</a>
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td>{{ $finding->contract?->dataset?->name ?: '—' }}</td>
                                        <td>{{ $finding->tool?->name ?: '—' }}</td>
                                        <td>{{ strtoupper($finding->taxonomy) }}</td>
                                        <td>
                                            <strong>{{ $finding->category_code }}</strong>
                                            <small class="analysis-results-category-name">{{ $finding->category_name }}</small>
                                        </td>
                                        <td><span class="status-badge" data-status="{{ $finding->severity }}">{{ __('app.analysis_results_severity_'.$finding->severity) }}</span></td>
                                        <td>{{ $finding->file_path ? basename($finding->file_path).':'.$finding->line_start : '—' }}</td>
                                        <td><span class="status-badge" data-status="{{ $finding->status }}">{{ __('app.analysis_results_status_'.$finding->status) }}</span></td>
                                        <td>
                                            <div class="analysis-action-group">
                                                @if ($finding->contract)
                                                    <a href="{{ route('contract-analysis-reports.show', $finding->contract) }}">{{ __('app.analysis_results_view_unified_report') }}</a>
                                                @endif
                                                @if ($finding->rawFinding)
                                                    <a href="{{ route('analysis-contract-runs.download-raw', $finding->rawFinding->analysis_contract_run_id) }}">{{ __('app.analysis_results_raw_link') }}</a>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    {{ $findings->links() }}
                </div>
            @endif
        @endif
    </div>
@endsection
