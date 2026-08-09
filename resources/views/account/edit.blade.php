@extends('layouts.app')

@section('title', __('app.account_title'))

@section('content')
    <div class="page-head">
        <div>
            <h2>{{ __('app.account_title') }}</h2>
            <p class="page-description">{{ __('app.account_description') }}</p>
        </div>
    </div>

    <div class="account-grid">
        <div class="placeholder-card account-card">
            <h3>{{ __('app.account_profile_section_title') }}</h3>

            @if (session('status') === 'profile-updated')
                <p class="form-success">{{ __('app.account_flash_profile_updated') }}</p>
            @endif

            @if ($errors->updateProfile->any())
                <div class="collect-error-banner">
                    @foreach ($errors->updateProfile->all() as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </div>
            @endif

            <form method="POST" action="{{ route('account.profile.update') }}" class="collect-form" id="accountProfileForm" data-original-email="{{ $user->email }}">
                @csrf
                @method('PUT')

                <label class="form-field">
                    <span>{{ __('app.account_name_label') }}</span>
                    <input type="text" name="name" value="{{ old('name', $user->name) }}" maxlength="255" required>
                </label>

                <label class="form-field">
                    <span>{{ __('app.account_email_label') }}</span>
                    <input type="email" name="email" id="accountEmailInput" value="{{ old('email', $user->email) }}" maxlength="255" required>
                </label>

                <input type="hidden" name="current_password" id="accountProfileCurrentPassword" value="">

                <button type="submit" class="btn-primary">{{ __('app.account_save_profile_button') }}</button>
            </form>
        </div>

        <div class="placeholder-card account-card">
            <h3>{{ __('app.account_password_section_title') }}</h3>

            @if (session('status') === 'password-updated')
                <p class="form-success">{{ __('app.account_flash_password_updated') }}</p>
            @endif

            @if ($errors->updatePassword->any())
                <div class="collect-error-banner">
                    @foreach ($errors->updatePassword->all() as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </div>
            @endif

            <form method="POST" action="{{ route('account.password.update') }}" class="collect-form">
                @csrf
                @method('PUT')

                <label class="form-field">
                    <span>{{ __('app.account_current_password_label') }}</span>
                    <input type="password" name="current_password" required autocomplete="current-password">
                </label>

                <label class="form-field">
                    <span>{{ __('app.account_new_password_label') }}</span>
                    <input type="password" name="password" required autocomplete="new-password">
                </label>

                <label class="form-field">
                    <span>{{ __('app.account_new_password_confirm_label') }}</span>
                    <input type="password" name="password_confirmation" required autocomplete="new-password">
                </label>

                <button type="submit" class="btn-primary">{{ __('app.account_save_password_button') }}</button>
            </form>

            <p class="settings-security-note">{{ __('app.account_forgot_password_notice') }}</p>
        </div>
    </div>

    <div class="modal-overlay" id="emailConfirmOverlay" hidden>
        <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="emailConfirmTitle">
            <h3 id="emailConfirmTitle">{{ __('app.account_email_confirm_title') }}</h3>
            <p>{{ __('app.account_email_confirm_message') }}</p>

            <label class="form-field">
                <span>{{ __('app.account_current_password_label') }}</span>
                <input type="password" id="emailConfirmPasswordInput" autocomplete="current-password">
            </label>

            <div class="modal-actions">
                <button type="button" class="btn-secondary" id="emailConfirmCancel">{{ __('app.modal_cancel_button') }}</button>
                <button type="button" class="btn-primary" id="emailConfirmSubmit">{{ __('app.modal_confirm_button') }}</button>
            </div>
        </div>
    </div>
@endsection
