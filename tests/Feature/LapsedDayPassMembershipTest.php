<?php

namespace Tests\Feature;

use App\Http\Controllers\Pos\PosCustomersController;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Product;
use App\Models\User;
use App\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A day pass lasts the day it is bought, but nothing ever moves it to
 * expired: its status stays "active". It used to count as a running
 * membership for good, so the visitor got member prices at the till for ever
 * and staff and the till could not sell them a proper plan until someone
 * cancelled the old pass by hand.
 *
 * Selling them a plan now marks the old pass expired, so the door and the
 * kiosk go by what was just sold and not by the pass.
 */
class LapsedDayPassMembershipTest extends TestCase
{
    use RefreshDatabase;

    private const PIN = '24680';

    #[Test]
    public function a_day_pass_whose_day_has_gone_is_not_an_active_membership(): void
    {
        [$gym, $member] = $this->gymAndMember();
        $pass = $this->dayPass($gym, $member, now()->subDays(20));

        $this->assertFalse($member->hasActiveMembership());
        // The door still finds it, so it can say it has run out and offer another.
        $this->assertSame($pass->id, $member->getCurrentMembership()?->id);
    }

    #[Test]
    public function a_day_pass_bought_today_is_active(): void
    {
        [$gym, $member] = $this->gymAndMember();
        $this->dayPass($gym, $member, now());

        $this->assertTrue($member->hasActiveMembership());
    }

    #[Test]
    public function memberships_that_can_still_be_charged_or_renewed_keep_counting(): void
    {
        [$gym, $member] = $this->gymAndMember();
        // A one-off plan set to renew automatically could still be billed, so
        // selling a second membership beside it could charge them twice.
        $this->dayPass($gym, $member, now()->subDays(20), ['auto_renew' => true]);

        $this->assertTrue($member->hasActiveMembership());

        [$gym, $monthlyMember] = $this->gymAndMember();
        $monthly = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'billing_period' => 'monthly']);
        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $monthlyMember->id,
            'membership_plan_id' => $monthly->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => false,
            'start_date' => now()->subDays(40)->toDateString(),
            'end_date' => now()->subDays(10)->toDateString(),
        ]);

        // A lapsed monthly plan is renewed, not replaced: unchanged.
        $this->assertTrue($monthlyMember->hasActiveMembership());
    }

    #[Test]
    public function a_lapsed_day_pass_gets_no_member_price(): void
    {
        [$gym, $member] = $this->gymAndMember();
        $this->dayPass($gym, $member, now()->subDays(20));

        $product = Product::factory()->create([
            'gym_id' => $gym->id,
            'price' => 10.00,
            'eligible_for_member_discount' => true,
            'member_price' => 6.00,
        ]);

        $this->assertEqualsWithDelta(10.0, $product->getPriceForUser($member), 0.001);
    }

    #[Test]
    public function the_till_shows_no_member_pricing_for_a_lapsed_day_pass(): void
    {
        [$gym, $member] = $this->gymAndMember();
        $this->dayPass($gym, $member, now()->subDays(20), [], ['has_epos_discount' => true, 'epos_discount_percentage' => 10]);

        $row = $this->tillCustomerRow($member);
        $this->assertFalse($row['member_pricing']['active']);

        // The member panel says the same as the price the sale is rung at.
        $discount = $this->tillDiscountPanel($member);
        $this->assertSame(10.0, $discount['percentage']);
        $this->assertFalse($discount['applies']);
    }

    #[Test]
    public function the_till_prices_a_member_on_their_running_plan_not_a_later_lapsed_pass(): void
    {
        [$gym, $member] = $this->gymAndMember();
        $monthly = $this->runningMonthly($gym, $member, ['has_epos_discount' => true, 'epos_discount_percentage' => 5]);
        // Bought a day pass on top weeks later; its day has gone.
        $this->dayPass($gym, $member, now()->subDays(20), [], ['has_epos_discount' => true, 'epos_discount_percentage' => 10]);

        $row = $this->tillCustomerRow($member);
        $this->assertTrue($row['member_pricing']['active']);
        $this->assertSame(5.0, $row['member_pricing']['plan_discount_percentage']);

        $discount = $this->tillDiscountPanel($member);
        $this->assertSame(5.0, $discount['percentage']);
        $this->assertTrue($discount['applies']);
        $this->assertSame($monthly->id, $member->getCurrentMembership()?->id);
    }

    #[Test]
    public function staff_can_sell_a_new_plan_to_someone_whose_day_pass_has_run_out(): void
    {
        [$gym, $member] = $this->gymAndMember();
        $passDay = now()->subDays(20);
        $pass = $this->dayPass($gym, $member, $passDay);
        $monthly = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'billing_period' => 'monthly', 'price' => 40]);

        $membership = app(MembershipService::class)->createMembership($member, $monthly, [
            'start_date' => now(),
            'payment_method' => 'cash',
            'auto_renew' => false,
            'paid_via_pos' => true,
        ]);

        $this->assertSame((int) $monthly->id, (int) $membership->membership_plan_id);

        // The old pass is marked as what it already was: over, on its day.
        $pass->refresh();
        $this->assertSame(Membership::STATUS_EXPIRED, $pass->status);
        $this->assertSame($passDay->toDateString(), $pass->expired_at->toDateString());
        $this->assertSame($membership->id, $member->getCurrentMembership()?->id);
    }

    #[Test]
    public function the_till_sells_a_new_plan_to_someone_whose_day_pass_has_run_out_and_the_door_lets_them_in(): void
    {
        [$gym, $member] = $this->gymAndMember();
        $pass = $this->dayPass($gym, $member, now()->subDays(20));
        $monthly = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'billing_period' => 'monthly',
            'price' => 40,
            'has_24_7_access' => true,
        ]);

        $staff = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        $posLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => $staff->id,
        ]);

        $this->actingAs($staff);

        $this->postJson('/api/kiosk/'.$posLink->token().'/pos/transactions', [
            'customer_id' => $member->id,
            'items' => [[
                'name' => 'Membership - '.$monthly->name,
                'item_type' => 'membership',
                'membership_plan_id' => $monthly->id,
                'quantity' => 1,
                'unit_price' => 40.00,
                'tax_rate' => 0,
            ]],
            'payment_method' => 'cash',
            'amount_tendered' => 40.00,
        ], ['X-Kiosk-Secret' => (string) $posLink->secret()])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('membership_created', true);

        $sold = Membership::query()
            ->where('user_id', $member->id)
            ->where('membership_plan_id', $monthly->id)
            ->firstOrFail();
        $this->assertSame(Membership::STATUS_ACTIVE, $sold->status);
        $this->assertSame(Membership::STATUS_EXPIRED, $pass->fresh()->status);
        $this->assertSame($sold->id, $member->fresh()->getCurrentMembership()?->id);

        $this->checkInWithPin($gym)
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    #[Test]
    public function a_plan_pushed_to_the_account_beside_a_lapsed_pass_is_what_the_kiosk_asks_them_to_pay(): void
    {
        [$gym, $member] = $this->gymAndMember();
        $pass = $this->dayPass($gym, $member, now()->subDays(20));
        $monthly = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'billing_period' => 'monthly',
            'price' => 40,
            'has_24_7_access' => true,
        ]);
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);

        $this->actingAs($owner)->post(route('memberships.store'), [
            'user_id' => $member->id,
            'membership_plan_id' => $monthly->id,
            'payment_method' => 'push_account',
        ])->assertSessionHas('success');

        $pushed = Membership::query()
            ->where('user_id', $member->id)
            ->where('membership_plan_id', $monthly->id)
            ->firstOrFail();
        $this->assertSame(Membership::STATUS_PENDING, $pushed->status);
        $this->assertSame(Membership::STATUS_EXPIRED, $pass->fresh()->status);

        // Not "your day pass has run out, buy another": the monthly staff
        // sold them is what they pay for.
        $this->checkInWithPin($gym)
            ->assertStatus(400)
            ->assertJsonPath('failure_reason', 'membership_unpaid')
            ->assertJsonPath('renewal.membership.id', $pushed->id);
    }

    #[Test]
    public function a_plan_pushed_to_the_till_beside_a_lapsed_pass_sends_them_to_reception(): void
    {
        [$gym, $member] = $this->gymAndMember();
        $this->dayPass($gym, $member, now()->subDays(20));
        $monthly = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'billing_period' => 'monthly',
            'price' => 40,
            'has_24_7_access' => true,
        ]);
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);

        $this->actingAs($owner)->post(route('memberships.store'), [
            'user_id' => $member->id,
            'membership_plan_id' => $monthly->id,
            'payment_method' => 'push_till',
        ])->assertSessionHas('success');

        $this->checkInWithPin($gym)
            ->assertStatus(400)
            ->assertJsonPath('failure_reason', 'awaiting_reception_payment');
    }

    #[Test]
    public function an_unpaid_sign_up_written_beside_a_lapsed_pass_is_what_the_door_asks_for(): void
    {
        [$gym, $member] = $this->gymAndMember();
        $this->dayPass($gym, $member, now()->subDays(20));
        $monthly = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'billing_period' => 'monthly', 'has_24_7_access' => true]);
        // Written directly, as the Direct Debit checkout does, so the pass is
        // not marked expired by the sale.
        $pending = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $monthly->id,
            'status' => Membership::STATUS_PENDING,
            'start_date' => now()->subDays(25)->toDateString(),
            'end_date' => now()->addDays(5)->toDateString(),
        ]);

        $this->checkInWithPin($gym)
            ->assertStatus(400)
            ->assertJsonPath('failure_reason', 'membership_unpaid')
            ->assertJsonPath('renewal.membership.id', $pending->id);
    }

    #[Test]
    public function a_running_membership_comes_before_a_lapsed_pass_that_started_later(): void
    {
        [$gym, $member] = $this->gymAndMember();
        $monthly = $this->runningMonthly($gym, $member);
        $this->dayPass($gym, $member, now()->subDays(20));

        $this->assertSame($monthly->id, $member->getCurrentMembership()?->id);

        // The door used to pick the pass, the later start, and turn them away.
        $this->checkInWithPin($gym)
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function gymAndMember(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'lapsed-pass-'.uniqid(),
            'name' => 'Lapsed pass package',
            'description' => 'Lapsed pass package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['epos' => true, 'kiosk' => true, 'kiosk_pin' => true],
            'limits' => [],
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
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'pin_code' => User::encodePinForStorage(self::PIN),
        ]);

        return [$gym, $member];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $planAttributes
     */
    private function dayPass(Gym $gym, User $member, \DateTimeInterface $boughtOn, array $attributes = [], array $planAttributes = []): Membership
    {
        $plan = MembershipPlan::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'name' => 'Day Pass',
            'billing_period' => 'per_session',
            'commitment_type' => 'one_off',
            'price' => 8,
            'has_24_7_access' => true,
        ], $planAttributes));

        $day = \Illuminate\Support\Carbon::instance($boughtOn)->toDateString();

        return Membership::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => false,
            'start_date' => $day,
            'end_date' => $day,
            'next_billing_date' => null,
        ], $attributes));
    }

    /**
     * An automatic monthly membership that started before the day pass and
     * is still running.
     *
     * @param  array<string, mixed>  $planAttributes
     */
    private function runningMonthly(Gym $gym, User $member, array $planAttributes = []): Membership
    {
        $plan = MembershipPlan::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'name' => 'Monthly',
            'billing_period' => 'monthly',
            'has_24_7_access' => true,
        ], $planAttributes));

        return Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'start_date' => now()->subDays(60)->toDateString(),
            'end_date' => null,
            'next_billing_date' => now()->addDays(10)->toDateString(),
            'check_ins_this_period' => 0,
        ]);
    }

    private function checkInWithPin(Gym $gym): TestResponse
    {
        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        return $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/pin',
            ['pin' => self::PIN],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'lapsed-pass-'.uniqid()]
        );
    }

    /**
     * The member as the till's customer search lists them.
     *
     * @return array<string, mixed>
     */
    private function tillCustomerRow(User $member): array
    {
        $controller = app(PosCustomersController::class);
        $method = new \ReflectionMethod($controller, 'customerRow');

        return $method->invoke($controller, $member, null, null);
    }

    /**
     * The shop discount line on the till's member panel.
     *
     * @return array<string, mixed>
     */
    private function tillDiscountPanel(User $member): array
    {
        $controller = app(PosCustomersController::class);
        $method = new \ReflectionMethod($controller, 'memberDiscountPercentage');

        return $method->invoke($controller, $member->fresh());
    }
}
