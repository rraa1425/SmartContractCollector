<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    /**
     * Show the login form. No register link, no password-reset link — this
     * application does not offer public registration or self-service
     * password recovery.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Attempt to authenticate. Rate limited via the "login" limiter
     * registered in AppServiceProvider (applied as throttle:login on the
     * route), on top of Laravel's own per-attempt lockout behavior.
     */
    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, false)) {
            throw ValidationException::withMessages([
                'email' => __('app.login_error_invalid'),
            ]);
        }

        // Accounts created via the team join-link flow start out inactive
        // pending admin approval (see JoinController/MembersController::
        // activate()). This check is a necessary consequence of that
        // design — without it, "pending approval" would be meaningless,
        // since anyone could log in immediately after registering.
        if (! Auth::user()->is_active) {
            Auth::logout();

            throw ValidationException::withMessages([
                'email' => __('app.login_error_inactive'),
            ]);
        }

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    /**
     * Log out and fully invalidate the session, per the explicit
     * requirement: Auth::logout(), session()->invalidate(),
     * session()->regenerateToken().
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
