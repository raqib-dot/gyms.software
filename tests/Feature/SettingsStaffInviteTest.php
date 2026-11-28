<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Mail\StaffInvitation;
use App\Models\EmailLog;
use App\Models\Gym;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailTemplate;
use App\Models\StaffInvitation as StaffInvitationModel;
use App\Models\User;
use App\Services\ClusterUserSyncDispatchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SettingsStaffInviteTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function gym_owner_can_invite_staff_and_create_a_pending_expiring_invitation(): void
    {
        Mail::fake();

        $gymA = Gym::factory()->create();
        $gymB = Gym::factory()->create();

        $email = 'wajid@unsecure.co.uk';

        // This email already exists in another gym; that should NOT block inviting staff into this gym.
        User::factory()->create([
            'gym_id' => $gymB->id,
            'email' => $email,
            'role' => 'member',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gymA->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)
            ->from('/settings/staff')
            ->post('/settings/staff/invite', [
                'email' => $email,
                'first_name' => 'Wajid',
                'last_name' => 'Test',
                'role' => 'gym_front_desk',
            ]);

        $response->assertRedirect('/settings/staff');
        $response->assertSessionHas('success');

        $this->assertDatabaseMissing('users', [
            'gym_id' => $gymA->id,
            'email' => $email,
            'role' => 'gym_front_desk',
        ]);

        $invitation = StaffInvitationModel::query()
            ->where('gym_id', $gymA->id)
            ->where('email', $email)
            ->firstOrFail();

        $this->assertSame('gym_front_desk', $invitation->role);
        $this->assertNull($invitation->accepted_at);
        $this->assertNotNull($invitation->expires_at);
        $this->assertTrue($invitation->expires_at->isFuture());
        $this->assertSame($owner->id, $invitation->invited_by_user_id);

        Mail::assertSent(StaffInvitation::class, function (StaffInvitation $mail) use ($gymA, $email) {
            return $mail->gym->id === $gymA->id
                && $mail->invitation->email === $email
                && str_contains($mail->acceptUrl, '/staff/invitations/accept/');
        });

        $this->assertDatabaseHas('email_logs', [
            'gym_id' => $gymA->id,
            'recipient_email' => $email,
            'email_type' => EmailLog::TYPE_STAFF_INVITE,
            'status' => EmailLog::STATUS_SENT,
        ]);
    }

    #[Test]
    public function invited_staff_can_accept_invite_and_create_account_before_expiry(): void
    {
        Mail::fake();

        config([
            'cluster.node_role' => 'client',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
        ]);

        $gym = Gym::factory()->create([
            'subdomain' => 'invited-staff',
            'custom_domain' => null,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $email = 'invited.staff@example.com';

        $this->actingAs($owner)
            ->from('/settings/staff')
            ->post('/settings/staff/invite', [
                'email' => $email,
                'first_name' => 'Invited',
                'last_name' => 'Staff',
                'role' => 'gym_trainer',
            ])
            ->assertRedirect('/settings/staff');

        $this->post('/logout');

        $acceptUrl = null;

        Mail::assertSent(StaffInvitation::class, function (StaffInvitation $mail) use (&$acceptUrl, $email) {
            if ($mail->invitation->email !== $email) {
                return false;
            }

            $acceptUrl = $mail->acceptUrl;

            return str_contains($mail->acceptUrl, '/staff/invitations/accept/');
        });

        $this->assertIsString($acceptUrl);
        $this->assertNotSame('', $acceptUrl);

        $this->get($acceptUrl)->assertOk();

        $syncMock = \Mockery::mock(ClusterUserSyncDispatchService::class);
        $syncMock->shouldReceive('dispatchClientUserUpsert')
            ->once()
            ->withArgs(function (User $syncedUser) use ($gym, $email): bool {
                return (int) $syncedUser->gym_id === (int) $gym->id
                    && (string) $syncedUser->email === $email
                    && (string) $syncedUser->role === 'gym_trainer';
            })
            ->andReturn([
                'success' => true,
                'queued' => false,
                'message' => 'Sync delivered immediately.',
                'idempotency_key' => 'test-idempotency-key',
            ]);
        $this->app->instance(ClusterUserSyncDispatchService::class, $syncMock);

        $password = 'NewStrongPass123!';

        $this->post($acceptUrl, [
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
            'transactional_consent' => '1',
        ])->assertRedirect('/gym/dashboard');

        $invited = User::withoutGlobalScope('gym')
            ->where('gym_id', $gym->id)
            ->where('email', $email)
            ->firstOrFail();

        $this->assertAuthenticatedAs($invited);
        $this->assertSame('gym_trainer', $invited->role);
        $this->assertFalse((bool) $invited->must_change_password);
        $this->assertNotNull($invited->approved_at);
        $this->assertNotNull($invited->email_verified_at);

        $invitation = StaffInvitationModel::query()
            ->where('gym_id', $gym->id)
            ->where('email', $email)
            ->latest('id')
            ->firstOrFail();

        $this->assertNotNull($invitation->accepted_at);
        $this->assertSame($invited->id, $invitation->accepted_user_id);
    }

    #[Test]
    public function expired_staff_invitation_cannot_be_accepted(): void
    {
        Mail::fake();

        config([
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
        ]);

        $gym = Gym::factory()->create([
            'subdomain' => 'expired-invite',
            'custom_domain' => null,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $email = 'expired.staff@example.com';

        $this->actingAs($owner)
            ->from('/settings/staff')
            ->post('/settings/staff/invite', [
                'email' => $email,
                'first_name' => 'Expired',
                'last_name' => 'Invite',
                'role' => 'gym_admin',
            ])
            ->assertRedirect('/settings/staff');

        $acceptUrl = null;

        Mail::assertSent(StaffInvitation::class, function (StaffInvitation $mail) use (&$acceptUrl, $email) {
            if ($mail->invitation->email !== $email) {
                return false;
            }

            $acceptUrl = $mail->acceptUrl;

            return true;
        });

        $invitation = StaffInvitationModel::query()
            ->where('gym_id', $gym->id)
            ->where('email', $email)
            ->latest('id')
            ->firstOrFail();

        $invitation->forceFill([
            'expires_at' => now()->subMinute(),
        ])->save();

        $this->get($acceptUrl)->assertStatus(410);

        $this->post($acceptUrl, [
            'email' => $email,
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertStatus(410);

        $this->assertDatabaseMissing('users', [
            'gym_id' => $gym->id,
            'email' => $email,
        ]);
    }

    #[Test]
    public function non_owner_staff_cannot_access_staff_settings_or_send_invites(): void
    {
        $gym = Gym::factory()->create();

        $manager = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_admin',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($manager)
            ->get('/settings/staff')
            ->assertForbidden();

        $this->actingAs($manager)
            ->post('/settings/staff/invite', [
                'email' => 'blocked.staff@example.com',
                'first_name' => 'Blocked',
                'last_name' => 'User',
                'role' => 'gym_trainer',
            ])->assertForbidden();
    }

    #[Test]
    public function staff_settings_view_receives_logs_alias_for_backwards_compatibility(): void
    {
        $gym = Gym::factory()->create();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->get('/settings/staff');

        $response->assertOk();
        $response->assertViewHas('inviteEmailLogs');
        $response->assertViewHas('logs');
    }

    #[Test]
    public function staff_invite_uses_reach_template_when_enabled_and_selected(): void
    {
        Mail::fake();

        $gym = Gym::factory()->create();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $template = ReachEmailTemplate::create([
            'gym_id' => $gym->id,
            'name' => 'Custom — Staff invite',
            'subject' => 'Hello {{invited_first_name}}',
            'editor_state_json' => ['v' => 1],
            'html' => 'ACCEPT: {{invite_accept_url}} | EXP: {{invite_expires_at}}',
            'created_by_user_id' => $owner->id,
        ]);

        ReachAutomationSetting::create([
            'gym_id' => $gym->id,
            'automation_key' => EmailLog::TYPE_STAFF_INVITE,
            'enabled' => true,
            'reach_email_template_id' => $template->id,
        ]);

        $email = 'reach.invited.staff@example.com';

        $this->actingAs($owner)
            ->from('/settings/staff')
            ->post('/settings/staff/invite', [
                'email' => $email,
                'first_name' => 'Reach',
                'last_name' => 'Invite',
                'role' => 'gym_front_desk',
            ])
            ->assertRedirect('/settings/staff');

        $acceptUrl = null;
        $expiresAt = null;

        Mail::assertSent(StaffInvitation::class, function (StaffInvitation $mail) use (&$acceptUrl, &$expiresAt, $email) {
            if ($mail->invitation->email !== $email) {
                return false;
            }

            $acceptUrl = $mail->acceptUrl;
            $expiresAt = $mail->expiresAt->format('Y-m-d H:i');

            return (string) ($mail->subjectLineOverride ?? '') === 'Hello Reach'
                && (string) ($mail->htmlContentOverride ?? '') === "ACCEPT: {$acceptUrl} | EXP: {$expiresAt}";
        });

        $this->assertNotNull($acceptUrl);

        $log = EmailLog::query()
            ->where('gym_id', $gym->id)
            ->where('recipient_email', $email)
            ->where('email_type', EmailLog::TYPE_STAFF_INVITE)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame($template->uuid, data_get($log->metadata, 'template_uuid'));
    }
}
