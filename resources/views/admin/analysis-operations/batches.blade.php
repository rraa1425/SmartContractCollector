@extends('layouts.app')

@section('title', __('app.analysis_operations_title'))

@section('content')

    <div class="page-head">
        <div>
            <h2>{{ __('app.analysis_operations_title') }}</h2>
            <p class="page-description">{{ __('app.analysis_operations_batches_description') }}</p>
        </div>
    </div>

    @include('admin.analysis-operations.partials.tabs', ['activeTab' => 'batches'])

    @if ($batches->isEmpty())
        <div class="empty-state">
            <p>{{ __('app.analysis_operations_batches_empty') }}</p>
        </div>
    @else
        <div class="table-card">
            <div class="table-scroll">
                <table class="results-table">
                    <thead>
                        <tr>
                            <th>{{ __('app.analysis_operations_col_batch_id') }}</th>
                            <th>{{ __('app.analysis_operations_col_batch_dataset') }}</th>
                            <th>{{ __('app.analysis_operations_col_batch_tools') }}</th>
                            <th>{{ __('app.analysis_operations_col_batch_runs') }}</th>
                            <th>{{ __('app.analysis_operations_col_batch_progress') }}</th>
                            <th>{{ __('app.analysis_operations_col_batch_status') }}</th>
                            <th>{{ __('app.analysis_operations_col_batch_created') }}</th>
                            <th>{{ __('app.analysis_operations_col_batch_action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {{-- $progress comes from one aggregated GROUP BY
                        query for the whole page (see
                        AnalysisBatchProgressService::summarizeMany()) —
                        never a per-row query. --}}
                        @foreach ($batches as $batch)
                            @php($batchProgress = $progress[$batch->id] ?? null)
                            <tr>
                                <td class="cell-muted">#{{ $batch->id }}</td>
                                <td>
                                    @if ($batch->dataset)
                                        <a href="{{ route('collect.show', $batch->dataset) }}">{{ $batch->dataset->name }} (#{{ $batch->dataset->id }})</a>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>{{ implode('، ', $batch->config_snapshot['tool_names'] ?? []) ?: '—' }}</td>
                                <td>{{ $batch->runs_total }}</td>
                                <td>
                                    @if ($batchProgress)
                                        {{ __('app.analysis_operations_batch_progress_label', [
                                            'terminal' => $batchProgress['terminal_count'],
                                            'total' => $batchProgress['runs_total'],
                                            'percent' => $batchProgress['percent'],
                                        ]) }}
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>
                                    @if ($batchProgress)
                                        <span class="status-badge" data-status="{{ $batchProgress['status'] }}">
                                            {{ __('app.dataset_analysis_status_'.$batchProgress['status']) }}
                                        </span>
                                    @endif
                                </td>
                                <td>{{ $batch->created_at?->format('Y-m-d H:i:s') ?? '—' }}</td>
                                <td>
                                    <a href="{{ route('admin.analysis-operations.batches.show', $batch) }}" class="btn-secondary">
                                        {{ __('app.analysis_operations_batch_view_button') }}
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{ $batches->links() }}
        </div>
    @endif

@endsection
