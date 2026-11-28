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
use App\Services\TenantContext;
use App\Support\Settings\GymAccessRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The limits on guessing PINs and card numbers at the sign-in and sign-out
 * kiosks, which visit a sign-out closes, and the visit date the Reach
 * segments read.
 */
class KioskGuessLimitsAndVisitFixesTest extends TestCase
{
    use RefreshDatabase;

    private const PIN = '24681';

    private const OTHER_PIN = '13579';

    // ---- Sign-out PIN (R10) -------------------------------------------------

    #[Test]
    public function the_sign_out_pin_locks_a_tablet_after_the_gyms_wrong_pin_limit(): void
    {
        [$gym, $member] = $this->gymWithMember();
        $link = $this->link($gym, KioskLink::TYPE_CHECK_OUT);
        app(CheckInService::class)->checkInByPin($gym->id, self::PIN);
        $max = GymAccessRules::pinMaxAttempts($gym);

        for ($i = 0; $i < $max; $i++) {
            $this->postJson($this->url($link, 'check-out/pin'), ['pin' => sprintf('9%04d', $i)], $this->headers($link, 'exit-1'))
                ->assertStatus(400);
        }

        // Locked: even the right PIN is refused and nobody is signed out.
        $this->postJson($this->url($link, 'check-out/pin'), ['pin' => self::PIN], $this->headers($link, 'exit-1'))
            ->assertStatus(429);

        $this->assertTrue(
            CheckIn::forGym($gym->id)->byMember($member->id)->successful()->whereNull('checked_out_at')->exists(),
            'a locked sign-out tablet still signed the member out'
        );
    }

    #[Test]
    public function a_new_terminal_header_on_every_request_does_not_get_around_the_sign_out_pin_limit(): void
    {
        [$gym] = $this->gymWithMember();
        $link = $this->link($gym, KioskLink::TYPE_CHECK_OUT);
        $allowance = GymAccessRules::pinMaxAttempts($gym) * 5;

        for ($i = 0; $i < $allowance; $i++) {
            $status = $this->postJson($this->url($link, 'check-out/pin'), ['pin' => sprintf('9%04d', $i)], $this->headers($link, 'rotating-'.$i))
                ->getStatusCode();
            $this->assertSame(400, $status, "Locked out early, on attempt {$i}.");
        }

        $this->postJson($this->url($link, 'check-out/pin'), ['pin' => self::PIN], $this->headers($link, 'yet-another'))
            ->assertStatus(429);
    }

    #[Test]
    public function wrong_and_locked_out_sign_out_pins_leave_a_login_attempt_trail(): void
    {
        [$gym] = $this->gymWithMember();
        $link = $this->link($gym, KioskLink::TYPE_CHECK_OUT);
        $max = GymAccessRules::pinMaxAttempts($gym);

        for ($i = 0; $i < $max; $i++) {
            $this->postJson($this->url($link, 'check-out/pin'), ['pin' => sprintf('9%04d', $i)], $this->headers($link, 'exit-1'))
                ->assertStatus(400);
        }
        $this->postJson($this->url($link, 'check-out/pin'), ['pin' => self::PIN], $this->headers($link, 'exit-1'))
            ->assertStatus(429);

        $attempts = DB::table('login_attempts')->where('gym_id', $gym->id)->where('status', 'failed');
        $this->assertSame($max, (clone $attempts)->where('failure_reason', 'Invalid PIN at sign-out.')->count());
        $this->assertSame(1, (clone $attempts)->where('failure_reason', 'rate_limited')->count());
    }

    // ---- Card numbers (R11) -------------------------------------------------

    #[Test]
    public function the_link_wide_card_tap_limit_is_logged_once_when_it_trips(): void
    {
        [$gym, $member] = $this->gymWithMember();
        $link = $this->link($gym, KioskLink::TYPE_CHECK_OUT);

        // A busy minute across every reader on the link.
        $linkKey = "kiosk_checkin_link:{$gym->id}:rfid-tap:{$link->id}";
        for ($i = 0; $i < 60; $i++) {
            RateLimiter::hit($linkKey, 60);
        }

        Log::spy();

        foreach (['door-1', 'door-2'] as $tablet) {
            $this->postJson($this->url($link, 'check-out/rfid'), ['card_id' => (string) $member->member_number], $this->headers($link, $tablet))
                ->assertStatus(429);
        }

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => str_contains((string) $message, 'card tap limit reached')
                && ($context['kiosk_link_id'] ?? null) === (int) $link->id)
            ->once();
    }

    #[Test]
    public function a_new_terminal_header_does_not_get_around_the_card_limit_at_sign_in(): void
    {
        [$gym] = $this->gymWithMember();
        $link = $this->link($gym, KioskLink::TYPE_CHECK_IN);
        $allowance = GymAccessRules::pinMaxAttempts($gym) * 5;

        for ($i = 0; $i < $allowance; $i++) {
            $status = $this->postJson($this->url($link, 'check-in/rfid'), ['card_id' => 'NOPE-'.$i], $this->headers($link, 'rotating-'.$i))
                ->getStatusCode();
            $this->assertNotSame(429, $status, "Locked out early, on attempt {$i}.");
        }

        $this->postJson($this->url($link, 'check-in/rfid'), ['card_id' => 'NOPE-last'], $this->headers($link, 'yet-another'))
            ->assertStatus(429);
    }

    #[Test]
    public function a_new_terminal_header_does_not_get_around_the_card_limit_at_sign_out(): void
    {
        [$gym] = $this->gymWithMember();
        $link = $this->link($gym, KioskLink::TYPE_CHECK_OUT);
        $allowance = GymAccessRules::pinMaxAttempts($gym) * 5;

        for ($i = 0; $i < $allowance; $i++) {
            $status = $this->postJson($this->url($link, 'check-out/rfid'), ['card_id' => 'NOPE-'.$i], $this->headers($link, 'rotating-'.$i))
                ->getStatusCode();
            $this->assertSame(400, $status, "Locked out early, on attempt {$i}.");
        }

        $this->postJson($this->url($link, 'check-out/rfid'), ['card_id' => 'NOPE-last'], $this->headers($link, 'yet-another'))
            ->assertStatus(429);
    }

    #[Test]
    public function a_sweep_of_real_member_numbers_with_new_terminal_headers_is_stopped_at_sign_out(): void
    {
        [$gym, $member] = $this->gymWithMember();
        $link = $this->link($gym, KioskLink::TYPE_CHECK_OUT);
        $blocked = false;

        // Far more than one link could honestly see in a minute. Each request
        // uses a card that resolves, so only the per-card budget applies.
        for ($i = 0; $i < 200; $i++) {
            $status = $this->postJson($this->url($link, 'check-out/rfid'), ['card_id' => (string) $member->member_number], $this->headers($link, 'sweep-'.$i))
                ->getStatusCode();

            if ($status === 429) {
                $blocked = true;
                break;
            }
        }

        $this->assertTrue($blocked, 'A sweep of member numbers was never rate limited.');
    }

    #[Test]
    public function a_lapsed_members_card_does_not_lock_the_tablet_for_everyone_else(): void
    {
        [$gym, $member] = $this->gymWithMember();
        $lapsed = $this->memberWithMembership($gym, self::OTHER_PIN, Membership::STATUS_EXPIRED);
        $link = $this->link($gym, KioskLink::TYPE_CHECK_IN);
        $max = GymAccessRules::pinMaxAttempts($gym);

        // The lapsed member taps again and again. The card is theirs; that is
        // not somebody guessing card numbers.
        for ($i = 0; $i <= $max; $i++) {
            $status = $this->postJson($this->url($link, 'check-in/rfid'), ['card_id' => (string) $lapsed->member_number], $this->headers($link, 'door-1'))
                ->getStatusCode();
            $this->assertNotSame(429, $status, "The lapsed member's own card was counted as a guess on tap {$i}.");
        }

        $this->postJson($this->url($link, 'check-in/rfid'), ['card_id' => (string) $member->member_number], $this->headers($link, 'door-1'))
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    // ---- Correct PINs refused for another reason (R13) ----------------------

    #[Test]
    public function correct_pins_turned_away_at_the_door_do_not_lock_the_link(): void
    {
        [$gym] = $this->gymWithMember();
        $this->memberWithMembership($gym, self::OTHER_PIN);
        $link = $this->link($gym, KioskLink::TYPE_CHECK_IN);
        $max = GymAccessRules::pinMaxAttempts($gym);

        // Signed in, then trying again later: turned away as already inside.
        $this->postJson($this->url($link, 'check-in/pin'), ['pin' => self::PIN], $this->headers($link, 'tablet-a'))->assertOk();
        $this->travel(2)->minutes();

        foreach (['a', 'b', 'c', 'd', 'e'] as $tablet) {
            for ($i = 0; $i < $max; $i++) {
                $this->postJson($this->url($link, 'check-in/pin'), ['pin' => self::PIN], $this->headers($link, 'tablet-'.$tablet))
                    ->assertStatus(403)
                    ->assertJsonPath('failure_reason', 'passback_denied');
            }
        }

        // A member in good standing, on a tablet that saw all of that and on
        // one that saw none of it, still gets in.
        $this->postJson($this->url($link, 'check-in/pin'), ['pin' => self::OTHER_PIN], $this->headers($link, 'tablet-a'))
            ->assertOk();
        $this->travel(1)->seconds();
        $this->postJson($this->url($link, 'check-in/pin'), ['pin' => self::OTHER_PIN], $this->headers($link, 'fresh-tablet'))
            ->assertOk();
    }

    #[Test]
    public function unknown_pins_still_count_against_the_tablet(): void
    {
        [$gym] = $this->gymWithMember();
        $link = $this->link($gym, KioskLink::TYPE_CHECK_IN);
        $max = GymAccessRules::pinMaxAttempts($gym);

        for ($i = 0; $i < $max; $i++) {
            $this->postJson($this->url($link, 'check-in/pin'), ['pin' => '99999'], $this->headers($link, 'tablet-x'));
        }

        $this->postJson($this->url($link, 'check-in/pin'), ['pin' => self::PIN], $this->headers($link, 'tablet-x'))
            ->assertStatus(429);
    }

    // ---- Which visit a sign-out closes (R15) --------------------------------

    #[Test]
    public function a_visit_left_open_weeks_ago_is_not_closed_as_an_eight_week_visit(): void
    {
        [$gym, $member] = $this->gymWithMember();
        $link = $this->link($gym, KioskLink::TYPE_CHECK_OUT);
        $stale = $this->openVisit($gym, $member, now()->subDays(55));

        $this->postJson($this->url($link, 'check-out/pin'), ['pin' => self::PIN], $this->headers($link, 'exit-1'))
            ->assertStatus(404)
            ->assertJsonPath('success', false);

        $stale->refresh();
        $this->assertNull($stale->checked_out_at);
        $this->assertNull($stale->duration_minutes);
    }

    #[Test]
    public function signing_out_closes_a_repeat_visit_but_leaves_old_open_visits_alone(): void
    {
        [$gym, $member] = $this->gymWithMember();
        $link = $this->link($gym, KioskLink::TYPE_CHECK_OUT);
        $weeksOld = $this->openVisit($gym, $member, now()->subDays(55)->startOfMinute());
        $yesterday = $this->openVisit($gym, $member, now()->subDay()->startOfMinute());
        $repeat = $this->openVisit($gym, $member, now()->subHours(2));
        $today = $this->openVisit($gym, $member, now()->subHour());

        $this->postJson($this->url($link, 'check-out/pin'), ['pin' => self::PIN], $this->headers($link, 'exit-1'))
            ->assertOk();

        // Both visits from the last few hours are closed with their real length.
        $today->refresh();
        $this->assertNotNull($today->checked_out_at);
        $this->assertSame(60, (int) $today->duration_minutes);

        $repeat->refresh();
        $this->assertNotNull($repeat->checked_out_at, 'the repeat visit was left open');
        $this->assertSame(120, (int) $repeat->duration_minutes);

        // Older ones stay as they were. Closing them gave each a made-up
        // twelve hours that the visit-length figures counted as real.
        foreach (['weeks old' => $weeksOld, 'yesterday' => $yesterday] as $label => $old) {
            $old->refresh();
            $this->assertNull($old->checked_out_at, "the {$label} visit was closed by somebody else's sign-out");
            $this->assertNull($old->duration_minutes);
        }
    }

    #[Test]
    public function the_stale_visit_tidy_up_marks_visits_left_open_with_no_length(): void
    {
        [$gym, $member] = $this->gymWithMember();
        $stale = $this->openVisit($gym, $member, now()->subDays(2));
        $current = $this->openVisit($gym, $member, now()->subHour());

        $this->assertSame(1, app(CheckInService::class)->autoCheckOutStaleCheckIns($gym->id));

        $stale->refresh();
        $this->assertNotNull($stale->checked_out_at);
        $this->assertNull($stale->duration_minutes, 'a made-up length would count in the average visit');
        $this->assertSame(CheckInService::CHECKOUT_SOURCE_LEFT_OPEN, $stale->checkout_source);

        $this->assertNull($current->fresh()->checked_out_at);
    }

    #[Test]
    public function the_repair_reopens_old_visits_a_sign_out_closed_as_twelve_hour_visits(): void
    {
        [$gym, $member] = $this->gymWithMember();
        $cap = CheckIn::PRESENCE_HOURS;

        $swept = $this->closedVisit($gym, $member, now()->subDays(3)->startOfMinute(), $cap * 3600);
        // Signed out by the member after twelve hours and a few seconds.
        $real = $this->closedVisit($gym, $member, now()->subDays(4)->startOfMinute(), $cap * 3600 + 20);
        // Already marked as closed for them: not ours to reopen.
        $marked = $this->closedVisit($gym, $member, now()->subDays(5)->startOfMinute(), $cap * 3600, CheckInService::CHECKOUT_SOURCE_LEFT_OPEN);
        // Last touched before the sweep existed.
        $older = $this->closedVisit($gym, $member, now()->subDays(40)->startOfMinute(), $cap * 3600);
        DB::table('check_ins')->where('id', $older->id)->update(['updated_at' => '2026-09-01 00:00:00']);

        $migration = require base_path('database/migrations/2026_09_27_090000_reopen_old_visits_closed_by_sign_out.php');
        $migration->up();

        $swept->refresh();
        $this->assertNull($swept->checked_out_at);
        $this->assertNull($swept->duration_minutes);

        foreach (['real' => $real, 'marked' => $marked, 'older' => $older] as $label => $visit) {
            $visit->refresh();
            $this->assertNotNull($visit->checked_out_at, "the {$label} visit was reopened");
            $this->assertSame($cap * 60, (int) $visit->duration_minutes);
        }

        // Safe to run again by hand.
        $this->artisan('check-ins:repair')->assertSuccessful();
        $this->assertNull($swept->fresh()->checked_out_at);
        $this->assertNotNull($real->fresh()->checked_out_at);
    }

    // ---- The member's last visit (R34) --------------------------------------

    #[Test]
    public function a_kiosk_sign_in_records_the_members_last_visit(): void
    {
        [$gym, $member] = $this->gymWithMember();
        $this->assertNull($member->fresh()->last_check_in_at);

        $link = $this->link($gym, KioskLink::TYPE_CHECK_IN);
        $this->postJson($this->url($link, 'check-in/pin'), ['pin' => self::PIN], $this->headers($link, 'tablet-a'))->assertOk();

        $this->assertNotNull($member->fresh()->last_check_in_at);
        $this->assertTrue($member->fresh()->last_check_in_at->greaterThan(now()->subMinute()));
    }

    #[Test]
    public function the_backfill_sets_the_last_visit_from_the_members_sign_ins(): void
    {
        [$gym, $member] = $this->gymWithMember();
        $never = $this->memberWithMembership($gym, self::OTHER_PIN);
        $this->openVisit($gym, $member, now()->subDays(3)->startOfMinute());
        $latest = now()->subDay()->startOfMinute();
        $this->openVisit($gym, $member, $latest);
        // A refused attempt is not a visit.
        CheckIn::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_method' => 'pin',
            'status' => 'failed',
            'failure_reason' => 'membership_overdue',
            'checked_in_at' => now(),
            'is_valid' => false,
        ]);

        $migration = require base_path('database/migrations/2026_09_26_140000_backfill_users_last_check_in_at.php');
        $migration->up();

        $this->assertSame($latest->toDateTimeString(), $member->fresh()->last_check_in_at?->toDateTimeString());
        $this->assertNull($never->fresh()->last_check_in_at);

        // Running it again changes nothing, and never moves a date backwards.
        $newer = now()->startOfMinute();
        User::query()->whereKey($member->id)->update(['last_check_in_at' => $newer]);
        $migration->up();
        $this->assertSame($newer->toDateTimeString(), $member->fresh()->last_check_in_at?->toDateTimeString());
    }

    // ---- Photo check after a card sign-in -----------------------------------

    #[Test]
    public function a_short_email_is_masked_with_as_many_stars_as_letters_asked_for(): void
    {
        [$gym] = $this->gymWithMember();
        $member = $this->memberWithMembership($gym, self::OTHER_PIN, Membership::STATUS_ACTIVE, [
            'phone' => null,
            'email' => 'jo@example.com',
            'photo_path' => null,
        ]);
        $link = $this->link($gym, KioskLink::TYPE_CHECK_IN);

        $this->postJson($this->url($link, 'check-in/rfid'), ['card_id' => (string) $member->member_number], $this->headers($link, 'door-1'))
            ->assertOk()
            ->assertJsonPath('member.verification.challenge.method', 'email_chars')
            ->assertJsonPath('member.verification.challenge.required_length', 2)
            ->assertJsonPath('member.verification.challenge.masked_value', '**@example.com');
    }

    #[Test]
    public function a_partner_gym_in_a_shared_network_gives_no_fresh_photo_check_guesses(): void
    {
        Storage::fake('local');

        $package = $this->kioskPackage();
        // Straight to the table: creating the model also names a separate
        // network database, which the test database does not have.
        $networkId = DB::table('gym_networks')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Shared network',
            'share_dataset' => true,
            'gym_package_id' => $package->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $home = $this->kioskGym($package, ['gym_network_id' => $networkId]);
        $partner = $this->kioskGym($package, ['gym_network_id' => $networkId]);
        $member = $this->memberWithMembership($home, self::PIN, Membership::STATUS_ACTIVE, [
            'phone' => '+447700900456',
            'photo_path' => null,
        ]);

        $homeLink = $this->link($home, KioskLink::TYPE_CHECK_IN);
        $partnerLink = $this->link($partner, KioskLink::TYPE_CHECK_IN);
        $homeVisit = $this->openVisit($home, $member, now()->subMinute(), 'rfid');
        $partnerVisit = $this->openVisit($partner, $member, now()->subMinute(), 'rfid');

        foreach (['0000', '0001', '0002', '0003', '0004'] as $guess) {
            $this->postJson($this->url($homeLink, 'check-in/member-profile-photo'), [
                'check_in_id' => $homeVisit->id,
                'member_id' => $member->id,
                'phone_last4' => $guess,
                'photo_data' => 'data:image/jpeg;base64,'.base64_encode('stranger-face'),
            ], $this->headers($homeLink, 'door-1'))->assertStatus(422);
        }

        // Start the next request where a real one on another tablet would.
        TenantContext::clearCurrentGym();

        // The partner gym does not hand out a fresh set of guesses. Today the
        // partner kiosk cannot load another gym's member at all (members are
        // scoped to the gym in use), and the count is kept against the
        // member's own gym, so either way the right answer does not get
        // through after five wrong ones.
        $status = $this->postJson($this->url($partnerLink, 'check-in/member-profile-photo'), [
            'check_in_id' => $partnerVisit->id,
            'member_id' => $member->id,
            'phone_last4' => '0456',
            'photo_data' => 'data:image/jpeg;base64,'.base64_encode('stranger-face'),
        ], $this->headers($partnerLink, 'door-2'))->getStatusCode();

        $this->assertContains($status, [404, 429]);
        $this->assertNull($member->fresh()->photo_path);

        // And at the member's own gym, the limit holds for the right answer.
        TenantContext::clearCurrentGym();
        $this->postJson($this->url($homeLink, 'check-in/member-profile-photo'), [
            'check_in_id' => $homeVisit->id,
            'member_id' => $member->id,
            'phone_last4' => '0456',
            'photo_data' => 'data:image/jpeg;base64,'.base64_encode('stranger-face'),
        ], $this->headers($homeLink, 'door-3'))->assertStatus(429);
    }

    // ---- Fixtures -----------------------------------------------------------

    /**
     * @return array{0: Gym, 1: User}
     */
    private function gymWithMember(): array
    {
        $gym = $this->kioskGym($this->kioskPackage());

        return [$gym, $this->memberWithMembership($gym, self::PIN)];
    }

    private function kioskPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Guess limits package',
            'description' => 'Guess limits package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_rfid' => true,
            ],
            'limits' => [],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function kioskGym(GymPackage $package, array $attributes = []): Gym
    {
        return Gym::factory()->create(array_merge([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'rfid'],
            ],
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function memberWithMembership(Gym $gym, string $pin, string $status = Membership::STATUS_ACTIVE, array $attributes = []): User
    {
        $member = User::factory()->member()->create(array_merge([
            'gym_id' => $gym->id,
            'is_active' => true,
            'pin_code' => User::encodePinForStorage($pin),
            'member_number' => 'M-'.strtoupper(Str::random(8)),
            'last_check_in_at' => null,
        ], $attributes));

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
            'status' => $status,
            'start_date' => now()->subDays(5)->toDateString(),
            'next_billing_date' => now()->addDays(20)->toDateString(),
            'check_ins_this_period' => 0,
        ]);

        return $member->fresh();
    }

    private function link(Gym $gym, string $type): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => $type,
        ]);
    }

    private function openVisit(Gym $gym, User $member, \DateTimeInterface $at, string $method = 'pin'): CheckIn
    {
        return CheckIn::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_method' => $method,
            'status' => 'success',
            'is_valid' => true,
            'validation_status' => 'valid',
            'checked_in_at' => $at,
        ]);
    }

    private function closedVisit(Gym $gym, User $member, \DateTimeInterface $at, int $lengthSeconds, ?string $source = null): CheckIn
    {
        $in = \Illuminate\Support\Carbon::instance($at);

        return CheckIn::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_method' => 'pin',
            'status' => 'success',
            'is_valid' => true,
            'validation_status' => 'valid',
            'checked_in_at' => $in,
            'checked_out_at' => $in->copy()->addSeconds($lengthSeconds),
            'duration_minutes' => CheckIn::PRESENCE_HOURS * 60,
            'checkout_source' => $source,
        ]);
    }

    private function url(KioskLink $link, string $path): string
    {
        return '/api/kiosk/'.$link->token().'/'.$path;
    }

    /**
     * @return array<string, string>
     */
    private function headers(KioskLink $link, string $terminal): array
    {
        return ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => $terminal];
    }
}
