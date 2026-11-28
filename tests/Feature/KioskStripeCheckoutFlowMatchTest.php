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
 * Kiosk registration and kiosk renewal share one Stripe Checkout verifier. A
 * session paid for one flow must not be spendable on the other.
 */
class KioskStripeCheckoutFlowMatchTest extends TestCase
{
    use RefreshDatabase;

    protected FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_kiosk_flow_match']);

        $this->stripe = FakeStripeHttpClient::install();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_paid_renewal_session_cannot_register_a_new_member(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym);
        $membership = $this->createExpiredMembership($gym, $plan);
        $registrationLink = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION);
        $signInLink = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN);

        $this->stubSession('cs_renewal_1', 'pi_renewal_1', $this->renewalMetadata($gym, $plan, $membership, $signInLink));

        $this->postJson(
            '/api/kiosk/'.$registrationLink->token().'/register/member',
            $this->registrationBody($plan, 'cs_renewal_1'),
            ['X-Kiosk-Secret' => (string) $registrationLink->secret()]
        )->assertStatus(422)->assertJsonPath('success', false);

        $this->assertDatabaseMissing('users', ['email' => 'flow.match@example.test']);
        $this->assertSame(0, Payment::query()->where('provider_payment_id', 'cs_renewal_1')->count());
    }

    #[Test]
    public function a_paid_registration_session_cannot_renew_a_membership(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym);
        $membership = $this->createExpiredMembership($gym, $plan);
        $registrationLink = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION);
        $signInLink = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN);

        $this->stubSession('cs_registration_1', 'pi_registration_1', [
            'gym_id' => (string) $gym->id,
            'kiosk_token' => $registrationLink->token(),
            'membership_plan_id' => (string) $plan->id,
            'save_card_for_renewals' => '0',
        ]);

        $this->postJson(
            '/api/kiosk/'.$signInLink->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe',
                'payment_token' => 'cs_registration_1',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $signInLink->secret()]
        )->assertStatus(422)->assertJsonPath('success', false);

        $this->assertSame(0, Payment::query()->where('provider_payment_id', 'cs_registration_1')->count());
        $this->assertSame(Membership::STATUS_EXPIRED, (string) $membership->fresh()->status);
    }

    #[Test]
    public function a_renewal_session_for_another_membership_cannot_renew_this_one(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym);
        $membership = $this->createExpiredMembership($gym, $plan);
        $otherMembership = $this->createExpiredMembership($gym, $plan);
        $signInLink = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN);

        $this->stubSession('cs_renewal_other', 'pi_renewal_other', $this->renewalMetadata($gym, $plan, $otherMembership, $signInLink));

        $this->postJson(
            '/api/kiosk/'.$signInLink->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe',
                'payment_token' => 'cs_renewal_other',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $signInLink->secret()]
        )->assertStatus(422)->assertJsonPath('success', false);

        $this->assertSame(Membership::STATUS_EXPIRED, (string) $membership->fresh()->status);
    }

    #[Test]
    public function a_website_checkout_session_is_refused_at_the_kiosk(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym);
        $registrationLink = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION);

        $this->stubSession('cs_website_1', 'pi_website_1', [
            'gym_id' => (string) $gym->id,
            'membership_plan_id' => (string) $plan->id,
            'source' => 'public_website_checkout',
        ]);

        $this->postJson(
            '/api/kiosk/'.$registrationLink->token().'/register/member',
            $this->registrationBody($plan, 'cs_website_1'),
            ['X-Kiosk-Secret' => (string) $registrationLink->secret()]
        )->assertStatus(422)->assertJsonPath('success', false);

        $this->assertDatabaseMissing('users', ['email' => 'flow.match@example.test']);
    }

    #[Test]
    public function each_flow_still_accepts_its_own_session(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym);
        $membership = $this->createExpiredMembership($gym, $plan);
        $registrationLink = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION);
        $signInLink = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN);

        $this->stubSession('cs_registration_ok', 'pi_registration_ok', [
            'gym_id' => (string) $gym->id,
            'kiosk_token' => $registrationLink->token(),
            'membership_plan_id' => (string) $plan->id,
            'save_card_for_renewals' => '0',
        ]);
        $this->postJson(
            '/api/kiosk/'.$registrationLink->token().'/register/member',
            $this->registrationBody($plan, 'cs_registration_ok'),
            ['X-Kiosk-Secret' => (string) $registrationLink->secret()]
        )->assertStatus(201)->assertJsonPath('success', true);

        $this->stubSession('cs_renewal_ok', 'pi_renewal_ok', $this->renewalMetadata($gym, $plan, $membership, $signInLink));
        $this->postJson(
            '/api/kiosk/'.$signInLink->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe',
                'payment_token' => 'cs_renewal_ok',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $signInLink->secret()]
        )->assertOk()->assertJsonPath('success', true);
    }

    /**
     * @return array<string, string>
     */
    private function renewalMetadata(Gym $gym, MembershipPlan $plan, Membership $membership, KioskLink $link): array
    {
        // Mirrors the metadata KioskController puts on a renewal session.
        return [
            'gym_id' => (string) $gym->id,
            'kiosk_token' => $link->token(),
            'membership_id' => (string) $membership->id,
            'membership_plan_id' => (string) $plan->id,
            'source' => 'kiosk_checkin_renewal',
            'save_card_for_renewals' => '0',
            'member_chose_auto_renew' => '0',
        ];
    }

    /**
     * @param  array<string, string>  $metadata
     */
    private function stubSession(string $sessionId, string $paymentIntentId, array $metadata): void
    {
        $this->stripe->stub('GET', '/v1/checkout/sessions/'.$sessionId, [
            'id' => $sessionId,
            'object' => 'checkout.session',
            'payment_status' => 'paid',
            'amount_total' => 3000,
            'currency' => 'gbp',
            'customer' => 'cus_flow_1',
            'payment_intent' => [
                'id' => $paymentIntentId,
                'object' => 'payment_intent',
                'payment_method' => [
                    'id' => 'pm_flow_1',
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
            'first_name' => 'Flo',
            'last_name' => 'Match',
            'email' => 'flow.match@example.test',
            'phone' => '+447700900000',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'Sam Match',
            'emergency_contact_phone' => '+447700900001',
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

    private function createStripeReadyGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'kiosk-flow-match-'.uniqid(),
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
            'provider_account_id' => 'acct_test_kiosk_flow_match',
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
