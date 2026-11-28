<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * The kiosk's hosted card checkout for a gym that prices in yen. Stripe takes
 * yen in whole yen, so a 5,000 JPY plan is 5000 on the way out and 5000 on
 * the way back. Multiplying by a hundred asked the member's card for 500,000.
 */
class KioskStripeZeroDecimalCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.secret' => 'sk_test_kiosk_yen',
            // No platform fee, so the charge is all these tests look at.
            'services.stripe_accounts.application_fee_percent' => 0,
            'services.stripe_accounts.application_fee_fixed_minor' => 0,
        ]);

        $this->stripe = FakeStripeHttpClient::install();
        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_kiosk_yen_new',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.test/pay/cs_kiosk_yen_new',
        ]);
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_yen_renewal_at_the_kiosk_asks_stripe_for_the_price(): void
    {
        $gym = $this->yenGym();
        $plan = $this->yenPlan($gym);
        $membership = $this->expiredMembership($gym, $plan);
        $link = $this->kioskLink($gym, KioskLink::TYPE_CHECK_IN);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/payment-session',
            [
                'provider' => 'stripe',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->assertJson(['success' => true]);

        $params = $this->stripe->assertCalled('POST', '/v1/checkout/sessions')['params'];
        $this->assertSame(5000, (int) data_get($params, 'line_items.0.price_data.unit_amount'));
        $this->assertSame('jpy', data_get($params, 'line_items.0.price_data.currency'));
    }

    #[Test]
    public function a_yen_registration_at_the_kiosk_asks_stripe_for_the_price(): void
    {
        $gym = $this->yenGym();
        $plan = $this->yenPlan($gym);
        $link = $this->kioskLink($gym, KioskLink::TYPE_REGISTRATION);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member/payment-session',
            [
                'provider' => 'stripe',
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->assertJson(['success' => true]);

        $params = $this->stripe->assertCalled('POST', '/v1/checkout/sessions')['params'];
        $this->assertSame(5000, (int) data_get($params, 'line_items.0.price_data.unit_amount'));
        $this->assertSame('jpy', data_get($params, 'line_items.0.price_data.currency'));
    }

    #[Test]
    public function a_paid_yen_registration_is_accepted_and_recorded_at_the_price(): void
    {
        $gym = $this->yenGym();
        $plan = $this->yenPlan($gym);
        $link = $this->kioskLink($gym, KioskLink::TYPE_REGISTRATION);

        $this->stubPaidSession('cs_kiosk_yen_reg', [
            'gym_id' => (string) $gym->id,
            'kiosk_token' => $link->token(),
            'membership_plan_id' => (string) $plan->id,
            'save_card_for_renewals' => '0',
        ]);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, 'cs_kiosk_yen_reg'),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertStatus(201)->assertJson(['success' => true]);

        $payment = Payment::query()->where('provider_payment_id', 'cs_kiosk_yen_reg')->sole();
        $this->assertSame('JPY', $payment->currency);
        $this->assertEqualsWithDelta(5000.0, (float) $payment->amount, 0.001);
    }

    #[Test]
    public function a_paid_yen_renewal_is_accepted(): void
    {
        $gym = $this->yenGym();
        $plan = $this->yenPlan($gym);
        $membership = $this->expiredMembership($gym, $plan);
        $link = $this->kioskLink($gym, KioskLink::TYPE_CHECK_IN);

        $this->stubPaidSession('cs_kiosk_yen_renew', [
            'gym_id' => (string) $gym->id,
            'kiosk_token' => $link->token(),
            'membership_id' => (string) $membership->id,
            'membership_plan_id' => (string) $plan->id,
            'source' => 'kiosk_checkin_renewal',
            'save_card_for_renewals' => '0',
            'member_chose_auto_renew' => '0',
        ]);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe',
                'payment_token' => 'cs_kiosk_yen_renew',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->assertJson(['success' => true]);

        $payment = Payment::query()->where('provider_payment_id', 'cs_kiosk_yen_renew')->sole();
        $this->assertEqualsWithDelta(5000.0, (float) $payment->amount, 0.001);
    }

    #[Test]
    public function a_yen_price_saved_with_a_fraction_is_accepted_at_what_stripe_charged(): void
    {
        $gym = $this->yenGym();
        $plan = $this->yenPlan($gym, 5000.5);
        $membership = $this->expiredMembership($gym, $plan);
        $link = $this->kioskLink($gym, KioskLink::TYPE_CHECK_IN);

        // Stripe has no half yen, so the checkout asked for 5001.
        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/payment-session',
            [
                'provider' => 'stripe',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk();
        $this->assertSame(5001, (int) data_get(
            $this->stripe->assertCalled('POST', '/v1/checkout/sessions')['params'],
            'line_items.0.price_data.unit_amount'
        ));

        $this->stubPaidSession('cs_kiosk_yen_fraction', [
            'gym_id' => (string) $gym->id,
            'kiosk_token' => $link->token(),
            'membership_id' => (string) $membership->id,
            'membership_plan_id' => (string) $plan->id,
            'source' => 'kiosk_checkin_renewal',
            'save_card_for_renewals' => '0',
            'member_chose_auto_renew' => '0',
        ], 5001);

        // The member paid 5001. Turning the session away left them charged
        // with no membership.
        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe',
                'payment_token' => 'cs_kiosk_yen_fraction',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->assertJson(['success' => true]);

        $payment = Payment::query()->where('provider_payment_id', 'cs_kiosk_yen_fraction')->sole();
        $this->assertEqualsWithDelta(5001.0, (float) $payment->amount, 0.001);
    }

    #[Test]
    public function a_session_paid_for_less_than_the_price_is_still_turned_away(): void
    {
        $gym = $this->yenGym();
        $plan = $this->yenPlan($gym);
        $membership = $this->expiredMembership($gym, $plan);
        $link = $this->kioskLink($gym, KioskLink::TYPE_CHECK_IN);

        $this->stubPaidSession('cs_kiosk_yen_short', [
            'gym_id' => (string) $gym->id,
            'kiosk_token' => $link->token(),
            'membership_id' => (string) $membership->id,
            'membership_plan_id' => (string) $plan->id,
            'source' => 'kiosk_checkin_renewal',
            'save_card_for_renewals' => '0',
            'member_chose_auto_renew' => '0',
        ], 4999);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe',
                'payment_token' => 'cs_kiosk_yen_short',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $this->assertFalse((bool) $response->json('success'));
        $this->assertDatabaseMissing('payments', ['provider_payment_id' => 'cs_kiosk_yen_short']);
    }
    /**
     * @param  array<string, string>  $metadata
     */
    private function stubPaidSession(string $sessionId, array $metadata, int $amountTotal = 5000): void
    {
        $this->stripe->stub('GET', '/v1/checkout/sessions/'.$sessionId, [
            'id' => $sessionId,
            'object' => 'checkout.session',
            'payment_status' => 'paid',
            'amount_total' => $amountTotal,
            'currency' => 'jpy',
            'customer' => 'cus_kiosk_yen',
            'payment_intent' => [
                'id' => 'pi_'.$sessionId,
                'object' => 'payment_intent',
                'payment_method' => [
                    'id' => 'pm_kiosk_yen',
                    'object' => 'payment_method',
                    'card' => ['brand' => 'visa', 'last4' => '4242'],
                ],
            ],
            'metadata' => $metadata,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function registrationBody(MembershipPlan $plan, string $sessionId): array
    {
        return [
            'first_name' => 'Yui',
            'last_name' => 'Tanaka',
            'email' => 'yui.tanaka@example.test',
            'phone' => '+819012345678',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'Ken Tanaka',
            'emergency_contact_phone' => '+819012345679',
            'membership_plan_id' => $plan->id,
            'transactional_consent' => true,
            'marketing_consent' => false,
            'waiver_accepted' => true,
            'pay_at_reception' => false,
            'payment_provider' => 'stripe',
            'payment_token' => $sessionId,
            'photo_data' => 'data:image/jpeg;base64,'.base64_encode('fake-image-bytes'),
        ];
    }

    private function yenGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'kiosk-yen-'.uniqid(),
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
            'country' => 'JP',
            'currency' => 'JPY',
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
            'provider_account_id' => 'acct_test_kiosk_yen',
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

    private function yenPlan(Gym $gym, float $price = 5000): MembershipPlan
    {
        return MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => $price,
            'currency' => 'JPY',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
        ]);
    }

    private function expiredMembership(Gym $gym, MembershipPlan $plan): Membership
    {
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        return Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'currency' => 'JPY',
            'end_date' => now()->subDay()->toDateString(),
            'next_billing_date' => now()->subDay()->toDateString(),
            'expired_at' => now()->subDay(),
        ]);
    }

    private function kioskLink(Gym $gym, string $type): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => $type,
            'settings' => [
                'enabled' => true,
                'registration_payment_methods' => ['stripe'],
                'registration_pay_at_reception' => true,
            ],
        ]);
    }
}
