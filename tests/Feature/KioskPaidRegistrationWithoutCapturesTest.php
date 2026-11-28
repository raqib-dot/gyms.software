<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Paying on Stripe's own page takes the kiosk away from the registration
 * screen, and the photo and fingerprint scans from step 1 do not come back with
 * it. The card has been charged by then, so the member must still be created.
 */
class KioskPaidRegistrationWithoutCapturesTest extends TestCase
{
    use RefreshDatabase;

    protected FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_kiosk_no_captures']);

        $this->stripe = FakeStripeHttpClient::install();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_paid_checkout_registers_the_member_without_photo_or_fingerprint(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym, 30.00);
        $link = $this->createRegistrationLink($gym);

        $this->stripe->stub('GET', '/v1/checkout/sessions/cs_no_captures', [
            'id' => 'cs_no_captures',
            'object' => 'checkout.session',
            'payment_status' => 'paid',
            'amount_total' => 3000,
            'currency' => 'gbp',
            'customer' => 'cus_no_captures',
            'payment_intent' => [
                'id' => 'pi_no_captures',
                'object' => 'payment_intent',
                'payment_method' => [
                    'id' => 'pm_no_captures',
                    'object' => 'payment_method',
                    'card' => ['brand' => 'visa', 'last4' => '4242'],
                ],
            ],
            'metadata' => [
                'gym_id' => (string) $gym->id,
                'kiosk_token' => $link->token(),
                'membership_plan_id' => (string) $plan->id,
                'save_card_for_renewals' => '0',
            ],
        ]);

        // What the kiosk sends after the trip to Stripe: no photo, and an
        // empty list where the three scans were.
        $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan) + [
                'pay_at_reception' => false,
                'payment_provider' => 'stripe',
                'payment_token' => 'cs_no_captures',
                'fingerprint_data' => [],
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertStatus(201)->assertJsonPath('success', true);

        $member = User::query()->where('email', 'no.captures@example.test')->firstOrFail();
        $this->assertNull($member->photo_path);
        $this->assertFalse((bool) $member->has_biometric_enrolled);
        $this->assertSame(1, Payment::query()->where('user_id', $member->id)->where('status', 'succeeded')->count());
    }

    #[Test]
    public function naming_a_payment_does_not_skip_the_photo_when_nothing_was_paid(): void
    {
        $gym = $this->createStripeReadyGym();
        $freePlan = $this->createPlan($gym, 0);
        $link = $this->createRegistrationLink($gym);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($freePlan) + [
                'payment_provider' => 'stripe',
                'payment_token' => 'cs_never_paid',
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertStatus(422)->assertJsonValidationErrors(['photo_data']);

        $this->assertDatabaseMissing('users', ['email' => 'no.captures@example.test']);
    }

    #[Test]
    public function pay_at_reception_still_needs_the_photo(): void
    {
        $gym = $this->createStripeReadyGym();
        $plan = $this->createPlan($gym, 30.00);
        $link = $this->createRegistrationLink($gym);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan) + ['pay_at_reception' => true],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertStatus(422)->assertJsonValidationErrors(['photo_data']);

        $this->assertDatabaseMissing('users', ['email' => 'no.captures@example.test']);
    }

    /**
     * @return array<string, mixed>
     */
    private function registrationBody(MembershipPlan $plan): array
    {
        return [
            'first_name' => 'Nia',
            'last_name' => 'Captures',
            'email' => 'no.captures@example.test',
            'phone' => '+447700900000',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'Sam Captures',
            'emergency_contact_phone' => '+447700900001',
            'membership_plan_id' => $plan->id,
            'transactional_consent' => true,
            'marketing_consent' => false,
            'waiver_accepted' => true,
        ];
    }

    private function createStripeReadyGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'kiosk-no-captures-'.uniqid(),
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
                'fingerprint' => true,
                'epos' => true,
            ],
            'limits' => [],
        ]);

        // Photo capture and fingerprint collection are both left at their
        // default, which is on.
        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'country' => 'GB',
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'fingerprint'],
                'registration_payment_methods' => ['stripe'],
                'registration_pay_at_reception' => true,
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_test_kiosk_no_captures',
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

    private function createPlan(Gym $gym, float $price): MembershipPlan
    {
        return MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => $price,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
        ]);
    }

    private function createRegistrationLink(Gym $gym): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'enabled' => true,
                'plus_enabled' => true,
                'check_in_methods' => ['pin', 'fingerprint'],
                'registration_payment_methods' => ['stripe'],
                'registration_pay_at_reception' => true,
            ],
        ]);
    }
}
