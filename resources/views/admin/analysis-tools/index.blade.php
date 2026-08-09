@extends('layouts.app')

@section('title', __('app.analysis_tools_title'))

@section('content')
    <div class="page-head">
        <div>
            <h2>{{ __('app.analysis_tools_title') }}</h2>
            <p class="page-description">{{ __('app.analysis_tools_description') }}</p>
        </div>
    </div>

    @if (session('status') === 'availability-checked')
        <p class="form-success">{{ __('app.analysis_tools_checked_flash') }}</p>
    @endif

    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th>{{ __('app.analysis_tools_col_name') }}</th>
                    <th>{{ __('app.analysis_tools_col_group') }}</th>
                    <th>{{ __('app.analysis_tools_col_type') }}</th>
                    <th>{{ __('app.analysis_tools_col_driver') }}</th>
                    <th>{{ __('app.analysis_tools_col_version') }}</th>
                    <th>{{ __('app.analysis_tools_col_status') }}</th>
                    <th>{{ __('app.analysis_tools_col_timeout') }}</th>
                    <th>{{ __('app.analysis_tools_col_enabled') }}</th>
                    <th>{{ __('app.analysis_tools_col_actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($tools as $tool)
                    <tr data-analysis-tool-row data-tool-key="{{ $tool->key }}">
                        <td>{{ $tool->name }}</td>
                        <td>{{ __('app.analysis_tools_group_'.$tool->group_key) }}</td>
                        <td>{{ __('app.analysis_tools_type_'.$tool->tool_type) }}</td>
                        <td>{{ __('app.analysis_tools_driver_'.$tool->execution_driver) }}</td>
                        <td>{{ $tool->last_checked_version ?? '—' }}</td>
                        <td>
                            <span class="status-badge" data-status="{{ $tool->last_checked_status }}">
                                {{ __('app.analysis_tools_status_'.$tool->last_checked_status) }}
                            </span>
                        </td>
                        <td>{{ $tool->default_timeout_seconds }}s</td>
                        <td>{{ $tool->is_enabled ? __('app.analysis_tools_enabled_yes') : __('app.analysis_tools_enabled_no') }}</td>
                        <td>
                            <form method="POST" action="{{ route('admin.analysis-tools.check', $tool) }}">
                                @csrf
                                <button type="submit" class="btn-secondary">{{ __('app.analysis_tools_check_button') }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endsection
