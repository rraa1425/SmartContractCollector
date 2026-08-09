<?php

namespace App\Rules;

use Illuminate\Validation\Rules\Password;

/**
 * The single, centralized password-strength policy for the whole
 * application. Every place that sets a password — admin:create, the
 * My Account password form, an Admin resetting a member's password, and
 * the team join-link registration form — must build its "password" rule
 * from this class (via User::passwordRule(), which simply delegates
 * here) so the policy can never drift or be duplicated per-controller.
 *
 * The minimum length (12) is the policy already in effect before this
 * class existed; it is intentionally left unchanged here, not
 * strengthened or relaxed.
 */
final class PasswordPolicy
{
    private const MIN_LENGTH = 12;

    public static function rule(): Password
    {
        return Password::min(self::MIN_LENGTH);
    }
}
