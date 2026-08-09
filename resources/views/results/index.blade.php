@extends('layouts.app')

@section('title', __('app.nav_results'))

@section('content')

    <div class="page-head">
        <div>
            <h2>{{ __('app.page_results_title') }}</h2>
            <p class="page-description">{{ __('app.page_results_description') }}</p>
        </div>
        <span class="status-badge">{{ __('app.status_system_ready') }}</span>
    </div>

    <div class="stats-grid">
        <div class="stat-card">
            <span class="stat-label">{{ __('app.stat_total_contracts') }}</span>
            <span class="stat-value">{{ $totals['total_contracts'] }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('app.stat_accepted_contracts') }}</span>
            <span class="stat-value">{{ $totals['accepted_contracts'] }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('app.stat_rejected_contracts') }}</span>
            <span class="stat-value">{{ $totals['rejected_contracts'] }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('app.stat_duplicate_contracts') }}</span>
            <span class="stat-value">{{ $totals['duplicate_contracts'] }}</span>
        </div>
    </div>

    <div class="summary-card">
        <h3>{{ __('app.summary_title') }}</h3>
        <ul class="summary-list">
            <li>
                <span>{{ __('app.summary_last_collection') }}</span>
                <span>
                    {{ $lastCollection ? $lastCollection->name.' — '.$lastCollection->created_at->format('Y-m-d H:i') : __('app.summary_value_none') }}
                </span>
            </li>
            <li>
                <span>{{ __('app.summary_last_verification') }}</span>
                <span>
                    {{ $lastVerification ? $lastVerification->verification_status.' — '.$lastVerification->updated_at->format('Y-m-d H:i') : __('app.summary_value_none') }}
                </span>
            </li>
            <li>
                <span>{{ __('app.summary_last_export') }}</span>
                <span>
                    {{ $lastExport ? strtoupper($lastExport->format).' — '.$lastExport->exported_at->format('Y-m-d H:i') : __('app.summary_value_none') }}
                </span>
            </li>
        </ul>
    </div>

    <div class="results-filter-card" data-results-filter-panel>
        <form method="GET" action="{{ route('results.index') }}" class="results-filter-form" id="resultsFilterForm">
            <div class="results-filter-row results-filter-row-primary">
                <div class="form-field results-search-field">
                    <label for="results-search">{{ __('app.results_search_label') }}</label>
                    <input type="text" id="results-search" name="q" value="{{ $search }}"
                           placeholder="{{ __('app.results_search_placeholder') }}">
                </div>

                <div class="form-field">
                    <label for="results-dataset">{{ __('app.results_filter_dataset') }}</label>
                    <select id="results-dataset" name="dataset_id">
                        <option value="">{{ __('app.results_filter_all') }}</option>
                        @foreach ($filterOptions['datasets'] as $dataset)
                            <option value="{{ $dataset->id }}" @selected((string) $selectedFilters['dataset_id'] === (string) $dataset->id)>
                                {{ $dataset->name }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="form-field">
                    <label for="results-category">{{ __('app.results_filter_category') }}</label>
                    <select id="results-category" name="category">
                        <option value="">{{ __('app.results_filter_all') }}</option>
                        @foreach ($filterOptions['category'] as $value)
                            <option value="{{ $value }}" @selected($selectedFilters['category'] === $value)>{{ $value }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="form-field">
                    <label for="results-network">{{ __('app.results_filter_network') }}</label>
                    <select id="results-network" name="network">
                        <option value="">{{ __('app.results_filter_all') }}</option>
                        @foreach ($filterOptions['network'] as $value)
                            <option value="{{ $value }}" @selected($selectedFilters['network'] === $value)>{{ $value }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="results-filter-row results-filter-row-secondary">
                <div class="form-field">
                    <label for="results-compiler">{{ __('app.results_filter_compiler_version') }}</label>
                    <select id="results-compiler" name="compiler_version">
                        <option value="">{{ __('app.results_filter_all') }}</option>
                        @foreach ($filterOptions['compiler_version'] as $value)
                            <option value="{{ $value }}" @selected($selectedFilters['compiler_version'] === $value)>{{ $value }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="form-field">
                    <label for="results-license">{{ __('app.results_filter_license') }}</label>
                    <select id="results-license" name="license">
                        <option value="">{{ __('app.results_filter_all') }}</option>
                        @foreach ($filterOptions['license'] as $value)
                            <option value="{{ $value }}" @selected($selectedFilters['license'] === $value)>{{ $value }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="form-field">
                    <label for="results-verification">{{ __('app.results_filter_verification_status') }}</label>
                    <select id="results-verification" name="verification_status">
                        <option value="">{{ __('app.results_filter_all') }}</option>
                        @foreach ($filterOptions['verification_status'] as $value)
                            <option value="{{ $value }}" @selected($selectedFilters['verification_status'] === $value)>{{ $value }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="results-filter-actions">
                    <button type="submit" class="btn-primary">{{ __('app.results_apply_button') }}</button>
                    <a href="{{ route('results.index') }}" class="btn-secondary">{{ __('app.results_clear_button') }}</a>
                </div>
            </div>
        </form>
    </div>

    <div class="table-card">
        <div class="results-card-header" data-results-list-header>
            <h3 class="results-card-title">{{ __('app.table_section_title') }}</h3>
            <div class="results-card-controls">
                <label class="results-sort-control" for="results-sort" data-results-sort>
                    <span>{{ __('app.results_sort_label') }}</span>
                    <select id="results-sort" name="sort" form="resultsFilterForm">
                        @foreach ($sortOptions as $option)
                            <option value="{{ $option }}" @selected($selectedSort === $option)>{{ __('app.results_sort_'.$option) }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="results-per-page-control" for="results-per-page" data-results-per-page>
                    <span>{{ __('app.results_per_page_label') }}</span>
                    <select id="results-per-page" name="per_page" form="resultsFilterForm">
                        @foreach ($perPageOptions as $option)
                            <option value="{{ $option }}" @selected($selectedPerPage === $option)>{{ $option }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
        </div>
        <div class="table-scroll">
            <table class="results-table">
                <thead>
                    <tr>
                        <th>{{ __('app.col_contract_name') }}</th>
                        <th>{{ __('app.col_contract_address') }}</th>
                        <th>{{ __('app.col_network') }}</th>
                        <th>{{ __('app.col_category') }}</th>
                        <th>{{ __('app.col_verification_status') }}</th>
                        <th>{{ __('app.col_collection_date') }}</th>
                        <th>{{ __('app.col_actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($contracts as $contract)
                        <tr>
                            <td>{{ $contract->contract_name ?: '—' }}</td>
                            <td class="cell-address">{{ $contract->address }}</td>
                            <td>{{ $contract->network ?: '—' }}</td>
                            <td>{{ $contract->category ?: '—' }}</td>
                            <td>{{ $contract->verification_status ?: '—' }}</td>
                            <td>{{ $contract->collected_at_utc?->format('Y-m-d H:i') ?? '—' }}</td>
                            <td>
                                <a href="{{ route('contracts.show', $contract) }}" class="btn-secondary">
                                    {{ __('app.logs_action_view') }}
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7">
                                @if ($hasAnyContracts)
                                    <div class="empty-state">
                                        <h4>{{ __('app.empty_filtered_state_title') }}</h4>
                                        <p>{{ __('app.empty_filtered_state_description') }}</p>
                                        <a href="{{ route('results.index') }}" class="btn-primary">
                                            {{ __('app.empty_filtered_state_button') }}
                                        </a>
                                    </div>
                                @else
                                    <div class="empty-state">
                                        <h4>{{ __('app.empty_state_title') }}</h4>
                                        <p>{{ __('app.empty_state_description') }}</p>
                                        <a href="{{ route('collect.index') }}" class="btn-primary">
                                            {{ __('app.empty_state_button') }}
                                        </a>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($contracts->total() > 0)
            <div class="results-pagination-bar">
                <span>
                    {{ __('app.results_pagination_summary', ['from' => $contracts->firstItem(), 'to' => $contracts->lastItem(), 'total' => $contracts->total()]) }}
                    &middot;
                    {{ __('app.results_pagination_page', ['current' => $contracts->currentPage(), 'last' => $contracts->lastPage()]) }}
                </span>
                {{ $contracts->links() }}
            </div>
        @endif
    </div>

@endsection
