<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use App\Services\GymPackageCatalogService;
use App\Services\ServerConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A client node resolves a gym's package through the admin node. Every gated
 * request does this, so the answer is cached briefly, and an admin outage
 * falls back to the package row the node mirrors locally instead of failing
 * every feature gate closed.
 */
class GymPackageCatalogClientNodeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'client');
        Cache::flush();

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->andReturnUsing(fn () => Http::baseUrl('https://admin.example.test'));
        $this->app->instance(ServerConnector::class, $connector);
    }

    private function service(): GymPackageCatalogService
    {
        return $this->app->make(GymPackageCatalogService::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function remotePackagePayload(int $id, string $name = 'Growth'): array
    {
        return [
            'id' => $id,
            'code' => 'growth',
            'name' => $name,
            'description' => 'Growth package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 149.0,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_growth',
            'features' => ['classes' => true],
            'limits' => ['max_members' => 500],
        ];
    }

    #[Test]
    public function the_admin_answer_is_cached_so_repeated_lookups_do_not_round_trip(): void
    {
        Http::fake([
            'https://admin.example.test/api/internal/packages/55*' => Http::response([
                'success' => true,
                'package' => $this->remotePackagePayload(55),
            ]),
        ]);

        $first = $this->service()->findPackageById(55);
        $second = $this->service()->findPackageById(55);

        $this->assertInstanceOf(GymPackage::class, $first);
        $this->assertSame('Growth', $first->name);
        $this->assertSame('Growth', $second?->name);
        Http::assertSentCount(1);
    }

    #[Test]
    public function the_admin_answer_keeps_the_retired_stripe_prices(): void
    {
        Http::fake([
            'https://admin.example.test/api/internal/packages/55*' => Http::response([
                'success' => true,
                'package' => $this->remotePackagePayload(55) + [
                    'legacy_stripe_price_ids' => ['GBP' => ['price_growth_retired']],
                ],
            ]),
        ]);

        $package = $this->service()->findPackageById(55);

        $this->assertSame(['GBP' => ['price_growth_retired']], $package?->legacy_stripe_price_ids);
        $this->assertSame('GBP', $package->currencyForStripePriceId('price_growth_retired'));
    }

    #[Test]
    public function an_unreachable_admin_node_falls_back_to_the_locally_mirrored_package(): void
    {
        Http::fake([
            'https://admin.example.test/*' => Http::response(['success' => false, 'message' => 'down'], 503),
        ]);

        // Mirrored the way ClusterController::upsertIncomingGymPackageSnapshot
        // does: the admin's id is kept, so force-fill it past mass assignment.
        (new GymPackage())->forceFill([
            'id' => 55,
            'code' => 'growth',
            'name' => 'Growth (mirrored)',
            'description' => 'Growth package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 149.0,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_growth',
            'features' => ['classes' => true],
            'limits' => ['max_members' => 500],
        ])->save();

        $package = $this->service()->findPackageById(55);

        $this->assertInstanceOf(GymPackage::class, $package);
        $this->assertSame('Growth (mirrored)', $package->name);
        $this->assertTrue((bool) data_get($package->features, 'classes'));
    }

    #[Test]
    public function an_unreachable_admin_node_with_no_mirror_still_surfaces_the_error(): void
    {
        Http::fake([
            'https://admin.example.test/*' => Http::response(['success' => false, 'message' => 'down'], 503),
        ]);

        $this->expectException(\RuntimeException::class);

        $this->service()->findPackageById(55);
    }

    #[Test]
    public function a_package_the_admin_does_not_know_is_not_cached_as_anything(): void
    {
        Http::fake([
            'https://admin.example.test/api/internal/packages/77*' => Http::response(['success' => false], 404),
        ]);

        $this->assertNull($this->service()->findPackageById(77));
        $this->assertNull(Cache::get(GymPackageCatalogService::clientCacheKey(77)));
    }
}
