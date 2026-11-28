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
use App\Models\User;
use App\Services\StripeTerminalPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Reader payments that end at an awkward moment, and reader payments spent on
 * the wrong kiosk flow.
 */
class KioskCardReaderSettleFixesTest extends TestCase
{
    use RefreshDatabase;

    protected FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_card_reader_fixes']);

        $this->stripe = FakeStripeHttpClient::install();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_card_tapped_as_the_timer_runs_out_is_kept_not_written_off(): void
    {
        // Stripe answers "still waiting for a card" once, then refuses the
        // cancel because the tap is being authorised, and the authorisation
        // goes through.
        $stripe = new class extends FakeStripeHttpClient
        {
            public ?array $afterCancel = null;

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $response = parent::request($method, $absUrl, $headers, $params, $hasFile, $apiMode, $maxNetworkRetries);

                $path = (string) parse_url((string) $absUrl, PHP_URL_PATH);
                if (strtoupper((string) $method) === 'POST' && $path === '/v1/payment_intents/pi_reader_1/cancel' && $this->afterCancel !== null) {
                    $this->stub('GET', '/v1/payment_intents/pi_reader_1', $this->afterCancel);
                }

                return $response;
            }
        };
        ApiRequestor::setHttpClient($stripe);
        $this->stripe = $stripe;

        $gym = $this->createStripeReadyGym();
        $reader = $this->createCountertopReader($gym);
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stubCountertopStart();
        $reference = (string) $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->json('reference');

        BillingIntent::query()->where('uuid', $reference)->update(['expires_at' => now()->subSecond()]);

        $stripe->stub('GET', '/v1/payment_intents/pi_reader_1', [
            'id' => 'pi_reader_1',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
        ]);
        $stripe->stub('GET', '/v1/terminal/readers/tmr_front_desk', [
            'id' => 'tmr_front_desk',
            'object' => 'terminal.reader',
            'action' => [
                'type' => 'process_payment_intent',
                'status' => 'in_progress',
                'process_payment_intent' => ['payment_intent' => 'pi_reader_1'],
            ],
        ]);
        $stripe->stubError('POST', '/v1/terminal/readers/tmr_front_desk/cancel_action', [
            'type' => 'invalid_request_error',
            'code' => 'terminal_reader_busy',
            'message' => 'Reader is currently busy processing another request.',
        ]);
        $stripe->stubError('POST', '/v1/payment_intents/pi_reader_1/cancel', [
            'type' => 'invalid_request_error',
            'code' => 'payment_intent_unexpected_state',
            'message' => 'This PaymentIntent is being confirmed and cannot be canceled.',
        ]);
        $stripe->afterCancel = $this->succeededPaymentIntentBody();

        $status = $this->getJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments/'.$reference,
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $status->assertOk()->assertJson([
            'status' => StripeTerminalPaymentService::STATUS_SUCCEEDED,
            'succeeded' => true,
        ]);
    }

    #[Test]
    public function a_refused_cancel_keeps_the_payment_open_until_stripe_has_the_answer(): void
    {
        // Stripe refuses the cancel because the tap is being confirmed, but
        // the re-read comes back first and still says "waiting for a card".
        $gym = $this->createStripeReadyGym();
        $reader = $this->createCountertopReader($gym);
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);
        $headers = ['X-Kiosk-Secret' => (string) $link->secret()];

        $this->stubCountertopStart();
        $reference = (string) $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            $headers
        )->assertOk()->json('reference');

        BillingIntent::query()->where('uuid', $reference)->update(['expires_at' => now()->subSecond()]);

        $this->stripe->stub('GET', '/v1/payment_intents/pi_reader_1', [
            'id' => 'pi_reader_1',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
        ]);
        $this->stubRefusedRelease();

        $first = $this->getJson('/api/kiosk/'.$link->token().'/card-reader/payments/'.$reference, $headers)->assertOk();
        $this->assertNotSame(StripeTerminalPaymentService::STATUS_FAILED, $first->json('status'), 'a charged card was written off as a timeout');
        $this->assertFalse((bool) $first->json('succeeded'));

        // The confirmation lands. The next poll records the payment.
        $this->stripe->stub('GET', '/v1/payment_intents/pi_reader_1', $this->succeededPaymentIntentBody());

        $this->getJson('/api/kiosk/'.$link->token().'/card-reader/payments/'.$reference, $headers)
            ->assertOk()
            ->assertJson([
                'status' => StripeTerminalPaymentService::STATUS_SUCCEEDED,
                'succeeded' => true,
            ]);
    }

    #[Test]
    public function a_refused_cancel_is_written_off_once_the_grace_period_has_passed(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createCountertopReader($gym);
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);
        $headers = ['X-Kiosk-Secret' => (string) $link->secret()];

        $this->stubCountertopStart();
        $reference = (string) $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            $headers
        )->assertOk()->json('reference');

        BillingIntent::query()->where('uuid', $reference)->update([
            'expires_at' => now()->subSeconds(StripeTerminalPaymentService::CANCEL_REFUSED_GRACE_SECONDS + 1),
        ]);

        $this->stripe->stub('GET', '/v1/payment_intents/pi_reader_1', [
            'id' => 'pi_reader_1',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
        ]);
        $this->stubRefusedRelease();

        $this->getJson('/api/kiosk/'.$link->token().'/card-reader/payments/'.$reference, $headers)
            ->assertOk()
            ->assertJson([
                'status' => StripeTerminalPaymentService::STATUS_FAILED,
                'failure_code' => 'timed_out',
            ]);
    }

    #[Test]
    public function cancel_pressed_as_a_card_is_confirmed_does_not_throw_the_payment_away(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createCountertopReader($gym);
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);
        $headers = ['X-Kiosk-Secret' => (string) $link->secret()];

        $this->stubCountertopStart();
        $reference = (string) $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            $headers
        )->assertOk()->json('reference');

        $this->stripe->stub('GET', '/v1/payment_intents/pi_reader_1', [
            'id' => 'pi_reader_1',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
        ]);
        $this->stubRefusedRelease();

        $this->postJson('/api/kiosk/'.$link->token().'/card-reader/payments/'.$reference.'/cancel', [], $headers);

        $this->assertNotSame(
            StripeTerminalPaymentService::STATUS_CANCELED,
            (string) BillingIntent::query()->where('uuid', $reference)->value('status'),
            'a cancel Stripe refused was recorded as a cancellation'
        );

        $this->stripe->stub('GET', '/v1/payment_intents/pi_reader_1', $this->succeededPaymentIntentBody());

        $this->getJson('/api/kiosk/'.$link->token().'/card-reader/payments/'.$reference, $headers)
            ->assertOk()
            ->assertJson(['status' => StripeTerminalPaymentService::STATUS_SUCCEEDED]);
    }

    /**
     * The reader is busy and Stripe will not cancel the PaymentIntent: a card
     * is being confirmed.
     */
    private function stubRefusedRelease(): void
    {
        $this->stripe->stub('GET', '/v1/terminal/readers/tmr_front_desk', [
            'id' => 'tmr_front_desk',
            'object' => 'terminal.reader',
            'action' => [
                'type' => 'process_payment_intent',
                'status' => 'in_progress',
                'process_payment_intent' => ['payment_intent' => 'pi_reader_1'],
            ],
        ]);
        $this->stripe->stubError('POST', '/v1/terminal/readers/tmr_front_desk/cancel_action', [
            'type' => 'invalid_request_error',
            'code' => 'terminal_reader_busy',
            'message' => 'Reader is currently busy processing another request.',
        ]);
        $this->stripe->stubError('POST', '/v1/payment_intents/pi_reader_1/cancel', [
            'type' => 'invalid_request_error',
            'code' => 'payment_intent_unexpected_state',
            'message' => 'This PaymentIntent is being confirmed and cannot be canceled.',
        ]);
    }

    #[Test]
    public function a_timed_out_payment_nobody_tapped_is_still_written_off(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createCountertopReader($gym);
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stubCountertopStart();
        $reference = (string) $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->json('reference');

        BillingIntent::query()->where('uuid', $reference)->update(['expires_at' => now()->subSecond()]);

        $this->stripe->stub('GET', '/v1/payment_intents/pi_reader_1', [
            'id' => 'pi_reader_1',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
        ]);
        $this->stripe->stub('GET', '/v1/terminal/readers/tmr_front_desk', [
            'id' => 'tmr_front_desk',
            'object' => 'terminal.reader',
            'action' => null,
        ]);
        $this->stripe->stub('POST', '/v1/terminal/readers/tmr_front_desk/cancel_action', [
            'id' => 'tmr_front_desk',
            'object' => 'terminal.reader',
        ]);
        $this->stripe->stub('POST', '/v1/payment_intents/pi_reader_1/cancel', [
            'id' => 'pi_reader_1',
            'object' => 'payment_intent',
            'status' => 'canceled',
        ]);

        $this->getJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments/'.$reference,
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->assertJson([
            'status' => StripeTerminalPaymentService::STATUS_FAILED,
            'failure_code' => 'timed_out',
        ]);
    }

    #[Test]
    public function try_again_after_a_decline_on_a_bluetooth_reader_starts_a_new_payment(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createBluetoothReader($gym);
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stubBluetoothCreate('pi_bt_1');
        $firstReference = (string) $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->json('reference');

        // The card was declined. The tablet shows "Try again"; Stripe keeps
        // the PaymentIntent open for another card.
        $this->stripe->stub('GET', '/v1/payment_intents/pi_bt_1', [
            'id' => 'pi_bt_1',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
            'last_payment_error' => [
                'code' => 'card_declined',
                'message' => 'Your card was declined.',
            ],
        ]);
        $this->stripe->stub('POST', '/v1/payment_intents/pi_bt_1/cancel', [
            'id' => 'pi_bt_1',
            'object' => 'payment_intent',
            'status' => 'canceled',
        ]);
        $this->stubBluetoothCreate('pi_bt_2');

        $retry = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $retry->assertOk()->assertJson(['success' => true]);
        $this->assertSame('pi_bt_2_secret_test', $retry->json('client_secret'));

        $this->stripe->assertCalled('POST', '/v1/payment_intents/pi_bt_1/cancel');
        $this->assertSame(
            StripeTerminalPaymentService::STATUS_CANCELED,
            (string) BillingIntent::query()->where('uuid', $firstReference)->value('status')
        );
    }

    #[Test]
    public function paying_again_for_a_renewal_the_reader_already_took_hands_back_the_first_payment(): void
    {
        // The tablet lost its network as the card was confirmed. Its SDK said
        // the payment failed, Stripe took the money, and the member is asked
        // to pay again.
        $gym = $this->createStripeReadyGym();
        $reader = $this->createBluetoothReader($gym);
        $plan = $this->createPlan($gym);
        $membership = $this->createExpiredMembership($gym, $plan);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN, $reader);
        $headers = ['X-Kiosk-Secret' => (string) $link->secret()];
        $body = ['purpose' => 'renewal', 'membership_id' => $membership->id, 'membership_plan_id' => $plan->id];

        $this->stripe->stub('POST', '/v1/customers', ['id' => 'cus_reader_renewal', 'object' => 'customer']);
        $this->stubBluetoothCreate('pi_bt_1');
        $firstReference = (string) $this->postJson('/api/kiosk/'.$link->token().'/card-reader/payments', $body, $headers)
            ->assertOk()->json('reference');

        $this->stripe->stub('GET', '/v1/payment_intents/pi_bt_1', ['id' => 'pi_bt_1'] + $this->succeededPaymentIntentBody());
        $this->stubBluetoothCreate('pi_bt_2');

        $retry = $this->postJson('/api/kiosk/'.$link->token().'/card-reader/payments', $body, $headers);

        $retry->assertOk()->assertJson([
            'reference' => $firstReference,
            'succeeded' => true,
            // Nothing for the tablet's SDK to collect.
            'client_secret' => '',
        ]);
        $this->assertCount(1, $this->stripe->requestsFor('POST', '/v1/payment_intents'), 'the member was charged a second time');

        // Once the renewal is on the books the payment is spent, and the next
        // one is a new charge.
        Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $membership->user_id,
            'membership_id' => $membership->id,
            'payment_provider' => 'stripe',
            'provider_payment_id' => 'pi_bt_1',
        ]);

        $next = $this->postJson('/api/kiosk/'.$link->token().'/card-reader/payments', $body, $headers);

        $next->assertOk();
        $this->assertNotSame($firstReference, (string) $next->json('reference'));
        $this->assertSame('pi_bt_2_secret_test', $next->json('client_secret'));
    }

    #[Test]
    public function another_tablet_still_cannot_take_over_a_bluetooth_reader_mid_payment(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createBluetoothReader($gym);
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);
        $otherLink = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stubBluetoothCreate('pi_bt_1');
        $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk();

        $this->stripe->stub('GET', '/v1/payment_intents/pi_bt_1', [
            'id' => 'pi_bt_1',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
        ]);

        $this->postJson(
            '/api/kiosk/'.$otherLink->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $otherLink->secret()]
        )->assertStatus(422);

        $this->stripe->assertNotCalled('POST', '/v1/payment_intents/pi_bt_1/cancel');
    }

    #[Test]
    public function a_reader_payment_taken_for_a_new_member_cannot_renew_a_membership(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createCountertopReader($gym);
        $plan = $this->createPlan($gym);
        $membership = $this->createExpiredMembership($gym, $plan);
        $registrationLink = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);
        $signInLink = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN, $reader);

        $this->stubCountertopStart();
        $reference = (string) $this->postJson(
            '/api/kiosk/'.$registrationLink->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $registrationLink->secret()]
        )->assertOk()->json('reference');

        $this->stripe->stub('GET', '/v1/payment_intents/pi_reader_1', $this->succeededPaymentIntentBody());

        $this->postJson(
            '/api/kiosk/'.$signInLink->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe_reader',
                'payment_token' => $reference,
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $signInLink->secret()]
        )->assertStatus(422)->assertJsonPath('success', false);

        $this->assertSame(0, Payment::query()->where('provider_payment_id', 'pi_reader_1')->count());
        $this->assertSame(Membership::STATUS_EXPIRED, (string) $membership->fresh()->status);
    }

    #[Test]
    public function a_reader_payment_taken_for_a_renewal_cannot_register_a_new_member(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createCountertopReader($gym);
        $plan = $this->createPlan($gym);
        $membership = $this->createExpiredMembership($gym, $plan);
        $registrationLink = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);
        $signInLink = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN, $reader);

        $this->stripe->stub('POST', '/v1/customers', ['id' => 'cus_reader_renewal', 'object' => 'customer']);
        $this->stubCountertopStart();
        $reference = (string) $this->postJson(
            '/api/kiosk/'.$signInLink->token().'/card-reader/payments',
            ['purpose' => 'renewal', 'membership_id' => $membership->id, 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $signInLink->secret()]
        )->assertOk()->json('reference');

        $this->stripe->stub('GET', '/v1/payment_intents/pi_reader_1', $this->succeededPaymentIntentBody());

        $this->postJson(
            '/api/kiosk/'.$registrationLink->token().'/register/member',
            [
                'first_name' => 'Nia',
                'last_name' => 'Newcomer',
                'email' => 'nia.newcomer@example.test',
                'phone' => '+447700900000',
                'date_of_birth' => '1990-01-01',
                'emergency_contact_name' => 'Sam Newcomer',
                'emergency_contact_phone' => '+447700900001',
                'membership_plan_id' => $plan->id,
                'transactional_consent' => true,
                'marketing_consent' => false,
                'waiver_accepted' => true,
                'pay_at_reception' => false,
                'payment_provider' => 'stripe_reader',
                'payment_token' => $reference,
                'photo_data' => 'data:image/jpeg;base64,'.base64_encode('fake-image-bytes'),
            ],
            ['X-Kiosk-Secret' => (string) $registrationLink->secret()]
        )->assertStatus(422)->assertJsonPath('success', false);

        $this->assertDatabaseMissing('users', ['email' => 'nia.newcomer@example.test']);
        $this->assertSame(0, Payment::query()->where('provider_payment_id', 'pi_reader_1')->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function succeededPaymentIntentBody(): array
    {
        return [
            'id' => 'pi_reader_1',
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount' => 3000,
            'currency' => 'gbp',
            'customer' => 'cus_reader_1',
            'latest_charge' => [
                'id' => 'ch_reader_1',
                'object' => 'charge',
                'payment_method_details' => [
                    'type' => 'card_present',
                    'card_present' => [
                        'brand' => 'visa',
                        'last4' => '4242',
                        'generated_card' => 'pm_reader_generated_1',
                    ],
                ],
            ],
        ];
    }

    private function stubCountertopStart(): void
    {
        $this->stripe->stub('POST', '/v1/payment_intents', [
            'id' => 'pi_reader_1',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
            'amount' => 3000,
            'currency' => 'gbp',
        ]);

        $this->stripe->stub('POST', '/v1/terminal/readers/tmr_front_desk/process_payment_intent', [
            'id' => 'tmr_front_desk',
            'object' => 'terminal.reader',
            'action' => [
                'type' => 'process_payment_intent',
                'status' => 'in_progress',
                'process_payment_intent' => ['payment_intent' => 'pi_reader_1'],
            ],
        ]);
    }

    private function stubBluetoothCreate(string $paymentIntentId): void
    {
        $this->stripe->stub('POST', '/v1/payment_intents', [
            'id' => $paymentIntentId,
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
            'client_secret' => $paymentIntentId.'_secret_test',
            'amount' => 3000,
            'currency' => 'gbp',
        ]);
    }

    private function createCountertopReader(Gym $gym): StripeTerminalReader
    {
        return StripeTerminalReader::query()->create([
            'gym_id' => $gym->id,
            'stripe_reader_id' => 'tmr_front_desk',
            'stripe_location_id' => 'tml_test_1',
            'stripe_account_id' => 'acct_test_kiosk',
            'label' => 'Front desk',
            'device_type' => StripeTerminalReader::DEVICE_TYPE_S700,
            'serial_number' => 'STR-S700-0001',
            'status' => StripeTerminalReader::STATUS_ONLINE,
            'livemode' => false,
        ]);
    }

    private function createBluetoothReader(Gym $gym): StripeTerminalReader
    {
        $reader = new StripeTerminalReader;

        $reader->forceFill([
            'gym_id' => $gym->id,
            'stripe_reader_id' => null,
            'stripe_location_id' => 'tml_test_1',
            'stripe_account_id' => 'acct_test_kiosk',
            'label' => 'Front desk handheld',
            'device_type' => StripeTerminalReader::DEVICE_TYPE_WISEPAD3,
            'serial_number' => 'WSP-TEST-0001',
            'status' => null,
            'livemode' => false,
        ])->save();

        return $reader->refresh();
    }

    private function createStripeReadyGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'kiosk-reader-fixes-'.uniqid(),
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

    private function createKioskLink(Gym $gym, string $type, ?StripeTerminalReader $reader): KioskLink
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
