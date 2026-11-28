<?php

namespace Tests\Feature\Addons;

use App\Http\Controllers\Addons\HardwareController;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ShopCategory;
use App\Models\ShopProduct;
use App\Models\User;
use App\Http\Middleware\ValidateInternalApiRequest;
use App\Services\HardwareCatalogService;
use App\Services\ServerConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class ShopAddonAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_access_hardware_and_email_shop_pages_even_when_billing_currency_is_not_gbp(): void
    {
        $package = $this->createPackage(currency: 'EUR');
        [$gym, $owner] = $this->createOwnerGymContext($package, [
            'billing_currency' => 'EUR',
        ]);

        $category = ShopCategory::query()->create([
            'name' => 'Check-in devices',
            'description' => 'Hardware used around reception and self-service areas',
            'display_order' => 1,
            'is_active' => true,
        ]);

        ShopProduct::query()->create([
            'shop_category_id' => $category->id,
            'name' => 'Front Desk Tablet',
            'short_description' => 'Tablet kit for reception check-ins',
            'description_html' => '<section><h2>Built for front desks</h2><p>Includes a lockable stand.</p></section>',
            'price' => 299.00,
            'currency' => 'GBP',
            'sku' => 'TAB-001',
            'is_active' => true,
            'display_order' => 1,
        ]);

        ShopProduct::query()->create([
            'name' => 'Inactive Scanner',
            'short_description' => 'Hidden draft product',
            'price' => 149.00,
            'currency' => 'GBP',
            'is_active' => false,
            'display_order' => 2,
        ]);

        $this->assertSame(url('/hardware'), route('addons.hardware.index'));

        $this->actingAs($owner)
            ->get(route('addons.hardware.index'))
            ->assertOk()
            ->assertSee('Hardware')
            ->assertSee('Check-in devices')
            ->assertSee('Front Desk Tablet')
            ->assertSee('Tablet kit for reception check-ins')
            ->assertSee('TAB-001')
            ->assertSee('Details')
            ->assertSee('data-product-details-open', false)
            ->assertSee('data-product-details-modal', false)
            ->assertSee('z-[var(--z-modal)]', false)
            ->assertSee('Built for front desks')
            ->assertSee('data-product-details-frame', false)
            ->assertDontSee('Inactive Scanner');

        $this->actingAs($owner)
            ->get(route('addons.email.index'))
            ->assertOk()
            ->assertSee('Email');
    }

    public function test_non_owner_staff_cannot_access_shop_pages(): void
    {
        $package = $this->createPackage(currency: 'GBP');
        [$gym] = $this->createOwnerGymContext($package, [
            'billing_currency' => 'GBP',
        ]);

        $manager = User::factory()->gymManager()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($manager)
            ->get(route('addons.hardware.index'))
            ->assertForbidden();

        $this->actingAs($manager)
            ->get(route('addons.email.index'))
            ->assertForbidden();
    }

    public function test_hardware_shop_renders_empty_state_when_shop_tables_are_missing_from_active_connection(): void
    {
        config([
            'database.connections.shop_missing' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => false,
            ],
        ]);

        $originalConnection = DB::getDefaultConnection();
        DB::setDefaultConnection('shop_missing');

        try {
            $view = app(HardwareController::class)->index();
        } finally {
            DB::setDefaultConnection($originalConnection);
            DB::purge('shop_missing');
        }

        $this->assertSame('addons.hardware', $view->name());
        $this->assertSame(0, $view->getData()['productCount']);
        $this->assertTrue($view->getData()['categories']->isEmpty());
        $this->assertTrue($view->getData()['uncategorized']->isEmpty());
    }

    public function test_client_node_hardware_shop_loads_catalog_from_admin_node(): void
    {
        config()->set('cluster.node_role', 'client');

        $pending = Mockery::mock(PendingRequest::class);
        $response = Mockery::mock(Response::class);

        $pending->shouldReceive('timeout')->once()->with(15)->andReturnSelf();
        $pending->shouldReceive('get')->once()->with('/api/internal/shop/hardware')->andReturn($response);

        $response->shouldReceive('successful')->once()->andReturn(true);
        $response->shouldReceive('json')->once()->with('success')->andReturn(true);
        $response->shouldReceive('json')->once()->with('catalog')->andReturn([
            'categories' => [
                [
                    'id' => 10,
                    'name' => 'Admin Hardware',
                    'description' => 'Products managed on the admin node',
                    'color' => '#111827',
                    'display_order' => 1,
                    'products' => [
                        [
                            'id' => 100,
                            'name' => 'Admin Fingerprint Scanner',
                            'short_description' => 'Synced scanner from admin catalog',
                            'description' => 'Scanner configured centrally.',
                            'description_html' => '<section><h2>Synced rich scanner details</h2></section>',
                            'price' => 189.00,
                            'currency' => 'GBP',
                            'sku' => 'ADM-SCAN',
                            'image_url' => 'https://admin.gyms.software/storage/shop/products/scanner.png',
                            'is_featured' => true,
                            'display_order' => 1,
                        ],
                    ],
                ],
            ],
            'uncategorized' => [
                [
                    'id' => 101,
                    'name' => 'Admin Tablet Stand',
                    'short_description' => 'Countertop stand from admin catalog',
                    'description' => null,
                    'price' => 49.00,
                    'currency' => 'GBP',
                    'sku' => 'ADM-STAND',
                    'image_url' => null,
                    'is_featured' => false,
                    'display_order' => 2,
                ],
            ],
        ]);

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->once()->andReturn($pending);
        $this->app->instance(ServerConnector::class, $connector);

        $catalog = $this->app->make(HardwareCatalogService::class)->catalog();

        $this->assertSame(2, $catalog['productCount']);
        $this->assertSame('Admin Hardware', $catalog['categories']->first()->name);
        $this->assertSame('Admin Fingerprint Scanner', $catalog['categories']->first()->activeProducts->first()->name);
        $this->assertSame('<section><h2>Synced rich scanner details</h2></section>', $catalog['categories']->first()->activeProducts->first()->description_html);
        $this->assertSame('https://admin.gyms.software/storage/shop/products/scanner.png', $catalog['categories']->first()->activeProducts->first()->image_url);
        $this->assertSame('Admin Tablet Stand', $catalog['uncategorized']->first()->name);
    }

    public function test_admin_internal_hardware_catalog_includes_rich_product_description_html(): void
    {
        config()->set('cluster.node_role', 'admin');

        $category = ShopCategory::query()->create([
            'name' => 'Reception kits',
            'display_order' => 1,
            'is_active' => true,
        ]);

        ShopProduct::query()->create([
            'shop_category_id' => $category->id,
            'name' => 'Wall Mounted Check-in Screen',
            'short_description' => 'Screen kit for lobby check-ins',
            'description_html' => '<section><h2>Wall-ready kit</h2><p>Designed in Mailcast.</p></section>',
            'price' => 399.00,
            'currency' => 'GBP',
            'sku' => 'WALL-SCREEN',
            'is_active' => true,
            'display_order' => 1,
        ]);

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/shop/hardware')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath(
                'catalog.categories.0.products.0.description_html',
                '<section><h2>Wall-ready kit</h2><p>Designed in Mailcast.</p></section>'
            );
    }

    /**
     * @param array<string, mixed> $gymOverrides
     * @return array{0: Gym, 1: User}
     */
    private function createOwnerGymContext(GymPackage $package, array $gymOverrides = []): array
    {
        $gym = Gym::factory()->subscribed()->create(array_merge([
            'gym_package_id' => $package->id,
        ], $gymOverrides));

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        return [$gym, $owner];
    }

    private function createPackage(string $currency = 'GBP'): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'shop-' . strtolower($currency),
            'name' => 'Shop ' . $currency,
            'description' => 'Package for shop addon testing',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => $currency,
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);
    }
}
