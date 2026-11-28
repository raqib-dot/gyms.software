<?php

namespace Tests\Feature;

use App\Mail\StaffInvitation as StaffInvitationMail;
use App\Models\EmailLog;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Services\EmailNotificationSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StaffInviteSeatsAndEmailSwitchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
        ]);
    }

    #[Test]
    public function open_coach_invites_count_against_the_plans_coach_seats(): void
    {
        Mail::fake();

        [$gym, $owner] = $this->gymWithCoachSeats(2);

        User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_GYM_COACH,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->inviteCoach($owner, 'first.coach@example.test')
            ->assertSessionHas('success');

        // One coach plus one open invite fill a two-seat plan.
        $this->inviteCoach($owner, 'second.coach@example.test')
            ->assertSessionHas('error');

        $this->assertDatabaseMissing('staff_invitations', ['email' => 'second.coach@example.test']);
        Mail::assertSent(StaffInvitationMail::class, 1);

        // Re-sending the same address replaces its invite, not a new seat.
        $this->inviteCoach($owner, 'first.coach@example.test')
            ->assertSessionHas('success');
    }

    #[Test]
    public function a_coach_invite_cannot_be_accepted_once_the_plans_coach_seats_are_full(): void
    {
        Mail::fake();

        [$gym, $owner] = $this->gymWithCoachSeats(1);

        $this->inviteCoach($owner, 'late.coach@example.test')->assertSessionHas('success');
        $acceptUrl = $this->acceptUrlFor('late.coach@example.test');

        // The owner fills the only seat after sending the invite.
        $frontDesk = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_GYM_FRONT_DESK,
            'approved_at' => now(),
            'is_active' => true,
        ]);
        $this->actingAs($owner)
            ->from('/settings/staff')
            ->put('/settings/staff/'.$frontDesk->id, ['role' => User::ROLE_GYM_COACH])
            ->assertSessionHas('success');

        $this->post('/logout');

        $this->post($acceptUrl, $this->acceptForm('late.coach@example.test'))
            ->assertSessionHasErrors('email');

        $this->assertSame(1, User::withoutGlobalScopes()
            ->where('gym_id', $gym->id)
            ->where('role', User::ROLE_GYM_COACH)
            ->count());
        $this->assertTrue(StaffInvitation::query()->where('email', 'late.coach@example.test')->firstOrFail()->isPendingAcceptance());

        // Once a seat is free the same link works.
        $frontDesk->delete();

        $this->post($acceptUrl, $this->acceptForm('late.coach@example.test'))
            ->assertRedirect('/gym/dashboard');

        $this->assertDatabaseHas('users', [
            'gym_id' => $gym->id,
            'email' => 'late.coach@example.test',
            'role' => User::ROLE_GYM_COACH,
        ]);
    }

    #[Test]
    public function being_signed_in_to_another_gym_does_not_skip_the_coach_seat_check(): void
    {
        // On the admin node one session covers every gym's host, so the
        // person accepting can still be signed in to a different gym. That
        // gym's context used to hide this gym's coaches from the count.
        Mail::fake();

        [$gym, $owner] = $this->gymWithCoachSeats(1);

        $this->inviteCoach($owner, 'busy.coach@example.test')->assertSessionHas('success');
        $acceptUrl = $this->acceptUrlFor('busy.coach@example.test');

        $seatHolder = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_GYM_COACH,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        [, $otherGymOwner] = $this->gymWithCoachSeats(null);

        $this->actingAs($otherGymOwner)
            ->post($acceptUrl, $this->acceptForm('busy.coach@example.test'))
            ->assertSessionHasErrors('email');

        $this->assertSame(1, User::withoutGlobalScopes()
            ->where('gym_id', $gym->id)
            ->where('role', User::ROLE_GYM_COACH)
            ->count());
        $this->assertTrue(StaffInvitation::query()->where('email', 'busy.coach@example.test')->firstOrFail()->isPendingAcceptance());

        // With the seat free the same person, still signed in elsewhere,
        // gets their account in the gym that invited them.
        $seatHolder->delete();

        $this->actingAs($otherGymOwner)
            ->post($acceptUrl, $this->acceptForm('busy.coach@example.test'))
            ->assertRedirect('/gym/dashboard');

        $this->assertDatabaseHas('users', [
            'gym_id' => $gym->id,
            'email' => 'busy.coach@example.test',
            'role' => User::ROLE_GYM_COACH,
        ]);
    }

    #[Test]
    public function being_signed_in_to_another_gym_does_not_skip_the_existing_account_check(): void
    {
        Mail::fake();

        [$gym, $owner] = $this->gymWithCoachSeats(null);

        $this->actingAs($owner)
            ->from('/settings/staff')
            ->post('/settings/staff/invite', [
                'email' => 'taken.address@example.test',
                'first_name' => 'Taken',
                'last_name' => 'Address',
                'role' => User::ROLE_GYM_FRONT_DESK,
            ])
            ->assertSessionHas('success');
        $acceptUrl = $this->acceptUrlFor('taken.address@example.test');

        // The same address joined the gym as a member after the invite went out.
        User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'taken.address@example.test',
        ]);

        [, $otherGymOwner] = $this->gymWithCoachSeats(null);

        $this->actingAs($otherGymOwner)
            ->post($acceptUrl, $this->acceptForm('taken.address@example.test'))
            ->assertSessionHasErrors('email');

        $this->assertSame(1, User::withoutGlobalScopes()
            ->where('gym_id', $gym->id)
            ->where('email', 'taken.address@example.test')
            ->count());
    }

    #[Test]
    public function the_accept_page_still_opens_after_the_email_was_posted_as_a_list(): void
    {
        Mail::fake();

        [, $owner] = $this->gymWithCoachSeats(null);

        $this->inviteCoach($owner, 'list.email@example.test')->assertSessionHas('success');
        $acceptUrl = $this->acceptUrlFor('list.email@example.test');
        $this->post('/logout');

        // A crafted post sends the email as a list. It is refused and the
        // list is flashed back for the page to refill.
        $this->from($acceptUrl)
            ->post($acceptUrl, array_merge($this->acceptForm('list.email@example.test'), [
                'email' => ['list.email@example.test'],
            ]))
            ->assertRedirect($acceptUrl)
            ->assertSessionHasErrors('email');

        $this->get($acceptUrl)
            ->assertOk()
            ->assertSee('value="list.email@example.test"', false);
    }

    #[Test]
    public function an_invite_is_not_reported_as_sent_when_invite_emails_are_switched_off(): void
    {
        Mail::fake();

        [, $owner] = $this->gymWithCoachSeats(null);

        app(EmailNotificationSettingsService::class)->setEnabled('new_user_registration', false);

        $this->actingAs($owner)
            ->from('/settings/staff')
            ->post('/settings/staff/invite', [
                'email' => 'nobody.told@example.test',
                'first_name' => 'Nobody',
                'last_name' => 'Told',
                'role' => User::ROLE_GYM_FRONT_DESK,
            ])
            ->assertSessionHas('error')
            ->assertSessionMissing('success');

        $this->assertDatabaseMissing('staff_invitations', ['email' => 'nobody.told@example.test']);
        $this->assertDatabaseMissing('email_logs', [
            'recipient_email' => 'nobody.told@example.test',
            'status' => EmailLog::STATUS_SENT,
        ]);
    }

    #[Test]
    public function a_resend_keeps_the_old_link_working_when_invite_emails_are_switched_off(): void
    {
        Mail::fake();

        [, $owner] = $this->gymWithCoachSeats(null);

        $this->actingAs($owner)
            ->from('/settings/staff')
            ->post('/settings/staff/invite', [
                'email' => 'keeps.link@example.test',
                'first_name' => 'Keeps',
                'last_name' => 'Link',
                'role' => User::ROLE_GYM_FRONT_DESK,
            ])
            ->assertSessionHas('success');

        $invitation = StaffInvitation::query()->where('email', 'keeps.link@example.test')->firstOrFail();
        $tokenHash = $invitation->token_hash;

        app(EmailNotificationSettingsService::class)->setOutboundDisabled(true);

        $this->actingAs($owner)
            ->from('/settings/staff')
            ->post('/settings/staff/invitations/'.$invitation->id.'/resend')
            ->assertSessionHas('error');

        $this->assertSame($tokenHash, $invitation->fresh()->token_hash);
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function gymWithCoachSeats(?int $maxTrainers): array
    {
        $package = GymPackage::query()->create([
            'code' => 'coach-seats-'.uniqid(),
            'name' => 'Coach Seats Test',
            'description' => 'Coach seats test package',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.99,
            'billing_period' => 'monthly',
            'features' => ['classes_enabled' => true],
            'limits' => ['max_trainers' => $maxTrainers],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'subdomain' => 'coach-seats-'.uniqid(),
            'custom_domain' => null,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        return [$gym, $owner];
    }

    private function inviteCoach(User $owner, string $email): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($owner)
            ->from('/settings/staff')
            ->post('/settings/staff/invite', [
                'email' => $email,
                'first_name' => 'Invited',
                'last_name' => 'Coach',
                'role' => User::ROLE_GYM_COACH,
            ]);
    }

    private function acceptUrlFor(string $email): string
    {
        $acceptUrl = null;

        Mail::assertSent(StaffInvitationMail::class, function (StaffInvitationMail $mail) use (&$acceptUrl, $email): bool {
            if ($mail->invitation->email !== $email) {
                return false;
            }

            $acceptUrl = $mail->acceptUrl;

            return true;
        });

        $this->assertIsString($acceptUrl);

        return $acceptUrl;
    }

    /**
     * @return array<string, string>
     */
    private function acceptForm(string $email): array
    {
        return [
            'email' => $email,
            'password' => 'NewStrongPass123!',
            'password_confirmation' => 'NewStrongPass123!',
            'transactional_consent' => '1',
        ];
    }
}
