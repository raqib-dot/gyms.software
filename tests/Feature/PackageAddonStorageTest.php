<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackageAddon;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PackageAddonStorageTest extends TestCase
{
    use RefreshDatabase;

    public function test_gym_resolves_active_package_addon_quantity(): void
    {
        $gym = Gym::factory()->create();

        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => 'extra_kiosk',
            'status' => 'active',
            'quantity' => 3,
            'unit_amount_pence' => 2900,
            'currency' => 'GBP',
            'stripe_price_id' => 'price_extra_kiosk',
            'stripe_subscription_item_id' => 'si_extra_kiosk',
        ]);

        $this->assertSame(3, $gym->fresh()->packageAddonQuantity('extra_kiosk'));
        $this->assertTrue($gym->fresh()->hasActivePackageAddon('extra_kiosk'));
    }

    public function test_package_addon_storage_stays_on_central_connection_in_tenant_context(): void
    {
        $this->app->instance('tenant_connection_name', 'tenant');

        try {
            $this->assertNotSame('tenant', (new GymPackageAddon)->getConnectionName());
        } finally {
            $this->app->forgetInstance('tenant_connection_name');
        }
    }

    public function test_package_addon_lookup_bootstraps_missing_storage_table(): void
    {
        $gym = Gym::factory()->create();

        Schema::dropIfExists('gym_package_addons');
        GymPackageAddon::flushStorageReadyMemo();

        $this->assertSame(0, $gym->fresh()->packageAddonQuantity('pos'));
        $this->assertTrue(Schema::hasTable('gym_package_addons'));
    }

    public function test_package_addon_billing_service_bootstraps_missing_storage_table(): void
    {
        $gym = Gym::factory()->create();

        Schema::dropIfExists('gym_package_addons');
        GymPackageAddon::flushStorageReadyMemo();

        app(PackageAddonBillingService::class)->disable($gym, PackageAddonConfigService::POS);

        $this->assertTrue(Schema::hasTable('gym_package_addons'));
    }

    public function test_package_addons_are_deleted_when_gym_is_force_deleted(): void
    {
        $gym = Gym::factory()->create();

        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => 'extra_kiosk',
            'status' => 'active',
            'quantity' => 1,
        ]);

        $gym->forceDelete();

        $this->assertDatabaseMissing('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => 'extra_kiosk',
        ]);
    }

    public function test_inactive_or_zero_quantity_package_addons_do_not_count_as_active(): void
    {
        $gym = Gym::factory()->create();

        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => 'inactive_kiosk',
            'status' => 'inactive',
            'quantity' => 3,
        ]);

        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => 'zero_kiosk',
            'status' => 'active',
            'quantity' => 0,
        ]);

        $freshGym = $gym->fresh();

        $this->assertSame(0, $freshGym->packageAddonQuantity('inactive_kiosk'));
        $this->assertFalse($freshGym->hasActivePackageAddon('inactive_kiosk'));
        $this->assertSame(0, $freshGym->packageAddonQuantity('zero_kiosk'));
        $this->assertFalse($freshGym->hasActivePackageAddon('zero_kiosk'));
    }
}
