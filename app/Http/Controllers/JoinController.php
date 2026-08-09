<?php

namespace App\Http\Controllers;

use App\Models\TeamJoinLink;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class JoinController extends Controller
{
    /**
     * Show the team join form for a shared, time-limited link. The token
     * is validated server-side on every request (not just hidden from the
     * UI): a malformed or unrecognised token yields 404, an
     * expired/revoked one yields 410, and only a currently-active link
     * renders the actual registration form (200).
     */
    public function show(string $token): Response
    {
        $link = TeamJoinLink::findByRawToken($token);

        if (! $link) {
            return $this->unavailableResponse(404, 'not_found');
        }

        if (! $link->isActive()) {
            return $this->unavailableResponse(410, $link->status());
        }

        return response()->view('join.show', ['token' => $token]);
    }

    /**
     * Register a new (inactive) account against a shared join link. The
     * link is re-validated here independently of show() — a link could
     * expire between the GET and the POST, and this endpoint must never
     * trust client-side state. No role can be supplied by the caller: the
     * role is always forced to "member" and the account starts inactive,
     * pending an admin's explicit approval from the members page. The
     * user is never logged in automatically.
     */
    public function store(Request $request, string $token): Response
    {
        $link = TeamJoinLink::findByRawToken($token);

        if (! $link) {
            return $this->unavailableResponse(404, 'not_found');
        }

        if (! $link->isActive()) {
            return $this->unavailableResponse(410, $link->status());
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                function ($attribute, $value, $fail) {
                    // Case-insensitive uniqueness — also the mechanism that
                    // prevents more than one pending request per email
                    // address, since a join creates the (inactive) user
                    // row immediately rather than a separate "request".
                    $taken = User::query()
                        ->whereRaw('LOWER(email) = ?', [Str::lower((string) $value)])
                        ->exists();

                    if ($taken) {
                        $fail(__('app.join_error_email_taken'));
                    }
                },
            ],
            'password' => ['required', 'confirmed', User::passwordRule()],
        ]);

        User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            // Deliberately hard-coded, ignoring any "role" the request may
            // contain: a join link can never grant admin, and the actual
            // role (member/viewer) is chosen later by an admin at
            // approval time.
            'role' => User::ROLE_MEMBER,
            'is_active' => false,
        ]);

        return response()->view('join.submitted');
    }

    private function unavailableResponse(int $status, string $reason): Response
    {
        return response()->view('join.unavailable', ['reason' => $reason], $status);
    }
}
