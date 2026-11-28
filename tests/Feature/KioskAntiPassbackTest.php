<?php

namespace Tests\Feature;

use App\Exceptions\CheckInException;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\CheckInService;
use App\Services\TurnstileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A PIN is the one credential a member can hand to somebody else, so a second
 * entry on one while their visit is still open is how an unpaid guest gets
 * through the barrier. These pin the rule down: PIN only, a short window for
 * fumbled entries, and reception holding the only key that clears it.
 */
class KioskAntiPassbackTest extends TestCase
{
    use RefreshDatabase;

    private const PIN = '12345';

    #[Test]
    public function a_second_pin_entry_is_turned_away_while_the_member_is_still_signed_in(): void
    {
        [$gym, $member] = $this->createMemberWithMembership();

        /** @var CheckInService $service */
        $service = app(CheckInService::class);
        $service->checkInByPin($gym->id, self::PIN);

        $this->travel(CheckInService::PASSBACK_RETRY_SECONDS + 5)->seconds();

        try {
            $service->checkInByPin($gym->id, self::PIN);
            $this->fail('A repeat PIN entry should have been turned away.');
        } catch (CheckInException $e) {
            $this->assertSame('passback_denied', $e->getContext()['failure_reason'] ?? null);
            $this->assertSame((int) $member->id, $e->getUserId());
            $this->assertStringContainsString('already signed in', $e->getMessage());
        }
    }

    #[Test]
    public function a_repeat_pin_entry_inside_the_retry_window_still_goes_through(): void
    {
        [$gym] = $this->createMemberWithMembership();

        /** @var CheckInService $service */
        $service = app(CheckInService::class);
        $first = $service->checkInByPin($gym->id, self::PIN);

        $this->travel(CheckInService::PASSBACK_RETRY_SECONDS - 5)->seconds();

        $second = $service->checkInByPin($gym->id, self::PIN);

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('success', $second->status);
    }

    #[Test]
    public function a_member_held_up_at_the_check_in_has_45_seconds_to_sign_in_again(): void
    {
        [$gym] = $this->createMemberWithMembership();

        /** @var CheckInService $service */
        $service = app(CheckInService::class);
        $service->checkInByPin($gym->id, self::PIN);

        // Held up and missed the barrier: signing in again 40 seconds later works.
        $this->travel(40)->seconds();
        $this->assertSame('success', $service->checkInByPin($gym->id, self::PIN)->status);

        // Measured from the first sign-in, so 50 seconds after it is passback.
        $this->travel(10)->seconds();
        $this->expectException(CheckInException::class);
        $service->checkInByPin($gym->id, self::PIN);
    }

    #[Test]
    public function staff_can_still_sign_a_member_in_by_hand_while_their_visit_is_open(): void
    {
        [$gym, $member, $owner] = $this->createMemberWithMembership();

        /** @var CheckInService $service */
        $service = app(CheckInService::class);
        $service->checkInByPin($gym->id, self::PIN);

        $this->travel(10)->minutes();

        $manual = $service->manualCheckIn($gym->id, (int) $member->id, (int) $owner->id);

        $this->assertSame('success', $manual->status);
        $this->assertSame('manual', $manual->check_in_method);
    }

    #[Test]
    public function the_kiosk_records_the_denial_and_never_opens_the_barrier(): void
    {
        [$gym, $member] = $this->createMemberWithMembership();

        app(CheckInService::class)->checkInByPin($gym->id, self::PIN);

        $this->travel(10)->minutes();

        // The barrier is the whole point: a turned-away entry must not pulse it.
        $turnstile = Mockery::mock(TurnstileService::class);
        $turnstile->shouldNotReceive('requestUnlock');
        $this->app->instance(TurnstileService::class, $turnstile);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/pin',
            ['pin' => self::PIN],
            [
                'X-Kiosk-Secret' => (string) $link->secret(),
                'X-Terminal-Id' => 'front-kiosk-1',
            ],
        );

        $response->assertStatus(403)->assertJson([
            'success' => false,
            'failure_reason' => 'passback_denied',
        ]);

        $denial = CheckIn::forGym($gym->id)->failed()->byMember($member->id)->latest('id')->first();

        $this->assertNotNull($denial, 'The turned-away entry should be recorded for the desk to see.');
        $this->assertSame('passback_denied', $denial->failure_reason);
        $this->assertTrue($denial->isPassbackDenied());
    }

    #[Test]
    public function the_monitoring_station_badges_the_denial_and_lists_it_for_the_desk(): void
    {
        [$gym, $member, $owner] = $this->createMemberWithMembership();

        app(CheckInService::class)->checkInByPin($gym->id, self::PIN);

        $this->travel(10)->minutes();
        $this->denyAtKiosk($gym);

        $data = $this->actingAs($owner)
            ->getJson('/dashboard/monitoring/feed')
            ->assertOk()
            ->json('data');

        $this->assertSame('passback', $data['entries'][0]['outcome']);
        $this->assertSame('Already signed in — entry denied', $data['entries'][0]['failure_reason']);

        $row = collect($data['attention'])->firstWhere('kind', 'passback');

        $this->assertNotNull($row, 'The desk needs the denial on the attention list to clear it.');
        $this->assertSame((int) $member->id, $row['member_id']);
        $this->assertSame('Already signed in — entry denied', $row['title']);
    }

    #[Test]
    public function the_attention_row_clears_once_the_member_is_signed_out(): void
    {
        [$gym, $member, $owner] = $this->createMemberWithMembership();

        app(CheckInService::class)->checkInByPin($gym->id, self::PIN);
        $this->travel(10)->minutes();
        $this->denyAtKiosk($gym);

        $this->actingAs($owner)
            ->postJson('/dashboard/monitoring/members/'.$member->id.'/reset-presence')
            ->assertOk();

        $attention = $this->actingAs($owner)
            ->getJson('/dashboard/monitoring/feed')
            ->assertOk()
            ->json('data.attention');

        $this->assertNull(collect($attention)->firstWhere('kind', 'passback'));
    }

    #[Test]
    public function resetting_a_member_signs_them_out_and_lets_them_back_in(): void
    {
        [$gym, $member, $owner] = $this->createMemberWithMembership();

        /** @var CheckInService $service */
        $service = app(CheckInService::class);
        $open = $service->checkInByPin($gym->id, self::PIN);

        $this->travel(10)->minutes();

        $this->actingAs($owner)
            ->postJson('/dashboard/monitoring/members/'.$member->id.'/reset-presence')
            ->assertOk()
            ->assertJson(['success' => true, 'data' => ['visits_closed' => 1]]);

        $open->refresh();
        $this->assertNotNull($open->checked_out_at);
        $this->assertSame(10, (int) $open->duration_minutes);

        // With the visit closed the block is gone: they can sign in again.
        $again = $service->checkInByPin($gym->id, self::PIN);
        $this->assertSame('success', $again->status);
    }

    #[Test]
    public function the_reset_is_scoped_to_the_staff_gym(): void
    {
        [, , $owner] = $this->createMemberWithMembership();
        [, $otherMember] = $this->createMemberWithMembership('54321');

        $this->actingAs($owner)
            ->postJson('/dashboard/monitoring/members/'.$otherMember->id.'/reset-presence')
            ->assertNotFound();
    }

    /** Drive a real turned-away PIN entry through the kiosk endpoint. */
    private function denyAtKiosk(Gym $gym): void
    {
        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/pin',
            ['pin' => self::PIN],
            [
                'X-Kiosk-Secret' => (string) $link->secret(),
                'X-Terminal-Id' => 'front-kiosk-1',
            ],
        )->assertStatus(403);
    }

    /**
     * @return array{0: Gym, 1: User, 2: User}
     */
    private function createMemberWithMembership(string $pin = self::PIN): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Anti-passback package',
            'description' => 'Anti-passback package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
            ],
            'limits' => ['kiosk_licenses' => 1],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin'],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'pin_code' => $pin,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'visit_limit_per_period' => null,
            'access_hours' => null,
            'has_24_7_access' => false,
        ]);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => now()->subDays(5)->toDateString(),
            'next_billing_date' => now()->addMonthNoOverflow()->toDateString(),
            'check_ins_this_period' => 0,
        ]);

        return [$gym, $member, $owner];
    }
}
