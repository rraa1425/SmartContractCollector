@extends('layouts.app')

@section('title', __('app.nav_admin'))

@section('content')
    <div class="page-head">
        <div>
            <h2>{{ __('app.admin_dashboard_title') }}</h2>
            <p class="page-description">{{ __('app.admin_dashboard_description') }}</p>
        </div>
    </div>

    <div class="placeholder-card admin-dashboard-card">
        <div class="active-collection-row">
            <span>{{ __('app.admin_dashboard_python_label') }}</span>
            <span class="status-badge" data-status="{{ $pythonConfigured ? 'completed' : 'pending' }}">
                {{ $pythonConfigured ? __('app.admin_dashboard_status_complete') : __('app.admin_dashboard_status_incomplete') }}
            </span>
        </div>
        <div class="active-collection-row">
            <span>{{ __('app.admin_dashboard_collector_label') }}</span>
            <span class="status-badge" data-status="{{ $pathConfigured ? 'completed' : 'pending' }}">
                {{ $pathConfigured ? __('app.admin_dashboard_status_complete') : __('app.admin_dashboard_status_incomplete') }}
            </span>
        </div>
        <div class="active-collection-row">
            <span>{{ __('app.admin_dashboard_api_key_label') }}</span>
            <span class="status-badge" data-status="{{ $apiKeySaved ? 'completed' : 'pending' }}">
                {{ $apiKeySaved ? __('app.admin_dashboard_status_saved') : __('app.admin_dashboard_status_not_saved') }}
            </span>
        </div>

        <a href="{{ route('admin.settings.edit') }}" class="btn-primary admin-dashboard-action">
            {{ __('app.admin_dashboard_settings_button') }}
        </a>

        <form method="POST" action="{{ route('logout') }}" class="admin-dashboard-logout">
            @csrf
            <button type="submit" class="admin-logout-link">{{ __('app.logout') }}</button>
        </form>
    </div>
@endsection
