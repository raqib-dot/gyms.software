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
use App\Services\MonitoringStationService;
use App\Services\ReportingService;
use App\Support\MemberQrPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A day pass at a 24-hour gym, signed out on the far side of midnight.
 *
 * A day pass covers the day it was bought: buy one at 23:59 and it reads as
 * expired from 00:00. The member is still on the training floor. Signing out
 * is not an access grant - it closes a visit the building already allowed -
 * so an expired pass must never be the reason somebody cannot record that
 * they left. Leaving the row open strands them in the occupancy count and,
 * at a gym with a turnstile, behind it.
 */
class KioskDayPassMidnightSignOutTest extends TestCase
{
    use RefreshDatabase;

    /**
     * One minute to midnight, and four hours one minute later.
     *
     * Read in the gym's own timezone, not the server's. A day pass is bounded
     * by the gym's calendar day, and the kiosk request applies the gym's
     * timezone before anything is compared - so a test that travels in UTC
     * lands on the wrong side of midnight and proves nothing.
     */
    private const GYM_TIMEZONE = 'Europe/London';
    private const SIGNED_IN_AT = '2026-09-08 23:59:00';
    private const SIGNED_OUT_AT = '2026-09-09 04:00:00';

    private function gymTime(string $localTime): Carbon
    {
        return Carbon::parse($localTime, self::GYM_TIMEZONE);
    }

    #[Test]
    public function a_day_pass_member_who_signed_in_before_midnight_signs_out_at_four_am_by_pin(): void
    {
        [$gym, $member, $membership] = $this->gymWithDayPassMember();
        $inLink = $this->link($gym, KioskLink::TYPE_CHECK_IN);
        $outLink = $this->link($gym, KioskLink::TYPE_CHECK_OUT);

        $this->travelTo($this->gymTime(self::SIGNED_IN_AT));
        $this->postJson(
            '/api/kiosk/'.$inLink->token().'/check-in/pin',
            ['pin' => '13579'],
            $this->kioskHeaders($inLink, 'day-pass-in')
        )->assertOk()->assertJsonPath('success', true);

        $this->travelTo($this->gymTime(self::SIGNED_OUT_AT));

        // The pass is dead by now. That is the whole point of the test.
        $this->assertTrue($membership->fresh()->isExpired());

        $this->postJson(
            '/api/kiosk/'.$outLink->token().'/check-out/pin',
            ['pin' => '13579'],
            $this->kioskHeaders($outLink, 'day-pass-out')
        )
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('check_in.duration_minutes', 241);

        $checkIn = CheckIn::query()->where('user_id', $member->id)->latest('id')->first();
        $this->assertNotNull($checkIn->checked_out_at, 'the visit was left open past midnight');
        $this->assertSame(
            self::SIGNED_OUT_AT,
            $checkIn->checked_out_at->copy()->setTimezone(self::GYM_TIMEZONE)->format('Y-m-d H:i:s')
        );
    }

    #[Test]
    public function the_same_member_signs_out_by_qr_code(): void
    {
        [$gym, $member] = $this->gymWithDayPassMember();
        $outLink = $this->link($gym, KioskLink::TYPE_CHECK_OUT);

        $this->openVisit($gym, $member);
        $this->travelTo($this->gymTime(self::SIGNED_OUT_AT));

        $this->postJson(
            '/api/kiosk/'.$outLink->token().'/check-out/qr',
            ['qr_code' => MemberQrPayload::build(memberId: (int) $member->id, gymId: (int) $gym->id)],
            $this->kioskHeaders($outLink, 'day-pass-qr')
        )
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('check_in.duration_minutes', 241);
    }

    #[Test]
    public function the_same_member_signs_out_by_rfid_card(): void
    {
        [$gym, $member] = $this->gymWithDayPassMember();
        $outLink = $this->link($gym, KioskLink::TYPE_CHECK_OUT);

        $this->openVisit($gym, $member);
        $this->travelTo($this->gymTime(self::SIGNED_OUT_AT));

        $this->postJson(
            '/api/kiosk/'.$outLink->token().'/check-out/rfid',
            ['card_id' => (string) $member->member_number],
            $this->kioskHeaders($outLink, 'day-pass-rfid')
        )
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('check_in.duration_minutes', 241);
    }

    /**
     * The desk still sees them inside until they tap out.
     *
     * An occupancy count that quietly drops people at midnight is how a fire
     * roll call comes up short.
     */
    #[Test]
    public function the_gym_still_shows_the_member_inside_after_midnight(): void
    {
        [$gym, $member] = $this->gymWithDayPassMember();

        $this->openVisit($gym, $member);
        $this->travelTo($this->gymTime(self::SIGNED_OUT_AT));

        $occupancy = app(CheckInService::class)->getCurrentOccupancy((int) $gym->id);

        $this->assertSame(
            1,
            (int) $occupancy['current_count'],
            'the member vanished from the occupancy count when the date rolled over'
        );
    }

    /**
     * The owner's dashboard agrees with the kiosk.
     *
     * Same defect, more query sites: the dashboard occupancy figure and the
     * "Inside now" roster both read "checked in today and not checked out",
     * so at 00:00 the gym looked one person emptier than it was.
     */
    #[Test]
    public function the_dashboard_occupancy_still_counts_the_member_after_midnight(): void
    {
        [$gym, $member] = $this->gymWithDayPassMember();

        $this->openVisit($gym, $member);
        $this->travelTo($this->gymTime(self::SIGNED_OUT_AT));

        $occupancy = app(ReportingService::class)->getCurrentOccupancy((int) $gym->id);

        $this->assertSame(1, (int) $occupancy['current_occupancy']);
    }

    /**
     * The roster staff open when somebody cannot tap out themselves.
     *
     * With no row on this list there is nothing for the desk to close by hand,
     * which is the one fallback when a member is stuck behind a turnstile.
     */
    #[Test]
    public function the_inside_now_roster_still_lists_the_member_after_midnight(): void
    {
        [$gym, $member] = $this->gymWithDayPassMember();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $this->openVisit($gym, $member);
        $this->travelTo($this->gymTime(self::SIGNED_OUT_AT));

        $payload = app(MonitoringStationService::class)
            ->payload((int) $gym->id, $owner, self::GYM_TIMEZONE);

        $this->assertContains(
            (int) $member->id,
            array_column($payload['insideNow'], 'member_id'),
            'the member dropped off the Inside now roster when the date rolled over'
        );
    }

    /** An open visit from before midnight, without going through the kiosk. */
    private function openVisit(Gym $gym, User $member): CheckIn
    {
        $this->travelTo($this->gymTime(self::SIGNED_IN_AT));

        // now(), not the parsed constant: the column is a TIMESTAMP and a
        // Carbon carrying an explicit offset reads back an hour out under BST,
        // which would quietly shorten every duration this test measures.
        return CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'success',
            'checked_in_at' => now(),
            'checked_out_at' => null,
        ]);
    }

    /** @return array{0: Gym, 1: User, 2: Membership} */
    private function gymWithDayPassMember(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Day pass kiosk package',
            'description' => 'Day pass kiosk package',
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
                'kiosk_rfid' => true,
                'fingerprint' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'timezone' => self::GYM_TIMEZONE,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code', 'rfid', 'fingerprint'],
            ],
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'pin_code' => User::encodePinForStorage('13579'),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Day Pass',
            'price' => 8.00,
            'billing_period' => 'per_session',
            'commitment_type' => MembershipPlan::COMMITMENT_ONE_OFF,
            'is_active' => true,
            'is_visible' => true,
            'has_24_7_access' => true,
            'visit_limit_per_period' => null,
            'max_access_per_day' => null,
        ]);

        // Bought on the 8th, so it covers the 8th and nothing after it.
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => '2026-09-08',
            'end_date' => '2026-09-08',
            'auto_renew' => false,
            'check_ins_this_period' => 0,
        ]);

        return [$gym, $member, $membership];
    }

    private function link(Gym $gym, string $type): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => $type,
        ]);
    }

    /** @return array<string, string> */
    private function kioskHeaders(KioskLink $link, string $terminal): array
    {
        return [
            'X-Kiosk-Secret' => (string) $link->secret(),
            'X-Terminal-Id' => $terminal,
        ];
    }
}
