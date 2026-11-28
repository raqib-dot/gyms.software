<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use App\Notifications\BrandedResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminAllUsersReactLivePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_users_page_bootstraps_live_react_payload_with_api_routes(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'name' => 'Software Admin',
            'gym_id' => null,
        ]);

        $gym = Gym::factory()->create(['name' => 'Premium Fitness']);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Paul Roberts',
            'email' => 'paul@premiumfitness.test',
            'created_at' => now()->subDay(),
            'last_login_at' => now()->subHours(2),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.users.index'));

        $response->assertOk();
        $response->assertSee('id="admin-users-root"', false);
        $response->assertSee('data-admin-users-entry="resources/js/admin-users/index.jsx"', false);

        $payload = $this->extractAdminUsersPayload($response->getContent());

        $this->assertSame('All Users', $payload['meta']['title']);
        $this->assertSame('/api/super-admin/users', $payload['api']['index']);
        $this->assertSame('/api/super-admin/users/export', $payload['api']['export']);
        $this->assertSame('/api/super-admin/users/activity', $payload['api']['activity']);
        $this->assertArrayHasKey('metrics', $payload);
        $this->assertArrayHasKey('role_distribution', $payload);
        $this->assertArrayHasKey('filters', $payload);
    }

    public function test_all_users_api_returns_database_backed_users_metrics_filters_distribution_and_activity(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['name' => 'Premium Fitness']);
        $otherGym = Gym::factory()->create(['name' => 'Other Gym']);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Paul Roberts',
            'email' => 'paul@premiumfitness.test',
            'last_login_at' => now()->subMinutes(12),
            'created_at' => now()->subDays(3),
            'is_active' => true,
        ]);

        User::factory()->trainer()->create([
            'gym_id' => $otherGym->id,
            'name' => 'Staff Filter Out',
            'email' => 'staff@other.test',
            'is_active' => false,
        ]);

        $deleted = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'name' => 'Deleted Member',
            'email' => 'deleted@premiumfitness.test',
        ]);
        $deleted->delete();

        AuditLog::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $admin->id,
            'auditable_type' => User::class,
            'auditable_id' => $owner->id,
            'event' => AuditLog::EVENT_UPDATED,
            'notes' => 'Reviewed owner account',
            'created_at' => now()->addMinute(),
            'updated_at' => now()->addMinute(),
        ]);

        $response = $this->actingAs($admin)->getJson('/api/super-admin/users?' . http_build_query([
            'search' => 'premium',
            'role' => User::ROLE_GYM_OWNER,
            'gym_id' => $gym->id,
            'status' => 'active',
            'sort' => 'name',
            'direction' => 'asc',
            'page' => 1,
            'per_page' => 10,
            'include_trashed' => 1,
        ]));

        $response->assertOk()
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $owner->id)
            ->assertJsonPath('data.0.name', 'Paul Roberts')
            ->assertJsonPath('data.0.email', 'paul@premiumfitness.test')
            ->assertJsonPath('data.0.role', User::ROLE_GYM_OWNER)
            ->assertJsonPath('data.0.role_label', 'Gym Owner')
            ->assertJsonPath('data.0.gym.name', 'Premium Fitness')
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.can_view', true)
            ->assertJsonPath('data.0.can_edit', true)
            ->assertJsonPath('metrics.total_users', 4)
            ->assertJsonPath('metrics.active_users', 2)
            ->assertJsonPath('metrics.gym_owners', 1)
            ->assertJsonPath('metrics.soft_deleted_users', 1)
            ->assertJsonPath('filters.gyms.0.name', 'Other Gym')
            ->assertJsonPath('filters.statuses.0.value', '')
            ->assertJsonPath('role_distribution.0.role', User::ROLE_GYM_OWNER);

        $this->assertTrue(collect($response->json('recent_activity'))
            ->contains(fn (array $activity): bool => data_get($activity, 'target_user.email') === 'paul@premiumfitness.test'));
    }

    public function test_all_users_api_actions_soft_delete_restore_bulk_and_export_are_live(): void
    {
        config()->set('cluster.node_role', 'admin');
        Notification::fake();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['name' => 'Action Gym']);
        $target = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Action Owner',
            'email' => 'action-owner@gym.test',
            'is_active' => true,
        ]);

        $createResponse = $this->actingAs($admin)->postJson('/api/super-admin/users', [
            'name' => 'Created Staff',
            'email' => 'created-staff@gym.test',
            'role' => User::ROLE_GYM_COACH,
            'gym_id' => $gym->id,
            'status' => 'active',
            'send_invite' => true,
        ]);

        $createResponse->assertCreated()
            ->assertJsonPath('user.email', 'created-staff@gym.test')
            ->assertJsonPath('user.role_label', 'Coach');

        $createdId = $createResponse->json('user.id');

        $this->actingAs($admin)->patchJson("/api/super-admin/users/{$createdId}", [
            'name' => 'Updated Staff',
            'email' => 'updated-staff@gym.test',
            'role' => User::ROLE_GYM_COACH,
            'gym_id' => $gym->id,
            'status' => 'inactive',
        ])->assertOk()
            ->assertJsonPath('user.name', 'Updated Staff')
            ->assertJsonPath('user.status', 'inactive');

        $this->actingAs($admin)->deleteJson("/api/super-admin/users/{$admin->id}")
            ->assertStatus(422)
            ->assertJsonPath('message', 'You cannot soft delete your own admin account.');

        $this->actingAs($admin)->deleteJson("/api/super-admin/users/{$target->id}")
            ->assertOk()
            ->assertJsonPath('message', 'User soft deleted.');

        $this->assertSoftDeleted('users', ['id' => $target->id]);

        $this->actingAs($admin)->postJson("/api/super-admin/users/{$target->id}/restore")
            ->assertOk()
            ->assertJsonPath('message', 'User restored.');

        $this->assertFalse($target->fresh()->trashed());

        $this->actingAs($admin)->postJson('/api/super-admin/users/bulk-action', [
            'action' => 'suspend',
            'ids' => [$target->id, $createdId],
        ])->assertOk()
            ->assertJsonPath('updated_count', 2);

        $this->assertFalse((bool) $target->fresh()->is_active);
        $this->assertFalse((bool) User::find($createdId)->is_active);

        $exportResponse = $this->actingAs($admin)->get('/api/super-admin/users/export?' . http_build_query([
            'ids' => [$target->id, $createdId],
        ]));

        $exportResponse->assertOk();
        $exportResponse->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $csv = $exportResponse->streamedContent();
        $this->assertStringContainsString('ID,Name,Email,Role,Gym,Status,"Last Active",Joined,"Deleted At"', $csv);
        $this->assertStringContainsString('action-owner@gym.test', $csv);
        $this->assertStringContainsString('updated-staff@gym.test', $csv);
    }

    /**
     * The page shows only the message. "Bulk action completed." for a list
     * where every user was skipped told the admin the accounts were suspended
     * while all of them could still sign in.
     */
    public function test_a_bulk_action_says_how_many_users_changed_and_why_the_rest_were_skipped(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $clientNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);
        $remoteGym = Gym::factory()->create(['server_node_id' => $clientNode->id]);
        $remoteStaff = User::factory()->frontDesk()->count(2)->create([
            'gym_id' => $remoteGym->id,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->postJson('/api/super-admin/users/bulk-action', [
            'action' => 'suspend',
            'ids' => $remoteStaff->pluck('id')->all(),
        ])->assertOk()
            ->assertJsonPath('updated_count', 0)
            ->assertJsonPath('skipped_count', 2);

        $this->assertSame(
            'Suspended 0 users. 2 users were skipped because their gym is hosted on another node. Manage those accounts on that node.',
            $response->json('message')
        );
        $this->assertTrue((bool) $remoteStaff[0]->fresh()->is_active);

        // One changed, the rest skipped for different reasons.
        $localGym = Gym::factory()->create();
        $localStaff = User::factory()->frontDesk()->create(['gym_id' => $localGym->id, 'is_active' => true]);
        $deleted = User::factory()->frontDesk()->create(['gym_id' => $localGym->id]);
        $deleted->delete();

        $response = $this->actingAs($admin)->postJson('/api/super-admin/users/bulk-action', [
            'action' => 'suspend',
            'ids' => [$localStaff->id, $deleted->id, $admin->id, $remoteStaff[0]->id],
        ])->assertOk()
            ->assertJsonPath('updated_count', 1)
            ->assertJsonPath('skipped_count', 3);

        $this->assertSame(
            'Suspended 1 user. 1 user was skipped because their gym is hosted on another node. Manage that account on that node.'
            .' Your own account was left as it is. 1 user was already deleted.',
            $response->json('message')
        );
        $this->assertFalse((bool) $localStaff->fresh()->is_active);
        $this->assertTrue((bool) $admin->fresh()->is_active);

        // Nothing skipped: the message still says what was done.
        $this->actingAs($admin)->postJson('/api/super-admin/users/bulk-action', [
            'action' => 'activate',
            'ids' => [$localStaff->id],
        ])->assertOk()
            ->assertJsonPath('message', 'Activated 1 user.');
    }

    public function test_saving_the_edit_dialog_keeps_the_first_and_last_name(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['name' => 'Name Gym']);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'name' => 'Jane Smith',
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'email' => 'jane@namegym.test',
            'is_active' => true,
        ]);

        // The dialog sends the full name only. A status change must not blank
        // the two name columns.
        $dialog = [
            'name' => 'Jane Smith',
            'email' => 'jane@namegym.test',
            'role' => User::ROLE_MEMBER,
            'gym_id' => $gym->id,
            'status' => 'inactive',
            'password' => '',
            'send_invite' => false,
        ];

        $this->actingAs($admin)->patchJson("/api/super-admin/users/{$member->id}", $dialog)
            ->assertOk()
            ->assertJsonPath('user.status', 'inactive');

        $member->refresh();
        $this->assertSame('Jane', $member->first_name);
        $this->assertSame('Smith', $member->last_name);

        // A new name in the dialog replaces the stored first and last name, or
        // full_name would keep showing the old one.
        $this->actingAs($admin)->patchJson("/api/super-admin/users/{$member->id}", [
            ...$dialog,
            'name' => 'Jane Anne Jones',
        ])->assertOk();

        $member->refresh();
        $this->assertSame('Jane Anne Jones', $member->name);
        $this->assertSame('Jane Anne', $member->first_name);
        $this->assertSame('Jones', $member->last_name);
        $this->assertSame('Jane Anne Jones', $member->full_name);

        // A caller that sends the two fields still decides them.
        $this->actingAs($admin)->patchJson("/api/super-admin/users/{$member->id}", [
            ...$dialog,
            'name' => 'Jane Anne Jones',
            'first_name' => 'Jane',
            'last_name' => 'Anne Jones',
        ])->assertOk();

        $member->refresh();
        $this->assertSame('Jane', $member->first_name);
        $this->assertSame('Anne Jones', $member->last_name);
    }

    public function test_add_new_user_emails_a_set_password_link_and_approves_the_account(): void
    {
        config()->set('cluster.node_role', 'admin');
        Notification::fake();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['name' => 'Invite Gym']);

        $response = $this->actingAs($admin)->postJson('/api/super-admin/users', [
            'name' => 'Fran Desk',
            'email' => 'fran@invitegym.test',
            'role' => User::ROLE_GYM_FRONT_DESK,
            'gym_id' => $gym->id,
            'status' => 'active',
            'password' => '',
            'send_invite' => true,
        ]);

        $response->assertCreated()
            ->assertJsonPath('invite_sent', true)
            ->assertJsonPath('message', 'User created. A link to set a password was emailed to fran@invitegym.test.');

        $staff = User::query()->where('email', 'fran@invitegym.test')->firstOrFail();

        Notification::assertSentTo($staff, BrandedResetPasswordNotification::class);
        $this->assertNotNull($staff->approved_at);
        $this->assertSame($admin->id, (int) $staff->approved_by);
        $this->assertTrue((bool) $staff->is_active);
        // They choose their own password from the link, so there is no
        // temporary one to make them change at first sign-in.
        $this->assertFalse((bool) $staff->must_change_password);

        // An owner added by hand is approved too, and still has to pick a
        // package when they first sign in, as one approved from the queue does.
        $this->actingAs($admin)->postJson('/api/super-admin/users', [
            'name' => 'Olive Owner',
            'email' => 'olive@invitegym.test',
            'role' => User::ROLE_GYM_OWNER,
            'gym_id' => $gym->id,
            'status' => 'active',
            'password' => 'TempPass123',
            'send_invite' => true,
        ])->assertCreated();

        $owner = User::query()->where('email', 'olive@invitegym.test')->firstOrFail();
        Notification::assertSentTo($owner, BrandedResetPasswordNotification::class);
        $this->assertNotNull($owner->approved_at);
        $this->assertSame(User::ACCOUNT_STATUS_PRE_ONBOARDING, $owner->account_status);
        $this->assertTrue((bool) $owner->must_change_password);
    }

    public function test_add_new_user_needs_a_password_when_no_invite_is_sent(): void
    {
        config()->set('cluster.node_role', 'admin');
        Notification::fake();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['name' => 'Quiet Gym']);

        $payload = [
            'name' => 'Cody Coach',
            'email' => 'cody@quietgym.test',
            'role' => User::ROLE_GYM_COACH,
            'gym_id' => $gym->id,
            'status' => 'active',
            'password' => '',
            'send_invite' => false,
        ];

        $this->actingAs($admin)->postJson('/api/super-admin/users', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        $this->assertDatabaseMissing('users', ['email' => 'cody@quietgym.test']);

        $this->actingAs($admin)->postJson('/api/super-admin/users', [...$payload, 'password' => 'TempPass123'])
            ->assertCreated()
            ->assertJsonPath('invite_sent', false)
            ->assertJsonPath('message', 'User created.');

        $coach = User::query()->where('email', 'cody@quietgym.test')->firstOrFail();
        $this->assertNotNull($coach->approved_at);
        Notification::assertNothingSent();
    }

    private function extractAdminUsersPayload(string $html): array
    {
        preg_match('/<script\b(?=[^>]*\bnonce="[^"]+")(?=[^>]*\btype="application\/json")(?=[^>]*\bid="admin-users-props")[^>]*>\s*(.*?)\s*<\/script>/s', $html, $matches);

        $this->assertNotEmpty($matches[1] ?? '', 'The admin users payload script was not found.');

        $payload = json_decode(html_entity_decode($matches[1]), true);

        $this->assertIsArray($payload);

        return $payload;
    }
}
