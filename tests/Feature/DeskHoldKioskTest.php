<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\CheckInService;
use App\Support\MemberQrPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * "Hold at desk" on the monitoring station is not a note on one entry: it stops
 * the member at the sign-in and sign-out kiosks until staff clear it.
 */
class DeskHoldKioskTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function holding_an_entry_at_the_desk_holds_the_member_at_the_sign_in_kiosk(): void
    {
        [$gym, $owner, $member, $link] = $this->gymWithMember();

        $entry = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->subMinutes(3),
        ]);

        $this->actingAs($owner)
            ->postJson("/dashboard/monitoring/entries/{$entry->id}/review", [
                'decision' => 'held',
                'note' => 'Membership card photo does not match',
            ])
            ->assertOk()
            ->assertJsonPath('data.member_held', true);

        $member->refresh();
        $this->assertTrue($member->isHeldAtDesk());
        $this->assertSame('Membership card photo does not match', $member->desk_hold_reason);
        $this->assertSame((int) $owner->id, (int) $member->desk_hold_by);

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/pin',
            ['pin' => '13579'],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'desk-hold-1']
        );

        $response->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('failure_reason', 'held_at_desk')
            ->assertJsonPath('message', 'Please see the front desk before you sign in.');

        // The attempt is logged as a failed entry (with an id so the kiosk can
        // still attach its photo), and no new visit is recorded.
        $this->assertGreaterThan(0, (int) $response->json('check_in_id'));
        $this->assertSame(0, CheckIn::query()
            ->where('user_id', $member->id)
            ->where('status', 'success')
            ->where('id', '>', $entry->id)
            ->count());
    }

    #[Test]
    public function a_held_member_is_stopped_scanning_their_qr_code_too(): void
    {
        [$gym, $owner, $member, $link] = $this->gymWithMember();
        $member->holdAtDesk($owner, 'Speak to reception');

        $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/qr',
            ['qr_code' => MemberQrPayload::build(memberId: (int) $member->id, gymId: (int) $gym->id)],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'desk-hold-2']
        )
            ->assertStatus(403)
            ->assertJsonPath('failure_reason', 'held_at_desk');
    }

    #[Test]
    public function a_held_member_is_stopped_at_the_sign_out_kiosk(): void
    {
        [$gym, $owner, $member] = $this->gymWithMember();

        $checkOutLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
        ]);

        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->subHour(),
            'checked_out_at' => null,
        ]);

        $member->holdAtDesk($owner);

        $this->postJson(
            '/api/kiosk/' . $checkOutLink->token() . '/check-out/pin',
            ['pin' => '13579'],
            ['X-Kiosk-Secret' => (string) $checkOutLink->secret(), 'X-Terminal-Id' => 'desk-hold-3']
        )
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Please see the front desk before you sign out.');

        $this->assertNull(CheckIn::query()->where('user_id', $member->id)->latest('id')->first()?->checked_out_at);
    }

    #[Test]
    public function releasing_the_hold_lets_the_member_back_through_the_kiosk(): void
    {
        [$gym, $owner, $member, $link] = $this->gymWithMember();

        $entry = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->subMinutes(5),
            // Closed, so this stays a test about the hold: an open visit would
            // stop the sign-in below on anti-passback instead.
            'checked_out_at' => now()->subMinutes(4),
        ]);

        $member->holdAtDesk($owner, 'Check their ID');

        $this->actingAs($owner)
            ->postJson("/dashboard/monitoring/entries/{$entry->id}/review", ['decision' => 'released'])
            ->assertOk()
            ->assertJsonPath('data.member_held', false);

        $this->assertFalse($member->fresh()->isHeldAtDesk());

        $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/pin',
            ['pin' => '13579'],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'desk-hold-4']
        )
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    #[Test]
    public function the_entry_tag_turns_from_on_hold_to_released(): void
    {
        [$gym, $owner, $member] = $this->gymWithMember();

        $entry = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->subMinutes(2),
        ]);

        $this->actingAs($owner)
            ->postJson("/dashboard/monitoring/entries/{$entry->id}/review", [
                'decision' => 'held',
                'note' => 'Left without paying for a day pass',
            ])
            ->assertOk();

        $this->assertSame('held', $entry->fresh()->desk_hold_state);
        $this->assertSame('held', $this->feedEntry($owner, $entry->id)['outcome']);
        $this->assertSame('Left without paying for a day pass', $this->feedEntry($owner, $entry->id)['hold_note']);

        $this->actingAs($owner)
            ->postJson("/dashboard/monitoring/entries/{$entry->id}/review", ['decision' => 'released'])
            ->assertOk()
            ->assertJsonPath('data.member_held', false);

        $this->assertSame('released', $entry->fresh()->desk_hold_state);
        $this->assertSame('released', $this->feedEntry($owner, $entry->id)['outcome']);
        // The note stays with the entry so the desk can still read why.
        $this->assertSame('Left without paying for a day pass', $this->feedEntry($owner, $entry->id)['hold_note']);
    }

    #[Test]
    public function the_note_staff_left_follows_the_member_to_their_next_attempt(): void
    {
        [$gym, $owner, $member, $link] = $this->gymWithMember();

        $entry = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->subMinutes(2),
        ]);

        $this->actingAs($owner)
            ->postJson("/dashboard/monitoring/entries/{$entry->id}/review", [
                'decision' => 'held',
                'note' => 'Ask about the locker key',
            ])
            ->assertOk();

        $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/pin',
            ['pin' => '13579'],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'desk-hold-note']
        )->assertStatus(403);

        $attempt = CheckIn::query()->where('user_id', $member->id)->latest('id')->firstOrFail();

        $this->assertSame('held', $attempt->desk_hold_state);
        $this->assertSame('Ask about the locker key', $attempt->desk_hold_note);
        $this->assertSame('Ask about the locker key', $this->feedEntry($owner, $attempt->id)['hold_note']);
        $this->assertSame('held', $this->feedEntry($owner, $attempt->id)['outcome']);

        // Lifting the hold retags the stopped attempt too.
        $this->actingAs($owner)
            ->postJson("/dashboard/monitoring/members/{$member->id}/release-hold")
            ->assertOk();

        $this->assertSame('released', $this->feedEntry($owner, $attempt->id)['outcome']);
    }

    /**
     * @return array<string, mixed>
     */
    private function feedEntry(User $staff, int $checkInId): array
    {
        $entries = $this->actingAs($staff)
            ->getJson('/dashboard/monitoring/feed')
            ->assertOk()
            ->json('data.entries');

        return collect($entries)->firstWhere('check_in_id', $checkInId) ?? [];
    }

    #[Test]
    public function staff_can_clear_a_hold_from_the_attention_list_without_an_entry_to_review(): void
    {
        [$gym, $owner, $member, $link] = $this->gymWithMember();
        $member->holdAtDesk($owner, 'Left kit behind');

        // No entry today: the hold is cleared against the member instead.
        $this->actingAs($owner)
            ->postJson("/dashboard/monitoring/members/{$member->id}/release-hold")
            ->assertOk()
            ->assertJsonPath('data.member_held', false);

        $this->assertFalse($member->fresh()->isHeldAtDesk());

        $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/pin',
            ['pin' => '13579'],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'desk-hold-5']
        )->assertOk()->assertJsonPath('success', true);
    }

    #[Test]
    public function a_hold_can_only_be_cleared_by_staff_at_that_gym(): void
    {
        [, , $member] = $this->gymWithMember();
        [, $otherOwner] = $this->gymWithMember();

        $member->holdAtDesk(null, 'Photo mismatch');

        $this->actingAs($otherOwner)
            ->postJson("/dashboard/monitoring/members/{$member->id}/release-hold")
            ->assertNotFound();

        $this->assertTrue($member->fresh()->isHeldAtDesk());
    }

    #[Test]
    public function staff_can_still_sign_a_held_member_in_by_hand(): void
    {
        [$gym, $owner, $member] = $this->gymWithMember();
        $member->holdAtDesk($owner, 'Waiting on payment');

        $checkIn = app(CheckInService::class)->manualCheckIn((int) $gym->id, (int) $member->id, (int) $owner->id);

        $this->assertSame('success', $checkIn->status);
        // The hold stays on until staff clear it from the station.
        $this->assertTrue($member->fresh()->isHeldAtDesk());
    }

    #[Test]
    public function a_sign_in_by_hand_records_which_staff_member_did_it(): void
    {
        [$gym, $owner, $member] = $this->gymWithMember();

        $checkIn = app(CheckInService::class)->manualCheckIn((int) $gym->id, (int) $member->id, (int) $owner->id);

        $saved = $checkIn->fresh();
        $this->assertSame((int) $owner->id, (int) $saved->override_by);
        // Naming the staff member does not turn the visit into a desk review.
        $this->assertFalse((bool) $saved->is_manual_override);
    }

    #[Test]
    public function the_sign_in_kiosk_has_no_member_search_by_name(): void
    {
        [, , $member, $link] = $this->gymWithMember();
        $member->forceFill(['first_name' => 'Jolene', 'name' => 'Jolene Marsh'])->save();

        $response = $this->getJson(
            '/api/kiosk/' . $link->token() . '/search?query=jo',
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'desk-hold-search']
        );

        $response->assertNotFound();
        $this->assertStringNotContainsString((string) $member->email, (string) $response->getContent());
    }

    #[Test]
    public function a_stopped_sign_in_reads_as_held_at_desk_not_failed(): void
    {
        [$gym, $owner, $member, $link] = $this->gymWithMember();
        $member->holdAtDesk($owner, 'Photo mismatch');

        $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/pin',
            ['pin' => '13579'],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'desk-hold-6']
        )->assertStatus(403);

        $attempt = CheckIn::query()->where('user_id', $member->id)->latest('id')->firstOrFail();
        $this->assertTrue($attempt->isHeldAtDeskAttempt());
        $this->assertSame('Held at desk', $attempt->failure_reason_display);

        // Monitoring station: its own outcome, not "failed".
        $entries = $this->actingAs($owner)
            ->getJson('/dashboard/monitoring/feed')
            ->assertOk()
            ->json('data.entries');

        $entry = collect($entries)->firstWhere('check_in_id', $attempt->id);
        $this->assertSame('held', $entry['outcome']);

        // Dashboard live feed: flagged so the badge reads "Held at desk".
        $feed = $this->actingAs($owner)
            ->getJson('/dashboard/recent-check-ins?include_failed=1&include_checkouts=1')
            ->assertOk()
            ->json('data');

        $row = collect($feed)->firstWhere('check_in_id', $attempt->id);
        $this->assertTrue($row['is_held']);
    }

    #[Test]
    public function the_monitoring_station_shows_who_is_being_held(): void
    {
        [$gym, $owner, $member] = $this->gymWithMember();

        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->subMinutes(6),
        ]);

        $member->holdAtDesk($owner, 'Photo mismatch');

        $payload = $this->actingAs($owner)
            ->getJson('/dashboard/monitoring/feed')
            ->assertOk()
            ->json('data');

        $this->assertTrue($payload['entries'][0]['member_held']);
        $this->assertSame('Photo mismatch', $payload['entries'][0]['hold']['reason']);
        $this->assertSame($owner->full_name, $payload['entries'][0]['hold']['by']);

        $holdRow = collect($payload['attention'])->firstWhere('kind', 'hold');
        $this->assertNotNull($holdRow);
        $this->assertSame('Held at desk', $holdRow['title']);
        $this->assertStringContainsString($member->full_name, $holdRow['meta']);
        $this->assertSame(1, $payload['stats']['on_hold']);
    }

    /**
     * @return array{Gym, User, User, KioskLink}
     */
    private function gymWithMember(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(Str::random(8)),
            'name' => 'Desk hold package',
            'description' => 'Desk hold package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
                'fingerprint' => false,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'pin_code' => User::encodePinForStorage('13579'),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'has_24_7_access' => true,
            'visit_limit_per_period' => null,
            'max_access_per_day' => null,
        ]);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subDays(7)->toDateString(),
            'next_billing_date' => now()->addDays(21)->toDateString(),
            'check_ins_this_period' => 0,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        return [$gym, $owner, $member, $link];
    }
}
