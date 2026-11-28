<?php

namespace Tests\Feature;

use App\Http\Controllers\KioskController;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Spending a Stripe Checkout session at the kiosk.
 *
 * The gym's Stripe account holds sessions from the member portal and the
 * website as well as the kiosk's own. Only a session the kiosk opened, and
 * never one whose money is already in the ledger, may pay for a membership,
 * and two requests carrying the same token must not both get through.
 */
class KioskStripeCheckoutSpendTest extends TestCase
{
    use RefreshDatabase;

    protected FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_kiosk_checkout']);

        $this->stripe = FakeStripeHttpClient::install();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function registration_accepts_a_session_the_kiosk_opened(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION);

        $this->stubSession('cs_kiosk_1', 'pi_kiosk_1', $this->kioskRegistrationMetadata($gym, $plan, $link));

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, 'cs_kiosk_1'),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(201)->assertJson(['success' => true]);
        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'payment_provider' => 'stripe',
            'provider_payment_id' => 'cs_kiosk_1',
        ]);
    }

    #[Test]
    public function registration_refuses_a_member_portal_pay_now_session(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION);

        // What StripeMemberBillingService::createPayNowSession puts on a
        // session: no plan and no kiosk token, for the same amount.
        $this->stubSession('cs_portal_1', 'pi_portal_1', [
            'gym_id' => (string) $gym->id,
            'member_id' => '99',
            'membership_id' => '42',
            'source' => 'member_portal_pay_now',
            'save_card' => '0',
        ]);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, 'cs_portal_1'),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422)->assertJson(['success' => false]);
        $this->assertDatabaseMissing('users', ['email' => 'kiosk.stripe@example.test']);
        $this->assertSame(0, Payment::query()->where('provider_payment_id', 'cs_portal_1')->count());
    }

    #[Test]
    public function registration_refuses_a_session_from_another_gym(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION);

        $metadata = $this->kioskRegistrationMetadata($gym, $plan, $link);
        $metadata['gym_id'] = (string) ($gym->id + 1000);
        $this->stubSession('cs_other_gym', 'pi_other_gym', $metadata);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, 'cs_other_gym'),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422)->assertJson(['success' => false]);
        $this->assertDatabaseMissing('users', ['email' => 'kiosk.stripe@example.test']);
    }

    #[Test]
    public function registration_refuses_a_session_whose_payment_intent_is_already_recorded(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION);

        $this->stubSession('cs_kiosk_2', 'pi_already_paid', $this->kioskRegistrationMetadata($gym, $plan, $link));

        // The member portal files its payments under the PaymentIntent id.
        $existingMember = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        Payment::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $existingMember->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'provider_payment_id' => 'pi_already_paid',
            'amount' => 30.00,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'processed_at' => now(),
        ]);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, 'cs_kiosk_2'),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422)
            ->assertJsonPath('message', 'This Stripe payment has already been used.');
        $this->assertDatabaseMissing('users', ['email' => 'kiosk.stripe@example.test']);
    }

    #[Test]
    public function the_same_session_cannot_register_two_members(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION);

        $this->stubSession('cs_kiosk_3', 'pi_kiosk_3', $this->kioskRegistrationMetadata($gym, $plan, $link));

        $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, 'cs_kiosk_3'),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertStatus(201);

        $second = $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, 'cs_kiosk_3', 'second.stripe@example.test'),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $second->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'second.stripe@example.test']);
        $this->assertSame(1, Payment::query()->where('provider_payment_id', 'cs_kiosk_3')->count());
    }

    #[Test]
    public function registration_waits_out_a_request_already_spending_the_same_token(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION);

        $this->stubSession('cs_kiosk_4', 'pi_kiosk_4', $this->kioskRegistrationMetadata($gym, $plan, $link));

        // Another request is between checking this token and recording it.
        $held = Cache::lock($this->lockKeyFor('cs_kiosk_4'), 60);
        $this->assertTrue($held->get());

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, 'cs_kiosk_4'),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(409)->assertJson(['success' => false]);
        $this->assertDatabaseMissing('users', ['email' => 'kiosk.stripe@example.test']);
        $this->stripe->assertNotCalled('GET', '/v1/checkout/sessions/cs_kiosk_4');

        // Once that request is done the token is free again, and the lock
        // does not outlive a request that took it.
        $held->release();

        $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, 'cs_kiosk_4'),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertStatus(201);

        $this->assertTrue(Cache::lock($this->lockKeyFor('cs_kiosk_4'), 1)->get());
    }

    #[Test]
    public function renewal_refuses_a_member_portal_pay_now_session(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym);
        $membership = $this->createExpiredMembership($gym, $plan);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN);

        $this->stubSession('cs_portal_renew', 'pi_portal_renew', [
            'gym_id' => (string) $gym->id,
            'member_id' => (string) $membership->user_id,
            'membership_id' => (string) $membership->id,
            'source' => 'member_portal_pay_now',
            'save_card' => '0',
        ]);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe',
                'payment_token' => 'cs_portal_renew',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422)->assertJson(['success' => false]);
        $this->assertSame(0, Payment::query()->where('membership_id', $membership->id)->count());
        $this->assertSame(Membership::STATUS_EXPIRED, (string) $membership->fresh()->status);
    }

    #[Test]
    public function renewal_accepts_its_own_session_once_and_waits_out_a_concurrent_spend(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym);
        $membership = $this->createExpiredMembership($gym, $plan);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN);

        $this->stubSession('cs_renew_1', 'pi_renew_1', [
            'gym_id' => (string) $gym->id,
            'kiosk_token' => $link->token(),
            'membership_id' => (string) $membership->id,
            'membership_plan_id' => (string) $plan->id,
            'source' => 'kiosk_checkin_renewal',
            'save_card_for_renewals' => '0',
            'member_chose_auto_renew' => '0',
        ]);

        $body = [
            'provider' => 'stripe',
            'payment_token' => 'cs_renew_1',
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
        ];
        $headers = ['X-Kiosk-Secret' => (string) $link->secret()];

        $held = Cache::lock($this->lockKeyFor('cs_renew_1'), 60);
        $this->assertTrue($held->get());

        $this->postJson('/api/kiosk/'.$link->token().'/check-in/renewal/complete', $body, $headers)
            ->assertStatus(409);
        $this->assertSame(0, Payment::query()->where('provider_payment_id', 'cs_renew_1')->count());

        $held->release();

        $this->postJson('/api/kiosk/'.$link->token().'/check-in/renewal/complete', $body, $headers)
            ->assertOk()
            ->assertJson(['success' => true]);

        // Lapsed again, so only the spent session can stop a second renewal.
        $membership->fresh()->forceFill([
            'status' => Membership::STATUS_EXPIRED,
            'end_date' => now()->subDay()->toDateString(),
            'expired_at' => now()->subDay(),
        ])->save();

        $this->postJson('/api/kiosk/'.$link->token().'/check-in/renewal/complete', $body, $headers)
            ->assertStatus(422)
            ->assertJsonPath('message', 'This Stripe payment has already been used.');

        $this->assertSame(1, Payment::query()->where('provider_payment_id', 'cs_renew_1')->count());
    }

    private function lockKeyFor(string $paymentToken): string
    {
        return (string) (new \ReflectionMethod(KioskController::class, 'kioskPaymentTokenLockKey'))
            ->invoke(app(KioskController::class), $paymentToken);
    }

    /**
     * @return array<string, string>
     */
    private function kioskRegistrationMetadata(Gym $gym, MembershipPlan $plan, KioskLink $link): array
    {
        // Mirrors the metadata KioskController puts on a registration session.
        return [
            'gym_id' => (string) $gym->id,
            'kiosk_token' => $link->token(),
            'membership_plan_id' => (string) $plan->id,
            'save_card_for_renewals' => '0',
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
            'customer' => 'cus_kiosk_1',
            'payment_intent' => [
                'id' => $paymentIntentId,
                'object' => 'payment_intent',
                'payment_method' => [
                    'id' => 'pm_kiosk_1',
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
    private function registrationBody(MembershipPlan $plan, string $sessionId, string $email = 'kiosk.stripe@example.test'): array
    {
        return [
            'first_name' => 'Kim',
            'last_name' => 'Stripe',
            'email' => $email,
            'phone' => '+447700900000',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'Sam Stripe',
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
            'code' => 'kiosk-checkout-spend-'.uniqid(),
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
            'provider_account_id' => 'acct_test_kiosk_checkout',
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
