<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Stripe swaps {CHECKOUT_SESSION_ID} into the success URL by literal string
 * match. Run the placeholder through http_build_query and the braces come out
 * percent-encoded, Stripe leaves it alone, and the kiosk posts the placeholder
 * itself back as the session id — the member is charged and the renewal never
 * lands. These tests pin the placeholder to the URL unescaped.
 */
class KioskStripeCheckoutReturnUrlTest extends TestCase
{
    use RefreshDatabase;

    protected FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_kiosk_return_url']);

        $this->stripe = FakeStripeHttpClient::install();
        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_test_kiosk_1',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.test/pay/cs_test_kiosk_1',
        ]);
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function check_in_renewal_success_url_keeps_the_session_placeholder_unescaped(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym);
        $membership = $this->createExpiredMembership($gym, $plan);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/payment-session',
            [
                'provider' => 'stripe',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertOk()->assertJson(['success' => true]);

        $successUrl = $this->successUrlSentToStripe();

        $this->assertStringContainsString('renewal_payment_token={CHECKOUT_SESSION_ID}', $successUrl);
        $this->assertStringNotContainsString('%7BCHECKOUT_SESSION_ID%7D', $successUrl);
    }

    #[Test]
    public function member_registration_success_url_keeps_the_session_placeholder_unescaped(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member/payment-session',
            [
                'provider' => 'stripe',
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertOk()->assertJson(['success' => true]);

        $successUrl = $this->successUrlSentToStripe();

        $this->assertStringContainsString('payment_token={CHECKOUT_SESSION_ID}', $successUrl);
        $this->assertStringNotContainsString('%7BCHECKOUT_SESSION_ID%7D', $successUrl);
    }

    private function successUrlSentToStripe(): string
    {
        $request = $this->stripe->assertCalled('POST', '/v1/checkout/sessions');

        return (string) ($request['params']['success_url'] ?? '');
    }

    private function createStripeReadyGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'kiosk-stripe-return-'.uniqid(),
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
            'provider_account_id' => 'acct_test_kiosk',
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

    private function createPlan(Gym $gym): MembershipPlan
    {
        return MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 30.00,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
        ]);
    }

    private function createExpiredMembership(Gym $gym, MembershipPlan $plan): Membership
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
            'end_date' => now()->subDay()->toDateString(),
            'next_billing_date' => now()->subDay()->toDateString(),
            'expired_at' => now()->subDay(),
        ]);
    }

    private function createKioskLink(Gym $gym, string $type): KioskLink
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
