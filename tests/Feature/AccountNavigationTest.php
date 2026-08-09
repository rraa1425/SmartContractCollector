<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lightweight UI/navigation checks for the account-menu redesign (sidebar
 * link removed, header user-menu dropdown added). Deliberately separate
 * from AccountManagementTest, whose existing assertions/logic are left
 * untouched per the user's instruction not to weaken or alter them.
 */
class AccountNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_page_contains_both_forms(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $response = $this->actingAs($user)->get(route('account.edit'));

        $response->assertOk();
        $response->assertSee(route('account.profile.update'), false);
        $response->assertSee(route('account.password.update'), false);
    }

    public function test_sidebar_does_not_contain_account_link(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $response = $this->actingAs($user)->get(route('results.index'));
        $response->assertOk();

        $html = $response->getContent();
        $sidebarStart = strpos($html, '<nav class="sidebar-nav">');
        $sidebarEnd = strpos($html, '</nav>', $sidebarStart);
        $this->assertNotFalse($sidebarStart);
        $this->assertNotFalse($sidebarEnd);

        $sidebarHtml = substr($html, $sidebarStart, $sidebarEnd - $sidebarStart);

        $this->assertStringNotContainsString(route('account.edit'), $sidebarHtml);
    }

    public function test_header_user_menu_contains_account_link(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $response = $this->actingAs($user)->get(route('results.index'));

        $response->assertOk();
        $response->assertSee('id="userMenuDropdown"', false);
        $response->assertSee(route('account.edit'), false);
    }

    public function test_logout_route_only_accepts_post(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $getResponse = $this->actingAs($user)->get('/logout');
        $getResponse->assertStatus(405);

        $postResponse = $this->actingAs($user)->post(route('logout'));
        $postResponse->assertRedirect();
    }

    public function test_member_can_open_their_account_page(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $response = $this->actingAs($member)->get(route('account.edit'));

        $response->assertOk();
    }

    public function test_viewer_can_open_their_account_page(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $response = $this->actingAs($viewer)->get(route('account.edit'));

        $response->assertOk();
    }

    /**
     * A visible ("please type your current password") field must appear
     * exactly once on the page — inside the password-change card. The
     * profile card is allowed a hidden carrier input (populated by the
     * email-confirmation modal's JS, only when the email actually
     * changes), which is not a visible/duplicated prompt.
     */
    public function test_visible_current_password_field_appears_exactly_once(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $html = $this->actingAs($user)->get(route('account.edit'))->getContent();

        $this->assertSame(1, substr_count($html, 'type="password" name="current_password"'));
    }

    /**
     * The profile-information card specifically (name/email/save button)
     * must not contain a visible current_password input.
     */
    public function test_profile_card_has_no_visible_current_password_field(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $html = $this->actingAs($user)->get(route('account.edit'))->getContent();

        $profileStart = strpos($html, 'id="accountProfileForm"');
        $profileEnd = strpos($html, '</form>', $profileStart);
        $this->assertNotFalse($profileStart);
        $this->assertNotFalse($profileEnd);

        $profileFormHtml = substr($html, $profileStart, $profileEnd - $profileStart);

        $this->assertStringNotContainsString('type="password" name="current_password"', $profileFormHtml);
        // The hidden carrier field is expected to be present.
        $this->assertStringContainsString('type="hidden" name="current_password"', $profileFormHtml);
    }
}
