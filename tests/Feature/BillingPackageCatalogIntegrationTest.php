<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use App\Services\GymBillingSyncService;
use App\Services\GymPackageCatalogService;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

// Alias mocks replace real Stripe classes for the rest of the process, which
// breaks later tests that use the real ones, so each test runs on its own.
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class BillingPackageCatalogIntegrationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function settings_billing_page_uses_catalog_service_packages(): void
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => null,
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $remotePackage = $this->makeVirtualPackage([
            'id' => 901,
            'code' => 'remote-pro',
            'name' => 'Remote Pro',
            'description' => 'Package from main gyms.software',
            'price' => 79.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_remote_pro',
            'is_active' => true,
            'is_public' => true,
            'features' => ['reports' => true],
            'limits' => ['max_members' => 500],
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('publicPackages')->once()->andReturn(collect([$remotePackage]));

        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('Remote Pro');
    }

    #[Test]
    public function checkout_uses_catalog_service_when_local_package_row_is_missing(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('services.stripe.billing_enabled', false);
        config()->set('services.stripe.secret', '');

        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'stripe_customer_id' => 'cus_123',
            'stripe_subscription_id' => 'sub_123',
            'subscription_status' => 'active',
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $remotePackage = $this->makeVirtualPackage([
            'id' => 999,
            'code' => 'remote-enterprise',
            'name' => 'Remote Enterprise',
            'description' => 'Package from main gyms.software',
            'currency' => 'GBP',
            'price' => 199.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_remote_enterprise',
            'is_active' => true,
            'is_public' => true,
            'features' => ['reports' => true, 'epos' => true],
            'limits' => ['max_members' => null],
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog
            ->shouldReceive('findPublicPackageById')
            ->once()
            ->with(999)
            ->andReturn($remotePackage);

        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig
            ->shouldReceive('resolveConfig')
            ->once()
            ->andReturn([
                'billing_enabled' => true,
                'key' => 'pk_live_from_admin',
                'secret' => 'sk_live_from_admin',
                'webhook_secret' => 'whsec_live_from_admin',
            ]);

        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync
            ->shouldReceive('syncToAdmin')
            ->once()
            ->with(Mockery::type(Gym::class));

        $this->app->instance(GymBillingSyncService::class, $billingSync);

        $stripeSubscription = Mockery::mock('alias:Stripe\\Subscription');

        $stripeSubscription
            ->shouldReceive('retrieve')
            ->once()
            ->with('sub_123', ['expand' => ['items']])
            ->andReturn((object) [
                'id' => 'sub_123',
                'items' => (object) [
                    'data' => [
                        (object) ['id' => 'si_1'],
                    ],
                ],
            ]);

        $stripeSubscription
            ->shouldReceive('update')
            ->once()
            ->with('sub_123', Mockery::on(function (array $payload) {
                return ($payload['items'][0]['price'] ?? null) === 'price_remote_enterprise';
            }))
            ->andReturn((object) [
                'id' => 'sub_123',
                'current_period_end' => time() + 3600,
            ]);

        $this
            ->actingAs($owner)
            ->post(route('settings.billing.checkout'), [
                'package_id' => 999,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $gym->refresh();
        $this->assertSame(999, (int) $gym->gym_package_id);

        $this->assertDatabaseHas('gym_packages', [
            'id' => 999,
            'code' => 'remote-enterprise',
            'stripe_price_id' => 'price_remote_enterprise',
            'is_public' => true,
            'is_active' => true,
        ]);
    }

    private function makeVirtualPackage(array $attributes): GymPackage
    {
        $package = new GymPackage();
        $package->forceFill($attributes);

        return $package;
    }
}
