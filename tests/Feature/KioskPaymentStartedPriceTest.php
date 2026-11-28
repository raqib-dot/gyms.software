<?php

namespace Tests\Feature;

use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\StripeTerminalReader;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * A kiosk card payment is checked against what the kiosk asked for when the
 * payment started, not against the plan as it is when the member comes back.
 *
 * The plan can change in between: the owner edits the price, or changes the
 * gym's currency and the plans follow it. Checking against the plan then
 * turned away money the card had already paid, and the member was left
 * charged with no membership.
 *
 * A new member paying by card also pays the plan's joining fee, as on the
 * website. A renewal does not.
 */
class KioskPaymentStartedPriceTest extends TestCase
{
    use RefreshDatabase;

    protected FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.secret' => 'sk_test_kiosk_started_price',
            // No platform fee, so the charge is all these tests look at.
            'services.stripe_accounts.application_fee_percent' => 0,
            'services.stripe_accounts.application_fee_fixed_minor' => 0,
        ]);

        $this->stripe = FakeStripeHttpClient::install();
        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_kiosk_started_new',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.test/pay/cs_kiosk_started_new',
        ]);
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_registration_checkout_charges_the_joining_fee_on_its_own_line(): void
    {
        $gym = $this->createGym();
        $plan = $this->createPlan($gym, ['joining_fee' => 20.00]);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member/payment-session',
            ['provider' => 'stripe', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->assertJson(['success' => true]);

        $params = $this->stripe->assertCalled('POST', '/v1/checkout/sessions')['params'];
        $this->assertSame(3000, (int) data_get($params, 'line_items.0.price_data.unit_amount'));
        $this->assertSame(2000, (int) data_get($params, 'line_items.1.price_data.unit_amount'));
        $this->assertSame('gbp', data_get($params, 'line_items.1.price_data.currency'));
        $this->assertStringStartsWith('Joining fee', (string) data_get($params, 'line_items.1.price_data.product_data.name'));

        // What was asked for travels with the session, for the check on return.
        $this->assertSame('GBP', data_get($params, 'metadata.currency'));
        $this->assertSame('30.00', data_get($params, 'metadata.plan_price'));
        $this->assertSame('20.00', data_get($params, 'metadata.joining_fee'));
    }

    #[Test]
    public function the_registration_screen_is_told_the_joining_fee(): void
    {
        $gym = $this->createGym();
        $plan = $this->createPlan($gym, ['joining_fee' => 20.00]);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION);

        $plans = collect($this->getJson(
            '/kiosk/'.$link->token().'/screen/member-registration',
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->json('data.plans'));

        $row = $plans->firstWhere('id', $plan->id);
        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(20.0, (float) $row['joining_fee'], 0.001);
    }

    #[Test]
    public function a_paid_registration_with_the_joining_fee_is_recorded_at_the_whole_amount(): void
    {
        $gym = $this->createGym();
        $plan = $this->createPlan($gym, ['joining_fee' => 20.00]);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION);

        $this->stubPaidSession('cs_kiosk_fee_paid', [
            'gym_id' => (string) $gym->id,
            'kiosk_token' => $link->token(),
            'membership_plan_id' => (string) $plan->id,
            'currency' => 'GBP',
            'plan_price' => '30.00',
            'joining_fee' => '20.00',
            'save_card_for_renewals' => '0',
        ], 5000);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, 'stripe', 'cs_kiosk_fee_paid'),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertStatus(201)->assertJson(['success' => true]);

        $payment = Payment::query()->where('provider_payment_id', 'cs_kiosk_fee_paid')->sole();
        $this->assertEqualsWithDelta(50.0, (float) $payment->amount, 0.001);
        $this->assertSame('GBP', $payment->currency);
        $this->assertEqualsWithDelta(20.0, (float) data_get($payment->metadata, 'joining_fee'), 0.001);
    }

    #[Test]
    public function a_registration_paid_without_the_joining_fee_it_asked_for_is_turned_away(): void
    {
        $gym = $this->createGym();
        $plan = $this->createPlan($gym, ['joining_fee' => 20.00]);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION);

        $this->stubPaidSession('cs_kiosk_fee_short', [
            'gym_id' => (string) $gym->id,
            'kiosk_token' => $link->token(),
            'membership_plan_id' => (string) $plan->id,
            'currency' => 'GBP',
            'plan_price' => '30.00',
            'joining_fee' => '20.00',
            'save_card_for_renewals' => '0',
        ], 3000);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, 'stripe', 'cs_kiosk_fee_short'),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertStatus(422)
            ->assertJsonPath('message', 'Stripe payment amount does not match the selected plan.');

        $this->assertDatabaseMissing('payments', ['provider_payment_id' => 'cs_kiosk_fee_short']);
    }

    #[Test]
    public function a_renewal_checkout_takes_no_joining_fee_and_records_what_it_asked_for(): void
    {
        $gym = $this->createGym();
        $plan = $this->createPlan($gym, ['joining_fee' => 20.00]);
        $membership = $this->createExpiredMembership($gym, $plan);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/payment-session',
            ['provider' => 'stripe', 'membership_id' => $membership->id, 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->assertJson(['success' => true]);

        $params = $this->stripe->assertCalled('POST', '/v1/checkout/sessions')['params'];
        $this->assertCount(1, (array) data_get($params, 'line_items'));
        $this->assertSame(3000, (int) data_get($params, 'line_items.0.price_data.unit_amount'));
        $this->assertSame('GBP', data_get($params, 'metadata.currency'));
        $this->assertSame('30.00', data_get($params, 'metadata.plan_price'));
    }

    #[Test]
    public function a_renewal_paid_before_the_plan_moved_currency_is_accepted_in_the_currency_paid(): void
    {
        $gym = $this->createGym();
        $plan = $this->createPlan($gym);
        $membership = $this->createExpiredMembership($gym, $plan);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN);

        $this->stubPaidSession('cs_kiosk_moved_currency', $this->renewalMetadata($gym, $link, $membership, $plan, 'GBP', '30.00'), 3000, 'gbp');

        // While the member was on Stripe's page the owner switched the gym to
        // euros, and the plan followed.
        $gym->forceFill(['currency' => 'EUR'])->save();
        $plan->forceFill(['currency' => 'EUR'])->save();

        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe',
                'payment_token' => 'cs_kiosk_moved_currency',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->assertJson(['success' => true]);

        $payment = Payment::query()->where('provider_payment_id', 'cs_kiosk_moved_currency')->sole();
        $this->assertSame('GBP', $payment->currency);
        $this->assertEqualsWithDelta(30.0, (float) $payment->amount, 0.001);

        // The sale is filed in the currency the card paid, not the gym's new one.
        $transaction = Transaction::query()->findOrFail($payment->transaction_id);
        $this->assertSame('GBP', $transaction->currency);
        $this->assertEqualsWithDelta(30.0, (float) $transaction->total_amount, 0.001);
    }

    #[Test]
    public function a_renewal_paid_before_a_price_change_is_accepted_and_filed_at_what_was_paid(): void
    {
        $gym = $this->createGym();
        $plan = $this->createPlan($gym);
        $membership = $this->createExpiredMembership($gym, $plan);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN);

        $this->stubPaidSession('cs_kiosk_price_changed', $this->renewalMetadata($gym, $link, $membership, $plan, 'GBP', '30.00'), 3000, 'gbp');

        $plan->forceFill(['price' => 40.00])->save();

        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe',
                'payment_token' => 'cs_kiosk_price_changed',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->assertJson(['success' => true]);

        $payment = Payment::query()->where('provider_payment_id', 'cs_kiosk_price_changed')->sole();
        $this->assertEqualsWithDelta(30.0, (float) $payment->amount, 0.001);
        $transaction = Transaction::query()->findOrFail($payment->transaction_id);
        $this->assertEqualsWithDelta(30.0, (float) $transaction->total_amount, 0.001);
        $this->assertEqualsWithDelta(30.0, (float) $transaction->amount_paid, 0.001);
    }

    #[Test]
    public function a_session_with_nothing_written_down_is_still_checked_against_the_plan(): void
    {
        $gym = $this->createGym();
        $plan = $this->createPlan($gym);
        $membership = $this->createExpiredMembership($gym, $plan);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN);

        // Opened before the kiosk wrote down what it asked for.
        $metadata = $this->renewalMetadata($gym, $link, $membership, $plan, '', '');
        unset($metadata['currency'], $metadata['plan_price']);
        $this->stubPaidSession('cs_kiosk_old_session', $metadata, 3000, 'gbp');

        $plan->forceFill(['currency' => 'EUR'])->save();

        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe',
                'payment_token' => 'cs_kiosk_old_session',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertStatus(422)
            ->assertJsonPath('message', 'Stripe payment currency does not match the selected plan.');

        $this->assertDatabaseMissing('payments', ['provider_payment_id' => 'cs_kiosk_old_session']);
    }

    #[Test]
    public function a_reader_registration_puts_the_joining_fee_on_the_reader_and_records_it(): void
    {
        $gym = $this->createGym();
        $reader = $this->createReader($gym);
        $plan = $this->createPlan($gym, ['joining_fee' => 20.00]);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stubReaderPaymentStart();

        $start = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );
        $start->assertOk()->assertJson(['success' => true]);
        $reference = (string) $start->json('reference');

        $this->assertSame(5000, $this->stripe->assertCalled('POST', '/v1/payment_intents')['params']['amount']);
        $intent = BillingIntent::query()->where('uuid', $reference)->sole();
        $this->assertEqualsWithDelta(20.0, (float) data_get($intent->metadata, 'joining_fee'), 0.001);

        $this->stubSucceededPaymentIntent();

        $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, 'stripe_reader', $reference),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertSuccessful()->assertJson(['success' => true]);

        $payment = Payment::query()->where('provider_payment_id', 'pi_reader_started')->sole();
        $this->assertEqualsWithDelta(50.0, (float) $payment->amount, 0.001);
        $this->assertEqualsWithDelta(20.0, (float) data_get($payment->metadata, 'joining_fee'), 0.001);
    }

    #[Test]
    public function a_reader_renewal_is_accepted_after_the_plan_moves_currency(): void
    {
        $gym = $this->createGym();
        $reader = $this->createReader($gym);
        $plan = $this->createPlan($gym, ['joining_fee' => 20.00]);
        $membership = $this->createExpiredMembership($gym, $plan);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN, $reader);

        $this->stripe->stub('POST', '/v1/customers', ['id' => 'cus_reader_started', 'object' => 'customer']);
        $this->stubReaderPaymentStart();

        $start = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'renewal', 'membership_id' => $membership->id, 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );
        $start->assertOk()->assertJson(['success' => true]);
        $reference = (string) $start->json('reference');

        // A renewal is not a joining: the plan price alone goes on the reader.
        $this->assertSame(3000, $this->stripe->assertCalled('POST', '/v1/payment_intents')['params']['amount']);

        $gym->forceFill(['currency' => 'EUR'])->save();
        $plan->forceFill(['currency' => 'EUR', 'price' => 35.00])->save();

        $this->stubSucceededPaymentIntent();

        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe_reader',
                'payment_token' => $reference,
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->assertJson(['success' => true]);

        $payment = Payment::query()->where('provider_payment_id', 'pi_reader_started')->sole();
        $this->assertSame('GBP', $payment->currency);
        $this->assertEqualsWithDelta(30.0, (float) $payment->amount, 0.001);
        $this->assertNull(data_get($payment->metadata, 'joining_fee'));
    }

    /**
     * @return array<string, string>
     */
    private function renewalMetadata(Gym $gym, KioskLink $link, Membership $membership, MembershipPlan $plan, string $currency, string $planPrice): array
    {
        return [
            'gym_id' => (string) $gym->id,
            'kiosk_token' => $link->token(),
            'membership_id' => (string) $membership->id,
            'membership_plan_id' => (string) $plan->id,
            'currency' => $currency,
            'plan_price' => $planPrice,
            'source' => 'kiosk_checkin_renewal',
            'save_card_for_renewals' => '0',
            'member_chose_auto_renew' => '0',
        ];
    }

    /**
     * @param  array<string, string>  $metadata
     */
    private function stubPaidSession(string $sessionId, array $metadata, int $amountTotal, string $currency = 'gbp'): void
    {
        $this->stripe->stub('GET', '/v1/checkout/sessions/'.$sessionId, [
            'id' => $sessionId,
            'object' => 'checkout.session',
            'payment_status' => 'paid',
            'amount_total' => $amountTotal,
            'currency' => $currency,
            'customer' => 'cus_kiosk_started',
            'payment_intent' => [
                'id' => 'pi_'.$sessionId,
                'object' => 'payment_intent',
                'payment_method' => [
                    'id' => 'pm_kiosk_started',
                    'object' => 'payment_method',
                    'card' => ['brand' => 'visa', 'last4' => '4242'],
                ],
            ],
            'metadata' => $metadata,
        ]);
    }

    private function stubReaderPaymentStart(): void
    {
        $this->stripe->stub('POST', '/v1/payment_intents', [
            'id' => 'pi_reader_started',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
        ]);

        $this->stripe->stub('POST', '/v1/terminal/readers/tmr_started/process_payment_intent', [
            'id' => 'tmr_started',
            'object' => 'terminal.reader',
            'action' => [
                'type' => 'process_payment_intent',
                'status' => 'in_progress',
                'process_payment_intent' => ['payment_intent' => 'pi_reader_started'],
            ],
        ]);
    }

    private function stubSucceededPaymentIntent(): void
    {
        $this->stripe->stub('GET', '/v1/payment_intents/pi_reader_started', [
            'id' => 'pi_reader_started',
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'latest_charge' => [
                'id' => 'ch_reader_started',
                'object' => 'charge',
                'payment_method_details' => [
                    'type' => 'card_present',
                    'card_present' => ['brand' => 'visa', 'last4' => '4242'],
                ],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function registrationBody(MembershipPlan $plan, string $provider, string $token): array
    {
        return [
            'first_name' => 'Nia',
            'last_name' => 'Fee',
            'email' => 'nia.fee@example.test',
            'phone' => '+447700900100',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'Sam Fee',
            'emergency_contact_phone' => '+447700900101',
            'membership_plan_id' => $plan->id,
            'transactional_consent' => true,
            'marketing_consent' => false,
            'waiver_accepted' => true,
            'pay_at_reception' => false,
            'payment_provider' => $provider,
            'payment_token' => $token,
            'photo_data' => 'data:image/jpeg;base64,'.base64_encode('fake-image-bytes'),
        ];
    }

    private function createGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'kiosk-started-'.uniqid(),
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
            'provider_account_id' => 'acct_test_kiosk_started',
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
            'currency' => 'GBP',
            'end_date' => now()->subDay()->toDateString(),
            'next_billing_date' => now()->subDay()->toDateString(),
            'expired_at' => now()->subDay(),
        ]);
    }

    private function createReader(Gym $gym): StripeTerminalReader
    {
        return StripeTerminalReader::query()->create([
            'gym_id' => $gym->id,
            'stripe_reader_id' => 'tmr_started',
            'stripe_location_id' => 'tml_test_started',
            'stripe_account_id' => 'acct_test_kiosk_started',
            'label' => 'Front desk',
            'device_type' => StripeTerminalReader::DEVICE_TYPE_S700,
            'serial_number' => 'STR-S700-0100',
            'status' => StripeTerminalReader::STATUS_ONLINE,
            'livemode' => false,
        ]);
    }

    private function createKioskLink(Gym $gym, string $type, ?StripeTerminalReader $reader = null): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => $type,
            'settings' => array_filter([
                'enabled' => true,
                'registration_payment_methods' => ['stripe'],
                'registration_pay_at_reception' => true,
                'card_reader_id' => $reader?->id,
            ], static fn ($value): bool => $value !== null),
        ]);
    }
}
