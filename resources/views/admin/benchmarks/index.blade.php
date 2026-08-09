@extends('layouts.app')

@section('title', __('app.benchmarks_title'))

@section('content')
    <div class="page-head">
        <div>
            <h2>{{ __('app.benchmarks_title') }}</h2>
            <p class="page-description">{{ __('app.benchmarks_description') }}</p>
        </div>
    </div>

    @if ($errors->any())
        <div class="collect-error-banner">
            @foreach ($errors->all() as $message)
                <p>{{ $message }}</p>
            @endforeach
        </div>
    @endif

    @if (session('status') === 'benchmark-imported')
        <p class="form-success">{{ __('app.benchmarks_imported_flash') }}</p>
    @elseif (session('status') === 'validation-started')
        <p class="form-success">{{ __('app.benchmarks_validation_started_flash') }}</p>
    @endif

    <div class="placeholder-card">
        <h3>{{ __('app.benchmarks_upload_label') }}</h3>
        <form method="POST" action="{{ route('admin.benchmarks.store') }}" enctype="multipart/form-data">
            @csrf
            <input type="file" name="benchmark_zip" accept=".zip" required>
            <button type="submit" class="btn-primary">{{ __('app.benchmarks_upload_button') }}</button>
        </form>
    </div>

    @foreach ($benchmarks as $benchmark)
        <div class="summary-card" data-benchmark-row data-benchmark-key="{{ $benchmark->key }}">
            <ul class="summary-list">
                <li><span>{{ __('app.benchmarks_col_name') }}</span><span>{{ $benchmark->name }}</span></li>
                <li><span>{{ __('app.benchmarks_col_taxonomy') }}</span><span>{{ strtoupper($benchmark->taxonomy) }}</span></li>
                <li><span>{{ __('app.benchmarks_col_contracts') }}</span><span>{{ $benchmark->contracts_count }}</span></li>
                <li><span>{{ __('app.benchmarks_col_license') }}</span><span>{{ $benchmark->license ?? '—' }}</span></li>
            </ul>

            <form method="POST" action="{{ route('admin.benchmarks.validate', $benchmark) }}" class="draft-inline-form">
                @csrf
                <label>
                    {{ __('app.benchmarks_validate_tool_label') }}
                    <select name="analysis_tool_id" required>
                        @foreach ($tools as $tool)
                            <option value="{{ $tool->id }}">{{ $tool->name }}</option>
                        @endforeach
                    </select>
                </label>
                <button type="submit" class="btn-secondary">{{ __('app.benchmarks_validate_button') }}</button>
            </form>

            <a href="{{ route('tool-validation.show', $benchmark) }}" class="btn-secondary">{{ __('app.benchmarks_view_results_link') }}</a>
        </div>
    @endforeach
@endsection
