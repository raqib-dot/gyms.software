<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use App\Services\MembershipBillingStateService;
use App\Services\StripeConnectedAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Stripe signs the endpoint for gyms' own accounts with a secret of its own.
 * The webhook only ever tried the platform secret, so every event from a
 * gym's account was turned away and nothing it carried was recorded.
 */
class StripeConnectWebhookSecretTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_SECRET = 'whsec_platform_endpoint';

    private const CONNECT_SECRET_SANDBOX = 'whsec_connect_sandbox_endpoint';

    private const CONNECT_SECRET_LIVE = 'whsec_connect_live_endpoint';

    protected function setUp(): void
    {
        parent::setUp();

        // Nothing here may reach Stripe: an unstubbed API call fails the test.
        FakeStripeHttpClient::install();
        GymPaymentConnection::flushStorageReadyMemo();
        config()->set('services.stripe.webhook_secret', self::PLATFORM_SECRET);
        config()->set('services.stripe.secret', '');
        config()->set('services.stripe_connect.webhook_secret_sandbox', '');
        config()->set('services.stripe_connect.webhook_secret_live', '');
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_pay_now_from_a_gyms_account_signed_with_the_connect_secret_is_recorded(): void
    {
        Setting::set('services.stripe_connect.webhook_secret_sandbox', self::CONNECT_SECRET_SANDBOX, 'encrypted');
        [$gym, $member, $membership] = $this->pastDueMember('acct_connect_gym', 'GBP', 30);

        $this->postEvent($this->payNowEvent($gym, $member, $membership, 'acct_connect_gym', 'cs_connect_1', 3000, 'gbp'), self::CONNECT_SECRET_SANDBOX)
            ->assertOk();

        $payment = Payment::query()->where('provider_payment_id', 'pi_cs_connect_1')->sole();
        $this->assertSame('succeeded', $payment->status);
        $this->assertEqualsWithDelta(30.0, (float) $payment->amount, 0.001);
        $this->assertFalse($membership->fresh()->isPastDue());
    }

    #[Test]
    public function the_live_connect_secret_is_tried_too(): void
    {
        Setting::set('services.stripe_connect.webhook_secret_sandbox', self::CONNECT_SECRET_SANDBOX, 'encrypted');
        Setting::set('services.stripe_connect.webhook_secret_live', self::CONNECT_SECRET_LIVE, 'encrypted');
        [$gym, $member, $membership] = $this->pastDueMember('acct_connect_live', 'GBP', 30);

        $this->postEvent($this->payNowEvent($gym, $member, $membership, 'acct_connect_live', 'cs_connect_live', 3000, 'gbp'), self::CONNECT_SECRET_LIVE)
            ->assertOk();

        $this->assertSame('succeeded', Payment::query()->where('provider_payment_id', 'pi_cs_connect_live')->value('status'));
    }

    #[Test]
    public function a_connect_secret_set_only_in_the_environment_is_tried(): void
    {
        config()->set('services.stripe_connect.webhook_secret_live', self::CONNECT_SECRET_LIVE);
        [$gym, $member, $membership] = $this->pastDueMember('acct_connect_env', 'GBP', 30);

        $this->postEvent($this->payNowEvent($gym, $member, $membership, 'acct_connect_env', 'cs_connect_env', 3000, 'gbp'), self::CONNECT_SECRET_LIVE)
            ->assertOk();

        $this->assertSame('succeeded', Payment::query()->where('provider_payment_id', 'pi_cs_connect_env')->value('status'));
    }

    #[Test]
    public function a_node_with_only_the_connect_secret_records_events_from_gyms_accounts(): void
    {
        config()->set('services.stripe.webhook_secret', '');
        Setting::set('services.stripe_connect.webhook_secret_sandbox', self::CONNECT_SECRET_SANDBOX, 'encrypted');
        [$gym, $member, $membership] = $this->pastDueMember('acct_connect_only', 'GBP', 30);

        $this->postEvent($this->payNowEvent($gym, $member, $membership, 'acct_connect_only', 'cs_connect_only', 3000, 'gbp'), self::CONNECT_SECRET_SANDBOX)
            ->assertOk();

        $this->assertSame('succeeded', Payment::query()->where('provider_payment_id', 'pi_cs_connect_only')->value('status'));
        $this->assertFalse($membership->fresh()->isPastDue());
    }

    #[Test]
    public function without_the_platform_secret_an_event_the_connect_secret_cannot_verify_is_left_for_later(): void
    {
        config()->set('services.stripe.webhook_secret', '');
        Setting::set('services.stripe_connect.webhook_secret_sandbox', self::CONNECT_SECRET_SANDBOX, 'encrypted');

        // Most likely a platform event: it can only be checked once the
        // platform secret is saved, so Stripe is asked to send it again.
        $response = $this->postEvent([
            'id' => 'evt_platform_waiting',
            'object' => 'event',
            'type' => 'balance.available',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => ['object' => 'balance']],
        ], self::PLATFORM_SECRET);

        $response->assertStatus(500);
        $this->assertSame('Webhook secret not configured', $response->getContent());
        $this->assertSame(
            'missing_secret',
            data_get(AuditLog::query()->where('event', 'stripe_webhook')->latest('id')->first()?->new_values, 'verification_status')
        );
    }

    #[Test]
    public function events_signed_with_the_platform_secret_still_verify(): void
    {
        Setting::set('services.stripe_connect.webhook_secret_sandbox', self::CONNECT_SECRET_SANDBOX, 'encrypted');

        $this->postEvent([
            'id' => 'evt_platform_ping',
            'object' => 'event',
            'type' => 'balance.available',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => ['object' => 'balance']],
        ], self::PLATFORM_SECRET)->assertOk();
    }

    #[Test]
    public function the_connect_secret_does_not_vouch_for_a_platform_account_event(): void
    {
        Setting::set('services.stripe_connect.webhook_secret_sandbox', self::CONNECT_SECRET_SANDBOX, 'encrypted');

        $response = $this->postEvent([
            'id' => 'evt_no_account',
            'object' => 'event',
            'type' => 'customer.subscription.deleted',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'sub_owner',
                'object' => 'subscription',
                'status' => 'canceled',
                'metadata' => ['gym_id' => '1'],
            ]],
        ], self::CONNECT_SECRET_SANDBOX);

        $response->assertStatus(400);
        $this->assertSame('Invalid signature', $response->getContent());
    }

    #[Test]
    public function an_event_signed_with_a_secret_we_do_not_hold_is_turned_away(): void
    {
        Setting::set('services.stripe_connect.webhook_secret_sandbox', self::CONNECT_SECRET_SANDBOX, 'encrypted');
        [$gym, $member, $membership] = $this->pastDueMember('acct_forged', 'GBP', 30);

        $this->postEvent($this->payNowEvent($gym, $member, $membership, 'acct_forged', 'cs_forged', 3000, 'gbp'), 'whsec_someone_else')
            ->assertStatus(400);

        $this->assertDatabaseMissing('payments', ['provider_payment_id' => 'pi_cs_forged']);
        $this->assertTrue($membership->fresh()->isPastDue());
    }

    #[Test]
    public function an_event_for_a_gym_on_another_node_is_acknowledged_and_changes_nothing(): void
    {
        Setting::set('services.stripe_connect.webhook_secret_sandbox', self::CONNECT_SECRET_SANDBOX, 'encrypted');
        [$gym, $member, $membership] = $this->pastDueMember('acct_here', 'GBP', 30);

        // Same shape as a real pay-now, but from an account no gym here uses.
        $response = $this->postEvent(
            $this->payNowEvent($gym, $member, $membership, 'acct_on_another_node', 'cs_elsewhere', 3000, 'gbp'),
            self::CONNECT_SECRET_SANDBOX
        );

        $response->assertOk();
        $this->assertSame('Account is not held on this node', $response->getContent());
        $this->assertDatabaseMissing('payments', ['provider_payment_id' => 'pi_cs_elsewhere']);
        $this->assertTrue($membership->fresh()->isPastDue());
    }

    #[Test]
    public function a_test_mode_event_from_a_live_gyms_account_is_not_recorded(): void
    {
        config()->set('services.stripe.secret', 'sk_live_platform_key');
        Setting::set('services.stripe_connect.webhook_secret_live', self::CONNECT_SECRET_LIVE, 'encrypted');
        [$gym, $member, $membership] = $this->pastDueMember('acct_live_gym', 'GBP', 30);

        // Stripe sends test-mode events from a connected account to the live
        // Connect endpoint too, and the account id is the same in both modes.
        $response = $this->postEvent(
            $this->payNowEvent($gym, $member, $membership, 'acct_live_gym', 'cs_test_on_live', 3000, 'gbp', livemode: false),
            self::CONNECT_SECRET_LIVE
        );

        $response->assertOk();
        $this->assertSame('Event mode does not match this gym\'s Stripe account', $response->getContent());
        $this->assertDatabaseMissing('payments', ['provider_payment_id' => 'pi_cs_test_on_live']);
        $this->assertTrue($membership->fresh()->isPastDue());
    }

    #[Test]
    public function without_a_platform_key_a_live_event_for_a_test_account_is_not_recorded(): void
    {
        Setting::set('services.stripe_connect.webhook_secret_sandbox', self::CONNECT_SECRET_SANDBOX, 'encrypted');
        [$gym, $member, $membership] = $this->pastDueMember('acct_sandbox_gym', 'GBP', 30);

        $this->postEvent(
            $this->payNowEvent($gym, $member, $membership, 'acct_sandbox_gym', 'cs_live_on_test', 3000, 'gbp', livemode: true),
            self::CONNECT_SECRET_SANDBOX
        )->assertOk();

        $this->assertDatabaseMissing('payments', ['provider_payment_id' => 'pi_cs_live_on_test']);
        $this->assertTrue($membership->fresh()->isPastDue());
    }

    #[Test]
    public function a_live_event_is_recorded_when_the_owner_left_the_connect_form_on_sandbox(): void
    {
        // The live platform key makes every charge on the gym's account a
        // live one, whatever the owner picked on the connect form.
        config()->set('services.stripe.secret', 'sk_live_platform_key');
        Setting::set('services.stripe_connect.webhook_secret_live', self::CONNECT_SECRET_LIVE, 'encrypted');
        [$gym, $member, $membership] = $this->pastDueMember('acct_live_labelled_sandbox', 'GBP', 30);
        $this->assertSame('sandbox', GymPaymentConnection::query()->where('gym_id', $gym->id)->value('environment'));

        $this->postEvent(
            $this->payNowEvent($gym, $member, $membership, 'acct_live_labelled_sandbox', 'cs_live_real', 3000, 'gbp', livemode: true),
            self::CONNECT_SECRET_LIVE
        )->assertOk();

        $this->assertSame('succeeded', Payment::query()->where('provider_payment_id', 'pi_cs_live_real')->value('status'));
        $this->assertFalse($membership->fresh()->isPastDue());
    }
    #[Test]
    public function a_yen_pay_now_is_recorded_at_the_price_not_a_hundredth_of_it(): void
    {
        [$gym, $member, $membership] = $this->pastDueMember('acct_yen_gym', 'JPY', 5000);

        $this->postEvent($this->payNowEvent($gym, $member, $membership, 'acct_yen_gym', 'cs_yen_1', 5000, 'jpy'), self::PLATFORM_SECRET)
            ->assertOk();

        $payment = Payment::query()->where('provider_payment_id', 'pi_cs_yen_1')->sole();
        $this->assertSame('JPY', $payment->currency);
        $this->assertEqualsWithDelta(5000.0, (float) $payment->amount, 0.001);
    }

    #[Test]
    public function a_charge_on_one_gyms_account_cannot_settle_another_gyms_payment(): void
    {
        [$gymA] = $this->pastDueMember('acct_gym_a', 'GBP', 30);
        [, , $membershipB] = $this->pastDueMember('acct_gym_b', 'GBP', 30);
        $paymentB = $this->pendingPayment($membershipB);

        $this->postEvent($this->paymentIntentEvent('acct_gym_a', 'pi_from_gym_a', $paymentB), self::PLATFORM_SECRET)
            ->assertOk();

        $paymentB->refresh();
        $this->assertSame('pending', $paymentB->status);
        $this->assertNotSame('pi_from_gym_a', $paymentB->provider_payment_id);
        $this->assertTrue($membershipB->fresh()->isPastDue());
        $this->assertNotSame((int) $gymA->id, (int) $paymentB->gym_id);
    }

    #[Test]
    public function a_charge_on_the_gyms_own_account_settles_its_payment(): void
    {
        [, , $membership] = $this->pastDueMember('acct_gym_own', 'GBP', 30);
        $payment = $this->pendingPayment($membership);

        $this->postEvent($this->paymentIntentEvent('acct_gym_own', 'pi_own_gym', $payment), self::PLATFORM_SECRET)
            ->assertOk();

        $payment->refresh();
        $this->assertSame('succeeded', $payment->status);
        $this->assertSame('pi_own_gym', $payment->provider_payment_id);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postEvent(array $body, string $secret): TestResponse
    {
        $payload = json_encode($body, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);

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

    /**
     * @return array<string, mixed>
     */
    private function payNowEvent(Gym $gym, User $member, Membership $membership, string $account, string $sessionId, int $amountMinor, string $currency, bool $livemode = false): array
    {
        return [
            'id' => 'evt_' . $sessionId,
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'account' => $account,
            'created' => time(),
            'livemode' => $livemode,
            'data' => ['object' => [
                'id' => $sessionId,
                'object' => 'checkout.session',
                'mode' => 'payment',
                'payment_status' => 'paid',
                'payment_intent' => 'pi_' . $sessionId,
                'customer' => 'cus_' . $sessionId,
                'amount_total' => $amountMinor,
                'currency' => $currency,
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'member_id' => (string) $member->id,
                    'membership_id' => (string) $membership->id,
                    'source' => 'member_portal_pay_now',
                    'save_card' => '0',
                ],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentIntentEvent(string $account, string $intentId, Payment $payment): array
    {
        return [
            'id' => 'evt_' . $intentId,
            'object' => 'event',
            'type' => 'payment_intent.succeeded',
            'account' => $account,
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => $intentId,
                'object' => 'payment_intent',
                'status' => 'succeeded',
                'amount' => 3000,
                'currency' => 'gbp',
                'metadata' => [
                    'payment_uuid' => (string) $payment->uuid,
                    'source' => 'membership_off_session',
                ],
            ]],
        ];
    }

    private function pendingPayment(Membership $membership): Payment
    {
        return Payment::factory()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'membership_id' => $membership->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'amount' => 30,
            'currency' => 'GBP',
            'status' => 'pending',
            'is_recurring' => true,
        ]);
    }

    /**
     * @return array{0: Gym, 1: User, 2: Membership}
     */
    private function pastDueMember(string $account, string $currency, float $price): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(Str::random(8)),
            'name' => 'Connect Webhook Package',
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
            'currency' => $currency,
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM,
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => $account,
            'connected_at' => now(),
            'last_verified_at' => now(),
            'metadata' => ['connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM],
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
            'next_billing_date' => now()->toDateString(),
        ]);

        app(MembershipBillingStateService::class)->recordMissingPaymentMethod(
            $membership,
            now()->startOfDay(),
            now()->addMonth()->subDay()->endOfDay(),
            notify: false,
        );
        $this->assertTrue($membership->fresh()->isPastDue());

        return [$gym, $member, $membership->fresh()];
    }
}
