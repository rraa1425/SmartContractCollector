@extends('layouts.app')

@section('title', __('app.analysis_results_title'))

@section('content')
    <div class="page-head">
        <div>
            <h2>{{ __('app.analysis_results_title') }}</h2>
            <p class="page-description">{{ __('app.analysis_results_description') }}</p>
        </div>
    </div>

    <div class="placeholder-card">
        <form method="GET" action="{{ route('analysis-results.index') }}" class="draft-inline-form">
            <label>{{ __('app.analysis_results_col_taxonomy') }}
                <input type="text" name="taxonomy" value="{{ $filters['taxonomy'] ?? '' }}">
            </label>
            <label>{{ __('app.analysis_results_col_category') }}
                <input type="text" name="category_code" value="{{ $filters['category_code'] ?? '' }}">
            </label>
            <label>{{ __('app.analysis_results_col_severity') }}
                <input type="text" name="severity" value="{{ $filters['severity'] ?? '' }}">
            </label>
            <label>{{ __('app.analysis_results_col_status') }}
                <input type="text" name="status" value="{{ $filters['status'] ?? '' }}">
            </label>
            <button type="submit" class="btn-primary">{{ __('app.analysis_results_filter_apply') }}</button>
        </form>

        <div class="contract-download-row">
            <a href="{{ route('analysis-results.export-csv', $filters) }}" class="btn-secondary">{{ __('app.analysis_results_export_csv') }}</a>
            <a href="{{ route('analysis-results.export-json', $filters) }}" class="btn-secondary">{{ __('app.analysis_results_export_json') }}</a>
        </div>
    </div>

    @if ($findings->isEmpty())
        <p class="contract-empty-note">{{ __('app.analysis_results_no_findings') }}</p>
    @else
        <div class="table-card">
            <table>
                <thead>
                    <tr>
                        <th>{{ __('app.analysis_results_col_contract') }}</th>
                        <th>{{ __('app.analysis_results_col_tool') }}</th>
                        <th>{{ __('app.analysis_results_col_taxonomy') }}</th>
                        <th>{{ __('app.analysis_results_col_category') }}</th>
                        <th>{{ __('app.analysis_results_col_severity') }}</th>
                        <th>{{ __('app.analysis_results_col_location') }}</th>
                        <th>{{ __('app.analysis_results_col_status') }}</th>
                        <th>{{ __('app.analysis_results_col_raw') }}</th>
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
                            <td>{{ $finding->tool?->name }}</td>
                            <td>{{ strtoupper($finding->taxonomy) }}</td>
                            <td>{{ $finding->category_code }}</td>
                            <td><span class="status-badge" data-status="{{ $finding->severity }}">{{ __('app.analysis_results_severity_'.$finding->severity) }}</span></td>
                            <td>{{ $finding->file_path ? basename($finding->file_path).':'.$finding->line_start : '—' }}</td>
                            <td><span class="status-badge" data-status="{{ $finding->status }}">{{ __('app.analysis_results_status_'.$finding->status) }}</span></td>
                            <td><a href="{{ route('analysis-contract-runs.download-raw', $finding->rawFinding->analysis_contract_run_id) }}">{{ __('app.analysis_results_raw_link') }}</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            {{ $findings->links() }}
        </div>
    @endif
@endsection
