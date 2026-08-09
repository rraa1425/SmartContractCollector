<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountManagementTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Changing only the name (email left exactly as-is) must not require
     * the current password at all — no current_password field is even
     * sent here, proving the backend doesn't silently require it.
     */
    public function test_user_can_change_their_name_without_a_password(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MEMBER, 'name' => 'Old Name']);

        $response = $this->actingAs($user)->put(route('account.profile.update'), [
            'name' => 'New Name',
            'email' => $user->email,
        ]);

        $response->assertRedirect(route('account.edit'));
        $this->assertSame('New Name', $user->fresh()->name);
    }

    public function test_user_can_change_their_email_after_correct_current_password(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $response = $this->actingAs($user)->put(route('account.profile.update'), [
            'name' => $user->name,
            'email' => 'new-email@example.com',
            'current_password' => 'password',
        ]);

        $response->assertRedirect(route('account.edit'));
        $this->assertSame('new-email@example.com', $user->fresh()->email);
    }

    public function test_email_already_used_by_another_user_is_rejected(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);
        $user = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $response = $this->actingAs($user)->put(route('account.profile.update'), [
            'name' => $user->name,
            'email' => 'TAKEN@example.com',
            'current_password' => 'password',
        ]);

        $response->assertSessionHasErrorsIn('updateProfile', ['email']);
        $this->assertNotSame('taken@example.com', $user->fresh()->email);
    }

    public function test_email_change_is_rejected_when_current_password_is_wrong(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MEMBER]);
        $originalEmail = $user->email;

        $response = $this->actingAs($user)->put(route('account.profile.update'), [
            'name' => $user->name,
            'email' => 'new-email@example.com',
            'current_password' => 'wrong-password',
        ]);

        $response->assertSessionHasErrorsIn('updateProfile', ['current_password']);
        $this->assertSame($originalEmail, $user->fresh()->email);
    }

    public function test_user_can_change_their_password(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $response = $this->actingAs($user)->put(route('account.password.update'), [
            'current_password' => 'password',
            'password' => 'a-brand-new-strong-password',
            'password_confirmation' => 'a-brand-new-strong-password',
        ]);

        $response->assertRedirect(route('account.edit'));
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('a-brand-new-strong-password', $user->fresh()->password));
    }

    public function test_password_change_is_rejected_when_current_password_is_wrong(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MEMBER]);
        $originalHash = $user->password;

        $response = $this->actingAs($user)->put(route('account.password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'a-brand-new-strong-password',
            'password_confirmation' => 'a-brand-new-strong-password',
        ]);

        $response->assertSessionHasErrorsIn('updatePassword', ['current_password']);
        $this->assertSame($originalHash, $user->fresh()->password);
    }

    public function test_admin_can_reset_a_members_password(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $member = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $response = $this->actingAs($admin)->put(route('admin.members.password.reset', $member), [
            'password' => 'a-brand-new-strong-password',
            'password_confirmation' => 'a-brand-new-strong-password',
        ]);

        $response->assertRedirect(route('admin.members.index'));
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('a-brand-new-strong-password', $member->fresh()->password));
    }

    public function test_member_cannot_reset_another_users_password(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER]);
        $otherUser = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $response = $this->actingAs($member)->put(route('admin.members.password.reset', $otherUser), [
            'password' => 'a-brand-new-strong-password',
            'password_confirmation' => 'a-brand-new-strong-password',
        ]);

        $response->assertStatus(403);
    }

    public function test_viewer_cannot_reset_another_users_password(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);
        $otherUser = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $response = $this->actingAs($viewer)->put(route('admin.members.password.reset', $otherUser), [
            'password' => 'a-brand-new-strong-password',
            'password_confirmation' => 'a-brand-new-strong-password',
        ]);

        $response->assertStatus(403);
    }

    public function test_last_remaining_admin_cannot_be_demoted(): void
    {
        $onlyAdmin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $response = $this->actingAs($onlyAdmin)->put(route('admin.members.role.update', $onlyAdmin), [
            'role' => User::ROLE_MEMBER,
        ]);

        $response->assertRedirect(route('admin.members.index'));
        $response->assertSessionHas('error');
        $this->assertSame(User::ROLE_ADMIN, $onlyAdmin->fresh()->role);
        $this->assertTrue((bool) $onlyAdmin->fresh()->is_admin);
    }
}
