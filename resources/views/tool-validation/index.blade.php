@extends('layouts.app')

@section('title', __('app.tool_validation_title'))

@section('content')
    <div class="page-head">
        <div>
            <h2>{{ __('app.tool_validation_title') }}</h2>
            <p class="page-description">{{ __('app.tool_validation_description') }}</p>
        </div>
    </div>

    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th>{{ __('app.tool_validation_col_benchmark') }}</th>
                    <th>{{ __('app.tool_validation_col_taxonomy') }}</th>
                    <th>{{ __('app.tool_validation_col_contracts') }}</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($benchmarks as $benchmark)
                    <tr>
                        <td>{{ $benchmark->name }}</td>
                        <td>{{ strtoupper($benchmark->taxonomy) }}</td>
                        <td>{{ $benchmark->contracts_count }}</td>
                        <td><a href="{{ route('tool-validation.show', $benchmark) }}" class="btn-secondary">{{ __('app.tool_validation_view_button') }}</a></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endsection
