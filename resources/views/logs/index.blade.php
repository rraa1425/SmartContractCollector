@extends('layouts.app')

@section('title', __('app.nav_logs'))

@section('content')

    <div class="page-head">
        <div>
            <h2>{{ __('app.logs_title') }}</h2>
            <p class="page-description">{{ __('app.logs_description') }}</p>
        </div>
    </div>

    @if (session('status') === 'dataset-deleted')
        <p class="form-success">{{ __('app.dataset_flash_deleted') }}</p>
    @elseif (session('status') === 'import-session-deleted')
        <p class="form-success">{{ __('app.import_session_flash_deleted') }}</p>
    @endif

    @error('delete')
        <div class="collect-error-banner">{{ $message }}</div>
    @enderror

    <div class="table-card">
        <div class="table-scroll">
            <table class="results-table">
                <thead>
                    <tr>
                        <th>{{ __('app.logs_col_id') }}</th>
                        <th>{{ __('app.logs_col_name') }}</th>
                        <th>{{ __('app.logs_col_status') }}</th>
                        <th>{{ __('app.logs_col_target') }}</th>
                        <th>{{ __('app.logs_col_collected') }}</th>
                        <th>{{ __('app.logs_col_created_at') }}</th>
                        <th>{{ __('app.logs_col_started_at') }}</th>
                        <th>{{ __('app.logs_col_finished_at') }}</th>
                        <th>{{ __('app.col_actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($datasets as $dataset)
                        <tr>
                            <td class="cell-muted">#{{ $dataset->id }}</td>
                            <td>{{ $dataset->name }}</td>
                            <td>
                                <span class="status-badge" data-status="{{ $dataset->status }}">
                                    {{ __('app.status_'.$dataset->status) }}
                                </span>
                            </td>
                            <td>{{ (int) $dataset->target_count }}</td>
                            <td>{{ (int) $dataset->contracts_count }}</td>
                            <td>{{ optional($dataset->created_at)->format('Y-m-d H:i') ?? '—' }}</td>
                            <td>{{ optional($dataset->started_at)->format('Y-m-d H:i') ?? '—' }}</td>
                            <td>{{ optional($dataset->completed_at ?? $dataset->failed_at)->format('Y-m-d H:i') ?? '—' }}</td>
                            <td class="logs-actions">
                                @if ($dataset->status === 'draft')
                                    <a href="{{ route('collect.show', $dataset) }}" class="btn-secondary">{{ __('app.logs_action_view') }}</a>
                                    <a href="{{ route('collect.edit', $dataset) }}" class="btn-secondary">{{ __('app.collect_edit_button') }}</a>
                                    <form method="POST" action="{{ route('collect.destroy', $dataset) }}"
                                          class="draft-inline-form" data-confirm="{{ __('app.collect_delete_confirm') }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn-danger">{{ __('app.collect_delete_button') }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('collect.start', $dataset) }}" class="draft-inline-form">
                                        @csrf
                                        <button type="submit" class="btn-primary">{{ __('app.collect_form_submit') }}</button>
                                    </form>
                                @elseif (in_array($dataset->status, ['queued', 'collecting']))
                                    <a href="{{ route('collect.show', $dataset) }}" class="btn-secondary">{{ __('app.collect_continue_button') }}</a>
                                @elseif ($dataset->status === 'completed')
                                    <a href="{{ route('results.index') }}" class="btn-secondary">{{ __('app.collect_view_results_button') }}</a>
                                @elseif (in_array($dataset->status, ['failed', 'cancelled']))
                                    <a href="{{ route('collect.show', $dataset) }}" class="btn-secondary">{{ __('app.logs_action_view') }}</a>
                                    <form method="POST" action="{{ route('collect.start', $dataset) }}" class="draft-inline-form">
                                        @csrf
                                        <button type="submit" class="btn-primary">{{ __('app.collect_retry_button') }}</button>
                                    </form>
                                @else
                                    <a href="{{ route('collect.show', $dataset) }}" class="btn-secondary">{{ __('app.logs_action_view') }}</a>
                                @endif

                                @include('partials.dataset-delete-form', ['dataset' => $dataset])
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9">
                                <div class="empty-state">
                                    <h4>{{ __('app.logs_empty_title') }}</h4>
                                    <p>{{ __('app.logs_empty_description') }}</p>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($datasets->hasPages())
            <div class="logs-pagination">
                {{ $datasets->links() }}
            </div>
        @endif
    </div>

    <div class="table-card" id="import-sessions">
        <h3>{{ __('app.logs_import_sessions_title') }}</h3>

        @if ($importSessions->isEmpty())
            <p class="cell-muted">{{ __('app.logs_import_sessions_empty') }}</p>
        @else
            <div class="table-scroll">
                <table class="results-table">
                    <thead>
                        <tr>
                            <th>{{ __('app.logs_col_session_id') }}</th>
                            <th>{{ __('app.logs_col_name') }}</th>
                            <th>{{ __('app.logs_col_filename') }}</th>
                            <th>{{ __('app.logs_col_status') }}</th>
                            <th>{{ __('app.logs_col_total_entries') }}</th>
                            <th>{{ __('app.logs_col_candidate') }}</th>
                            <th>{{ __('app.logs_col_valid') }}</th>
                            <th>{{ __('app.logs_col_rejected') }}</th>
                            <th>{{ __('app.logs_col_duplicate') }}</th>
                            <th>{{ __('app.logs_col_imported') }}</th>
                            <th>{{ __('app.logs_col_created_at') }}</th>
                            <th>{{ __('app.logs_col_updated_at') }}</th>
                            <th>{{ __('app.col_actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($importSessions as $importSession)
                            <tr>
                                <td class="cell-muted">#{{ $importSession->id }}</td>
                                <td>{{ $importSession->name }}</td>
                                <td>{{ $importSession->original_filename }}</td>
                                <td>
                                    <span class="status-badge" data-status="{{ $importSession->status }}">
                                        {{ __('app.import_session_status_'.$importSession->status) }}
                                    </span>
                                </td>
                                <td>{{ $importSession->total_entries ?? '—' }}</td>
                                <td>{{ $importSession->candidate_contracts_count ?? '—' }}</td>
                                <td>{{ $importSession->valid_contracts_count ?? '—' }}</td>
                                <td>{{ (int) $importSession->rejected_count }}</td>
                                <td>{{ (int) $importSession->duplicate_count }}</td>
                                <td>{{ (int) $importSession->imported_count }}</td>
                                <td>{{ optional($importSession->created_at)->format('Y-m-d H:i') ?? '—' }}</td>
                                <td>{{ optional($importSession->updated_at)->format('Y-m-d H:i') ?? '—' }}</td>
                                <td class="logs-actions">
                                    <a href="{{ route('import-sessions.show', $importSession) }}" class="btn-secondary">
                                        {{ __('app.logs_action_view') }}
                                    </a>

                                    @if (auth()->check() && auth()->user()->isActiveAdmin() && ! in_array($importSession->status, \App\Models\ImportSession::ACTIVE_STATUSES))
                                        <form method="POST" action="{{ route('admin.import-sessions.destroy', $importSession) }}"
                                              class="draft-inline-form" data-confirm="{{ __('app.import_session_delete_confirm') }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn-danger">{{ __('app.import_session_delete_button') }}</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($importSessions->hasPages())
                <div class="logs-pagination">
                    {{ $importSessions->links() }}
                </div>
            @endif
        @endif
    </div>

    <script>
        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (form.matches('.draft-inline-form[data-confirm]')) {
                if (!window.confirm(form.getAttribute('data-confirm'))) {
                    event.preventDefault();
                }
            }
        });
    </script>
@endsection
