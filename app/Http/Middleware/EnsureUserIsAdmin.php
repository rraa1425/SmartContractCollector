<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsAdmin
{
    /**
     * Allow the request through only if the user is authenticated, active
     * (is_active = true), AND is_admin = true. Guests are sent to /login
     * (via redirect()->guest() so the originally requested URL is
     * remembered for redirect()->intended() after a successful login).
     * Authenticated-but-not-allowed users (inactive, or active but not
     * admin) get a plain 403 — no further detail is leaked about the page
     * they tried to reach.
     *
     * The is_active check is normally redundant in practice (an inactive
     * account cannot log in at all — see Auth\LoginController), but it is
     * enforced here too as a defensive second layer: if an admin is
     * deactivated by another admin while they still hold a live session,
     * that session must lose admin access immediately rather than on next
     * login. Every admin-only route benefits from this, including the new
     * permanent dataset-deletion route, which explicitly requires
     * auth + active + admin.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            return redirect()->guest(route('login'));
        }

        if (! Auth::user()->is_active) {
            abort(403);
        }

        if (! Auth::user()->is_admin) {
            abort(403);
        }

        return $next($request);
    }
}
