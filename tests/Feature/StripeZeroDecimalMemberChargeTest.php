<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentProviderInsightsService;
use App\Services\StripeConnectedAccountService;
use App\Services\StripeMemberBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * A gym that prices in yen or won was charging members a hundred times the
 * price on a saved card and through Pay now, because every amount was
 * multiplied by a hundred on the way to Stripe.
 */
class StripeZeroDecimalMemberChargeTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stripe = FakeStripeHttpClient::install();
        GymPaymentConnection::flushStorageReadyMemo();
        config()->set('services.stripe.secret', 'sk_test_platform');
        // No platform fee here, so the charge is all these tests look at.
        config()->set('services.stripe_accounts.application_fee_percent', 0);
        config()->set('services.stripe_accounts.application_fee_fixed_minor', 0);
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_saved_card_renewal_in_yen_is_charged_the_price(): void
    {
        [$gym, $member, $membership] = $this->memberOnYenPlan();
        $profile = MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_yen_member',
            'metadata' => ['payment_method_id' => 'pm_yen_card'],
        ]);
        $payment = Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'amount' => 5000,
            'currency' => 'JPY',
            'status' => 'pending',
        ]);

        $this->stripe->stub('POST', '/v1/payment_intents', [
            'id' => 'pi_yen_renewal',
            'object' => 'payment_intent',
            'status' => 'succeeded',
        ]);

        $this->assertTrue(app(StripeMemberBillingService::class)->chargeSavedCard($membership, $payment, $profile));

        $params = $this->stripe->assertCalled('POST', '/v1/payment_intents')['params'];
        $this->assertSame(5000, (int) $params['amount']);
        $this->assertSame('jpy', $params['currency']);
    }

    #[Test]
    public function a_pound_renewal_is_still_charged_in_pence(): void
    {
        [$gym, $member, $membership] = $this->memberOnYenPlan('GBP', 29.99);
        $profile = MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_gbp_member',
            'metadata' => ['payment_method_id' => 'pm_gbp_card'],
        ]);
        $payment = Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'amount' => 29.99,
            'currency' => 'GBP',
            'status' => 'pending',
        ]);

        $this->stripe->stub('POST', '/v1/payment_intents', [
            'id' => 'pi_gbp_renewal',
            'object' => 'payment_intent',
            'status' => 'succeeded',
        ]);

        app(StripeMemberBillingService::class)->chargeSavedCard($membership, $payment, $profile);

        $this->assertSame(2999, (int) $this->stripe->assertCalled('POST', '/v1/payment_intents')['params']['amount']);
    }

    #[Test]
    public function pay_now_in_yen_asks_for_the_price_and_reads_it_back_the_same(): void
    {
        [$gym, $member, $membership] = $this->memberOnYenPlan();
        MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_yen_paynow',
        ]);

        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_yen_paynow',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.test/cs_yen_paynow',
        ]);

        $service = app(StripeMemberBillingService::class);
        $service->createPayNowSession($membership, 5000, 'JPY', 'https://gym.test/ok', 'https://gym.test/cancel');

        $params = $this->stripe->assertCalled('POST', '/v1/checkout/sessions')['params'];
        $this->assertSame(5000, (int) data_get($params, 'line_items.0.price_data.unit_amount'));
        $this->assertSame('jpy', data_get($params, 'line_items.0.price_data.currency'));

        $this->stripe->stub('GET', '/v1/checkout/sessions/cs_yen_paynow', [
            'id' => 'cs_yen_paynow',
            'object' => 'checkout.session',
            'mode' => 'payment',
            'payment_status' => 'paid',
            'payment_intent' => 'pi_yen_paynow',
            'customer' => 'cus_yen_paynow',
            'amount_total' => 5000,
            'currency' => 'jpy',
            'metadata' => [
                'gym_id' => (string) $gym->id,
                'member_id' => (string) $member->id,
                'membership_id' => (string) $membership->id,
                'save_card' => '0',
            ],
        ]);

        $verified = $service->verifyPayNowSession($gym, $member, 'cs_yen_paynow');
        $this->assertSame(5000.0, $verified['amount']);
        $this->assertSame('JPY', $verified['currency']);
    }

    #[Test]
    public function stripe_payouts_in_yen_are_shown_in_whole_yen(): void
    {
        [$gym] = $this->memberOnYenPlan();

        Http::fake([
            'https://api.stripe.com/v1/payouts*' => Http::response(['data' => [
                ['id' => 'po_yen_1', 'status' => 'in_transit', 'amount' => 5000, 'currency' => 'jpy'],
                ['id' => 'po_yen_2', 'status' => 'pending', 'amount' => 1200, 'currency' => 'jpy'],
            ]], 200),
            'https://api.stripe.com/v1/disputes*' => Http::response(['data' => []], 200),
        ]);

        $stripe = app(PaymentProviderInsightsService::class)->forGym($gym, refresh: true)['stripe'];

        $this->assertNull($stripe['error']);
        $this->assertSame('JPY', $stripe['currency']);
        $this->assertEqualsWithDelta(6200.0, (float) $stripe['pendingPayouts'], 0.001);
    }

    /**
     * @return array{0: Gym, 1: User, 2: Membership}
     */
    private function memberOnYenPlan(string $currency = 'JPY', float $price = 5000): array
    {
        $gym = Gym::factory()->create(['currency' => $currency]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_OAUTH,
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_zero_decimal_' . $gym->id,
            'access_token' => 'sk_test_gym_token',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'approved_at' => now()]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => $price,
            'currency' => $currency,
            'billing_period' => 'monthly',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'auto_renew' => true,
            'currency' => $currency,
            'start_date' => now()->subMonth()->toDateString(),
        ]);

        return [$gym, $member, $membership];
    }
}
