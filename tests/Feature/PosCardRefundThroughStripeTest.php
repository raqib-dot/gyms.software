<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\PosRegister;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\StripeConnectedAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Card refunds at the till.
 *
 * Every till card payment is saved with provider 'stripe', and a refund on
 * one used to be turned away ("Provider not supported for refunds"). The till
 * sent staff to the Stripe dashboard instead, and nothing brought that refund
 * back: the sale stayed in the takings at full value, the stock stayed off
 * the shelf and a membership sold with it stayed active.
 *
 * Now the till asks Stripe for the refund on the gym's own account, with a
 * request key, and records it once Stripe says yes. A refund made in the
 * Stripe dashboard is booked when Stripe sends charge.refunded.
 */
class PosCardRefundThroughStripeTest extends TestCase
{
    use RefreshDatabase;

    private const CONNECT_SECRET = 'whsec_connect_till_refunds';

    private const ACCOUNT = 'acct_till_refunds';

    private Gym $gym;

    private User $owner;

    private PosRegister $till;

    private MembershipPlan $plan;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stripe = FakeStripeHttpClient::install();
        GymPaymentConnection::flushStorageReadyMemo();
        config()->set('services.stripe.webhook_secret', 'whsec_platform_till_refunds');
        config()->set('services.stripe.secret', 'sk_test_platform_till_refunds');
        config()->set('services.stripe_connect.webhook_secret_sandbox', '');
        config()->set('services.stripe_connect.webhook_secret_live', '');
        Setting::set('services.stripe_connect.webhook_secret_sandbox', self::CONNECT_SECRET, 'encrypted');

        Mail::fake();
        Notification::fake();

        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Till package',
            'description' => 'Till package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['epos' => true],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
        ]);

        $this->connectStripe($this->gym, self::ACCOUNT);

        $this->owner = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'gym_owner',
        ]);

        $this->till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        $this->plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Iron Foundation',
            'price' => 39.00,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'renewal_collection' => 'at_gym',
        ]);
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_card_sale_refunded_at_the_till_goes_back_through_stripe_and_is_recorded_once(): void
    {
        $member = $this->member();
        $this->sellMembershipByCard($member, 'pi_till_full')->assertOk()->assertJson(['ok' => true]);
        $payment = $this->cardPayment('pi_till_full');
        $membership = Membership::query()->withoutGlobalScopes()->where('user_id', $member->id)->firstOrFail();

        $this->stripe->stub('POST', '/v1/refunds', $this->refundObject('re_till_full', 3900, 'pi_till_full'));

        $this->refundAtTill($payment, 39.00, 'requested_by_customer')
            ->assertOk()
            ->assertJsonPath('refund.refunded_total', 39)
            ->assertJsonPath('membership.outcome', 'cancelled');

        // Asked of Stripe on the gym's own account, for the card payment, in
        // pence, with a request key that a repeat would share.
        $request = $this->stripe->assertCalled('POST', '/v1/refunds');
        $this->assertSame('pi_till_full', $request['params']['payment_intent'] ?? null);
        $this->assertSame(3900, (int) ($request['params']['amount'] ?? 0));
        $this->assertSame('requested_by_customer', $request['params']['reason'] ?? null);
        $this->assertSame(self::ACCOUNT, $this->stripe->accountHeaderFor('POST', '/v1/refunds'));
        $this->assertSame('refund:'.$payment->uuid.':1', $this->idempotencyKeyOf($request));

        $payment->refresh();
        $this->assertSame('refunded', $payment->status);
        $this->assertSame(['re_till_full'], data_get($payment->metadata, 'provider_refund_ids'));
        $this->assertSame(1, $this->refundRows($payment)->count());
        $this->assertSame('-39.00', (string) $this->refundRows($payment)->value('amount'));
        $this->assertSame(Membership::STATUS_CANCELLED, $membership->fresh()->status);

        // Stripe then tells us about the same refund. It is already on the
        // payment, so nothing more is booked.
        $this->postEvent($this->chargeRefundedEvent('ch_till_full', 'pi_till_full', 3900, [
            $this->refundObject('re_till_full', 3900, 'pi_till_full'),
        ]))->assertOk();

        $this->assertSame(1, $this->refundRows($payment)->count());
        $this->assertSame('39.00', (string) $payment->fresh()->refund_amount);
    }

    #[Test]
    public function a_refund_stripe_turns_down_is_not_recorded(): void
    {
        $member = $this->member();
        $this->sellMembershipByCard($member, 'pi_till_refused')->assertOk();
        $payment = $this->cardPayment('pi_till_refused');
        $membership = Membership::query()->withoutGlobalScopes()->where('user_id', $member->id)->firstOrFail();

        $this->stripe->stubError('POST', '/v1/refunds', [
            'type' => 'invalid_request_error',
            'code' => 'charge_already_refunded',
            'message' => 'Charge ch_till_refused has already been refunded.',
        ], 400);

        $this->refundAtTill($payment, 39.00)
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', 'Stripe says this payment has already been refunded in full. Check it in your Stripe dashboard.');

        $payment->refresh();
        $this->assertSame('succeeded', $payment->status);
        $this->assertSame('0.00', (string) $payment->refund_amount);
        $this->assertSame(0, $this->refundRows($payment)->count());
        $this->assertSame('completed', Transaction::query()->withoutGlobalScopes()->findOrFail($payment->transaction_id)->status);
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status);
    }

    #[Test]
    public function a_refund_stripe_never_answers_is_not_recorded_and_the_retry_reuses_its_key(): void
    {
        $member = $this->member();
        $this->sellMembershipByCard($member, 'pi_till_timeout')->assertOk();
        $payment = $this->cardPayment('pi_till_timeout');

        $stripe = $this->stripeThatDropsTheFirstRefund();
        $stripe->stub('GET', '/v1/payment_intents/pi_till_timeout', $this->intentObject('pi_till_timeout', 3900));
        $stripe->stub('POST', '/v1/refunds', $this->refundObject('re_till_timeout', 3900, 'pi_till_timeout'));

        $response = $this->refundAtTill($payment, 39.00)->assertStatus(422);
        $this->assertStringContainsString('Check the payment in your Stripe dashboard', (string) $response->json('message'));

        $this->assertSame('0.00', (string) $payment->fresh()->refund_amount);
        $this->assertSame(0, $this->refundRows($payment)->count());

        // Sent again, the refund carries the same key, so Stripe answers
        // with the refund it may already have made rather than a second one.
        $this->refundAtTill($payment, 39.00)->assertOk();

        $keys = array_map(fn (array $request): ?string => $this->idempotencyKeyOf($request), $stripe->requestsFor('POST', '/v1/refunds'));
        $this->assertCount(2, $keys);
        $this->assertSame($keys[0], $keys[1]);
        $this->assertSame(1, $this->refundRows($payment)->count());
        $this->assertSame('refunded', $payment->fresh()->status);
    }

    #[Test]
    public function a_refund_made_in_the_stripe_dashboard_is_booked_once_and_puts_the_stock_back(): void
    {
        $shake = $this->product(['name' => 'Protein shake', 'price' => 5.00, 'stock_quantity' => 10]);
        $this->sellProductByCard($shake, 2, 'pi_dash_goods')->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(8, (int) $shake->fresh()->stock_quantity);
        $payment = $this->cardPayment('pi_dash_goods');

        // The charge in the event does not carry its refunds (Stripe's newer
        // API), so they are read from the gym's account.
        $this->stripe->stub('GET', '/v1/refunds', [
            'object' => 'list',
            'url' => '/v1/refunds',
            'has_more' => false,
            'data' => [$this->refundObject('re_dash_goods', 1000, 'pi_dash_goods')],
        ]);

        $event = $this->chargeRefundedEvent('ch_dash_goods', 'pi_dash_goods', 1000);
        $this->postEvent($event)->assertOk();

        $this->assertSame(self::ACCOUNT, $this->stripe->accountHeaderFor('GET', '/v1/refunds'));

        $payment->refresh();
        $this->assertSame('refunded', $payment->status);
        $this->assertSame('10.00', (string) $payment->refund_amount);
        $this->assertSame(['re_dash_goods'], data_get($payment->metadata, 'provider_refund_ids'));
        $this->assertSame(1, $this->refundRows($payment)->count());
        $this->assertSame('re_dash_goods', (string) $this->refundRows($payment)->value('provider_payment_id'));

        $sale = Transaction::query()->withoutGlobalScopes()->findOrFail($payment->transaction_id);
        $this->assertSame('refunded', $sale->status);
        $this->assertStringContainsString('Refunded 10.00 in Stripe', (string) $sale->staff_notes);
        $this->assertSame(10, (int) $shake->fresh()->stock_quantity, 'The stock did not go back on the shelf.');

        // Stripe sends it again: nothing more is booked and the stock is not
        // put back a second time.
        $event['id'] = 'evt_'.Str::random(12);
        $this->postEvent($event)->assertOk();

        $this->assertSame(1, $this->refundRows($payment)->count());
        $this->assertSame('10.00', (string) $payment->fresh()->refund_amount);
        $this->assertSame(10, (int) $shake->fresh()->stock_quantity);
    }

    #[Test]
    public function a_part_refund_made_in_the_stripe_dashboard_leaves_the_stock_and_the_membership(): void
    {
        $member = $this->member();
        $this->sellMembershipByCard($member, 'pi_dash_part')->assertOk();
        $payment = $this->cardPayment('pi_dash_part');
        $membership = Membership::query()->withoutGlobalScopes()->where('user_id', $member->id)->firstOrFail();

        $this->postEvent($this->chargeRefundedEvent('ch_dash_part', 'pi_dash_part', 1000, [
            $this->refundObject('re_dash_part', 1000, 'pi_dash_part'),
        ]))->assertOk();

        $this->assertSame('10.00', (string) $payment->fresh()->refund_amount);
        $this->assertSame('partially_refunded', Transaction::query()->withoutGlobalScopes()->findOrFail($payment->transaction_id)->status);
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status);
    }

    #[Test]
    public function a_full_refund_made_in_the_stripe_dashboard_takes_the_membership_back(): void
    {
        $member = $this->member();
        $this->sellMembershipByCard($member, 'pi_dash_member')->assertOk();
        $payment = $this->cardPayment('pi_dash_member');
        $membership = Membership::query()->withoutGlobalScopes()->where('user_id', $member->id)->firstOrFail();

        // An older event that still carries the refunds: Stripe is not read.
        $this->postEvent($this->chargeRefundedEvent('ch_dash_member', 'pi_dash_member', 3900, [
            $this->refundObject('re_dash_member', 3900, 'pi_dash_member'),
        ]))->assertOk();

        $this->stripe->assertNotCalled('GET', '/v1/refunds');
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertSame(Membership::STATUS_CANCELLED, $membership->fresh()->status, 'The member kept the membership they were refunded for.');
    }

    #[Test]
    public function a_refund_stripe_says_failed_is_not_booked(): void
    {
        $member = $this->member();
        $this->sellMembershipByCard($member, 'pi_dash_failed')->assertOk();
        $payment = $this->cardPayment('pi_dash_failed');

        $this->postEvent($this->chargeRefundedEvent('ch_dash_failed', 'pi_dash_failed', 3900, [
            $this->refundObject('re_dash_failed', 3900, 'pi_dash_failed', 'failed'),
        ]))->assertOk();

        $this->assertSame('0.00', (string) $payment->fresh()->refund_amount);
        $this->assertSame(0, $this->refundRows($payment)->count());
    }

    #[Test]
    public function a_refund_on_one_gyms_account_is_never_booked_against_another_gyms_payment(): void
    {
        $otherGym = Gym::factory()->create(['currency' => 'GBP']);
        $otherSale = Transaction::factory()->create([
            'gym_id' => $otherGym->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'total_amount' => 20.00,
            'amount_paid' => 20.00,
        ]);
        $otherPayment = Payment::query()->withoutGlobalScopes()->create([
            'gym_id' => $otherGym->id,
            'transaction_id' => $otherSale->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'provider_payment_id' => 'pi_other_gym',
            'amount' => 20.00,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'processed_at' => now(),
            'refund_amount' => 0,
        ]);

        // Sent by this gym's account, naming the other gym's card payment.
        $this->postEvent($this->chargeRefundedEvent('ch_other_gym', 'pi_other_gym', 2000, [
            $this->refundObject('re_other_gym', 2000, 'pi_other_gym'),
        ]))->assertOk();

        $this->assertSame('0.00', (string) $otherPayment->fresh()->refund_amount);
        $this->assertSame('succeeded', $otherPayment->fresh()->status);
    }

    #[Test]
    public function refunds_made_in_stripe_before_this_fix_are_listed_then_booked_once_without_moving_stock(): void
    {
        $shake = $this->product(['name' => 'Protein shake', 'price' => 5.00, 'stock_quantity' => 10]);
        $this->sellProductByCard($shake, 2, 'pi_old_goods')->assertOk();
        $payment = $this->cardPayment('pi_old_goods');

        $this->stripe->stub('GET', '/v1/refunds', [
            'object' => 'list',
            'url' => '/v1/refunds',
            'has_more' => false,
            'data' => [$this->refundObject('re_old_goods', 1000, 'pi_old_goods')],
        ]);

        // Without --apply it only lists.
        $this->artisan('stripe:book-dashboard-refunds', ['--gym' => $this->gym->id])
            ->expectsOutputToContain('re_old_goods')
            ->expectsOutputToContain('Nothing was booked')
            ->assertSuccessful();
        $this->assertSame('0.00', (string) $payment->fresh()->refund_amount);

        $this->artisan('stripe:book-dashboard-refunds', ['--gym' => $this->gym->id, '--apply' => true])
            ->expectsOutputToContain('check the stock')
            ->assertSuccessful();

        $payment->refresh();
        $this->assertSame('refunded', $payment->status);
        $this->assertSame(1, $this->refundRows($payment)->count());
        $this->assertSame('refunded', Transaction::query()->withoutGlobalScopes()->findOrFail($payment->transaction_id)->status);
        $this->assertSame(8, (int) $shake->fresh()->stock_quantity, 'An old refund moved the stock without anyone checking the shelf.');

        // Safe to run again.
        $this->artisan('stripe:book-dashboard-refunds', ['--gym' => $this->gym->id, '--apply' => true])
            ->expectsOutputToContain('No card refunds made in Stripe are missing.')
            ->assertSuccessful();
        $this->assertSame(1, $this->refundRows($payment)->count());
    }

    // Helpers.

    private function connectStripe(Gym $gym, string $account): void
    {
        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM,
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => $account,
            'connected_at' => now(),
            'last_verified_at' => now(),
            'metadata' => [
                'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM,
                'charges_enabled' => true,
            ],
        ]);
    }

    private function member(): User
    {
        return User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'member',
            'date_of_birth' => now()->subYears(30)->toDateString(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(array $attributes): Product
    {
        return Product::factory()->create($attributes + [
            'gym_id' => $this->gym->id,
            'tax_rate' => 0,
            'price_includes_tax' => true,
            'is_active' => true,
            'show_on_pos' => true,
            'track_inventory' => true,
            'allow_backorder' => false,
            'member_price' => null,
        ]);
    }

    /**
     * A new membership sold at the till, paid by card. The card payment is
     * read back from Stripe before the sale is recorded.
     */
    private function sellMembershipByCard(User $member, string $intentId): TestResponse
    {
        $this->stripe->stub('GET', '/v1/payment_intents/'.$intentId, $this->intentObject($intentId, 3900));

        return $this->actingAs($this->owner)->postJson('/pos/register/'.$this->till->id.'/orders/checkout', [
            'cart_id' => 'cart-'.Str::random(10),
            'customer_id' => $member->id,
            'items' => [[
                'membership_plan_id' => $this->plan->id,
                'item_type' => 'membership',
                'product_name' => 'Iron Foundation',
                'quantity' => 1,
                'unit_price' => 39.00,
                'tax_rate_percent' => 0,
            ]],
            'payments' => [['method' => 'card', 'amount' => 39.00, 'stripe_payment_intent_id' => $intentId]],
            'total' => 39.00,
        ]);
    }

    private function sellProductByCard(Product $product, int $quantity, string $intentId): TestResponse
    {
        $total = round((float) $product->price * $quantity, 2);
        $this->stripe->stub('GET', '/v1/payment_intents/'.$intentId, $this->intentObject($intentId, (int) round($total * 100)));

        return $this->actingAs($this->owner)->postJson('/pos/register/'.$this->till->id.'/orders/checkout', [
            'cart_id' => 'cart-'.Str::random(10),
            'items' => [[
                'product_id' => $product->id,
                'product_name' => (string) $product->name,
                'quantity' => $quantity,
                'unit_price' => (float) $product->price,
                'tax_rate_percent' => 0,
            ]],
            'payments' => [['method' => 'card', 'amount' => $total, 'stripe_payment_intent_id' => $intentId]],
            'total' => $total,
        ]);
    }

    private function cardPayment(string $intentId): Payment
    {
        return Payment::query()->withoutGlobalScopes()
            ->where('gym_id', $this->gym->id)
            ->where('provider_payment_id', $intentId)
            ->where('amount', '>', 0)
            ->firstOrFail();
    }

    private function refundRows(Payment $payment)
    {
        return Payment::query()->withoutGlobalScopes()
            ->where('gym_id', $payment->gym_id)
            ->where('metadata->refund_entry', true)
            ->where('metadata->refund_for_payment_id', (int) $payment->id);
    }

    private function refundAtTill(Payment $payment, float $amount, string $reason = 'changed their mind'): TestResponse
    {
        return $this->actingAs($this->owner)->postJson(
            '/pos/register/'.$this->till->id.'/payments/'.$payment->id.'/refund',
            ['amount' => $amount, 'reason' => $reason]
        );
    }

    /**
     * @param  array{method: string, path: string, url: string, params: array<string, mixed>, headers: array<int, string>}  $request
     */
    private function idempotencyKeyOf(array $request): ?string
    {
        foreach ($request['headers'] as $header) {
            if (stripos($header, 'Idempotency-Key:') === 0) {
                return trim(substr($header, strlen('Idempotency-Key:')));
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function intentObject(string $intentId, int $amountMinor): array
    {
        return [
            'id' => $intentId,
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount' => $amountMinor,
            'amount_received' => $amountMinor,
            'currency' => 'gbp',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function refundObject(string $refundId, int $amountMinor, string $intentId, string $status = 'succeeded'): array
    {
        return [
            'id' => $refundId,
            'object' => 'refund',
            'amount' => $amountMinor,
            'currency' => 'gbp',
            'status' => $status,
            'payment_intent' => $intentId,
            'charge' => 'ch_'.substr($intentId, 3),
            'created' => time(),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $refunds  null leaves them off the charge, as Stripe's newer API does
     * @return array<string, mixed>
     */
    private function chargeRefundedEvent(string $chargeId, string $intentId, int $refundedMinor, ?array $refunds = null): array
    {
        $charge = [
            'id' => $chargeId,
            'object' => 'charge',
            'payment_intent' => $intentId,
            'amount' => $refundedMinor,
            'amount_refunded' => $refundedMinor,
            'currency' => 'gbp',
            'refunded' => true,
        ];

        if ($refunds !== null) {
            $charge['refunds'] = [
                'object' => 'list',
                'url' => '/v1/charges/'.$chargeId.'/refunds',
                'has_more' => false,
                'data' => $refunds,
            ];
        }

        return [
            'id' => 'evt_'.Str::random(12),
            'object' => 'event',
            'type' => 'charge.refunded',
            'account' => self::ACCOUNT,
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => $charge],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postEvent(array $body): TestResponse
    {
        $payload = json_encode($body, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, self::CONNECT_SECRET);

        return $this->call(
            'POST',
            route('webhooks.stripe'),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
            ],
            $payload
        );
    }

    /**
     * A Stripe stand-in whose first refund request gets no answer, as when
     * the connection drops after Stripe has the request.
     */
    private function stripeThatDropsTheFirstRefund(): FakeStripeHttpClient
    {
        $client = new class extends FakeStripeHttpClient {
            private bool $dropped = false;

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $path = (string) (parse_url((string) $absUrl, PHP_URL_PATH) ?: '');

                if (! $this->dropped && strtoupper((string) $method) === 'POST' && $path === '/v1/refunds') {
                    $this->dropped = true;
                    $this->requests[] = [
                        'method' => 'POST',
                        'path' => $path,
                        'url' => (string) $absUrl,
                        'params' => is_array($params) ? $params : [],
                        'headers' => is_array($headers) ? array_values($headers) : [],
                    ];

                    throw \Stripe\Exception\ApiConnectionException::factory('Could not connect to Stripe.');
                }

                return parent::request($method, $absUrl, $headers, $params, $hasFile, $apiMode, $maxNetworkRetries);
            }
        };
        ApiRequestor::setHttpClient($client);
        $this->stripe = $client;

        return $client;
    }
}
