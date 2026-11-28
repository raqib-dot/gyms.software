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
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Taking a membership payment on the card reader beside a kiosk.
 *
 * The reader is not a checkout page: the kiosk asks for an amount to go on a
 * device, and the answer arrives whenever the member gets their card out. These
 * tests pin the parts of that which cost real money if they are wrong — the
 * reader is not double-booked, one tap is not spent twice, and a payment nobody
 * made never grants a membership.
 */
class KioskCardReaderPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_card_reader']);

        $this->stripe = FakeStripeHttpClient::install();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function registration_terminal_puts_the_amount_on_the_reader_assigned_to_it(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createReader($gym, 'Front desk');
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stubReaderPaymentStart();

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'status' => StripeTerminalPaymentService::STATUS_PROCESSING,
                'settled' => false,
                'reader_label' => 'Front desk',
            ]);

        $intentRequest = $this->stripe->assertCalled('POST', '/v1/payment_intents');
        $this->assertSame(['card_present'], $intentRequest['params']['payment_method_types']);
        $this->assertSame(3000, $intentRequest['params']['amount']);
        $this->assertSame('gbp', $intentRequest['params']['currency']);

        // Direct charges: everything must be aimed at the gym's own account.
        $this->assertSame('acct_test_kiosk', $this->stripe->accountHeaderFor('POST', '/v1/payment_intents'));

        $push = $this->stripe->assertCalled('POST', '/v1/terminal/readers/tmr_front_desk/process_payment_intent');
        $this->assertSame('pi_reader_1', $push['params']['payment_intent']);
        $this->assertSame('true', $push['params']['process_config']['enable_customer_cancellation']);
        $this->assertSame('true', $push['params']['process_config']['skip_tipping']);
    }

    #[Test]
    public function a_terminal_with_no_reader_assigned_says_so_instead_of_charging(): void
    {
        $gym = $this->createStripeReadyGym();
        $this->createReader($gym, 'Front desk');
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, null);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422)
            ->assertJson(['success' => false])
            ->assertJsonPath('message', 'No card reader is assigned to this terminal in Gym Settings > Terminals.');

        $this->stripe->assertNotCalled('POST', '/v1/payment_intents');
    }

    #[Test]
    public function a_reader_already_taking_a_payment_refuses_a_second_one(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createReader($gym, 'Front desk');
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stubReaderPaymentStart();
        // Still waiting for a card, so the first payment is still live.
        $this->stripe->stub('GET', '/v1/payment_intents/pi_reader_1', [
            'id' => 'pi_reader_1',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
        ]);
        $this->stripe->stub('GET', '/v1/terminal/readers/tmr_front_desk', [
            'id' => 'tmr_front_desk',
            'object' => 'terminal.reader',
            'action' => [
                'type' => 'process_payment_intent',
                'status' => 'in_progress',
                'process_payment_intent' => ['payment_intent' => 'pi_reader_1'],
            ],
        ]);

        $first = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );
        $first->assertOk();

        $second = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $second->assertStatus(422)
            ->assertJsonPath('message', 'That card reader is already taking a payment. Finish or cancel it first.');

        $this->assertCount(1, $this->stripe->requestsFor('POST', '/v1/payment_intents'));
    }

    #[Test]
    public function polling_reports_the_decline_the_reader_gave(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createReader($gym, 'Front desk');
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stubReaderPaymentStart();

        $start = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );
        $reference = (string) $start->json('reference');

        $this->stripe->stub('GET', '/v1/payment_intents/pi_reader_1', [
            'id' => 'pi_reader_1',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
        ]);
        $this->stripe->stub('GET', '/v1/terminal/readers/tmr_front_desk', [
            'id' => 'tmr_front_desk',
            'object' => 'terminal.reader',
            'action' => [
                'type' => 'process_payment_intent',
                'status' => 'failed',
                'failure_code' => 'card_declined',
                'failure_message' => 'Your card has insufficient funds.',
                'process_payment_intent' => ['payment_intent' => 'pi_reader_1'],
            ],
        ]);

        $status = $this->getJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments/'.$reference,
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $status->assertOk()->assertJson([
            'status' => StripeTerminalPaymentService::STATUS_FAILED,
            'settled' => true,
            'succeeded' => false,
            'failure_code' => 'card_declined',
            'failure_message' => 'Your card has insufficient funds.',
        ]);
    }

    #[Test]
    public function a_tapped_card_registers_the_member_and_keeps_the_card_for_renewals(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createReader($gym, 'Front desk');
        // A plan that renews itself is what makes the card worth keeping.
        $plan = $this->createPlan($gym, ['renewal_collection' => MembershipPlan::RENEWAL_COLLECTION_AUTOMATIC]);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stripe->stub('POST', '/v1/customers', ['id' => 'cus_reader_1', 'object' => 'customer']);
        $this->stubReaderPaymentStart();

        $start = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            [
                'purpose' => 'registration',
                'membership_plan_id' => $plan->id,
                'name' => 'Dana Reader',
                'email' => 'dana.reader@example.test',
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );
        $start->assertOk();
        $reference = (string) $start->json('reference');

        // Saving the card needs a customer on the intent and the consent flag
        // on the push, or Stripe mints no reusable card at all.
        $intentRequest = $this->stripe->assertCalled('POST', '/v1/payment_intents');
        $this->assertSame('cus_reader_1', $intentRequest['params']['customer']);
        $this->assertSame('off_session', $intentRequest['params']['setup_future_usage']);
        $push = $this->stripe->assertCalled('POST', '/v1/terminal/readers/tmr_front_desk/process_payment_intent');
        $this->assertSame('always', $push['params']['process_config']['allow_redisplay']);

        $this->stubSucceededPaymentIntent();

        $status = $this->getJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments/'.$reference,
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );
        $status->assertOk()->assertJson([
            'status' => StripeTerminalPaymentService::STATUS_SUCCEEDED,
            'succeeded' => true,
        ]);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, $reference),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertSuccessful()->assertJson(['success' => true]);

        // The PaymentIntent id is what the ledger records, not the reference,
        // so a reader sale reconciles against Stripe like any other.
        $payment = Payment::query()->where('gym_id', $gym->id)->latest('id')->first();
        $this->assertNotNull($payment);
        $this->assertSame('stripe', $payment->payment_provider);
        $this->assertSame('pi_reader_1', $payment->provider_payment_id);
        $this->assertSame(30.00, (float) $payment->amount);

        $member = User::query()->where('email', 'dana.reader@example.test')->first();
        $this->assertNotNull($member);
        $this->assertDatabaseHas('memberships', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
        ]);
    }

    #[Test]
    public function the_same_tap_cannot_be_spent_twice(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createReader($gym, 'Front desk');
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stubReaderPaymentStart();
        $start = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );
        $reference = (string) $start->json('reference');

        $this->stubSucceededPaymentIntent();

        $first = $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, $reference),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );
        $first->assertSuccessful();

        $second = $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, $reference, 'second.reader@example.test'),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $second->assertStatus(422)
            ->assertJsonPath('message', 'This card reader payment has already been used.');

        $this->assertSame(1, Payment::query()->where('provider_payment_id', 'pi_reader_1')->count());
    }

    #[Test]
    public function a_reference_from_another_gym_is_not_found(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createReader($gym, 'Front desk');
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $otherGym = $this->createStripeReadyGym('acct_test_other_gym');
        $strangersIntent = BillingIntent::query()->create([
            'gym_id' => $otherGym->id,
            'provider' => StripeTerminalPaymentService::PROVIDER,
            'flow_type' => StripeTerminalPaymentService::FLOW_REGISTRATION,
            'status' => StripeTerminalPaymentService::STATUS_SUCCEEDED,
            'amount' => 30.00,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'pi_someone_else',
        ]);

        $response = $this->getJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments/'.$strangersIntent->uuid,
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(404);

        $registration = $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, (string) $strangersIntent->uuid),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $registration->assertStatus(422)
            ->assertJsonPath('message', 'That card reader payment was not found.');
    }

    #[Test]
    public function a_sign_in_terminal_renews_an_expired_membership_on_the_reader(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createReader($gym, 'Front desk');
        $plan = $this->createPlan($gym);
        $membership = $this->createExpiredMembership($gym, $plan);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN, $reader);

        // The membership renews automatically, so the card is kept against a
        // Stripe customer made from the member on file.
        $this->stripe->stub('POST', '/v1/customers', ['id' => 'cus_reader_renewal', 'object' => 'customer']);
        $this->stubReaderPaymentStart();

        $start = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            [
                'purpose' => 'renewal',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $start->assertOk()->assertJson(['success' => true]);

        $customerRequest = $this->stripe->assertCalled('POST', '/v1/customers');
        $this->assertSame($membership->user->email, $customerRequest['params']['email']);
        $this->assertSame('off_session', $this->stripe->assertCalled('POST', '/v1/payment_intents')['params']['setup_future_usage']);
        $reference = (string) $start->json('reference');

        $this->stubSucceededPaymentIntent();

        $complete = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe_reader',
                'payment_token' => $reference,
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $complete->assertOk()->assertJson(['success' => true]);

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'payment_provider' => 'stripe',
            'provider_payment_id' => 'pi_reader_1',
        ]);
        $this->assertNotSame(
            Membership::STATUS_EXPIRED,
            (string) $membership->fresh()->status
        );
    }

    #[Test]
    public function a_member_renewing_on_the_reader_can_switch_to_automatic_renewal(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createReader($gym, 'Front desk');
        $plan = $this->createPlan($gym, ['renewal_collection' => MembershipPlan::RENEWAL_COLLECTION_MEMBER_CHOICE]);
        $membership = $this->createExpiredMembership($gym, $plan);
        // Paying at the gym until now, which is who the question is for.
        $membership->forceFill(['auto_renew' => false, 'next_billing_date' => null])->save();
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN, $reader);

        // The renewal screen is told to ask for this plan.
        $gymModel = $gym->fresh();
        $options = (new \ReflectionMethod(\App\Http\Controllers\KioskController::class, 'buildRenewalPlanOptionsForMembership'))
            ->invoke(app(\App\Http\Controllers\KioskController::class), $gymModel, $membership->fresh('membershipPlan'));
        $this->assertTrue(collect($options['plans'])->firstWhere('id', $plan->id)['asks_renewal']);

        $this->stripe->stub('POST', '/v1/customers', ['id' => 'cus_reader_1', 'object' => 'customer']);
        $this->stubReaderPaymentStart();

        $start = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            [
                'purpose' => 'renewal',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
                'auto_renew' => true,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );
        $start->assertOk()->assertJson(['success' => true]);
        $reference = (string) $start->json('reference');

        // The yes has to reach Stripe with the payment, or there is no card
        // to charge next time.
        $intentRequest = $this->stripe->assertCalled('POST', '/v1/payment_intents');
        $this->assertSame('off_session', $intentRequest['params']['setup_future_usage']);

        $this->stubSucceededPaymentIntent();

        $complete = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe_reader',
                'payment_token' => $reference,
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $complete->assertOk()->assertJson(['success' => true, 'auto_renew' => true]);

        $membership->refresh();
        $this->assertTrue((bool) $membership->auto_renew);
        $this->assertSame('kiosk_renewal', $membership->renewal_preference_source);
        $this->assertNotNull($membership->next_billing_date);
        $this->assertTrue($membership->next_billing_date->isFuture());

        // Counted as recurring revenue from the first payment.
        $payment = Payment::query()->where('provider_payment_id', 'pi_reader_1')->first();
        $this->assertNotNull($payment);
        $this->assertTrue((bool) $payment->is_recurring);
    }

    #[Test]
    public function a_member_who_says_no_on_the_renewal_screen_keeps_paying_at_the_gym(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createReader($gym, 'Front desk');
        $plan = $this->createPlan($gym, ['renewal_collection' => MembershipPlan::RENEWAL_COLLECTION_MEMBER_CHOICE]);
        $membership = $this->createExpiredMembership($gym, $plan);
        $membership->forceFill(['auto_renew' => false, 'next_billing_date' => null])->save();
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN, $reader);

        $this->stubReaderPaymentStart();

        $start = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            [
                'purpose' => 'renewal',
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
                'auto_renew' => false,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );
        $start->assertOk();

        $this->stubSucceededPaymentIntent();

        $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/renewal/complete',
            [
                'provider' => 'stripe_reader',
                'payment_token' => (string) $start->json('reference'),
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->assertJson(['success' => true, 'auto_renew' => false]);

        $this->assertFalse((bool) $membership->fresh()->auto_renew);
        $this->assertFalse((bool) Payment::query()->where('provider_payment_id', 'pi_reader_1')->value('is_recurring'));
    }

    #[Test]
    public function cancelling_after_the_card_was_tapped_keeps_the_payment(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createReader($gym, 'Front desk');
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stubReaderPaymentStart();
        $start = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );
        $reference = (string) $start->json('reference');

        // The member got their card in just as somebody reached for Cancel.
        $this->stubSucceededPaymentIntent();

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments/'.$reference.'/cancel',
            [],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        // Recording this as cancelled would take the money and give nothing back.
        $response->assertOk()->assertJson([
            'status' => StripeTerminalPaymentService::STATUS_SUCCEEDED,
            'succeeded' => true,
        ]);

        $this->assertSame(
            StripeTerminalPaymentService::STATUS_SUCCEEDED,
            (string) BillingIntent::query()->where('uuid', $reference)->value('status')
        );

        // And it is still spendable, so the member gets what they paid for.
        $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationBody($plan, $reference),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertSuccessful();
    }

    #[Test]
    public function a_card_being_authorised_is_not_written_off_when_the_timer_runs_out(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createReader($gym, 'Front desk');
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stubReaderPaymentStart();
        $start = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );
        $reference = (string) $start->json('reference');

        // The wait is over, but the card is in the reader and the bank is
        // thinking about it. 'processing' means the money may already be moving.
        BillingIntent::query()->where('uuid', $reference)->update(['expires_at' => now()->subMinute()]);

        $this->stripe->stub('GET', '/v1/payment_intents/pi_reader_1', [
            'id' => 'pi_reader_1',
            'object' => 'payment_intent',
            'status' => 'processing',
        ]);
        $this->stripe->stub('GET', '/v1/terminal/readers/tmr_front_desk', [
            'id' => 'tmr_front_desk',
            'object' => 'terminal.reader',
            'action' => [
                'type' => 'process_payment_intent',
                'status' => 'in_progress',
                'process_payment_intent' => ['payment_intent' => 'pi_reader_1'],
            ],
        ]);

        $status = $this->getJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments/'.$reference,
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $status->assertOk()->assertJson([
            'status' => StripeTerminalPaymentService::STATUS_PROCESSING,
            'settled' => false,
        ]);

        // Nothing may be taken back off the reader while a card is in it.
        $this->stripe->assertNotCalled('POST', '/v1/payment_intents/pi_reader_1/cancel');
        $this->stripe->assertNotCalled('POST', '/v1/terminal/readers/tmr_front_desk/cancel_action');
    }

    /**
     * Everything Stripe is asked for between "put it on the reader" and the tap.
     */
    private function stubReaderPaymentStart(): void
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

    /**
     * A tap that went through, carrying the reusable card Stripe minted from it.
     */
    private function stubSucceededPaymentIntent(): void
    {
        $this->stripe->stub('GET', '/v1/payment_intents/pi_reader_1', [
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
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function registrationBody(MembershipPlan $plan, string $reference, string $email = 'dana.reader@example.test'): array
    {
        return [
            'first_name' => 'Dana',
            'last_name' => 'Reader',
            'email' => $email,
            'phone' => '+447700900000',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'Sam Reader',
            'emergency_contact_phone' => '+447700900001',
            'membership_plan_id' => $plan->id,
            'transactional_consent' => true,
            'marketing_consent' => false,
            'waiver_accepted' => true,
            'pay_at_reception' => false,
            'payment_provider' => 'stripe_reader',
            'payment_token' => $reference,
            'photo_data' => 'data:image/jpeg;base64,'.base64_encode('fake-image-bytes'),
        ];
    }

    private function createReader(Gym $gym, string $label): StripeTerminalReader
    {
        return StripeTerminalReader::query()->create([
            'gym_id' => $gym->id,
            'stripe_reader_id' => 'tmr_front_desk',
            'stripe_location_id' => 'tml_test_1',
            'stripe_account_id' => 'acct_test_kiosk',
            'label' => $label,
            'device_type' => StripeTerminalReader::DEVICE_TYPE_S700,
            'serial_number' => 'STR-S700-0001',
            'status' => StripeTerminalReader::STATUS_ONLINE,
            'livemode' => false,
        ]);
    }

    private function createStripeReadyGym(string $accountId = 'acct_test_kiosk'): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'kiosk-card-reader-'.uniqid(),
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
            'provider_account_id' => $accountId,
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
