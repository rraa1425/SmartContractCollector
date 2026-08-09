@extends('layouts.app')

@section('title', __('app.collect_edit_title'))

@section('content')
    <div class="page-head">
        <div>
            <h2>{{ __('app.collect_edit_title') }}</h2>
            <p class="page-description">{{ $dataset->name }} &middot; #{{ $dataset->id }}</p>
        </div>
    </div>

    <div class="placeholder-card placeholder-card-form">
        @if ($errors->any())
            <div class="collect-error-banner">
                @foreach ($errors->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('collect.update', $dataset) }}" class="collect-form">
            @csrf
            @method('PUT')

            {{-- Start mode is chosen once, on the create form (see
                 collect/create.blade.php), and never re-editable here — these
                 hidden fields simply carry the draft's existing choice
                 through so editing name/count does not silently reset it
                 back to "continue". --}}
            <input type="hidden" name="start_mode" value="{{ $dataset->start_mode }}">
            @if ($dataset->start_mode === 'custom')
                <input type="hidden" name="custom_start_block" value="{{ $dataset->requested_start_block }}">
            @endif

            <label class="form-field">
                <span>{{ __('app.collect_form_name_label') }}</span>
                <input type="text" name="name" value="{{ old('name', $dataset->name) }}" maxlength="255" required>
                @error('name')
                    <span class="form-error">{{ $message }}</span>
                @enderror
            </label>

            <label class="form-field">
                <span>
                    {{ __('app.collect_form_count_label') }}
                    <span class="form-label-note">{{ __('app.collect_form_count_max_note', ['max' => $maxTargetCount]) }}</span>
                </span>
                <input type="number" name="target_count" value="{{ old('target_count', $dataset->target_count) }}" min="1" max="{{ $maxTargetCount }}" required>
                @error('target_count')
                    <span class="form-error">{{ $message }}</span>
                @enderror
            </label>

            <div class="edit-form-actions">
                <button type="submit" class="btn-primary">{{ __('app.collect_save_button') }}</button>
                <a href="{{ route('collect.show', $dataset) }}" class="btn-secondary">{{ __('app.collect_back_button') }}</a>
            </div>
        </form>
    </div>
@endsection
