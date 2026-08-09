@extends('layouts.app')

@section('title', __('app.nav_collect'))

@section('content')
    @if ($activeDataset)
        <div class="placeholder-card active-collection-card">
            <h2>{{ __('app.collect_active_notice') }}</h2>

            <div class="active-collection-row">
                <span>{{ __('app.collect_active_dataset_label') }}</span>
                <span>{{ $activeDataset->name }}</span>
            </div>
            <div class="active-collection-row">
                <span>{{ __('app.collect_status_label') }}</span>
                <span>{{ __('app.status_'.$activeDataset->status) }}</span>
            </div>
            <div class="active-collection-row">
                <span>{{ __('app.collect_target_label') }}</span>
                <span>{{ (int) $activeDataset->target_count }}</span>
            </div>

            <a href="{{ route('collect.show', $activeDataset) }}" class="btn-primary">
                {{ __('app.collect_continue_button') }}
            </a>
        </div>
    @else
        <div class="placeholder-card placeholder-card-form">
            <h2>{{ __('app.nav_collect') }}</h2>

            @error('collector')
                <div class="collect-error-banner">{{ $message }}</div>
            @enderror

            <form method="POST" action="{{ route('collect.store') }}" class="collect-form">
                @csrf

                <label class="form-field">
                    <span>{{ __('app.collect_form_name_label') }}</span>
                    <input type="text" name="name" value="{{ old('name') }}" maxlength="255" required>
                    @error('name')
                        <span class="form-error">{{ $message }}</span>
                    @enderror
                </label>

                <label class="form-field">
                    <span>{{ __('app.collect_form_count_label') }}</span>
                    <input type="number" name="target_count" value="{{ old('target_count') }}" min="1" max="5" required>
                    @error('target_count')
                        <span class="form-error">{{ $message }}</span>
                    @enderror
                </label>

                <button type="submit" class="btn-primary">{{ __('app.collect_form_submit') }}</button>
            </form>
        </div>
    @endif
@endsection
