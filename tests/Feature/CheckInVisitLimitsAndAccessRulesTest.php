<?php

namespace Tests\Feature;

use App\Exceptions\CheckInException;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Terminal;
use App\Models\User;
use App\Services\CheckInService;
use App\Services\TenantContext;
use App\Services\TurnstileService;
use App\Support\MemberQrPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Who the door lets in, and how many times:
 *
 * - a repeat sign-in just after the member came in uses no visit and is
 *   not turned away by the visit limit, but coming back later does;
 * - "visits per period" means one billing period, not the whole paid term;
 * - a member with linked-gym access can sign in, and out, at a partner
 *   gym's kiosk;
 * - the per-member guest limit counts the guests a member brought;
 * - the door still does not check the gym's opening hours (held back until
 *   the owner decides how it should work).
 */
class CheckInVisitLimitsAndAccessRulesTest extends TestCase
{
    use RefreshDatabase;

    private const PIN = '24681';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantContext::clearCurrentGym();
        CheckIn::flushGuestCategorySupport();

        parent::tearDown();
    }

    // ---- Repeat sign-ins (E8, E59) ------------------------------------------

    #[Test]
    public function repeat_scans_while_inside_do_not_use_up_the_members_visits(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 09:00:00', 'UTC'));

        $gym = $this->gym();
        [$member, $membership] = $this->member($gym, ['visit_limit_per_period' => 2]);
        $service = app(CheckInService::class);

        // One visit, scanned three times: the turnstile did not turn, then a
        // second door.
        $first = $service->checkInByRfid($gym->id, (string) $member->member_number);
        $this->travel(30)->seconds();
        $service->checkInByRfid($gym->id, (string) $member->member_number);
        $this->travel(30)->seconds();
        $service->checkInByRfid($gym->id, (string) $member->member_number);

        $this->assertSame(3, CheckIn::forGym($gym->id)->byMember($member->id)->successful()->count());
        $this->assertFalse($membership->fresh()->hasReachedVisitLimit(), 'repeat scans used up visits');

        // The second visit is still theirs.
        $this->travel(1)->hours();
        $service->checkOut($first->id);
        $this->travel(2)->hours();
        $second = $service->checkInByRfid($gym->id, (string) $member->member_number);

        // And the third is not.
        $this->travel(1)->hours();
        $service->checkOut($second->id);
        $this->travel(2)->hours();

        try {
            $service->checkInByRfid($gym->id, (string) $member->member_number);
            $this->fail('a third visit on a two-visit plan was let in');
        } catch (CheckInException $e) {
            $this->assertSame('You have reached your visit limit', $e->getMessage());
        }
    }

    #[Test]
    public function a_pin_retry_inside_the_passback_window_is_let_in_on_a_one_visit_a_day_plan(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 09:00:00', 'UTC'));

        $gym = $this->gym();
        [$member] = $this->member($gym, ['max_access_per_day' => 1]);
        $service = app(CheckInService::class);

        $first = $service->checkInByPin($gym->id, self::PIN);

        // The barrier pulse passed before they reached it.
        $this->travel(20)->seconds();
        $retry = $service->checkInByPin($gym->id, self::PIN);
        $this->assertSame('success', $retry->status);

        // A real second visit that day is still refused.
        $service->checkOut($first->id);
        $this->travel(3)->hours();

        $this->expectException(CheckInException::class);
        $this->expectExceptionMessage('You have reached your visit limit');
        $service->checkInByPin($gym->id, self::PIN);
    }

    #[Test]
    public function coming_back_later_without_signing_out_is_a_new_visit(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 09:00:00', 'UTC'));

        $gym = $this->gym();
        [$member] = $this->member($gym, ['max_access_per_day' => 1]);
        $service = app(CheckInService::class);

        // In at nine; they never sign out, so the visit stays open.
        $service->checkInByRfid($gym->id, (string) $member->member_number);

        // A second tap soon after is part of the same visit.
        $this->travel(20)->minutes();
        $this->assertSame('success', $service->checkInByRfid($gym->id, (string) $member->member_number)->status);

        // Back in the afternoon is a second visit, which the plan does not have.
        $this->travel(6)->hours();

        try {
            $service->checkInByRfid($gym->id, (string) $member->member_number);
            $this->fail('a second visit on a one-visit-a-day plan was let in because the first was never closed');
        } catch (CheckInException $e) {
            $this->assertSame('You have reached your visit limit', $e->getMessage());
        }
    }

    #[Test]
    public function a_class_check_in_while_inside_is_part_of_the_visit(): void
    {
        $gym = $this->gym();
        [$member, $membership] = $this->member($gym, ['max_access_per_day' => 2]);

        $this->openVisit($gym, $member, $membership, '2026-10-07 09:00:00', 'rfid');
        $this->openVisit($gym, $member, $membership, '2026-10-07 10:30:00', 'class_booking');

        $day = Carbon::parse('2026-10-07 00:00:00', 'UTC');
        $this->assertSame(1, $membership->fresh()->visitsBetween($day, $day->copy()->addDay()));

        // A scan at the door hours later is a visit of its own.
        $this->openVisit($gym, $member, $membership, '2026-10-07 15:00:00', 'rfid');
        $this->assertSame(2, $membership->fresh()->visitsBetween($day, $day->copy()->addDay()));
    }

    // ---- Visit period (E58) -------------------------------------------------

    #[Test]
    public function three_months_bought_at_once_give_each_month_its_own_visits(): void
    {
        $gym = $this->gym();
        // Paid at the till for three 30-day periods: 1 Apr + 90 days.
        [$member, $membership] = $this->member($gym, [
            'visit_limit_per_period' => 2,
            'auto_renew' => false,
        ], [
            'auto_renew' => false,
            'start_date' => '2026-04-01',
            'last_billing_date' => '2026-04-01',
            'next_billing_date' => null,
            'end_date' => '2026-06-30',
        ]);

        $this->closedVisit($gym, $member, $membership, '2026-04-03 09:00:00');
        $this->closedVisit($gym, $member, $membership, '2026-04-05 09:00:00');

        Carbon::setTestNow(Carbon::parse('2026-04-20 09:00:00', 'UTC'));
        $this->assertTrue($membership->fresh()->hasReachedVisitLimit(), 'the first period kept no limit');

        // The second month starts with its own two visits.
        Carbon::setTestNow(Carbon::parse('2026-05-12 09:00:00', 'UTC'));
        $this->assertFalse($membership->fresh()->hasReachedVisitLimit(), 'three months shared one allowance');
    }

    #[Test]
    public function the_last_day_of_a_fixed_term_counts_with_the_period_before_it(): void
    {
        $gym = $this->gym();
        [$member, $membership] = $this->member($gym, [
            'visit_limit_per_period' => 1,
            'auto_renew' => false,
        ], [
            'auto_renew' => false,
            'start_date' => '2026-04-01',
            'last_billing_date' => '2026-04-01',
            'next_billing_date' => null,
            'end_date' => '2026-05-01',
        ]);

        $this->closedVisit($gym, $member, $membership, '2026-04-10 09:00:00');

        // 1 May is the term's last day, not a new period with a visit of its own.
        Carbon::setTestNow(Carbon::parse('2026-05-01 09:00:00', 'UTC'));
        $this->assertTrue($membership->fresh()->hasReachedVisitLimit());
    }

    #[Test]
    public function an_early_renewal_does_not_start_a_fresh_count_mid_period(): void
    {
        $gym = $this->gym();
        // Renewed at the till on 25 Jan: last_billing_date moved to that day,
        // and the next billing date went from 10 Feb to 10 Mar.
        [$member, $membership] = $this->member($gym, ['visit_limit_per_period' => 2], [
            'auto_renew' => true,
            'start_date' => '2026-01-10',
            'last_billing_date' => '2026-01-25',
            'renewed_at' => '2026-01-25 12:00:00',
            'next_billing_date' => '2026-03-10',
        ]);

        $this->closedVisit($gym, $member, $membership, '2026-01-12 09:00:00');
        $this->closedVisit($gym, $member, $membership, '2026-01-15 09:00:00');

        Carbon::setTestNow(Carbon::parse('2026-01-28 09:00:00', 'UTC'));
        $this->assertTrue($membership->fresh()->hasReachedVisitLimit(), 'the renewal handed out a second allowance mid-period');

        Carbon::setTestNow(Carbon::parse('2026-02-12 09:00:00', 'UTC'));
        $this->assertFalse($membership->fresh()->hasReachedVisitLimit(), 'the next period did not start afresh');
    }

    #[Test]
    public function a_freeze_moves_the_visit_periods_with_the_paid_through_date(): void
    {
        $gym = $this->gym();
        // Billed on 1 April; a ten-day freeze pushed the next bill from
        // 1 May to 11 May. The periods now end on the 11th.
        [$member, $membership] = $this->member($gym, ['visit_limit_per_period' => 2], [
            'auto_renew' => true,
            'start_date' => '2026-03-01',
            'last_billing_date' => '2026-04-01',
            'next_billing_date' => '2026-05-11',
        ]);

        $this->closedVisit($gym, $member, $membership, '2026-04-03 09:00:00');
        $this->closedVisit($gym, $member, $membership, '2026-04-05 09:00:00');

        // Intended, and in the member's favour: those two now count towards
        // the period that ended on 11 April.
        Carbon::setTestNow(Carbon::parse('2026-04-25 09:00:00', 'UTC'));
        $this->assertFalse($membership->fresh()->hasReachedVisitLimit());

        $this->closedVisit($gym, $member, $membership, '2026-04-12 09:00:00');
        $this->closedVisit($gym, $member, $membership, '2026-04-14 09:00:00');
        $this->assertTrue($membership->fresh()->hasReachedVisitLimit());
    }

    #[Test]
    public function with_no_paid_through_date_the_periods_run_on_from_the_last_payment(): void
    {
        $gym = $this->gym();
        // Paid on 1 April, with neither a next billing date nor an end date
        // saved: the months still run 1 April, 1 May, 1 June...
        [$member, $membership] = $this->member($gym, ['visit_limit_per_period' => 2], [
            'auto_renew' => true,
            'start_date' => '2026-04-01',
            'last_billing_date' => '2026-04-01',
            'next_billing_date' => null,
            'end_date' => null,
        ]);

        $this->closedVisit($gym, $member, $membership, '2026-04-03 09:00:00');
        $this->closedVisit($gym, $member, $membership, '2026-04-05 09:00:00');

        Carbon::setTestNow(Carbon::parse('2026-04-20 09:00:00', 'UTC'));
        $this->assertTrue($membership->fresh()->hasReachedVisitLimit());

        Carbon::setTestNow(Carbon::parse('2026-05-12 09:00:00', 'UTC'));
        $this->assertFalse($membership->fresh()->hasReachedVisitLimit(), 'with no next billing date, April\'s count never ended');

        $this->closedVisit($gym, $member, $membership, '2026-05-02 09:00:00');
        $this->closedVisit($gym, $member, $membership, '2026-05-04 09:00:00');
        $this->assertTrue($membership->fresh()->hasReachedVisitLimit());
    }

    #[Test]
    public function visits_at_a_linked_gym_count_towards_the_home_plans_limit(): void
    {
        [$home, $partner] = $this->network();
        [$member, $membership] = $this->member($home, [
            'allows_linked_gym_access' => true,
            'visit_limit_per_period' => 2,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-10-07 09:00:00', 'UTC'));
        $this->closedVisit($home, $member, $membership, '2026-10-02 09:00:00');
        $this->closedVisit($partner, $member, $membership, '2026-10-04 09:00:00');

        // Checked from the home gym, whose scope cannot see the partner's rows.
        TenantContext::setCurrentGym($home->id);

        $this->assertTrue($membership->fresh()->hasReachedVisitLimit(), 'the visit at the partner gym was free');
    }

    // ---- Opening hours (E56, held back) -------------------------------------

    #[Test]
    public function a_day_pass_bought_late_in_the_evening_still_opens_the_door(): void
    {
        // The gym saved its own hours and sells 24/7 access, and the day pass
        // is not a 24/7 plan (no plan is, until the owner turns it on). The
        // kiosk, the till and the website all sell day passes at any hour, so
        // until they stop doing that after closing, the door must not turn
        // away somebody who has just paid for today.
        Carbon::setTestNow(Carbon::parse('2026-10-07 23:00:00', 'UTC'));

        $hours = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $hours[$day] = ['open' => '07:00', 'close' => '21:00', 'closed' => false];
        }
        $gym = $this->gym(['opening_hours' => $hours]);
        $this->plan($gym, ['has_24_7_access' => true]);

        [$member] = $this->member($gym, [
            'name' => 'Day Pass',
            'billing_period' => 'per_session',
            'commitment_type' => MembershipPlan::COMMITMENT_ONE_OFF,
            'has_24_7_access' => false,
        ], [
            'auto_renew' => false,
            'start_date' => '2026-10-07',
            'end_date' => '2026-10-07',
            'next_billing_date' => null,
            'last_billing_date' => '2026-10-07',
        ]);

        $this->assertSame('success', app(CheckInService::class)->checkInByRfid($gym->id, (string) $member->member_number)->status);
    }

    // ---- Linked gyms (E57) --------------------------------------------------

    #[Test]
    public function a_member_with_linked_gym_access_signs_in_by_pin_at_a_partner_gyms_kiosk(): void
    {
        [$home, $partner] = $this->network();
        [$member] = $this->member($home, ['allows_linked_gym_access' => true, 'name' => 'Network Gold']);
        $link = KioskLink::factory()->create(['gym_id' => $partner->id, 'type' => KioskLink::TYPE_CHECK_IN]);

        // The partner's barrier, next to this kiosk.
        $turnstile = Terminal::query()->create([
            'gym_id' => $partner->id,
            'name' => 'Front turnstile',
            'device_type' => 'turnstile_controller',
            'status' => 'online',
            'settings' => ['relay_driver' => 'mqtt_gateway', 'kiosk_terminal_ids' => ['door-1']],
        ]);
        $turnstiles = Mockery::mock(TurnstileService::class);
        $turnstiles->shouldReceive('requestUnlock')
            ->once()
            ->with($partner->id, $turnstile->id, $member->id, Mockery::type('int'))
            ->andReturn(true);
        $this->app->instance(TurnstileService::class, $turnstiles);

        $this->postJson('/api/kiosk/'.$link->token().'/check-in/pin', ['pin' => self::PIN], $this->kioskHeaders($link))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('turnstile_unlock.requested', true)
            ->assertJsonPath('turnstile_unlock.success', true)
            // Their plan, from their own gym.
            ->assertJsonPath('member.plan', 'Network Gold')
            // Their photo lives at their own gym: this kiosk can neither show
            // it nor save a new one, so it does not ask.
            ->assertJsonPath('member.photo_url', null)
            ->assertJsonPath('photo_capture_required', false)
            // Renewing is for their own gym's kiosk, which can save the answer.
            ->assertJsonPath('renewal_prompt', null);

        $this->assertTrue(
            CheckIn::forGym($partner->id)->byMember($member->id)->successful()->exists(),
            'the partner gym did not record the visit'
        );
    }

    #[Test]
    public function a_member_qr_code_signs_in_at_a_partner_gyms_kiosk(): void
    {
        [$home, $partner] = $this->network();
        [$member] = $this->member($home, ['allows_linked_gym_access' => true, 'name' => 'Network Gold']);
        $link = KioskLink::factory()->create(['gym_id' => $partner->id, 'type' => KioskLink::TYPE_CHECK_IN]);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/qr',
            ['qr_code' => MemberQrPayload::build($member->id, $home->id)],
            $this->kioskHeaders($link)
        )
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('member.id', $member->id)
            ->assertJsonPath('member.plan', 'Network Gold')
            ->assertJsonPath('photo_capture_required', false)
            // A QR code records the visit but never opens the barrier.
            ->assertJsonPath('turnstile_unlock', null);

        $this->assertTrue(CheckIn::forGym($partner->id)->byMember($member->id)->successful()->exists());
    }

    #[Test]
    public function a_pin_from_a_linked_gym_without_linked_access_reads_as_a_wrong_pin(): void
    {
        [$home, $partner] = $this->network();
        [$member] = $this->member($home, ['allows_linked_gym_access' => false]);
        $link = KioskLink::factory()->create(['gym_id' => $partner->id, 'type' => KioskLink::TYPE_CHECK_IN]);

        $this->postJson('/api/kiosk/'.$link->token().'/check-in/pin', ['pin' => self::PIN], $this->kioskHeaders($link))
            ->assertJsonPath('success', false)
            ->assertJsonPath('member', null);

        $this->assertFalse(CheckIn::forGym($partner->id)->byMember($member->id)->successful()->exists());
    }

    #[Test]
    public function the_partner_gyms_own_member_wins_a_pin_they_share_with_a_linked_member(): void
    {
        [$home, $partner] = $this->network();
        [$visitor] = $this->member($home, ['allows_linked_gym_access' => true]);
        [$local] = $this->member($partner);

        TenantContext::setCurrentGym($partner->id);
        $checkIn = app(CheckInService::class)->checkInByPin($partner->id, self::PIN);

        $this->assertSame($local->id, (int) $checkIn->user_id);
        $this->assertNotSame($visitor->id, (int) $checkIn->user_id);
    }

    #[Test]
    public function a_member_qr_code_and_card_work_at_a_partner_gym_with_the_gym_scope_in_place(): void
    {
        [$home, $partner] = $this->network();
        [$member] = $this->member($home, ['allows_linked_gym_access' => true]);
        $payload = MemberQrPayload::build($member->id, $home->id);
        $service = app(CheckInService::class);

        // As a kiosk request runs: scoped to the partner gym.
        TenantContext::setCurrentGym($partner->id);

        $checkIn = $service->checkInByQrCode($partner->id, $payload);
        $this->assertSame($member->id, (int) $checkIn->user_id);
        $this->assertSame($member->id, (int) $checkIn->user?->id, 'the kiosk reply could not see the member');

        $this->assertSame($member->id, $service->findMemberByRfidCard($partner->id, $payload)?->id);
    }

    #[Test]
    public function a_linked_member_signs_out_by_pin_at_the_partner_gym(): void
    {
        [$home, $partner] = $this->network();
        [$member] = $this->member($home, ['allows_linked_gym_access' => true]);
        $in = KioskLink::factory()->create(['gym_id' => $partner->id, 'type' => KioskLink::TYPE_CHECK_IN]);
        $out = KioskLink::factory()->create(['gym_id' => $partner->id, 'type' => KioskLink::TYPE_CHECK_OUT]);

        $this->postJson('/api/kiosk/'.$in->token().'/check-in/pin', ['pin' => self::PIN], $this->kioskHeaders($in))
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->travel(1)->hours();

        $this->postJson('/api/kiosk/'.$out->token().'/check-out/pin', ['pin' => self::PIN], $this->kioskHeaders($out))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('member.id', $member->id);

        $this->assertFalse(
            CheckIn::query()->withoutGlobalScope('gym')
                ->where('gym_id', $partner->id)
                ->where('user_id', $member->id)
                ->whereNull('checked_out_at')
                ->exists(),
            'the visit at the partner gym was left open'
        );
    }

    #[Test]
    public function a_linked_member_held_at_the_desk_is_stopped_on_the_way_out_at_the_partner_gym(): void
    {
        [$home, $partner] = $this->network();
        [$member, $membership] = $this->member($home, ['allows_linked_gym_access' => true]);
        $visit = $this->openVisit($partner, $member, $membership, now()->subHour()->toDateTimeString(), 'qr_code');

        // Staff put a hold on them while they train.
        $member->holdAtDesk(null, 'Locker key');

        // As the sign-out kiosk runs: scoped to the partner gym.
        TenantContext::setCurrentGym($partner->id);
        $service = app(CheckInService::class);

        try {
            $service->checkOut($visit->id);
            $this->fail('a held member from a linked gym signed out without seeing the desk');
        } catch (CheckInException $e) {
            $this->assertSame('Please see the front desk before you sign out.', $e->getMessage());
        }

        $this->assertNull($visit->fresh()->checked_out_at);
    }

    // ---- Guest limit (E12) --------------------------------------------------

    #[Test]
    public function a_member_can_only_bring_the_gyms_number_of_guests_a_day(): void
    {
        $gym = $this->gym();
        [$host] = $this->member($gym);
        [$otherHost] = $this->member($gym, [], [], '13579');
        $service = app(CheckInService::class);

        $first = $service->guestCheckIn($gym->id, ['name' => 'Guest One'], $host->id);
        $service->guestCheckIn($gym->id, ['name' => 'Guest Two'], $host->id);

        $this->assertSame($host->id, (int) $first->fresh()->host_member_id);

        try {
            $service->guestCheckIn($gym->id, ['name' => 'Guest Three'], $host->id);
            $this->fail('a third guest of the same member was let in');
        } catch (CheckInException $e) {
            $this->assertSame(403, $e->getCode());
        }

        // Somebody else's guests are their own.
        $this->assertSame('success', $service->guestCheckIn($gym->id, ['name' => 'Guest Four'], $otherHost->id)->status);
    }

    #[Test]
    public function a_guest_limit_of_zero_or_less_means_no_limit(): void
    {
        $service = app(CheckInService::class);

        foreach ([0, -1] as $limit) {
            $gym = $this->gym(['settings' => ['max_guests_per_member' => $limit]]);
            [$host] = $this->member($gym);

            foreach (['Guest One', 'Guest Two', 'Guest Three'] as $name) {
                $this->assertSame('success', $service->guestCheckIn($gym->id, ['name' => $name], $host->id)->status);
            }
        }
    }

    #[Test]
    public function guests_are_let_in_where_the_check_ins_table_cannot_name_the_host_yet(): void
    {
        $gym = $this->gym();
        [$host] = $this->member($gym);

        // A gym database whose tenant migrations have not added the column.
        $connection = (new CheckIn)->getConnection();
        (new \ReflectionProperty(CheckIn::class, 'hostMemberSupport'))
            ->setValue(null, [$connection->getName().'@'.$connection->getDatabaseName() => false]);

        $service = app(CheckInService::class);

        foreach (['Guest One', 'Guest Two', 'Guest Three'] as $name) {
            $guest = $service->guestCheckIn($gym->id, ['name' => $name], $host->id);

            $this->assertSame('success', $guest->status);
            $this->assertNull($guest->fresh()->host_member_id);
        }
    }

    // ---- Fixtures -----------------------------------------------------------

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function gym(array $attributes = []): Gym
    {
        return Gym::factory()->create(array_merge([
            'timezone' => 'UTC',
            'kiosk_settings' => [
                'enabled' => true,
                'allow_guest_checkin' => true,
                'check_in_methods' => ['pin', 'rfid', 'qr_code'],
            ],
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function plan(Gym $gym, array $attributes = []): MembershipPlan
    {
        return MembershipPlan::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'is_active' => true,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'has_24_7_access' => true,
            'access_hours' => null,
            'visit_limit_per_period' => null,
            'max_access_per_day' => null,
            'allows_linked_gym_access' => false,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $planAttributes
     * @param  array<string, mixed>  $membershipAttributes
     * @return array{0: User, 1: Membership}
     */
    private function member(Gym $gym, array $planAttributes = [], array $membershipAttributes = [], string $pin = self::PIN): array
    {
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'pin_code' => User::encodePinForStorage($pin),
            'member_number' => 'M-'.strtoupper(Str::random(8)),
        ]);

        $membership = Membership::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $this->plan($gym, $planAttributes)->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'start_date' => now()->subDays(5)->toDateString(),
            'next_billing_date' => now()->addDays(20)->toDateString(),
            'end_date' => null,
            'check_ins_this_period' => 0,
        ], $membershipAttributes));

        return [$member->fresh(), $membership];
    }

    private function closedVisit(Gym $gym, User $member, Membership $membership, string $at): CheckIn
    {
        $in = Carbon::parse($at, 'UTC');

        return CheckIn::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'check_in_method' => 'rfid',
            'status' => 'success',
            'is_valid' => true,
            'validation_status' => 'valid',
            'checked_in_at' => $in,
            'checked_out_at' => $in->copy()->addHour(),
        ]);
    }

    private function openVisit(Gym $gym, User $member, Membership $membership, string $at, string $method): CheckIn
    {
        return CheckIn::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'check_in_method' => $method,
            'status' => 'success',
            'is_valid' => true,
            'validation_status' => 'valid',
            'checked_in_at' => Carbon::parse($at, 'UTC'),
            'checked_out_at' => null,
        ]);
    }

    /**
     * Two gyms in one network that does not share its data: the partner's
     * kiosk runs scoped to the partner alone.
     *
     * @return array{0: Gym, 1: Gym}
     */
    private function network(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Linked gyms package',
            'description' => 'Linked gyms package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['kiosk' => true, 'kiosk_pin' => true, 'kiosk_rfid' => true, 'kiosk_qr' => true, 'kiosk_qr_code' => true],
            'limits' => [],
        ]);

        // Straight to the table: creating the model also names a separate
        // network database, which the test database does not have.
        $networkId = DB::table('gym_networks')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Linked network',
            'share_dataset' => false,
            'gym_package_id' => $package->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $attributes = [
            'gym_package_id' => $package->id,
            'gym_network_id' => $networkId,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ];

        return [$this->gym($attributes), $this->gym($attributes)];
    }

    /**
     * @return array<string, string>
     */
    private function kioskHeaders(KioskLink $link): array
    {
        return ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'door-1'];
    }
}
