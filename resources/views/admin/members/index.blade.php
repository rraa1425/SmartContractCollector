@extends('layouts.app')

@section('title', __('app.members_title'))

@section('content')
    <div class="page-head">
        <div>
            <h2>{{ __('app.members_title') }}</h2>
            <p class="page-description">{{ __('app.members_description') }}</p>
        </div>
    </div>

    @if (session('status') === 'password-reset')
        <p class="form-success">{{ __('app.members_flash_password_reset') }}</p>
    @elseif (session('status') === 'role-updated')
        <p class="form-success">{{ __('app.members_flash_role_updated') }}</p>
    @elseif (session('status') === 'join-link-created')
        <p class="form-success">{{ __('app.members_flash_join_link_created') }}</p>
    @elseif (session('status') === 'join-link-revoked')
        <p class="form-success">{{ __('app.members_flash_join_link_revoked') }}</p>
    @elseif (session('status') === 'member-activated')
        <p class="form-success">{{ __('app.members_flash_member_activated') }}</p>
    @elseif (session('status') === 'reviewer-updated')
        <p class="form-success">{{ __('app.members_flash_reviewer_updated') }}</p>
    @endif

    @if (session('error'))
        <div class="collect-error-banner"><p>{{ session('error') }}</p></div>
    @endif

    <div class="placeholder-card join-link-card">
        <h3>{{ __('app.members_join_link_title') }}</h3>
        <p class="page-description">{{ __('app.members_join_link_description') }}</p>

        @if (session('new_join_link_url'))
            <div class="join-link-new-url">
                <span class="settings-security-note">{{ __('app.members_join_link_new_url_label') }}</span>
                <div class="join-link-copy-row">
                    <input type="text" id="newJoinLinkUrl" value="{{ session('new_join_link_url') }}" readonly>
                    <button type="button" class="btn-secondary" data-copy-target="newJoinLinkUrl" data-copied-label="{{ __('app.members_join_link_copied') }}">
                        {{ __('app.members_join_link_copy_button') }}
                    </button>
                </div>
                <p class="settings-security-note">{{ __('app.members_join_link_new_url_notice') }}</p>
            </div>
        @endif

        @if ($joinLink)
            <div class="active-collection-row">
                <span>{{ __('app.members_join_link_status_label') }}</span>
                <span class="status-badge" data-status="{{ $joinLink->status() === 'active' ? 'completed' : ($joinLink->status() === 'expired' ? 'draft' : 'cancelled') }}">
                    {{ __('app.members_join_link_status_'.$joinLink->status()) }}
                </span>
            </div>
            <div class="active-collection-row">
                <span>{{ __('app.members_join_link_created_at_label') }}</span>
                <span>{{ $joinLink->created_at->format('Y-m-d H:i') }}</span>
            </div>
            <div class="active-collection-row">
                <span>{{ __('app.members_join_link_expires_at_label') }}</span>
                <span>{{ $joinLink->expires_at->format('Y-m-d H:i') }}</span>
            </div>
        @else
            <p class="settings-security-note">{{ __('app.members_join_link_none') }}</p>
        @endif

        <div class="join-link-actions">
            <form method="POST" action="{{ route('admin.members.join-link.create') }}" class="draft-inline-form">
                @csrf
                <button type="submit" class="btn-primary">
                    {{ $joinLink ? __('app.members_join_link_create_new_button') : __('app.members_join_link_create_button') }}
                </button>
            </form>

            @if ($joinLink && $joinLink->isActive())
                <form method="POST" action="{{ route('admin.members.join-link.revoke', $joinLink) }}" class="draft-inline-form">
                    @csrf
                    <button type="submit" class="btn-danger">{{ __('app.members_join_link_revoke_button') }}</button>
                </form>
            @endif
        </div>
    </div>

    <div class="table-card">
        <h3>{{ __('app.members_pending_title') }}</h3>
        <p class="page-description">{{ __('app.members_pending_description') }}</p>

        @if ($pendingUsers->isEmpty())
            <p class="settings-security-note">{{ __('app.members_pending_empty') }}</p>
        @else
            <div class="table-scroll">
                <table class="results-table">
                    <thead>
                        <tr>
                            <th>{{ __('app.members_col_name') }}</th>
                            <th>{{ __('app.members_col_email') }}</th>
                            <th>{{ __('app.members_pending_requested_at_label') }}</th>
                            <th>{{ __('app.members_col_actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($pendingUsers as $pending)
                            <tr>
                                <td>{{ $pending->name }}</td>
                                <td class="cell-muted">{{ $pending->email }}</td>
                                <td class="cell-muted">{{ $pending->created_at->format('Y-m-d H:i') }}</td>
                                <td>
                                    <form method="POST" action="{{ route('admin.members.activate', $pending) }}" class="draft-inline-form">
                                        @csrf
                                        @method('PUT')
                                        <select name="role" aria-label="{{ __('app.members_activate_role_label') }}">
                                            <option value="{{ \App\Models\User::ROLE_MEMBER }}">{{ __('app.members_role_member') }}</option>
                                            <option value="{{ \App\Models\User::ROLE_VIEWER }}">{{ __('app.members_role_viewer') }}</option>
                                        </select>
                                        <button type="submit" class="btn-primary">{{ __('app.members_activate_button') }}</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="table-card">
        <div class="table-scroll">
            <table class="results-table">
                <thead>
                    <tr>
                        <th>{{ __('app.members_col_name') }}</th>
                        <th>{{ __('app.members_col_email') }}</th>
                        <th>{{ __('app.members_col_role') }}</th>
                        <th>{{ __('app.members_col_reviewer') }}</th>
                        <th>{{ __('app.members_col_actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($users as $member)
                        <tr>
                            <td>
                                {{ $member->name }}
                                @if ($member->isLastAdmin())
                                    <span class="status-badge" data-status="completed">{{ __('app.members_last_admin_badge') }}</span>
                                @endif
                            </td>
                            <td class="cell-muted">{{ $member->email }}</td>
                            <td>
                                <form method="POST" action="{{ route('admin.members.role.update', $member) }}" class="draft-inline-form">
                                    @csrf
                                    @method('PUT')
                                    <select name="role" {{ $member->isLastAdmin() ? 'disabled' : '' }}>
                                        @foreach (\App\Models\User::ROLES as $role)
                                            <option value="{{ $role }}" {{ $member->role === $role ? 'selected' : '' }}>
                                                {{ __('app.members_role_'.$role) }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <button type="submit" class="btn-secondary" {{ $member->isLastAdmin() ? 'disabled' : '' }}>
                                        {{ __('app.members_change_role_button') }}
                                    </button>
                                </form>
                            </td>
                            <td>
                                @if ($member->role === \App\Models\User::ROLE_MEMBER)
                                    @if ($member->is_reviewer)
                                        <span class="status-badge" data-status="completed">{{ __('app.members_reviewer_badge') }}</span>
                                    @endif
                                    <form method="POST" action="{{ route('admin.members.reviewer.update', $member) }}" class="draft-inline-form">
                                        @csrf
                                        @method('PUT')
                                        <input type="hidden" name="is_reviewer" value="{{ $member->is_reviewer ? '0' : '1' }}">
                                        <button type="submit" class="btn-secondary">
                                            {{ $member->is_reviewer ? __('app.members_reviewer_toggle_off') : __('app.members_reviewer_toggle_on') }}
                                        </button>
                                    </form>
                                @endif
                            </td>
                            <td class="logs-actions">
                                <details>
                                    <summary class="btn-secondary members-reset-summary">{{ __('app.members_reset_password_button') }}</summary>
                                    <form method="POST" action="{{ route('admin.members.password.reset', $member) }}" class="collect-form members-reset-form">
                                        @csrf
                                        @method('PUT')

                                        <label class="form-field">
                                            <span>{{ __('app.members_new_password_label') }}</span>
                                            <input type="password" name="password" required autocomplete="new-password">
                                        </label>

                                        <label class="form-field">
                                            <span>{{ __('app.members_new_password_confirm_label') }}</span>
                                            <input type="password" name="password_confirmation" required autocomplete="new-password">
                                        </label>

                                        <button type="submit" class="btn-primary">{{ __('app.members_reset_password_button') }}</button>
                                    </form>
                                </details>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endsection
