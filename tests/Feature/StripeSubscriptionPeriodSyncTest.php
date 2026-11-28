<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Services\StripeSubscriptionPackageSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StripeSubscriptionPeriodSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_annual_price_webhook_updates_period_even_when_package_is_already_assigned(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'test-basic', 'name' => 'Basic', 'currency' => 'GBP', 'price' => 50,
            'annual_price' => 500, 'stripe_price_id' => 'price_month', 'annual_stripe_price_id' => 'price_year',
            'billing_period' => 'monthly', 'is_active' => true, 'is_public' => true,
        ]);
        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'settings' => ['package_assignment' => ['gym_package_id' => $package->id, 'effective_package_id' => $package->id], 'billing' => ['period' => 'monthly']],
        ]);
        $subscription = ['items' => ['data' => [[
            'price' => ['id' => 'price_year', 'recurring' => ['interval' => 'year', 'interval_count' => 1]],
        ]]]];

        $resolved = app(StripeSubscriptionPackageSyncService::class)->syncGymPackageFromSubscription($gym, $subscription);

        $this->assertSame($package->id, $resolved?->id);
        $this->assertSame('yearly', data_get($gym->fresh()->settings, 'billing.billing_period'));
    }

    public function test_the_sync_fills_in_the_billing_currency_from_the_subscription(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'test-basic', 'name' => 'Basic', 'currency' => 'USD', 'price' => 68,
            'stripe_price_id' => 'price_month', 'billing_period' => 'monthly', 'is_active' => true, 'is_public' => true,
        ]);
        $gym = Gym::factory()->create(['billing_currency' => null, 'settings' => []]);
        $subscription = ['currency' => 'gbp', 'items' => ['data' => [[
            'price' => ['id' => 'price_month', 'currency' => 'gbp', 'recurring' => ['interval' => 'month', 'interval_count' => 1]],
        ]]]];

        app(StripeSubscriptionPackageSyncService::class)->syncGymPackageFromSubscription($gym, $subscription);

        $this->assertSame($package->id, $gym->fresh()->gym_package_id);
        $this->assertSame('GBP', $gym->fresh()->billing_currency);

        // A currency already written is the gym's answer; the sync leaves it.
        $gym->forceFill(['billing_currency' => 'EUR'])->save();
        app(StripeSubscriptionPackageSyncService::class)->syncGymPackageFromSubscription($gym->fresh(), $subscription);
        $this->assertSame('EUR', $gym->fresh()->billing_currency);
    }

    public function test_a_catalogue_package_without_an_archive_does_not_wipe_the_local_retired_prices(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'test-basic', 'name' => 'Basic', 'currency' => 'USD', 'price' => 50,
            'stripe_price_id' => 'price_month', 'billing_period' => 'monthly', 'is_active' => true, 'is_public' => true,
        ]);
        $package->forceFill(['legacy_stripe_price_ids' => ['GBP' => ['price_old']]])->save();

        // The billing page passes the catalogue's packages in. On a client node
        // those are built from the admin's answer, not read from this table.
        $fromCatalogue = (new GymPackage())->forceFill([
            'id' => $package->id, 'code' => 'test-basic', 'name' => 'Basic', 'currency' => 'USD', 'price' => 50,
            'stripe_price_id' => 'price_month', 'billing_period' => 'monthly', 'is_active' => true, 'is_public' => true,
        ]);
        $service = app(StripeSubscriptionPackageSyncService::class);

        $service->syncGymPackageFromSubscription(
            Gym::factory()->create(['settings' => []]),
            ['items' => ['data' => [['price' => ['id' => 'price_month', 'recurring' => ['interval' => 'month', 'interval_count' => 1]]]]]],
            collect([$fromCatalogue])
        );

        $this->assertSame(['GBP' => ['price_old']], $package->fresh()->legacy_stripe_price_ids);

        // A gym still billed on the retired price is still matched afterwards.
        $resolved = $service->resolvePackageFromSubscription(
            ['items' => ['data' => [['price' => ['id' => 'price_old']]]]]
        );
        $this->assertSame($package->id, $resolved?->id);
    }
}
