<?php

namespace Tests\Feature\Addons;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ServerNode;
use App\Models\ShopOrder;
use App\Models\ShopProduct;
use App\Models\User;
use App\Services\ServerConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * A gym owner pays for a hardware order by card through Stripe Checkout on
 * the platform account. The order is saved first, the owner is sent to
 * Stripe, and the payment is recorded when they come back or when Stripe's
 * webhook arrives, whichever is first.
 */
class HardwareCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'whsec_hardware';

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stripe = FakeStripeHttpClient::install();
        config()->set('cluster.node_role', 'admin');
        config()->set('services.stripe.billing_enabled', true);
        config()->set('services.stripe.secret', 'sk_test_hardware');
        config()->set('services.stripe.webhook_secret', self::WEBHOOK_SECRET);
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    public function test_submitting_the_cart_saves_the_order_and_sends_the_owner_to_stripe_checkout(): void
    {
        [$gym, $owner] = $this->ownerGym(['stripe_customer_id' => 'cus_gym']);
        $product = $this->product(129.99);

        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_hardware_1',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.com/c/pay/cs_hardware_1',
        ]);

        $this->actingAs($owner)
            ->post('/hardware/orders', [
                'redirect_to' => 'cart',
                'items' => [['id' => $product->id, 'quantity' => 2]],
            ])
            ->assertRedirect('https://checkout.stripe.com/c/pay/cs_hardware_1');

        $order = ShopOrder::query()->where('gym_uuid', $gym->uuid)->firstOrFail();
        $this->assertSame(ShopOrder::PAYMENT_UNPAID, $order->payment_status);
        $this->assertSame('cs_hardware_1', $order->stripe_checkout_session_id);

        $request = $this->stripe->assertCalled('POST', '/v1/checkout/sessions');
        $params = $request['params'];
        $this->assertSame('payment', $params['mode']);
        $this->assertSame('cus_gym', $params['customer']);
        $this->assertSame((string) $order->uuid, $params['metadata']['hardware_order_uuid']);
        $this->assertSame('gbp', $params['line_items'][0]['price_data']['currency']);
        $this->assertSame(12999, $params['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame(2, (int) $params['line_items'][0]['quantity']);
        $this->assertSame('Desk Scanner Pro', $params['line_items'][0]['price_data']['product_data']['name']);
        $this->assertContains('GB', $params['shipping_address_collection']['allowed_countries']);
        $this->assertStringContainsString('/hardware/orders/'.$order->uuid.'/paid?session_id={CHECKOUT_SESSION_ID}', $params['success_url']);
        $this->assertStringContainsString('/hardware/orders/'.$order->uuid.'/cancelled', $params['cancel_url']);
    }

    public function test_an_order_is_still_saved_when_stripe_is_not_set_up(): void
    {
        config()->set('services.stripe.billing_enabled', false);
        config()->set('services.stripe.secret', '');

        [$gym, $owner] = $this->ownerGym();
        $product = $this->product(129.99);

        $this->actingAs($owner)
            ->post('/hardware/orders', [
                'items' => [['id' => $product->id, 'quantity' => 1]],
            ])
            ->assertRedirect(route('addons.hardware.index'))
            ->assertSessionHas('warning')
            ->assertSessionHas('hardware_order_submitted', true);

        $this->assertDatabaseHas('shop_orders', [
            'gym_uuid' => $gym->uuid,
            'payment_status' => ShopOrder::PAYMENT_UNPAID,
        ]);
        $this->stripe->assertNotCalled('POST', '/v1/checkout/sessions');
    }

    public function test_coming_back_from_stripe_records_the_payment_and_delivery_address(): void
    {
        [$gym, $owner] = $this->ownerGym();
        $order = $this->unpaidOrder($gym, $owner, 'cs_hardware_2');

        $this->stripe->stub('GET', '/v1/checkout/sessions/cs_hardware_2', $this->paidSession('cs_hardware_2', $order));

        $this->actingAs($owner)
            ->get('/hardware/orders/'.$order->uuid.'/paid?session_id=cs_hardware_2')
            ->assertRedirect(route('addons.hardware.cart'))
            ->assertSessionHas('success')
            ->assertSessionHas('hardware_order_submitted', true);

        $order->refresh();
        $this->assertTrue($order->isPaid());
        $this->assertNotNull($order->paid_at);
        $this->assertSame('pi_hardware_2', $order->stripe_payment_intent_id);
        $this->assertSame('12 Gym Street', $order->shipping_address['address']['line1']);
        $this->assertSame(['Sach Owner', '12 Gym Street', 'Leeds', 'LS1 1AA', 'GB'], $order->shippingAddressLines());

        // The order stays in the admin queue as pending work, now marked paid.
        $this->assertSame(ShopOrder::STATUS_PENDING, $order->status);
    }

    public function test_a_session_for_a_different_order_does_not_mark_this_one_paid(): void
    {
        [$gym, $owner] = $this->ownerGym();
        $order = $this->unpaidOrder($gym, $owner, 'cs_hardware_3');
        $other = $this->unpaidOrder($gym, $owner, 'cs_hardware_other');

        $this->stripe->stub('GET', '/v1/checkout/sessions/cs_hardware_other', $this->paidSession('cs_hardware_other', $other));

        $this->actingAs($owner)
            ->get('/hardware/orders/'.$order->uuid.'/paid?session_id=cs_hardware_other')
            ->assertRedirect(route('addons.hardware.cart'))
            ->assertSessionHas('error');

        $this->assertFalse($order->refresh()->isPaid());
    }

    public function test_an_unpaid_session_is_not_recorded_as_paid(): void
    {
        [$gym, $owner] = $this->ownerGym();
        $order = $this->unpaidOrder($gym, $owner, 'cs_hardware_4');

        $this->stripe->stub('GET', '/v1/checkout/sessions/cs_hardware_4', array_replace($this->paidSession('cs_hardware_4', $order), ['payment_status' => 'unpaid']));

        $this->actingAs($owner)
            ->get('/hardware/orders/'.$order->uuid.'/paid?session_id=cs_hardware_4')
            ->assertSessionHas('error');

        $this->assertFalse($order->refresh()->isPaid());
    }

    public function test_the_webhook_records_a_payment_for_an_owner_who_never_came_back(): void
    {
        [$gym, $owner] = $this->ownerGym();
        $order = $this->unpaidOrder($gym, $owner, 'cs_hardware_5');

        $this->postEvent([
            'id' => 'evt_hardware_5',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => $this->paidSession('cs_hardware_5', $order)],
        ])->assertOk();

        $order->refresh();
        $this->assertTrue($order->isPaid());
        $this->assertSame('pi_hardware_5', $order->stripe_payment_intent_id);

        // Stripe resends; the second copy changes nothing.
        $paidAt = $order->paid_at;
        $this->postEvent([
            'id' => 'evt_hardware_5',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => $this->paidSession('cs_hardware_5', $order)],
        ])->assertOk();
        $this->assertEquals($paidAt, $order->refresh()->paid_at);
    }

    public function test_pay_now_closes_the_earlier_checkout_link_and_opens_a_new_one(): void
    {
        [$gym, $owner] = $this->ownerGym();
        $order = $this->unpaidOrder($gym, $owner, 'cs_hardware_old');

        $this->stripe->stub('GET', '/v1/checkout/sessions/cs_hardware_old', [
            'id' => 'cs_hardware_old',
            'object' => 'checkout.session',
            'status' => 'open',
        ]);
        $this->stripe->stub('POST', '/v1/checkout/sessions/cs_hardware_old/expire', [
            'id' => 'cs_hardware_old',
            'object' => 'checkout.session',
            'status' => 'expired',
        ]);
        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_hardware_new',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.com/c/pay/cs_hardware_new',
        ]);

        $this->actingAs($owner)
            ->post('/hardware/orders/'.$order->uuid.'/pay')
            ->assertRedirect('https://checkout.stripe.com/c/pay/cs_hardware_new');

        $this->stripe->assertCalled('POST', '/v1/checkout/sessions/cs_hardware_old/expire');
        $this->assertSame('cs_hardware_new', $order->refresh()->stripe_checkout_session_id);
    }

    public function test_a_paid_order_cannot_be_paid_again(): void
    {
        [$gym, $owner] = $this->ownerGym();
        $order = $this->unpaidOrder($gym, $owner, 'cs_hardware_6');
        $order->forceFill(['payment_status' => ShopOrder::PAYMENT_PAID, 'paid_at' => now()])->save();

        $this->actingAs($owner)
            ->post('/hardware/orders/'.$order->uuid.'/pay')
            ->assertRedirect(route('addons.hardware.cart'))
            ->assertSessionHas('error', 'This order has already been paid.');

        $this->stripe->assertNotCalled('POST', '/v1/checkout/sessions');
    }

    public function test_another_gyms_owner_cannot_pay_for_or_see_the_order(): void
    {
        [$gym, $owner] = $this->ownerGym();
        $order = $this->unpaidOrder($gym, $owner, 'cs_hardware_7');
        [, $stranger] = $this->ownerGym();

        $this->actingAs($stranger)
            ->post('/hardware/orders/'.$order->uuid.'/pay')
            ->assertNotFound();

        $this->actingAs($stranger)
            ->get('/hardware/orders/'.$order->uuid.'/paid?session_id=cs_hardware_7')
            ->assertNotFound();
    }

    public function test_order_history_offers_pay_now_only_for_unpaid_orders(): void
    {
        [$gym, $owner] = $this->ownerGym();
        $unpaid = $this->unpaidOrder($gym, $owner, 'cs_hardware_8');
        $paid = $this->unpaidOrder($gym, $owner, 'cs_hardware_9');
        $paid->forceFill(['payment_status' => ShopOrder::PAYMENT_PAID, 'paid_at' => now()])->save();

        $this->actingAs($owner)
            ->get('/hardware/cart')
            ->assertOk()
            ->assertSee('Pay by card')
            ->assertSee('Awaiting payment')
            ->assertSee('Paid')
            ->assertSee('/hardware/orders/'.$unpaid->uuid.'/pay', false)
            ->assertDontSee('/hardware/orders/'.$paid->uuid.'/pay', false);
    }

    public function test_a_client_node_asks_the_admin_node_for_the_checkout_link(): void
    {
        config()->set('cluster.node_role', 'client');
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        [$gym, $owner] = $this->ownerGym();
        $orderUuid = '11111111-2222-4333-8444-555555555555';

        $pending = Mockery::mock(PendingRequest::class);
        $response = Mockery::mock(Response::class);

        $pending->shouldReceive('timeout')->with(15)->andReturnSelf();
        $pending->shouldReceive('post')
            ->once()
            ->with('/api/internal/shop/hardware/orders/'.$orderUuid.'/checkout', Mockery::on(function (array $payload) use ($gym, $orderUuid): bool {
                return ($payload['gym_uuid'] ?? null) === $gym->uuid
                    && str_contains((string) ($payload['success_url'] ?? ''), '/hardware/orders/'.$orderUuid.'/paid?session_id={CHECKOUT_SESSION_ID}')
                    && str_contains((string) ($payload['cancel_url'] ?? ''), '/hardware/orders/'.$orderUuid.'/cancelled');
            }))
            ->andReturn($response);

        $response->shouldReceive('status')->andReturn(200);
        $response->shouldReceive('successful')->once()->andReturn(true);
        $response->shouldReceive('json')->once()->with('success')->andReturn(true);
        $response->shouldReceive('json')->once()->with('checkout_url')->andReturn('https://checkout.stripe.com/c/pay/cs_client');

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->once()->andReturn($pending);
        $this->app->instance(ServerConnector::class, $connector);

        $this->actingAs($owner)
            ->post('/hardware/orders/'.$orderUuid.'/pay')
            ->assertRedirect('https://checkout.stripe.com/c/pay/cs_client');

        $this->stripe->assertNotCalled('POST', '/v1/checkout/sessions');
    }

    public function test_the_admin_node_accepts_a_success_url_with_stripes_session_placeholder(): void
    {
        // Stripe fills {CHECKOUT_SESSION_ID} in itself, so the URL a client
        // node sends still has the braces and must not fail URL validation.
        $clientNode = $this->clientNode('client-token');
        [$gym, $owner] = $this->ownerGym(['server_node_id' => $clientNode->id]);
        $order = $this->unpaidOrder($gym, $owner, null);

        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_from_client',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.com/c/pay/cs_from_client',
        ]);

        $successUrl = 'https://client-eu-01.gyms.software/hardware/orders/'.$order->uuid.'/paid?session_id={CHECKOUT_SESSION_ID}';
        $cancelUrl = 'https://client-eu-01.gyms.software/hardware/orders/'.$order->uuid.'/cancelled';

        $this->signedPost($clientNode, 'client-token', '/api/internal/shop/hardware/orders/'.$order->uuid.'/checkout', [
            'gym_uuid' => $gym->uuid,
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
        ])->assertOk()->assertJsonPath('checkout_url', 'https://checkout.stripe.com/c/pay/cs_from_client');

        $params = $this->stripe->assertCalled('POST', '/v1/checkout/sessions')['params'];
        $this->assertSame($successUrl, $params['success_url']);
        $this->assertSame($cancelUrl, $params['cancel_url']);
        $this->assertSame('cs_from_client', $order->refresh()->stripe_checkout_session_id);

        // A URL that is not one even with the placeholder filled in is still refused.
        $this->signedPost($clientNode, 'client-token', '/api/internal/shop/hardware/orders/'.$order->uuid.'/checkout', [
            'gym_uuid' => $gym->uuid,
            'success_url' => 'not a url {CHECKOUT_SESSION_ID}',
            'cancel_url' => $cancelUrl,
        ])->assertUnprocessable()->assertJsonValidationErrors('success_url');
    }

    public function test_a_client_node_has_the_admin_node_confirm_the_payment(): void
    {
        config()->set('cluster.node_role', 'client');
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        [$gym, $owner] = $this->ownerGym();
        $orderUuid = '11111111-2222-4333-8444-666666666666';

        $pending = Mockery::mock(PendingRequest::class);
        $response = Mockery::mock(Response::class);

        $pending->shouldReceive('timeout')->with(15)->andReturnSelf();
        $pending->shouldReceive('post')
            ->once()
            ->with('/api/internal/shop/hardware/orders/'.$orderUuid.'/confirm-payment', Mockery::on(fn (array $payload): bool => ($payload['gym_uuid'] ?? null) === $gym->uuid
                && ($payload['session_id'] ?? null) === 'cs_client_paid'))
            ->andReturn($response);

        $response->shouldReceive('status')->andReturn(200);
        $response->shouldReceive('successful')->once()->andReturn(true);
        $response->shouldReceive('json')->once()->with('success')->andReturn(true);
        $response->shouldReceive('json')->once()->with('order')->andReturn([
            'id' => 9,
            'uuid' => $orderUuid,
            'order_number' => 'HW-261013-000009',
            'status' => 'pending',
            'payment_status' => 'paid',
            'currency' => 'GBP',
            'subtotal' => 129.99,
            'total' => 129.99,
        ]);

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->once()->andReturn($pending);
        $this->app->instance(ServerConnector::class, $connector);

        $this->actingAs($owner)
            ->get('/hardware/orders/'.$orderUuid.'/paid?session_id=cs_client_paid')
            ->assertRedirect(route('addons.hardware.cart'))
            ->assertSessionHas('success', 'Thanks, order HW-261013-000009 is paid. We will be in touch about delivery.');
    }

    /**
     * @return array<string, mixed>
     */
    private function paidSession(string $sessionId, ShopOrder $order): array
    {
        return [
            'id' => $sessionId,
            'object' => 'checkout.session',
            'mode' => 'payment',
            'status' => 'complete',
            'payment_status' => 'paid',
            'payment_intent' => str_replace('cs_', 'pi_', $sessionId),
            'customer' => null,
            'metadata' => [
                'hardware_order_uuid' => (string) $order->uuid,
                'hardware_order_number' => (string) $order->order_number,
                'gym_uuid' => (string) $order->gym_uuid,
            ],
            'collected_information' => [
                'shipping_details' => [
                    'name' => 'Sach Owner',
                    'address' => [
                        'line1' => '12 Gym Street',
                        'line2' => null,
                        'city' => 'Leeds',
                        'state' => null,
                        'postal_code' => 'LS1 1AA',
                        'country' => 'GB',
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postEvent(array $body): TestResponse
    {
        $payload = json_encode($body, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, self::WEBHOOK_SECRET);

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

    private function unpaidOrder(Gym $gym, User $owner, ?string $sessionId): ShopOrder
    {
        $product = ShopProduct::query()->first() ?? $this->product(129.99);

        $order = ShopOrder::query()->create([
            'order_number' => 'HW-261013-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
            'gym_id' => $gym->id,
            'gym_uuid' => $gym->uuid,
            'gym_name' => $gym->name,
            'owner_user_id' => $owner->id,
            'owner_uuid' => $owner->uuid,
            'owner_name' => $owner->name,
            'owner_email' => $owner->email,
            'status' => ShopOrder::STATUS_PENDING,
            'payment_status' => ShopOrder::PAYMENT_UNPAID,
            'currency' => 'GBP',
            'subtotal' => 129.99,
            'total' => 129.99,
            'stripe_checkout_session_id' => $sessionId,
        ]);

        $order->items()->create([
            'shop_product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'currency' => 'GBP',
            'unit_price' => 129.99,
            'quantity' => 1,
            'line_total' => 129.99,
        ]);

        return $order;
    }

    /**
     * @param  array<string, mixed>  $gymAttributes
     * @return array{0: Gym, 1: User}
     */
    private function ownerGym(array $gymAttributes = []): array
    {
        $package = GymPackage::query()->firstOrCreate(['code' => 'hardware-checkout'], [
            'name' => 'Hardware Checkout',
            'description' => 'Package for hardware checkout testing',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
        ] + $gymAttributes);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        return [$gym, $owner];
    }

    private function product(float $price): ShopProduct
    {
        return ShopProduct::query()->create([
            'name' => 'Desk Scanner Pro',
            'short_description' => 'Fast USB scanner',
            'price' => $price,
            'currency' => 'GBP',
            'sku' => 'SCAN-PRO',
            'is_active' => true,
            'display_order' => 1,
        ]);
    }

    private function clientNode(string $token): ServerNode
    {
        $admin = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'admin-01',
            'url' => 'https://admin-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
        ]);
        config()->set('cluster.node_id', (string) $admin->uuid);
        config()->set('cluster.admin_node_uuid', (string) $admin->uuid);

        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'client-eu-01',
            'url' => 'https://client-eu-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt($token),
            'api_token_encrypted' => encrypt($token),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function signedPost(ServerNode $caller, string $token, string $path, array $data): TestResponse
    {
        $body = json_encode($data);
        $nonce = Str::random(32);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', implode('.', [
            'POST',
            $path,
            hash('sha256', $body),
            $timestamp,
            $nonce,
        ]), $token);

        return $this->withHeaders([
            'X-Cluster-Node-Id' => (string) $caller->uuid,
            'X-Cluster-Timestamp' => $timestamp,
            'X-Cluster-Nonce' => $nonce,
            'X-Cluster-Signature' => $signature,
        ])->postJson($path, $data);
    }
}
