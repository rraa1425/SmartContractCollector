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

    <title>{{ __('app.app_name') }} &middot; @yield('title', __('app.nav_results'))</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <div class="app-shell">

        <aside class="sidebar" id="sidebar">
            <div class="sidebar-brand">{{ __('app.app_name') }}</div>

            <nav class="sidebar-nav">
                @auth
                    <a href="{{ route('dashboard') }}" class="nav-link {{ request()->routeIs('dashboard') ? 'active' : '' }}">
                        <span class="nav-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l9-7 9 7"/><path d="M5 10v9a1 1 0 001 1h4a1 1 0 001-1v-4h2v4a1 1 0 001 1h4a1 1 0 001-1v-9"/></svg>
                        </span>
                        <span class="nav-label">{{ __('app.nav_dashboard') }}</span>
                    </a>
                @endauth

                <span class="nav-section-label">{{ __('app.nav_section_data') }}</span>

                <a href="{{ route('results.index') }}" class="nav-link {{ request()->routeIs('results.index') ? 'active' : '' }}">
                    <span class="nav-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/></svg>
                    </span>
                    <span class="nav-label">{{ __('app.nav_results') }}</span>
                </a>

                <a href="{{ route('collect.index') }}" class="nav-link {{ request()->routeIs('collect.index') ? 'active' : '' }}">
                    <span class="nav-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12"/><path d="M7 10l5 5 5-5"/><path d="M4 19h16"/></svg>
                    </span>
                    <span class="nav-label">{{ __('app.nav_collect') }}</span>
                </a>

                <a href="{{ route('verify.index') }}" class="nav-link {{ request()->routeIs('verify.index') ? 'active' : '' }}">
                    <span class="nav-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7 3v6c0 4.2-2.9 7.4-7 9-4.1-1.6-7-4.8-7-9V6l7-3z"/><path d="M9 12l2 2 4-4"/></svg>
                    </span>
                    <span class="nav-label">{{ __('app.nav_verify') }}</span>
                </a>

                <span class="nav-section-label">{{ __('app.nav_section_analysis') }}</span>

                @if (auth()->check() && auth()->user()->isAdmin())
                    <a href="{{ route('admin.analysis-operations.index') }}" class="nav-link {{ request()->routeIs('admin.analysis-operations.*') ? 'active' : '' }}">
                        <span class="nav-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="4" width="7" height="7" rx="1.5"/><rect x="13" y="4" width="7" height="7" rx="1.5"/><path d="M7.5 11v9"/><path d="M16.5 11v4"/><circle cx="16.5" cy="17.5" r="2.5"/></svg>
                        </span>
                        <span class="nav-label">{{ __('app.nav_analysis_operations') }}</span>
                    </a>
                @endif

                <a href="{{ route('analysis-results.index') }}" class="nav-link {{ request()->routeIs('analysis-results.*') ? 'active' : '' }}">
                    <span class="nav-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19h16"/><path d="M6 15l4-4 3 3 5-6"/></svg>
                    </span>
                    <span class="nav-label">{{ __('app.nav_analysis_results') }}</span>
                </a>

                <span class="nav-section-label">{{ __('app.nav_section_research') }}</span>

                <a href="{{ route('tool-validation.index') }}" class="nav-link {{ request()->routeIs('tool-validation.*') ? 'active' : '' }}">
                    <span class="nav-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 012-2V5a2 2 0 012-2h11"/></svg>
                    </span>
                    <span class="nav-label">{{ __('app.nav_tool_validation') }}</span>
                </a>

                <a href="{{ route('conflict-queue.index') }}" class="nav-link {{ request()->routeIs('conflict-queue.*') ? 'active' : '' }}">
                    <span class="nav-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 8v5"/><circle cx="12" cy="16" r="0.9" fill="currentColor" stroke="none"/></svg>
                    </span>
                    <span class="nav-label">{{ __('app.nav_conflict_queue') }}</span>
                </a>

                <span class="nav-section-label">{{ __('app.nav_section_outputs') }}</span>

                <a href="{{ route('export.index') }}" class="nav-link {{ request()->routeIs('export.index') ? 'active' : '' }}">
                    <span class="nav-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 15V3"/><path d="M7 8l5-5 5 5"/><path d="M4 19h16"/></svg>
                    </span>
                    <span class="nav-label">{{ __('app.nav_export') }}</span>
                </a>

                @if (auth()->check() && auth()->user()->isAdmin())
                    <span class="nav-section-label">{{ __('app.nav_section_administration') }}</span>

                    <a href="{{ route('admin.index') }}" class="nav-link {{ request()->routeIs('admin.index') ? 'active' : '' }}">
                        <span class="nav-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 00.34 1.87l.06.06a2 2 0 11-2.83 2.83l-.06-.06a1.7 1.7 0 00-1.87-.34 1.7 1.7 0 00-1.04 1.56V21a2 2 0 01-4 0v-.09A1.7 1.7 0 008.96 19a1.7 1.7 0 00-1.87.34l-.06.06a2 2 0 11-2.83-2.83l.06-.06A1.7 1.7 0 004.6 15a1.7 1.7 0 00-1.56-1.04H3a2 2 0 010-4h.09A1.7 1.7 0 004.6 9a1.7 1.7 0 00-.34-1.87l-.06-.06a2 2 0 112.83-2.83l.06.06A1.7 1.7 0 009 4.6a1.7 1.7 0 001.04-1.56V3a2 2 0 014 0v.09A1.7 1.7 0 0015 4.6a1.7 1.7 0 001.87-.34l.06-.06a2 2 0 112.83 2.83l-.06.06A1.7 1.7 0 0019.4 9a1.7 1.7 0 001.56 1.04H21a2 2 0 010 4h-.09A1.7 1.7 0 0019.4 15z"/></svg>
                        </span>
                        <span class="nav-label">{{ __('app.nav_admin') }}</span>
                    </a>

                    <a href="{{ route('admin.members.index') }}" class="nav-link {{ request()->routeIs('admin.members.*') ? 'active' : '' }}">
                        <span class="nav-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg>
                        </span>
                        <span class="nav-label">{{ __('app.nav_members') }}</span>
                    </a>

                    <a href="{{ route('admin.analysis-tools.index') }}" class="nav-link {{ request()->routeIs('admin.analysis-tools.*') ? 'active' : '' }}">
                        <span class="nav-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 000 1.4l1.6 1.6a1 1 0 001.4 0l3.77-3.77a6 6 0 01-7.94 7.94l-6.91 6.91a2.12 2.12 0 01-3-3l6.91-6.91a6 6 0 017.94-7.94l-3.76 3.76z"/></svg>
                        </span>
                        <span class="nav-label">{{ __('app.nav_analysis_tools') }}</span>
                    </a>

                    <a href="{{ route('admin.queue-worker.index') }}" class="nav-link {{ request()->routeIs('admin.queue-worker.*') ? 'active' : '' }}">
                        <span class="nav-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/></svg>
                        </span>
                        <span class="nav-label">{{ __('app.nav_queue_worker') }}</span>
                    </a>

                    <a href="{{ route('logs.index') }}" class="nav-link {{ request()->routeIs('logs.index') ? 'active' : '' }}">
                        <span class="nav-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 3h9l4 4v14a1 1 0 01-1 1H6a1 1 0 01-1-1V4a1 1 0 011-1z"/><path d="M9 12h7"/><path d="M9 16h7"/><path d="M9 8h3"/></svg>
                        </span>
                        <span class="nav-label">{{ __('app.nav_logs') }}</span>
                    </a>
                @endif

                <a href="{{ route('about.index') }}" class="nav-link {{ request()->routeIs('about.index') ? 'active' : '' }}">
                    <span class="nav-icon">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 11v6"/><circle cx="12" cy="7.5" r="0.9" fill="currentColor" stroke="none"/></svg>
                    </span>
                    <span class="nav-label">{{ __('app.nav_about') }}</span>
                </a>
            </nav>
        </aside>

        <div class="app-main">
            <header class="app-header">
                <button type="button" id="sidebarToggle" class="sidebar-toggle" aria-label="{{ __('app.sidebar_toggle_label') }}" aria-controls="sidebar" aria-expanded="false">
                    <span></span><span></span><span></span>
                </button>

                <div class="header-titles">
                    <h1 class="header-title-primary">{{ __('app.app_name') }}</h1>
                    <p class="header-title-secondary">
                        {{ app()->getLocale() === 'ar' ? 'Smart Contract Collector' : 'نظام جمع العقود الذكية' }}
                    </p>
                </div>

                <div class="header-actions">
                    <div class="lang-switch">
                        <a href="{{ route('language.switch', ['locale' => 'ar', 'redirect' => request()->fullUrl()]) }}"
                           class="{{ app()->getLocale() === 'ar' ? 'active' : '' }}">العربية</a>
                        <span class="lang-sep">|</span>
                        <a href="{{ route('language.switch', ['locale' => 'en', 'redirect' => request()->fullUrl()]) }}"
                           class="{{ app()->getLocale() === 'en' ? 'active' : '' }}">English</a>
                    </div>

                    @auth
                        <div class="user-menu" id="userMenu">
                            <button type="button" id="userMenuToggle" class="user-menu-toggle"
                                    aria-haspopup="true" aria-expanded="false" aria-controls="userMenuDropdown">
                                <span class="user-menu-icon">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/></svg>
                                </span>
                                <span class="user-menu-name">{{ auth()->user()->name }}</span>
                                <span class="user-menu-caret" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg>
                                </span>
                            </button>

                            <div class="user-menu-dropdown" id="userMenuDropdown" role="menu">
                                <a href="{{ route('account.edit') }}" class="user-menu-item" role="menuitem">
                                    <span class="user-menu-item-icon">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/></svg>
                                    </span>
                                    <span>{{ __('app.nav_account') }}</span>
                                </a>

                                <form method="POST" action="{{ route('logout') }}">
                                    @csrf
                                    <button type="submit" class="user-menu-item user-menu-item-danger" role="menuitem">
                                        <span class="user-menu-item-icon">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/></svg>
                                        </span>
                                        <span>{{ __('app.logout') }}</span>
                                    </button>
                                </form>
                            </div>
                        </div>
                    @endauth
                </div>
            </header>

            <main class="app-content">
                @include('partials.queue-worker-banner')

                @yield('content')
            </main>

            <footer class="app-footer">
                <p class="footer-credit-line">{{ __('app.footer_credit_line') }}</p>
                <p class="footer-institution-line">{{ __('app.footer_institution_line') }}</p>
            </footer>
        </div>
    </div>

    <div class="sidebar-overlay" id="sidebarOverlay"></div>
</body>
</html>
