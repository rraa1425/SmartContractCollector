<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AccountController extends Controller
{
    /**
     * "My Account" page: edit name/email (with current-password
     * confirmation) and change password. No email-based recovery, no
     * public registration — this is the only self-service account page in
     * the app.
     */
    public function edit(Request $request): View
    {
        return view('account.edit', ['user' => $request->user()]);
    }

    /**
     * Update name/email. Never touches role/is_admin/status — those are
     * managed exclusively from the admin members page.
     *
     * current_password is only required when the email is actually
     * changing (exact string comparison against the stored value, before
     * validation). A name-only change needs no password: this is the
     * single behavioural switch that lets the "current password" field
     * live only in one place in the UI (a confirmation step that appears
     * solely for email changes) instead of being duplicated as a
     * permanent field on this card.
     */
    public function updateProfile(Request $request): RedirectResponse
    {
        $user = $request->user();

        $emailIsChanging = $request->input('email') !== $user->email;

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                function ($attribute, $value, $fail) use ($user) {
                    // Explicit case-insensitive comparison, independent of
                    // whatever collation the underlying SQLite column
                    // happens to use.
                    $taken = User::query()
                        ->whereRaw('LOWER(email) = ?', [Str::lower((string) $value)])
                        ->where('id', '!=', $user->id)
                        ->exists();

                    if ($taken) {
                        $fail(__('app.account_error_email_taken'));
                    }
                },
            ],
        ];

        if ($emailIsChanging) {
            $rules['current_password'] = ['required', 'current_password'];
        }

        $validated = $request->validateWithBag('updateProfile', $rules);

        $user->forceFill([
            'name' => $validated['name'],
            'email' => $validated['email'],
        ])->save();

        $request->session()->regenerate();

        return redirect()->route('account.edit')->with('status', 'profile-updated');
    }

    /**
     * Change password. Requires the current password, hashes the new one,
     * rotates remember_token, and regenerates the session id. The new
     * password is never logged or echoed anywhere.
     */
    public function updatePassword(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validateWithBag('updatePassword', [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', User::passwordRule()],
        ]);

        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'remember_token' => Str::random(60),
        ])->save();

        $request->session()->regenerate();

        return redirect()->route('account.edit')->with('status', 'password-updated');
    }
}
