<?php

namespace Tests\Feature;

use App\Events\MembershipCreated;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Somebody joins with "pay at reception" (or staff push a plan to their
 * account) and pays for it days later at the sign-in kiosk. The period they
 * pay for starts on the day they pay, as it does at the till, and is one
 * period of the plan they paid for. It used to keep the sign-up dates, so
 * every day in between was lost and an automatic membership was charged
 * again on the old date.
 */
class KioskUnpaidMembershipPaidLaterTest extends TestCase
{
    use RefreshDatabase;

    protected FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.secret' => 'sk_test_kiosk_paid_later',
            'services.stripe_accounts.application_fee_percent' => 0,
            'services.stripe_accounts.application_fee_fixed_minor' => 0,
        ]);

        $this->stripe = FakeStripeHttpClient::install();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_pending_membership_paid_at_the_kiosk_starts_on_the_day_it_is_paid(): void
    {
        $gym = $this->createGym();
        $plan = $this->createPlan($gym);
        $signedUp = now()->subDays(19)->startOfDay();
        $membership = $this->createUnpaidMembership($gym, $plan, [
            'status' => Membership::STATUS_PENDING,
            'start_date' => $signedUp->toDateString(),
            'end_date' => $signedUp->copy()->addDays(30)->toDateString(),
            'next_billing_date' => null,
            'auto_renew' => false,
        ]);
        $link = $this->createCheckInLink($gym);

        $this->payAtKiosk($gym, $link, $membership, $plan, 'cs_paid_later_pending')
            ->assertOk()
            ->assertJsonPath('outcome', 'activated');

        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertSame(now()->toDateString(), $membership->start_date->toDateString());
        // The full 30 days they paid for, counted from today.
        $this->assertSame(now()->addDays(30)->toDateString(), $membership->end_date->toDateString());
    }

    #[Test]
    public function an_unpaid_automatic_membership_is_next_charged_a_period_after_it_is_paid(): void
    {
        $gym = $this->createGym();
        $plan = $this->createPlan($gym);
        $signedUp = now()->subDays(19)->startOfDay();
        $membership = $this->createUnpaidMembership($gym, $plan, [
            'status' => Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
            'start_date' => $signedUp->toDateString(),
            'end_date' => null,
            'next_billing_date' => $signedUp->copy()->addMonthNoOverflow()->toDateString(),
            'auto_renew' => true,
            'renewal_preference_source' => 'staff',
        ]);
        $link = $this->createCheckInLink($gym);

        $this->payAtKiosk($gym, $link, $membership, $plan, 'cs_paid_later_awaiting')
            ->assertOk()
            ->assertJsonPath('outcome', 'activated');

        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertNotNull($membership->activated_at);
        $this->assertSame(now()->toDateString(), $membership->start_date->toDateString());
        // Not charged again 11 days after paying for a whole period: a month
        // from the day it was paid.
        $this->assertSame(now()->startOfDay()->addMonthNoOverflow()->toDateString(), $membership->next_billing_date->toDateString());
    }

    #[Test]
    public function paying_for_a_cheaper_plan_than_the_one_signed_up_for_gives_that_plans_period(): void
    {
        $gym = $this->createGym();
        $annual = $this->createPlan($gym, ['name' => 'Annual', 'billing_period' => 'yearly', 'price' => 300.00]);
        $weekly = $this->createPlan($gym, ['name' => 'Weekly', 'billing_period' => 'weekly', 'price' => 12.00]);
        $signedUp = now()->subDays(10)->startOfDay();
        $membership = $this->createUnpaidMembership($gym, $annual, [
            'status' => Membership::STATUS_PENDING,
            'start_date' => $signedUp->toDateString(),
            'end_date' => $signedUp->copy()->addDays(365)->toDateString(),
            'next_billing_date' => $signedUp->copy()->addYear()->toDateString(),
            'auto_renew' => false,
            'price_paid' => 300.00,
        ]);
        $link = $this->createCheckInLink($gym);

        $this->payAtKiosk($gym, $link, $membership, $weekly, 'cs_paid_later_downgrade')
            ->assertOk()
            ->assertJsonPath('outcome', 'activated');

        $membership->refresh();
        $this->assertSame((int) $weekly->id, (int) $membership->membership_plan_id);
        $this->assertSame(now()->toDateString(), $membership->start_date->toDateString());
        // A week, which is what was paid for. Copying the sign-up dates gave
        // the member a year for the price of a week.
        $this->assertSame(now()->addDays(7)->toDateString(), $membership->end_date->toDateString());
    }

    #[Test]
    public function paying_the_annual_price_for_a_weekly_sign_up_gives_a_year(): void
    {
        $gym = $this->createGym();
        $weekly = $this->createPlan($gym, ['name' => 'Weekly', 'billing_period' => 'weekly', 'price' => 12.00]);
        $annual = $this->createPlan($gym, ['name' => 'Annual', 'billing_period' => 'yearly', 'price' => 300.00]);
        $signedUp = now()->subDays(3)->startOfDay();
        $membership = $this->createUnpaidMembership($gym, $weekly, [
            'status' => Membership::STATUS_PENDING,
            'start_date' => $signedUp->toDateString(),
            'end_date' => $signedUp->copy()->addDays(7)->toDateString(),
            'next_billing_date' => $signedUp->copy()->addWeek()->toDateString(),
            'auto_renew' => false,
            'price_paid' => 12.00,
        ]);
        $link = $this->createCheckInLink($gym);

        $this->payAtKiosk($gym, $link, $membership, $annual, 'cs_paid_later_upgrade')
            ->assertOk()
            ->assertJsonPath('outcome', 'activated');

        $membership->refresh();
        $this->assertSame((int) $annual->id, (int) $membership->membership_plan_id);
        $this->assertSame(now()->toDateString(), $membership->start_date->toDateString());
        $this->assertSame(now()->addDays(365)->toDateString(), $membership->end_date->toDateString());
    }

    #[Test]
    public function the_till_gives_the_period_of_the_plan_paid_for_when_a_pushed_plan_is_switched(): void
    {
        $gym = $this->createGym();
        $annual = $this->createPlan($gym, ['name' => 'Annual', 'billing_period' => 'yearly', 'price' => 300.00]);
        $weekly = $this->createPlan($gym, ['name' => 'Weekly', 'billing_period' => 'weekly', 'price' => 12.00]);
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $posLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => $owner->id,
        ]);

        // Staff push the annual plan to the till; the member pays for a week.
        $this->actingAs($owner)->post(route('memberships.store'), [
            'user_id' => $member->id,
            'membership_plan_id' => $annual->id,
            'payment_method' => 'push_till',
        ]);

        $membership = Membership::query()->where('user_id', $member->id)->latest('id')->firstOrFail();
        $recall = \App\Models\Transaction::query()->where('membership_id', $membership->id)->firstOrFail();

        $this->postJson('/api/kiosk/'.$posLink->token().'/pos/transactions', [
            'recall_transaction_id' => $recall->id,
            'items' => [[
                'name' => 'Membership - Weekly',
                'item_type' => 'membership',
                'membership_plan_id' => $weekly->id,
                'quantity' => 1,
                'unit_price' => 12.00,
                'tax_rate' => 0,
            ]],
            'payment_method' => 'cash',
            'amount_tendered' => 12.00,
        ], ['X-Kiosk-Secret' => (string) $posLink->secret()])
            ->assertOk()
            ->assertJsonPath('success', true);

        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertSame((int) $weekly->id, (int) $membership->membership_plan_id);
        $this->assertSame(now()->toDateString(), $membership->start_date->toDateString());
        // A week, not the year the annual sign-up said.
        $this->assertSame(now()->addDays(7)->toDateString(), $membership->end_date->toDateString());
    }

    #[Test]
    public function a_first_payment_at_the_kiosk_tells_the_new_member_listeners(): void
    {
        Event::fake([MembershipCreated::class]);

        $gym = $this->createGym();
        $plan = $this->createPlan($gym);
        // Joined with pay at reception: nothing was raised when it was made.
        $membership = $this->createUnpaidMembership($gym, $plan, [
            'status' => Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
            'start_date' => now()->subDays(3)->toDateString(),
            'end_date' => now()->addDays(27)->toDateString(),
            'next_billing_date' => null,
            'auto_renew' => false,
        ]);
        $link = $this->createCheckInLink($gym);

        $this->payAtKiosk($gym, $link, $membership, $plan, 'cs_paid_later_welcome')
            ->assertOk()
            ->assertJsonPath('outcome', 'activated');

        // The Reach welcome email and the staff new-member alert both hang
        // off this event.
        Event::assertDispatchedTimes(MembershipCreated::class, 1);
        Event::assertDispatched(
            MembershipCreated::class,
            fn (MembershipCreated $event): bool => (int) $event->membership->id === (int) $membership->id
                && $event->fromImport === false
        );
    }

    #[Test]
    public function a_renewal_paid_at_the_kiosk_does_not_welcome_the_member_again(): void
    {
        Event::fake([MembershipCreated::class]);

        $gym = $this->createGym();
        $plan = $this->createPlan($gym);
        $joined = now()->subDays(65)->startOfDay();
        $membership = $this->createUnpaidMembership($gym, $plan, [
            'status' => Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
            'start_date' => $joined->toDateString(),
            'end_date' => now()->subDays(5)->toDateString(),
            'next_billing_date' => null,
            'auto_renew' => false,
            'activated_at' => $joined->copy(),
            'last_payment_date' => now()->subDays(35),
        ]);
        $link = $this->createCheckInLink($gym);

        $this->payAtKiosk($gym, $link, $membership, $plan, 'cs_paid_later_no_welcome')
            ->assertOk()
            ->assertJsonPath('outcome', 'renewed');

        Event::assertNotDispatched(MembershipCreated::class);
    }

    #[Test]
    public function a_plan_pushed_to_the_till_tells_the_new_member_listeners_once_it_is_paid(): void
    {
        Event::fake([MembershipCreated::class]);

        $gym = $this->createGym();
        $plan = $this->createPlan($gym);
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $posLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => $owner->id,
        ]);

        $this->actingAs($owner)->post(route('memberships.store'), [
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'payment_method' => 'push_till',
        ]);

        $membership = Membership::query()->where('user_id', $member->id)->latest('id')->firstOrFail();
        $recall = \App\Models\Transaction::query()->where('membership_id', $membership->id)->firstOrFail();

        // Nobody is welcomed for a plan that has not been paid for.
        Event::assertNotDispatched(MembershipCreated::class);

        $this->postJson('/api/kiosk/'.$posLink->token().'/pos/transactions', [
            'recall_transaction_id' => $recall->id,
            'items' => [[
                'name' => 'Membership - '.$plan->name,
                'item_type' => 'membership',
                'membership_plan_id' => $plan->id,
                'quantity' => 1,
                'unit_price' => 30.00,
                'tax_rate' => 0,
            ]],
            'payment_method' => 'cash',
            'amount_tendered' => 30.00,
        ], ['X-Kiosk-Secret' => (string) $posLink->secret()])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status);
        Event::assertDispatchedTimes(MembershipCreated::class, 1);
        Event::assertDispatched(
            MembershipCreated::class,
            fn (MembershipCreated $event): bool => (int) $event->membership->id === (int) $membership->id
        );
    }

    #[Test]
    public function a_membership_sold_to_start_later_keeps_its_start_date_when_paid_early(): void
    {
        $gym = $this->createGym();
        $plan = $this->createPlan($gym);
        $startsOn = now()->addDays(10)->startOfDay();
        $membership = $this->createUnpaidMembership($gym, $plan, [
            'status' => Membership::STATUS_PENDING,
            'start_date' => $startsOn->toDateString(),
            'end_date' => $startsOn->copy()->addDays(30)->toDateString(),
            'next_billing_date' => $startsOn->copy()->addMonthNoOverflow()->toDateString(),
            'auto_renew' => false,
        ]);
        $link = $this->createCheckInLink($gym);

        $this->payAtKiosk($gym, $link, $membership, $plan, 'cs_paid_later_future_start')
            ->assertOk()
            ->assertJsonPath('outcome', 'activated');

        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        // Staff sold it to start in ten days. Paying early does not move the
        // start forward.
        $this->assertSame($startsOn->toDateString(), $membership->start_date->toDateString());
        $this->assertSame($startsOn->copy()->addDays(30)->toDateString(), $membership->end_date->toDateString());
    }

    #[Test]
    public function a_lapsed_membership_parked_for_reception_gets_time_added_not_new_dates(): void
    {
        $gym = $this->createGym();
        $plan = $this->createPlan($gym);
        $joined = now()->subDays(65)->startOfDay();
        // Paid for before, lapsed five days ago, and parked at the kiosk to
        // pay at reception. Paying for it now is a renewal.
        $membership = $this->createUnpaidMembership($gym, $plan, [
            'status' => Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
            'start_date' => $joined->toDateString(),
            'end_date' => now()->subDays(5)->toDateString(),
            'next_billing_date' => null,
            'auto_renew' => false,
            'activated_at' => $joined->copy(),
            'last_payment_date' => now()->subDays(35),
        ]);
        $link = $this->createCheckInLink($gym);

        $this->payAtKiosk($gym, $link, $membership, $plan, 'cs_paid_later_renewal')
            ->assertOk()
            ->assertJsonPath('outcome', 'renewed');

        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        // Its history stays: it still started when they joined.
        $this->assertSame($joined->toDateString(), $membership->start_date->toDateString());
        $this->assertSame(now()->addDays(30)->toDateString(), $membership->end_date->toDateString());
    }

    #[Test]
    public function a_contract_paid_late_keeps_the_term_it_was_signed_for(): void
    {
        $gym = $this->createGym();
        $plan = $this->createPlan($gym, [
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
        ]);
        $signedUp = now()->subDays(20)->startOfDay();
        $membership = $this->createUnpaidMembership($gym, $plan, [
            'status' => Membership::STATUS_PENDING,
            'start_date' => $signedUp->toDateString(),
            'end_date' => null,
            'next_billing_date' => $signedUp->copy()->addMonthNoOverflow()->toDateString(),
            'auto_renew' => true,
            // Signed for six months, before the gym changed the plan to twelve.
            'contract_ends_at' => $signedUp->copy()->addMonthsNoOverflow(6)->toDateString(),
        ]);

        $dates = app(MembershipService::class)->firstPaidPeriodDates($membership->fresh());

        $this->assertSame(now()->toDateString(), $dates['start_date']->toDateString());
        // The six months, moved on by the 20 days it waited to be paid.
        $this->assertSame(
            $signedUp->copy()->addMonthsNoOverflow(6)->addDays(20)->toDateString(),
            $dates['contract_ends_at']
        );

        // Paid for on another plan: that plan's term, from today.
        $other = $this->createPlan($gym, ['commitment_type' => 'contract', 'minimum_contract_months' => 3]);
        $membership->update(['membership_plan_id' => $other->id]);

        $dates = app(MembershipService::class)->firstPaidPeriodDates($membership->fresh(), (int) $plan->id);

        $this->assertSame(now()->startOfDay()->addMonthsNoOverflow(3)->toDateString(), $dates['contract_ends_at']);
    }

    private function payAtKiosk(Gym $gym, KioskLink $link, Membership $membership, MembershipPlan $plan, string $sessionId): \Illuminate\Testing\TestResponse
    {
        $this->stripe->stub('GET', '/v1/checkout/sessions/'.$sessionId, [
            'id' => $sessionId,
            'object' => 'checkout.session',
            'payment_status' => 'paid',
            'amount_total' => (int) round((float) $plan->price * 100),
            'currency' => 'gbp',
            'customer' => 'cus_paid_later',
            'payment_intent' => [
                'id' => 'pi_'.$sessionId,
                'object' => 'payment_intent',
                'payment_method' => [
                    'id' => 'pm_paid_later',
                    'object' => 'payment_method',
                    'card' => ['brand' => 'visa', 'last4' => '4242'],
                ],
            ],
            'metadata' => [
                'gym_id' => (string) $gym->id,
                'kiosk_token' => $link->token(),
                'membership_id' => (string) $membership->id,
                'membership_plan_id' => (string) $plan->id,
                'currency' => 'GBP',
                'plan_price' => number_format((float) $plan->price, 2, '.', ''),
                'source' => 'kiosk_checkin_renewal',
                'save_card_for_renewals' => '0',
                'member_chose_auto_renew' => '0',
            ],
        ]);

        return $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe',
                'payment_token' => $sessionId,
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createUnpaidMembership(Gym $gym, MembershipPlan $plan, array $attributes): Membership
    {
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        return Membership::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'currency' => 'GBP',
            'price_paid' => 30.00,
            // Never switched on and never paid: this is its first payment.
            'activated_at' => null,
            'last_payment_date' => null,
        ], $attributes));
    }

    private function createGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'kiosk-paid-later-'.uniqid(),
            'name' => 'Kiosk package',
            'description' => 'Kiosk package',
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
                'epos' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'country' => 'GB',
            'currency' => 'GBP',
            'address_line_1' => '1 Test Street',
            'city' => 'Leeds',
            'postcode' => 'LS1 1AA',
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
                'registration_payment_methods' => ['stripe'],
                'registration_pay_at_reception' => true,
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_test_kiosk_paid_later',
            'access_token' => 'sk_test_connected_account',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
            ],
        ]);

        return $gym;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createPlan(Gym $gym, array $attributes = []): MembershipPlan
    {
        return MembershipPlan::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 30.00,
            'joining_fee' => 0,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
        ], $attributes));
    }

    private function createCheckInLink(Gym $gym): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'registration_payment_methods' => ['stripe'],
                'registration_pay_at_reception' => true,
            ],
        ]);
    }
}
