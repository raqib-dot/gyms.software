<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\KioskLink;
use App\Models\Terminal;
use App\Models\User;
use App\Services\GymBillingSyncService;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

// Alias mocks replace real Stripe classes for the rest of the process, which
// breaks later tests that use the real ones, so each test runs on its own.
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class SubscriptionPackageAddonCleanupTest extends TestCase
{
    use RefreshDatabase;

    public function test_upgrading_to_package_that_includes_pos_removes_paid_pos_addon_and_keeps_other_addons(): void
    {
        [$starter, $growth] = $this->createStarterAndGrowthPackages();
        [$gym, $owner] = $this->createSubscribedGymAndOwner($starter);

        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 9900,
            'currency' => 'GBP',
            'stripe_price_id' => 'price_pos',
            'stripe_subscription_item_id' => 'si_pos',
            'activated_at' => now()->subDay(),
        ]);

        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 2,
            'unit_amount_pence' => 2900,
            'currency' => 'GBP',
            'stripe_price_id' => 'price_extra_kiosk',
            'stripe_subscription_item_id' => 'si_extra_kiosk',
            'activated_at' => now()->subDay(),
        ]);

        $this->mockStripeConfig(2);
        $this->mockStripePackageSwitch($gym, $growth);

        $subscriptionItem = Mockery::mock();
        $subscriptionItem->shouldReceive('delete')->once();

        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('retrieve')
            ->once()
            ->with('si_pos')
            ->andReturn($subscriptionItem);

        $this->mockBillingSyncOnce();

        $this
            ->actingAs($owner)
            ->post(route('settings.billing.checkout'), ['package_id' => $growth->id])
            ->assertRedirect()
            ->assertSessionHas('success');

        $posAddon = GymPackageAddon::query()
            ->where('gym_id', $gym->id)
            ->where('key', PackageAddonConfigService::POS)
            ->firstOrFail();

        $extraKioskAddon = GymPackageAddon::query()
            ->where('gym_id', $gym->id)
            ->where('key', PackageAddonConfigService::EXTRA_KIOSK)
            ->firstOrFail();

        $this->assertSame('inactive', $posAddon->status);
        $this->assertSame(0, (int) $posAddon->quantity);
        $this->assertNull($posAddon->stripe_subscription_item_id);
        $this->assertSame('active', $extraKioskAddon->status);
        $this->assertSame(2, (int) $extraKioskAddon->quantity);
        $this->assertSame('si_extra_kiosk', $extraKioskAddon->stripe_subscription_item_id);
    }

    public function test_upgrading_to_custom_package_with_pos_feature_removes_paid_pos_addon(): void
    {
        [$starter] = $this->createStarterAndGrowthPackages();
        $customPosPackage = GymPackage::query()->create([
            'code' => 'custom-pos',
            'name' => 'Custom POS',
            'description' => 'Custom package',
            'display_order' => 2,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 79.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_custom_pos',
            'features' => [
                'kiosk_pos_enabled' => true,
            ],
            'limits' => [
                'kiosk_pos_licenses' => 2,
                'max_pos_terminals' => 2,
            ],
        ]);
        [$gym, $owner] = $this->createSubscribedGymAndOwner($starter);

        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 9900,
            'currency' => 'GBP',
            'stripe_price_id' => 'price_pos',
            'stripe_subscription_item_id' => 'si_pos',
            'activated_at' => now()->subDay(),
        ]);

        $this->mockStripeConfig(2);
        $this->mockStripePackageSwitch($gym, $customPosPackage);

        $subscriptionItem = Mockery::mock();
        $subscriptionItem->shouldReceive('delete')->once();

        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('retrieve')
            ->once()
            ->with('si_pos')
            ->andReturn($subscriptionItem);

        $this->mockBillingSyncOnce();

        $this
            ->actingAs($owner)
            ->post(route('settings.billing.checkout'), ['package_id' => $customPosPackage->id])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertFalse($gym->fresh()->hasActivePackageAddon(PackageAddonConfigService::POS));
    }

    public function test_package_switch_updates_base_plan_item_when_addon_item_is_listed_first(): void
    {
        [$starter, $growth] = $this->createStarterAndGrowthPackages();
        [$gym, $owner] = $this->createSubscribedGymAndOwner($starter);

        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 9900,
            'currency' => 'GBP',
            'stripe_price_id' => 'price_pos',
            'stripe_subscription_item_id' => 'si_pos',
            'activated_at' => now()->subDay(),
        ]);

        $this->mockStripeConfig(2);
        $this->mockStripePackageSwitch($gym, $growth, [
            $this->stripeSubscriptionItem('si_pos', 'price_pos', ['addon' => PackageAddonConfigService::POS]),
            $this->stripeSubscriptionItem('si_base_package', 'price_starter', ['package_id' => (string) $starter->id]),
        ]);

        $subscriptionItem = Mockery::mock();
        $subscriptionItem->shouldReceive('delete')->once();

        $stripeSubscriptionItem = Mockery::mock('alias:Stripe\SubscriptionItem');
        $stripeSubscriptionItem
            ->shouldReceive('retrieve')
            ->once()
            ->with('si_pos')
            ->andReturn($subscriptionItem);

        $this->mockBillingSyncOnce();

        $this
            ->actingAs($owner)
            ->post(route('settings.billing.checkout'), ['package_id' => $growth->id])
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    public function test_package_switch_updates_package_assignment_settings_for_current_plan_card(): void
    {
        [$starter, $growth] = $this->createStarterAndGrowthPackages();
        [$gym, $owner] = $this->createSubscribedGymAndOwner($starter);
        $gym->forceFill([
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $starter->id,
                    'gym_network_package_id' => null,
                    'effective_package_id' => $starter->id,
                ],
            ],
        ])->save();

        $this->mockStripeConfig();
        $this->mockStripePackageSwitch($gym, $growth);
        $this->mockBillingSyncOnce();

        $this
            ->actingAs($owner)
            ->post(route('settings.billing.checkout'), ['package_id' => $growth->id])
            ->assertRedirect()
            ->assertSessionHas('success');

        $gym->refresh();

        $this->assertSame((int) $growth->id, (int) $gym->gym_package_id);
        $this->assertSame((int) $growth->id, (int) data_get($gym->settings, 'package_assignment.gym_package_id'));
        $this->assertNull(data_get($gym->settings, 'package_assignment.gym_network_package_id'));
        $this->assertSame((int) $growth->id, (int) data_get($gym->settings, 'package_assignment.effective_package_id'));
        $this->assertSame((int) $growth->id, (int) ($gym->effectiveGymPackage()?->id ?? 0));
    }

    public function test_package_switch_returns_error_when_addon_cleanup_fails_after_stripe_update(): void
    {
        [$starter, $growth] = $this->createStarterAndGrowthPackages();
        [$gym, $owner] = $this->createSubscribedGymAndOwner($starter);

        $this->mockStripeConfig();
        $this->mockStripePackageSwitch($gym, $growth);

        $addonBilling = Mockery::mock(PackageAddonBillingService::class);
        // The controller asks which period the gym is on before it re-prices
        // add-ons for a period switch; this test keeps the gym on monthly.
        $addonBilling->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $addonBilling
            ->shouldReceive('removeAddonsIncludedByPackage')
            ->once()
            ->with(Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)), Mockery::on(fn (GymPackage $calledPackage): bool => $calledPackage->is($growth)))
            ->andThrow(new \RuntimeException('Stripe delete failed'));
        $this->app->instance(PackageAddonBillingService::class, $addonBilling);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync
            ->shouldReceive('syncToAdmin')
            ->once()
            ->with(Mockery::type(Gym::class));
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        $this
            ->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.checkout'), ['package_id' => $growth->id])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error');
    }

    public function test_downgrade_to_pos_addon_package_is_blocked_when_pos_usage_exists_without_active_pos_addon(): void
    {
        [$starter, $growth] = $this->createStarterAndGrowthPackages();
        [$gym, $owner] = $this->createSubscribedGymAndOwner($growth);

        Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Reception card reader',
            'device_type' => 'card_reader',
            'status' => 'online',
        ]);

        $this->mockStripeConfig();

        $stripeSubscription = Mockery::mock('alias:Stripe\Subscription');
        $stripeSubscription->shouldNotReceive('retrieve');
        $stripeSubscription->shouldNotReceive('update');

        $this
            ->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.checkout'), ['package_id' => $starter->id])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'This plan requires the POS add-on to keep using POS terminals. Enable the POS add-on or revoke POS terminals before switching.');
    }

    public function test_downgrade_to_legacy_starter_with_pos_limit_still_requires_active_pos_addon_for_pos_usage(): void
    {
        [$legacyStarter, $growth] = $this->createStarterAndGrowthPackages();
        $legacyStarter->forceFill([
            'name' => 'Legacy Starter',
            'stripe_price_id' => 'price_legacy_starter',
            'features' => [
                'kiosk_pos_enabled' => true,
            ],
            'limits' => [
                'kiosk_pos_licenses' => 1,
                'max_pos_terminals' => 1,
            ],
        ])->save();
        [$gym, $owner] = $this->createSubscribedGymAndOwner($growth);

        Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Reception card reader',
            'device_type' => 'card_reader',
            'status' => 'online',
        ]);

        $this->mockStripeConfig();

        $stripeSubscription = Mockery::mock('alias:Stripe\Subscription');
        $stripeSubscription->shouldNotReceive('retrieve');
        $stripeSubscription->shouldNotReceive('update');

        $this
            ->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.checkout'), ['package_id' => $legacyStarter->id])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'This plan requires the POS add-on to keep using POS terminals. Enable the POS add-on or revoke POS terminals before switching.');
    }

    public function test_downgrade_to_pos_addon_package_is_allowed_when_pos_addon_is_active(): void
    {
        [$starter, $growth] = $this->createStarterAndGrowthPackages();
        [$gym, $owner] = $this->createSubscribedGymAndOwner($growth);

        Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Reception card reader',
            'device_type' => 'card_reader',
            'status' => 'online',
        ]);

        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 9900,
            'currency' => 'GBP',
            'stripe_price_id' => 'price_pos',
            'stripe_subscription_item_id' => 'si_pos',
            'activated_at' => now()->subDay(),
        ]);

        $this->mockStripeConfig();
        $this->mockStripePackageSwitch($gym, $starter);
        $this->mockBillingSyncOnce();

        $this
            ->actingAs($owner)
            ->post(route('settings.billing.checkout'), ['package_id' => $starter->id])
            ->assertRedirect()
            ->assertSessionHas('success');

        $gym->refresh();
        $this->assertSame((int) $starter->id, (int) $gym->gym_package_id);
        $this->assertTrue($gym->hasActivePackageAddon(PackageAddonConfigService::POS));
    }

    public function test_downgrade_to_pos_addon_package_is_blocked_when_pos_usage_exceeds_addon_license(): void
    {
        [$starter, $growth] = $this->createStarterAndGrowthPackages();
        $growth->forceFill([
            'limits' => [
                'kiosk_pos_licenses' => 2,
                'max_pos_terminals' => 2,
            ],
        ])->save();
        [$gym, $owner] = $this->createSubscribedGymAndOwner($growth);

        Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Reception card reader',
            'device_type' => 'card_reader',
            'status' => 'online',
        ]);
        Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Cafe card reader',
            'device_type' => 'card_reader',
            'status' => 'online',
        ]);

        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 9900,
            'currency' => 'GBP',
            'stripe_price_id' => 'price_pos',
            'stripe_subscription_item_id' => 'si_pos',
            'activated_at' => now()->subDay(),
        ]);

        $this->mockStripeConfig();

        $stripeSubscription = Mockery::mock('alias:Stripe\Subscription');
        $stripeSubscription->shouldNotReceive('retrieve');
        $stripeSubscription->shouldNotReceive('update');

        $this
            ->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.checkout'), ['package_id' => $starter->id])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'This plan allows up to 1 POS kiosk licence(s), but you currently have 2 terminal(s).');
    }

    public function test_downgrade_to_pos_addon_package_counts_active_pos_kiosk_links(): void
    {
        [$starter, $growth] = $this->createStarterAndGrowthPackages();
        $growth->forceFill([
            'limits' => [
                'kiosk_pos_licenses' => 2,
                'max_pos_terminals' => 2,
            ],
        ])->save();
        [$gym, $owner] = $this->createSubscribedGymAndOwner($growth);

        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
        ]);
        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
        ]);

        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 9900,
            'currency' => 'GBP',
            'stripe_price_id' => 'price_pos',
            'stripe_subscription_item_id' => 'si_pos',
            'activated_at' => now()->subDay(),
        ]);

        $this->mockStripeConfig();

        $stripeSubscription = Mockery::mock('alias:Stripe\Subscription');
        $stripeSubscription->shouldNotReceive('retrieve');
        $stripeSubscription->shouldNotReceive('update');

        $this
            ->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.checkout'), ['package_id' => $starter->id])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'This plan allows up to 1 POS kiosk licence(s), but you currently have 2 terminal(s).');
    }

    public function test_downgrade_to_pos_addon_package_counts_mixed_pos_kiosk_link_and_card_reader_usage(): void
    {
        [$starter, $growth] = $this->createStarterAndGrowthPackages();
        $growth->forceFill([
            'limits' => [
                'kiosk_pos_licenses' => 2,
                'max_pos_terminals' => 2,
            ],
        ])->save();
        [$gym, $owner] = $this->createSubscribedGymAndOwner($growth);

        Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Reception card reader',
            'device_type' => 'card_reader',
            'status' => 'online',
        ]);
        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
        ]);

        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 9900,
            'currency' => 'GBP',
            'stripe_price_id' => 'price_pos',
            'stripe_subscription_item_id' => 'si_pos',
            'activated_at' => now()->subDay(),
        ]);

        $this->mockStripeConfig();

        $stripeSubscription = Mockery::mock('alias:Stripe\Subscription');
        $stripeSubscription->shouldNotReceive('retrieve');
        $stripeSubscription->shouldNotReceive('update');

        $this
            ->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.checkout'), ['package_id' => $starter->id])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'This plan allows up to 1 POS kiosk licence(s), but you currently have 2 terminal(s).');
    }

    /**
     * @return array{0: GymPackage, 1: GymPackage}
     */
    private function createStarterAndGrowthPackages(): array
    {
        $starter = GymPackage::query()->create([
            'code' => 'starter',
            'name' => 'Starter',
            'description' => 'Starter package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 29.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_starter',
            'features' => [
                'kiosk_pos_enabled' => false,
            ],
            'limits' => [
                'kiosk_pos_licenses' => 0,
                'max_pos_terminals' => 0,
            ],
        ]);

        $growth = GymPackage::query()->create([
            'code' => 'growth',
            'name' => 'Growth',
            'description' => 'Growth package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 59.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_growth',
            'features' => [
                'kiosk_pos_enabled' => true,
            ],
            'limits' => [
                'kiosk_pos_licenses' => 1,
                'max_pos_terminals' => 1,
            ],
        ]);

        return [$starter, $growth];
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function createSubscribedGymAndOwner(GymPackage $package): array
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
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

        return [$gym, $owner];
    }

    private function mockStripeConfig(int $times = 1): void
    {
        config()->set('services.stripe.billing_enabled', true);
        config()->set('services.stripe.secret', 'sk_test_123');

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig
            ->shouldReceive('resolveConfig')
            ->times($times)
            ->andReturn([
                'billing_enabled' => true,
                'key' => 'pk_test_123',
                'secret' => 'sk_test_123',
                'webhook_secret' => 'whsec_test_123',
            ]);

        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);
    }

    private function mockStripePackageSwitch(Gym $gym, GymPackage $targetPackage, ?array $items = null): void
    {
        $stripeSubscription = Mockery::mock('alias:Stripe\Subscription');

        $items ??= [
            $this->stripeSubscriptionItem('si_base_package', (string) GymPackage::query()->whereKey($gym->gym_package_id)->value('stripe_price_id')),
        ];

        $stripeSubscription
            ->shouldReceive('retrieve')
            ->once()
            ->with('sub_123', ['expand' => ['items']])
            ->andReturn((object) [
                'id' => 'sub_123',
                'status' => 'active',
                'items' => (object) [
                    'data' => $items,
                ],
            ]);

        $stripeSubscription
            ->shouldReceive('update')
            ->once()
            ->with('sub_123', Mockery::on(function (array $payload) use ($gym, $targetPackage): bool {
                return ($payload['items'][0]['id'] ?? null) === 'si_base_package'
                    && ($payload['items'][0]['price'] ?? null) === $targetPackage->stripe_price_id
                    && ($payload['metadata']['gym_id'] ?? null) === $gym->id
                    && ($payload['metadata']['package_id'] ?? null) === $targetPackage->id;
            }))
            ->andReturn((object) [
                'id' => 'sub_123',
                'current_period_end' => time() + 3600,
            ]);
    }

    /**
     * @param  array<string, string>  $metadata
     */
    private function stripeSubscriptionItem(string $id, string $priceId, array $metadata = []): object
    {
        return (object) [
            'id' => $id,
            'price' => (object) ['id' => $priceId],
            'metadata' => (object) $metadata,
        ];
    }

    private function mockBillingSyncOnce(): void
    {
        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync
            ->shouldReceive('syncToAdmin')
            ->once()
            ->with(Mockery::type(Gym::class));

        $this->app->instance(GymBillingSyncService::class, $billingSync);
    }
}
