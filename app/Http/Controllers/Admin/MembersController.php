<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TeamJoinLink;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MembersController extends Controller
{
    /**
     * List every active account so an Admin can manage roles and reset
     * passwords (and for other admins) without any email-based recovery
     * flow, plus any account still pending approval from the team
     * join-link flow, and the current team join-link's status.
     */
    public function index(): View
    {
        $users = User::query()->where('is_active', true)->orderBy('name')->get();
        $pendingUsers = User::query()->where('is_active', false)->orderBy('created_at')->get();
        $joinLink = TeamJoinLink::latest();

        return view('admin.members.index', [
            'users' => $users,
            'pendingUsers' => $pendingUsers,
            'joinLink' => $joinLink,
        ]);
    }

    /**
     * Admin sets a brand-new password for any account (self-service is
     * covered separately by AccountController). The Admin never sees the
     * current password — only ever sets a new one. remember_token is
     * rotated and the new value is never logged or flashed back.
     */
    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'confirmed', User::passwordRule()],
        ]);

        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'remember_token' => Str::random(60),
        ])->save();

        return redirect()->route('admin.members.index')->with('status', 'password-reset');
    }

    /**
     * Change a user's role. Guarded so the last remaining admin can never
     * be demoted, which would otherwise leave the system with no admin
     * account able to manage it.
     */
    public function updateRole(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'role' => ['required', Rule::in(User::ROLES)],
        ]);

        if ($user->isLastAdmin() && $validated['role'] !== User::ROLE_ADMIN) {
            return redirect()
                ->route('admin.members.index')
                ->with('error', __('app.members_error_last_admin'));
        }

        $user->forceFill(['role' => $validated['role']])->save();

        return redirect()->route('admin.members.index')->with('status', 'role-updated');
    }

    /**
     * Grant/revoke the Phase 2 batch 6 "reviewer" permission (Conflict
     * Queue adjudication — see App\Models\User::canAdjudicate()).
     * Meaningless for admin (always allowed) and viewer (never allowed)
     * accounts, so it is only ever applied to a member; the checkbox is
     * simply not shown for the other two roles in the view.
     */
    public function updateReviewer(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'is_reviewer' => ['required', 'boolean'],
        ]);

        $user->forceFill(['is_reviewer' => $validated['is_reviewer']])->save();

        return redirect()->route('admin.members.index')->with('status', 'reviewer-updated');
    }

    /**
     * Create a brand-new shared join link, automatically revoking any
     * previously active one (TeamJoinLink::generate() itself enforces
     * "only one active link at a time" and never reuses an old token).
     * The full URL — the only time the raw token is ever available — is
     * flashed to the session for this one redirect only; it is never
     * stored or logged anywhere.
     */
    public function createJoinLink(Request $request): RedirectResponse
    {
        [, $rawToken] = TeamJoinLink::generate($request->user()->id);

        return redirect()->route('admin.members.index')
            ->with('status', 'join-link-created')
            ->with('new_join_link_url', route('join.show', ['token' => $rawToken]));
    }

    /**
     * Manually revoke the given join link before its 24-hour window
     * expires on its own.
     */
    public function revokeJoinLink(TeamJoinLink $link): RedirectResponse
    {
        if (! $link->isRevoked()) {
            $link->forceFill(['revoked_at' => now()])->save();
        }

        return redirect()->route('admin.members.index')->with('status', 'join-link-revoked');
    }

    /**
     * Approve a pending join-link registration: the Admin picks member or
     * viewer (never admin — that option is intentionally not offered
     * here) and the account becomes active.
     */
    public function activate(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'role' => ['required', Rule::in([User::ROLE_MEMBER, User::ROLE_VIEWER])],
        ]);

        $user->forceFill([
            'role' => $validated['role'],
            'is_active' => true,
        ])->save();

        return redirect()->route('admin.members.index')->with('status', 'member-activated');
    }
}
