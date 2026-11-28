<?php

namespace Tests\Feature\Addons;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ShopOrder;
use App\Models\ShopCategory;
use App\Models\ShopProduct;
use App\Models\User;
use App\Services\ServerConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Mockery;
use Tests\TestCase;

class HardwareCartTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // These cover the order itself; card payment is in HardwareCheckoutTest.
        config()->set('services.stripe.billing_enabled', false);
        config()->set('services.stripe.secret', '');
    }

    public function test_owner_can_submit_hardware_cart_to_create_admin_order(): void
    {
        config()->set('cluster.node_role', 'admin');

        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerGymContext($package);
        $product = $this->createHardwareProduct(price: 129.99);

        $this->actingAs($owner)
            ->post('/hardware/orders', [
                'customer_note' => 'Please ship with setup instructions.',
                'items' => [
                    [
                        'id' => $product->id,
                        'quantity' => 2,
                    ],
                ],
            ])
            ->assertRedirect(route('addons.hardware.index'))
            ->assertSessionHas('warning');

        $this->assertDatabaseHas('shop_orders', [
            'gym_uuid' => $gym->uuid,
            'gym_name' => $gym->name,
            'owner_uuid' => $owner->uuid,
            'owner_email' => $owner->email,
            'status' => 'pending',
            'currency' => 'GBP',
            'subtotal' => '259.98',
            'customer_note' => 'Please ship with setup instructions.',
        ]);

        $this->assertDatabaseHas('shop_order_items', [
            'shop_product_id' => $product->id,
            'product_name' => 'Desk Scanner Pro',
            'sku' => 'SCAN-PRO',
            'quantity' => 2,
            'unit_price' => '129.99',
            'line_total' => '259.98',
        ]);
    }

    public function test_client_node_submits_hardware_cart_to_admin_node(): void
    {
        config()->set('cluster.node_role', 'client');
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerGymContext($package);

        $pending = Mockery::mock(PendingRequest::class);
        $response = Mockery::mock(Response::class);

        $pending->shouldReceive('timeout')->twice()->with(15)->andReturnSelf();
        $pending->shouldReceive('post')
            ->once()
            ->with('/api/internal/shop/hardware/orders', Mockery::on(function (array $payload) use ($gym, $owner): bool {
                return ($payload['gym']['uuid'] ?? null) === $gym->uuid
                    && ($payload['owner']['uuid'] ?? null) === $owner->uuid
                    && ($payload['owner']['email'] ?? null) === $owner->email
                    && ($payload['items'][0]['id'] ?? null) === 100
                    && ($payload['items'][0]['quantity'] ?? null) === 3
                    && ($payload['customer_note'] ?? null) === 'Need two at reception and one spare.';
            }))
            ->andReturn($response);

        $response->shouldReceive('successful')->once()->andReturn(true);
        $response->shouldReceive('json')->once()->with('success')->andReturn(true);
        $response->shouldReceive('json')->once()->with('order')->andReturn([
            'id' => 55,
            'uuid' => '11111111-2222-4333-8444-000000000055',
            'order_number' => 'HW-260425-000055',
            'status' => 'pending',
            'currency' => 'GBP',
            'subtotal' => 387.00,
            'total' => 387.00,
        ]);

        // The admin node then declines to open a Checkout link (Stripe is not
        // set up); the order stays saved and unpaid.
        $checkoutResponse = Mockery::mock(Response::class);
        $checkoutResponse->shouldReceive('status')->andReturn(422);
        $checkoutResponse->shouldReceive('successful')->andReturn(false);
        $checkoutResponse->shouldReceive('json')->with('message')->andReturn('Stripe billing is not configured.');
        $pending->shouldReceive('post')
            ->once()
            ->with('/api/internal/shop/hardware/orders/11111111-2222-4333-8444-000000000055/checkout', Mockery::type('array'))
            ->andReturn($checkoutResponse);

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->twice()->andReturn($pending);
        $this->app->instance(ServerConnector::class, $connector);

        $this->actingAs($owner)
            ->post('/hardware/orders', [
                'customer_note' => 'Need two at reception and one spare.',
                'items' => [
                    [
                        'id' => 100,
                        'quantity' => 3,
                    ],
                ],
            ])
            ->assertRedirect(route('addons.hardware.index'))
            ->assertSessionHas('warning');
    }

    public function test_client_node_hardware_page_pulls_order_history_from_admin_node(): void
    {
        config()->set('cluster.node_role', 'client');
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerGymContext($package);

        $pending = Mockery::mock(PendingRequest::class);
        $catalogResponse = Mockery::mock(Response::class);
        $historyResponse = Mockery::mock(Response::class);

        $pending->shouldReceive('timeout')->with(15)->andReturnSelf();
        $pending->shouldReceive('get')->once()->with('/api/internal/shop/hardware')->andReturn($catalogResponse);
        $pending->shouldReceive('get')
            ->once()
            ->with('/api/internal/shop/hardware/orders', Mockery::on(fn (array $query): bool => ($query['gym_uuid'] ?? null) === $gym->uuid))
            ->andReturn($historyResponse);

        $catalogResponse->shouldReceive('successful')->once()->andReturn(true);
        $catalogResponse->shouldReceive('json')->once()->with('success')->andReturn(true);
        $catalogResponse->shouldReceive('json')->once()->with('catalog')->andReturn([
            'categories' => [],
            'uncategorized' => [],
        ]);

        $historyResponse->shouldReceive('successful')->once()->andReturn(true);
        $historyResponse->shouldReceive('json')->once()->with('success')->andReturn(true);
        $historyResponse->shouldReceive('json')->once()->with('orders')->andReturn([
            [
                'id' => 55,
                'uuid' => 'order-uuid',
                'order_number' => 'HW-260425-000055',
                'status' => 'processing',
                'currency' => 'GBP',
                'subtotal' => 129.00,
                'total' => 129.00,
                'created_at' => now()->toISOString(),
                'items' => [
                    [
                        'product_name' => 'Admin Fingerprint Scanner',
                        'quantity' => 1,
                        'line_total' => 129.00,
                    ],
                ],
            ],
        ]);

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->andReturn($pending);
        $this->app->instance(ServerConnector::class, $connector);

        $this->actingAs($owner)
            ->get(route('addons.hardware.index'))
            ->assertOk()
            ->assertSee('HW-260425-000055')
            ->assertSee('Processing')
            ->assertSee('Admin Fingerprint Scanner');
    }

    public function test_hardware_page_renders_cart_controls_and_admin_order_history(): void
    {
        config()->set('cluster.node_role', 'admin');

        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerGymContext($package);
        $product = $this->createHardwareProduct(price: 129.99);

        $order = ShopOrder::query()->create([
            'order_number' => 'HW-260425-000010',
            'gym_id' => $gym->id,
            'gym_uuid' => $gym->uuid,
            'gym_name' => $gym->name,
            'owner_user_id' => $owner->id,
            'owner_uuid' => $owner->uuid,
            'owner_name' => $owner->name,
            'owner_email' => $owner->email,
            'status' => 'processing',
            'currency' => 'GBP',
            'subtotal' => 129.99,
            'total' => 129.99,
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

        $this->actingAs($owner)
            ->get(route('addons.hardware.index'))
            ->assertOk()
            ->assertSee('Cart')
            ->assertSee('data-cart-global-count', false)
            ->assertSee('Add to cart')
            ->assertSee('Add Desk Scanner Pro to cart')
            ->assertSee('class="app-product-grid"', false)
            ->assertSee('rounded-2xl border border-neutral-200 bg-white shadow-sm transition-shadow', false)
            ->assertSee('relative h-56 w-full overflow-hidden', false)
            ->assertSee('line-clamp-2 text-sm font-semibold leading-snug', false)
            ->assertSee('mt-auto flex flex-col gap-3 pt-4', false)
            ->assertSee('flex w-full gap-2', false)
            ->assertSee('inline-flex w-1/2 min-w-0 items-center justify-center rounded-lg', false)
            ->assertSee('Details')
            ->assertDontSee('xl:grid-cols-[minmax(0,1fr)_22rem]', false)
            ->assertSee('/hardware/cart', false)
            ->assertSee('data-hardware-cart', false)
            ->assertSee('HW-260425-000010')
            ->assertSee('Processing')
            ->assertSee('Desk Scanner Pro');
    }

    public function test_hardware_cart_page_renders_checkout_form_and_order_history(): void
    {
        config()->set('cluster.node_role', 'admin');

        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerGymContext($package);
        $product = $this->createHardwareProduct(price: 129.99);

        $order = ShopOrder::query()->create([
            'order_number' => 'HW-260425-000011',
            'gym_id' => $gym->id,
            'gym_uuid' => $gym->uuid,
            'gym_name' => $gym->name,
            'owner_user_id' => $owner->id,
            'owner_uuid' => $owner->uuid,
            'owner_name' => $owner->name,
            'owner_email' => $owner->email,
            'status' => 'processing',
            'currency' => 'GBP',
            'subtotal' => 129.99,
            'total' => 129.99,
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

        $this->actingAs($owner)
            ->get('/hardware/cart')
            ->assertOk()
            ->assertSee('Hardware Cart')
            ->assertSee('Continue shopping')
            ->assertSee('/hardware/orders', false)
            ->assertSee('data-hardware-cart', false)
            ->assertSee('Pay by card')
            ->assertSee('HW-260425-000011')
            ->assertSee('Processing')
            ->assertSee('Desk Scanner Pro');
    }

    public function test_hardware_cart_page_submission_returns_to_cart_with_clear_signal(): void
    {
        config()->set('cluster.node_role', 'admin');

        $package = $this->createPackage();
        [, $owner] = $this->createOwnerGymContext($package);
        $product = $this->createHardwareProduct(price: 129.99);

        $this->actingAs($owner)
            ->post('/hardware/orders', [
                'redirect_to' => 'cart',
                'items' => [
                    [
                        'id' => $product->id,
                        'quantity' => 1,
                    ],
                ],
            ])
            ->assertRedirect('/hardware/cart')
            ->assertSessionHas('warning')
            ->assertSessionHas('hardware_order_submitted', true);
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function createOwnerGymContext(GymPackage $package): array
    {
        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        return [$gym, $owner];
    }

    private function createPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'hardware-cart',
            'name' => 'Hardware Cart',
            'description' => 'Package for hardware cart testing',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);
    }

    private function createHardwareProduct(float $price): ShopProduct
    {
        $category = ShopCategory::query()->create([
            'name' => 'Check-in devices',
            'description' => 'Hardware used around reception and self-service areas',
            'display_order' => 1,
            'is_active' => true,
        ]);

        return ShopProduct::query()->create([
            'shop_category_id' => $category->id,
            'name' => 'Desk Scanner Pro',
            'short_description' => 'Fast USB scanner',
            'description' => 'A reliable scanner for reception desks.',
            'price' => $price,
            'currency' => 'GBP',
            'sku' => 'SCAN-PRO',
            'is_active' => true,
            'display_order' => 1,
        ]);
    }
}
