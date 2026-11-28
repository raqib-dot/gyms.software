<?php

namespace Tests\Feature;

use App\Events\PaymentFailed;
use App\Events\PaymentSucceeded;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use App\Services\StripeConnectedAccountService;
use App\Services\StripeMemberBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Events from a gym's own Stripe account only started reaching us once the
 * Connect secret was checked, and Stripe retries a delivery for days. An
 * event can therefore arrive long after its payment was settled some other
 * way: a retry that replaced it, a payment at the desk, a refund. Only a
 * payment that is still open may be settled by one.
 */
class StripeConnectLatePaymentEventsTest extends TestCase
{
    use RefreshDatabase;

    private const CONNECT_SECRET = 'whsec_connect_late_events';

    private const ACCOUNT = 'acct_late_events';

    protected function setUp(): void
    {
        parent::setUp();

        FakeStripeHttpClient::install();
        GymPaymentConnection::flushStorageReadyMemo();
        config()->set('services.stripe.webhook_secret', 'whsec_platform_late_events');
        config()->set('services.stripe.secret', 'sk_test_platform_late_events');
        config()->set('services.stripe_connect.webhook_secret_sandbox', '');
        config()->set('services.stripe_connect.webhook_secret_live', '');
        // No platform fee, so the charge is all these tests look at.
        config()->set('services.stripe_accounts.application_fee_percent', 0);
        config()->set('services.stripe_accounts.application_fee_fixed_minor', 0);
        Setting::set('services.stripe_connect.webhook_secret_sandbox', self::CONNECT_SECRET, 'encrypted');

        Mail::fake();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_late_decline_for_an_attempt_a_retry_replaced_leaves_the_member_paid(): void
    {
        [, $membership] = $this->currentMember();
        $nextDue = $membership->next_billing_date->toDateString();
        [$replaced] = $this->replacedAttemptAndItsPaidRetry($membership);

        $this->postEvent($this->intentEvent('payment_intent.payment_failed', 'pi_late_decline', $replaced))->assertOk();

        $replaced->refresh();
        $this->assertSame('cancelled', $replaced->status);
        $this->assertSame(0, (int) $replaced->retry_count);
        $this->assertNull($replaced->next_retry_at);
        $this->assertNull(data_get($replaced->metadata, 'failure_recorded_at'));

        $membership->refresh();
        $this->assertFalse($membership->isPastDue());
        $this->assertSame($nextDue, $membership->next_billing_date->toDateString());
        $this->assertSame(0, Payment::query()->where('membership_id', $membership->id)->where('status', 'failed')->count());
    }

    #[Test]
    public function a_late_decline_after_the_member_paid_at_the_desk_leaves_them_paid(): void
    {
        [, $membership] = $this->currentMember();
        // Withdrawn by settleOutOfBand when the member paid at reception.
        $withdrawn = $this->offSessionAttempt($membership, 'cancelled', [
            'superseded_by_payment_id' => 999999,
            'superseded_at' => now()->toIso8601String(),
        ]);

        $this->postEvent($this->intentEvent('payment_intent.payment_failed', 'pi_desk_paid', $withdrawn))->assertOk();

        $this->assertSame('cancelled', $withdrawn->fresh()->status);
        $this->assertNull($withdrawn->fresh()->next_retry_at);
        $this->assertFalse($membership->fresh()->isPastDue());
    }

    #[Test]
    public function a_late_success_for_a_refunded_payment_leaves_it_refunded(): void
    {
        [, $membership] = $this->currentMember();
        $refunded = $this->offSessionAttempt($membership, 'refunded');
        $refunded->forceFill(['refund_amount' => 30, 'refunded_at' => now()])->save();
        // A later period the member still owes: recording the refunded
        // payment as paid would have cancelled it.
        $owed = $this->offSessionAttempt($membership, 'failed', [], now()->addMonth());

        Event::fake([PaymentSucceeded::class]);

        $this->postEvent($this->intentEvent('payment_intent.succeeded', 'pi_refunded_late', $refunded))->assertOk();

        $this->assertSame('refunded', $refunded->fresh()->status);
        $this->assertSame('failed', $owed->fresh()->status);
        Event::assertNotDispatched(PaymentSucceeded::class);
    }

    #[Test]
    public function money_for_a_replaced_attempt_is_noted_for_staff_not_recorded(): void
    {
        [, $membership] = $this->currentMember();
        [$replaced, $retry] = $this->replacedAttemptAndItsPaidRetry($membership);
        $owed = $this->offSessionAttempt($membership, 'failed', [], now()->addMonth());

        Event::fake([PaymentSucceeded::class]);

        $this->postEvent($this->intentEvent('payment_intent.succeeded', 'pi_replaced_paid', $replaced))->assertOk();

        $replaced->refresh();
        $this->assertSame('cancelled', $replaced->status);
        $this->assertSame('pi_replaced_paid', data_get($replaced->metadata, 'paid_after_withdrawal.payment_intent_id'));
        $this->assertSame((int) $retry->id, (int) data_get($replaced->metadata, 'superseded_by_payment_id'));
        $this->assertSame('failed', $owed->fresh()->status);
        Event::assertNotDispatched(PaymentSucceeded::class);
    }

    #[Test]
    public function a_decline_for_an_open_attempt_is_still_recorded(): void
    {
        [, $membership] = $this->currentMember();
        $open = $this->offSessionAttempt($membership, 'pending');

        $this->postEvent($this->intentEvent('payment_intent.payment_failed', 'pi_open_decline', $open))->assertOk();

        $open->refresh();
        $this->assertSame('failed', $open->status);
        $this->assertSame(1, (int) $open->retry_count);
        $this->assertSame('pi_open_decline', $open->provider_payment_id);
        $this->assertTrue($membership->fresh()->isPastDue());
    }

    #[Test]
    public function a_late_success_for_a_declined_attempt_still_settles_it(): void
    {
        [, $membership] = $this->currentMember();
        $declined = $this->offSessionAttempt($membership, 'failed');
        app(\App\Services\MembershipBillingStateService::class)->recordFailure($declined, 'Card declined', notify: false);
        $this->assertTrue($membership->fresh()->isPastDue());

        $this->postEvent($this->intentEvent('payment_intent.succeeded', 'pi_declined_then_paid', $declined))->assertOk();

        $declined->refresh();
        $this->assertSame('succeeded', $declined->status);
        $this->assertNull($declined->next_retry_at);
        $this->assertFalse($membership->fresh()->isPastDue());
    }

    #[Test]
    public function a_failure_for_a_withdrawn_subscription_invoice_leaves_the_member_paid(): void
    {
        [$gym, $membership] = $this->currentMember();
        MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $membership->user_id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_late_invoice',
            'provider_subscription_id' => 'sub_late_invoice',
            'subscription_status' => 'active',
        ]);
        $nextDue = $membership->next_billing_date->toDateString();

        // cancelOpenRecurringPayments withdrew it when the member paid at the
        // desk; voiding it at Stripe did not get there in time.
        $withdrawn = Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $membership->user_id,
            'membership_id' => $membership->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'provider_payment_id' => 'in_late_withdrawn',
            'amount' => 30,
            'currency' => 'GBP',
            'status' => 'cancelled',
            'is_recurring' => true,
            'billing_period_start' => now()->subMonth()->startOfDay(),
            'billing_period_end' => now()->subDay()->endOfDay(),
            'metadata' => [
                'stripe_subscription_id' => 'sub_late_invoice',
                'stripe_invoice_id' => 'in_late_withdrawn',
                'superseded_by_payment_id' => 999999,
            ],
        ]);

        $this->postEvent([
            'id' => 'evt_in_late_withdrawn',
            'object' => 'event',
            'type' => 'invoice.payment_failed',
            'account' => self::ACCOUNT,
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'in_late_withdrawn',
                'object' => 'invoice',
                'subscription' => 'sub_late_invoice',
                'customer' => 'cus_late_invoice',
                'billing_reason' => 'subscription_cycle',
                'currency' => 'gbp',
                'amount_due' => 3000,
                'amount_paid' => 0,
                'status' => 'open',
                'last_payment_error' => ['message' => 'Your card was declined.', 'code' => 'card_declined'],
            ]],
        ])->assertOk();

        $this->assertSame('cancelled', $withdrawn->fresh()->status);
        $membership->refresh();
        $this->assertFalse($membership->isPastDue());
        $this->assertSame($nextDue, $membership->next_billing_date->toDateString());
    }

    #[Test]
    public function the_member_hears_once_when_the_webhook_beats_the_charges_own_answer(): void
    {
        [$gym, $membership] = $this->currentMember();
        $profile = $this->savedCard($gym, $membership);
        $attempt = $this->offSessionAttempt($membership, 'pending');

        Event::fake([PaymentSucceeded::class, PaymentFailed::class]);

        $stripe = $this->stripeThatDeliversFirst(fn () => $this->postEvent(
            $this->intentEvent('payment_intent.succeeded', 'pi_race_paid', $attempt)
        )->assertOk());
        $stripe->stub('POST', '/v1/payment_intents', [
            'id' => 'pi_race_paid',
            'object' => 'payment_intent',
            'status' => 'succeeded',
        ]);

        $this->assertTrue(app(StripeMemberBillingService::class)->chargeSavedCard($membership, $attempt, $profile));

        $this->assertSame('succeeded', $attempt->fresh()->status);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    }

    #[Test]
    public function one_decline_counts_once_when_the_webhook_beats_the_charges_own_answer(): void
    {
        [$gym, $membership] = $this->currentMember();
        $profile = $this->savedCard($gym, $membership);
        $attempt = $this->offSessionAttempt($membership, 'pending');

        $stripe = $this->stripeThatDeliversFirst(fn () => $this->postEvent(
            $this->intentEvent('payment_intent.payment_failed', 'pi_race_declined', $attempt)
        )->assertOk());
        $stripe->stubError('POST', '/v1/payment_intents', [
            'type' => 'card_error',
            'code' => 'card_declined',
            'decline_code' => 'insufficient_funds',
            'message' => 'Your card has insufficient funds.',
            'payment_intent' => ['id' => 'pi_race_declined', 'object' => 'payment_intent', 'status' => 'requires_payment_method'],
        ], 402);

        $this->assertFalse(app(StripeMemberBillingService::class)->chargeSavedCard($membership, $attempt, $profile));

        $attempt->refresh();
        $this->assertSame('failed', $attempt->status);
        $this->assertSame(1, (int) $attempt->retry_count);
    }

    #[Test]
    public function a_charge_the_webhook_recorded_as_paid_is_not_failed_when_our_own_call_errors(): void
    {
        [$gym, $membership] = $this->currentMember();
        $profile = $this->savedCard($gym, $membership);
        $attempt = $this->offSessionAttempt($membership, 'pending');

        // Stripe took the money and told us through the webhook, but the
        // answer to our own call never arrived. Marking the row failed would
        // queue the nightly retry to charge the card again.
        $stripe = $this->stripeThatDeliversFirst(fn () => $this->postEvent(
            $this->intentEvent('payment_intent.succeeded', 'pi_race_timeout', $attempt)
        )->assertOk());
        $stripe->stubError('POST', '/v1/payment_intents', [
            'type' => 'api_error',
            'message' => 'An error occurred with our connection to Stripe.',
        ], 500);

        $this->assertTrue(app(StripeMemberBillingService::class)->chargeSavedCard($membership, $attempt, $profile));

        $attempt->refresh();
        $this->assertSame('succeeded', $attempt->status);
        $this->assertNull($attempt->next_retry_at);
        $this->assertFalse($membership->fresh()->isPastDue());
    }

    /**
     * A Stripe stand-in that, on the first request, delivers the webhook for
     * the charge before answering it, as happens when Stripe is quicker to
     * send the event than to answer the API call.
     */
    private function stripeThatDeliversFirst(\Closure $deliver): FakeStripeHttpClient
    {
        $client = new class extends FakeStripeHttpClient {
            public ?\Closure $beforeAnswer = null;

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                if ($this->beforeAnswer !== null) {
                    $deliver = $this->beforeAnswer;
                    $this->beforeAnswer = null;
                    $deliver();
                }

                return parent::request($method, $absUrl, $headers, $params, $hasFile, $apiMode, $maxNetworkRetries);
            }
        };
        $client->beforeAnswer = $deliver;
        ApiRequestor::setHttpClient($client);

        return $client;
    }

    /**
     * The nightly retry claimed a declined off-session attempt and charged a
     * new one, which went through.
     *
     * @return array{0: Payment, 1: Payment}
     */
    private function replacedAttemptAndItsPaidRetry(Membership $membership): array
    {
        $retry = $this->offSessionAttempt($membership, 'succeeded');
        $replaced = $this->offSessionAttempt($membership, 'cancelled', [
            'superseded_by_payment_id' => $retry->id,
            'superseded_at' => now()->toIso8601String(),
        ]);

        return [$replaced, $retry];
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function offSessionAttempt(Membership $membership, string $status, array $metadata = [], ?\Illuminate\Support\Carbon $periodStart = null): Payment
    {
        $periodStart ??= now()->subMonth();

        return Payment::factory()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'membership_id' => $membership->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'amount' => 30,
            'currency' => 'GBP',
            'status' => $status,
            'is_recurring' => true,
            'retry_count' => 0,
            'next_retry_at' => null,
            'billing_period_start' => $periodStart->copy()->startOfDay(),
            'billing_period_end' => $periodStart->copy()->addMonth()->subDay()->endOfDay(),
            'metadata' => array_merge([
                'charge_mode' => StripeMemberBillingService::CHARGE_MODE_OFF_SESSION,
            ], $metadata),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function intentEvent(string $type, string $intentId, Payment $payment): array
    {
        $failed = $type === 'payment_intent.payment_failed';

        return [
            'id' => 'evt_' . $intentId . '_' . Str::random(6),
            'object' => 'event',
            'type' => $type,
            'account' => self::ACCOUNT,
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => $intentId,
                'object' => 'payment_intent',
                'status' => $failed ? 'requires_payment_method' : 'succeeded',
                'amount' => 3000,
                'currency' => 'gbp',
                'last_payment_error' => $failed
                    ? ['message' => 'Your card was declined.', 'code' => 'card_declined']
                    : null,
                'metadata' => [
                    'payment_uuid' => (string) $payment->uuid,
                    'source' => 'membership_off_session',
                ],
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postEvent(array $body): TestResponse
    {
        $payload = json_encode($body, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, self::CONNECT_SECRET);

        return $this->call(
            'POST',
            route('webhooks.stripe'),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => 't=' . $timestamp . ',v1=' . $signature,
            ],
            $payload
        );
    }

    private function savedCard(Gym $gym, Membership $membership): MemberBillingProfile
    {
        return MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $membership->user_id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_late_events',
            'metadata' => ['payment_method_id' => 'pm_late_events'],
        ]);
    }

    /**
     * A member who is paid up, on a gym whose own Stripe account sends the
     * events.
     *
     * @return array{0: Gym, 1: Membership}
     */
    private function currentMember(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(Str::random(8)),
            'name' => 'Late Events Package',
            'description' => 'Test package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
            'currency' => 'GBP',
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM,
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => self::ACCOUNT,
            'connected_at' => now(),
            'last_verified_at' => now(),
            'metadata' => [
                'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM,
                'charges_enabled' => true,
            ],
        ]);

        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'approved_at' => now()]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'auto_renew' => true,
            'currency' => 'GBP',
            'billing_state' => Membership::BILLING_OK,
            'past_due_since' => null,
            'start_date' => now()->subMonths(2)->toDateString(),
            'next_billing_date' => now()->addDays(3)->toDateString(),
        ]);

        $this->assertFalse($membership->fresh()->isPastDue());

        return [$gym, $membership->fresh()];
    }
}
