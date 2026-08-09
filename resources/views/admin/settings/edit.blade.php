@extends('layouts.app')

@section('title', __('app.admin_settings_title'))

@section('content')
    <div class="page-head">
        <div>
            <h2>{{ __('app.admin_settings_title') }}</h2>
            <p class="page-description">{{ __('app.admin_settings_description') }}</p>
        </div>
    </div>

    <div class="placeholder-card settings-card">
        @if (session('status') === 'settings-updated')
            <p class="form-success">{{ __('app.admin_settings_saved') }}</p>
        @endif

        @if ($errors->any())
            <div class="collect-error-banner">
                @foreach ($errors->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('admin.settings.update') }}" class="collect-form">
            @csrf
            @method('PUT')

            <label class="form-field">
                <span>{{ __('app.admin_settings_python_label') }}</span>
                <input type="text" name="collector_python" value="{{ old('collector_python', $collectorPython) }}" maxlength="500">
                <p class="settings-current-value">{{ __('app.admin_settings_python_hint') }}</p>
                @error('collector_python')
                    <span class="form-error">{{ $message }}</span>
                @enderror
            </label>

            <label class="form-field">
                <span>{{ __('app.admin_settings_script_label') }}</span>
                <input type="text" name="collector_path" value="{{ old('collector_path', $collectorPath) }}" maxlength="500">
                <p class="settings-current-value">{{ __('app.admin_settings_script_hint') }}</p>
                @error('collector_path')
                    <span class="form-error">{{ $message }}</span>
                @enderror
            </label>

            <p class="settings-security-note">
                {{ __('app.admin_settings_doctor_hint') }}
            </p>

            <div class="form-field">
                <span>{{ __('app.admin_settings_api_key_label') }}</span>

                <p class="settings-current-value">
                    @if ($etherscanKeyMasked)
                        {{ __('app.admin_settings_api_key_saved', ['masked' => $etherscanKeyMasked]) }}
                    @else
                        {{ __('app.admin_settings_api_key_not_saved') }}
                    @endif
                </p>

                <input type="password" name="etherscan_api_key" maxlength="255" autocomplete="off"
                       placeholder="{{ __('app.admin_settings_api_key_placeholder') }}">
                @error('etherscan_api_key')
                    <span class="form-error">{{ $message }}</span>
                @enderror

                <p class="settings-security-note">{{ __('app.admin_settings_api_key_notice') }}</p>

                @if ($etherscanKeyMasked)
                    <label class="settings-checkbox-field">
                        <input type="checkbox" name="delete_etherscan_api_key" value="1">
                        <span>{{ __('app.admin_settings_api_key_delete') }}</span>
                    </label>
                @endif
            </div>

            <button type="submit" class="btn-primary">{{ __('app.admin_settings_submit') }}</button>
        </form>
    </div>
@endsection
