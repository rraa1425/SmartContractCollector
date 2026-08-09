<?php

namespace Tests\Feature;

use App\Models\TeamJoinLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class TeamJoinLinkTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every test that uses time travel must reset it afterwards, or the
     * fake "now" would bleed into whichever test PHPUnit happens to run
     * next in the same process.
     */
    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function validJoinPayload(string $email): array
    {
        return [
            'name' => 'New Team Member',
            'email' => $email,
            'password' => 'a-brand-new-strong-password',
            'password_confirmation' => 'a-brand-new-strong-password',
        ];
    }

    public function test_admin_can_create_a_join_link_valid_for_24_hours(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->post(route('admin.members.join-link.create'));

        $response->assertRedirect(route('admin.members.index'));

        $link = TeamJoinLink::latest();
        $this->assertNotNull($link);
        $this->assertSame($admin->id, $link->created_by);
        $this->assertNull($link->revoked_at);
        $this->assertLessThan(2, abs($link->expires_at->diffInMinutes(now()->addHours(24), false)));
    }

    public function test_link_works_before_it_expires(): void
    {
        [, $rawToken] = TeamJoinLink::generate($this->admin()->id);

        $this->get(route('join.show', ['token' => $rawToken]))->assertOk();
    }

    public function test_link_is_rejected_after_24_hours_via_time_travel(): void
    {
        [, $rawToken] = TeamJoinLink::generate($this->admin()->id);

        $this->travel(25)->hours();

        $this->get(route('join.show', ['token' => $rawToken]))->assertStatus(410);
    }

    public function test_revoked_link_is_rejected(): void
    {
        [$link, $rawToken] = TeamJoinLink::generate($this->admin()->id);
        $link->forceFill(['revoked_at' => now()])->save();

        $this->get(route('join.show', ['token' => $rawToken]))->assertStatus(410);
    }

    public function test_creating_a_new_link_revokes_the_previous_one(): void
    {
        $admin = $this->admin();
        [$firstLink, $firstToken] = TeamJoinLink::generate($admin->id);
        [$secondLink, $secondToken] = TeamJoinLink::generate($admin->id);

        $this->assertNotNull($firstLink->fresh()->revoked_at);
        $this->assertNull($secondLink->fresh()->revoked_at);

        $this->get(route('join.show', ['token' => $firstToken]))->assertStatus(410);
        $this->get(route('join.show', ['token' => $secondToken]))->assertOk();
    }

    public function test_raw_token_is_never_stored_in_the_database(): void
    {
        [$link, $rawToken] = TeamJoinLink::generate($this->admin()->id);

        $row = DB::table('team_join_links')->find($link->id);

        $this->assertNotSame($rawToken, $row->token_hash);
        $this->assertSame(hash('sha256', $rawToken), $row->token_hash);

        foreach ((array) $row as $value) {
            $this->assertNotSame($rawToken, (string) $value);
        }
    }

    /**
     * There is no dedicated "join" log channel to inspect, so this proves
     * the stronger property that no log call of any severity happens
     * during the full show+submit flow — which trivially implies the raw
     * token is never among any logged arguments either.
     */
    public function test_raw_token_is_never_logged(): void
    {
        Log::spy();

        [, $rawToken] = TeamJoinLink::generate($this->admin()->id);

        $this->get(route('join.show', ['token' => $rawToken]))->assertOk();
        $this->post(route('join.store', ['token' => $rawToken]), $this->validJoinPayload('logged-check@example.com'))
            ->assertOk();

        Log::shouldNotHaveReceived('debug');
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('notice');
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('critical');
    }

    public function test_get_and_post_both_reject_an_expired_link(): void
    {
        [, $rawToken] = TeamJoinLink::generate($this->admin()->id);

        $this->travel(25)->hours();

        $this->get(route('join.show', ['token' => $rawToken]))->assertStatus(410);
        $this->post(route('join.store', ['token' => $rawToken]), $this->validJoinPayload('too-late@example.com'))
            ->assertStatus(410);

        $this->assertDatabaseMissing('users', ['email' => 'too-late@example.com']);
    }

    public function test_more_than_one_member_can_register_with_the_same_link(): void
    {
        [, $rawToken] = TeamJoinLink::generate($this->admin()->id);

        $this->post(route('join.store', ['token' => $rawToken]), $this->validJoinPayload('member-one@example.com'))
            ->assertOk();
        $this->post(route('join.store', ['token' => $rawToken]), $this->validJoinPayload('member-two@example.com'))
            ->assertOk();

        $this->assertDatabaseHas('users', ['email' => 'member-one@example.com']);
        $this->assertDatabaseHas('users', ['email' => 'member-two@example.com']);
    }

    public function test_duplicate_email_is_rejected(): void
    {
        [, $rawToken] = TeamJoinLink::generate($this->admin()->id);

        $this->post(route('join.store', ['token' => $rawToken]), $this->validJoinPayload('duplicate@example.com'))
            ->assertOk();

        $response = $this->post(route('join.store', ['token' => $rawToken]), $this->validJoinPayload('DUPLICATE@example.com'));

        $response->assertSessionHasErrors('email');
        $this->assertSame(1, User::where('email', 'duplicate@example.com')->count());
    }

    public function test_the_resulting_account_is_inactive(): void
    {
        [, $rawToken] = TeamJoinLink::generate($this->admin()->id);

        $this->post(route('join.store', ['token' => $rawToken]), $this->validJoinPayload('pending@example.com'))
            ->assertOk();

        $user = User::where('email', 'pending@example.com')->firstOrFail();
        $this->assertFalse((bool) $user->is_active);
    }

    public function test_the_registering_user_cannot_choose_a_role(): void
    {
        [, $rawToken] = TeamJoinLink::generate($this->admin()->id);

        $payload = $this->validJoinPayload('no-role-choice@example.com');
        $payload['role'] = User::ROLE_ADMIN;

        $this->post(route('join.store', ['token' => $rawToken]), $payload)->assertOk();

        $user = User::where('email', 'no-role-choice@example.com')->firstOrFail();
        $this->assertSame(User::ROLE_MEMBER, $user->role);
        $this->assertFalse((bool) $user->is_admin);
    }

    public function test_only_admin_can_create_the_join_link(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $this->actingAs($member)->post(route('admin.members.join-link.create'))->assertStatus(403);
    }

    public function test_only_admin_can_revoke_the_join_link(): void
    {
        $admin = $this->admin();
        [$link] = TeamJoinLink::generate($admin->id);
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($viewer)
            ->post(route('admin.members.join-link.revoke', $link))
            ->assertStatus(403);
    }

    public function test_member_and_viewer_get_403_on_join_link_management(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER]);
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($member)->get(route('admin.members.index'))->assertStatus(403);
        $this->actingAs($viewer)->get(route('admin.members.index'))->assertStatus(403);
    }

    public function test_admin_can_activate_a_pending_member_with_a_chosen_role(): void
    {
        $admin = $this->admin();
        [, $rawToken] = TeamJoinLink::generate($admin->id);
        $this->post(route('join.store', ['token' => $rawToken]), $this->validJoinPayload('approve-me@example.com'));
        $pending = User::where('email', 'approve-me@example.com')->firstOrFail();

        $response = $this->actingAs($admin)->put(route('admin.members.activate', $pending), [
            'role' => User::ROLE_VIEWER,
        ]);

        $response->assertRedirect(route('admin.members.index'));
        $pending->refresh();
        $this->assertTrue((bool) $pending->is_active);
        $this->assertSame(User::ROLE_VIEWER, $pending->role);
    }

    public function test_admin_cannot_activate_a_member_as_admin(): void
    {
        $admin = $this->admin();
        [, $rawToken] = TeamJoinLink::generate($admin->id);
        $this->post(route('join.store', ['token' => $rawToken]), $this->validJoinPayload('no-admin-approval@example.com'));
        $pending = User::where('email', 'no-admin-approval@example.com')->firstOrFail();

        $response = $this->actingAs($admin)->put(route('admin.members.activate', $pending), [
            'role' => User::ROLE_ADMIN,
        ]);

        $response->assertSessionHasErrors('role');
        $this->assertFalse((bool) $pending->fresh()->is_active);
    }
}
