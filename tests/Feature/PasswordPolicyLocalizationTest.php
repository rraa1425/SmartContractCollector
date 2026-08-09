<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers two things introduced in this phase: (1) the password policy is
 * genuinely unified — the same App\Rules\PasswordPolicy is enforced for a
 * regular member's own password change, for an Admin's own password
 * change, and for the admin:create console command — and (2) validation
 * messages are actually Arabic, not silently falling back to Laravel's
 * bundled English defaults, now that lang/ar/validation.php exists.
 */
class PasswordPolicyLocalizationTest extends TestCase
{
    use RefreshDatabase;

    private const TOO_SHORT_PASSWORD = 'short1234';

    public function test_account_password_change_enforces_the_unified_policy(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $response = $this->actingAs($user)->put(route('account.password.update'), [
            'current_password' => 'password',
            'password' => self::TOO_SHORT_PASSWORD,
            'password_confirmation' => self::TOO_SHORT_PASSWORD,
        ]);

        $response->assertSessionHasErrorsIn('updatePassword', ['password']);
    }

    /**
     * An Admin changing their own password goes through the exact same
     * AccountController::updatePassword() as any other role — this proves
     * there is no separate, weaker (or stricter) policy for admins.
     */
    public function test_admin_is_subject_to_the_same_password_policy_as_everyone_else(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $response = $this->actingAs($admin)->put(route('account.password.update'), [
            'current_password' => 'password',
            'password' => self::TOO_SHORT_PASSWORD,
            'password_confirmation' => self::TOO_SHORT_PASSWORD,
        ]);

        $response->assertSessionHasErrorsIn('updatePassword', ['password']);
    }

    public function test_admin_create_command_enforces_the_unified_policy(): void
    {
        $this->artisan('admin:create')
            ->expectsQuestion('Admin name', 'Console Admin')
            ->expectsQuestion('Admin email', 'console-admin@example.com')
            ->expectsQuestion('Password (min. 12 characters)', self::TOO_SHORT_PASSWORD)
            ->expectsQuestion('Confirm password', self::TOO_SHORT_PASSWORD)
            ->assertExitCode(1);

        $this->assertDatabaseMissing('users', ['email' => 'console-admin@example.com']);
    }

    /**
     * The interface's default locale is Arabic (see App\Http\Middleware\
     * SetLocale), so a plain request without an explicit locale override
     * already exercises the Arabic validation lines — this test pins that
     * down explicitly via the session, independent of the default ever
     * changing, and asserts the exact English framework string the user
     * reported never appears.
     */
    public function test_arabic_validation_messages_do_not_contain_the_english_default(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $response = $this->withSession(['locale' => 'ar'])
            ->actingAs($user)
            ->put(route('account.password.update'), [
                'current_password' => 'password',
                'password' => self::TOO_SHORT_PASSWORD,
                'password_confirmation' => self::TOO_SHORT_PASSWORD,
            ]);

        $response->assertSessionHasErrorsIn('updatePassword', ['password']);

        $message = session('errors')->getBag('updatePassword')->first('password');

        $this->assertNotNull($message);
        $this->assertStringNotContainsString('must be at least', $message);
        $this->assertStringNotContainsString('12 characters', $message);
        $this->assertStringContainsString('كلمة المرور', $message);
    }
}
