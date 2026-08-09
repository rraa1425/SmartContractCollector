<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#ffffff">

    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('favicon/apple-touch-icon.png') }}">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('favicon/favicon-32x32.png') }}">
    <link rel="icon" type="image/png" sizes="16x16" href="{{ asset('favicon/favicon-16x16.png') }}">
    <link rel="icon" href="{{ asset('favicon/favicon.ico') }}">
    <link rel="manifest" href="{{ asset('favicon/site.webmanifest') }}">

    <title>{{ __('app.app_name') }} &middot; {{ __('app.login_title') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <div class="auth-page">
        <div class="auth-card">
            <h1 class="auth-title">{{ __('app.app_name') }}</h1>
            <p class="auth-subtitle">{{ __('app.login_title') }}</p>

            @if ($errors->any())
                <div class="collect-error-banner">
                    @foreach ($errors->all() as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </div>
            @endif

            <form method="POST" action="{{ route('login.store') }}" class="collect-form">
                @csrf

                <label class="form-field">
                    <span>{{ __('app.login_email_label') }}</span>
                    <input type="email" name="email" value="{{ old('email') }}" required autofocus>
                </label>

                <label class="form-field">
                    <span>{{ __('app.login_password_label') }}</span>
                    <input type="password" name="password" required>
                </label>

                <button type="submit" class="btn-primary auth-submit">{{ __('app.login_submit') }}</button>
            </form>
        </div>
    </div>
</body>
</html>
