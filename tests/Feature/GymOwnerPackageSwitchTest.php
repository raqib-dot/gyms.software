<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use App\Services\GymBillingSyncService;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

// Alias mocks replace real Stripe classes for the rest of the process, which
// breaks later tests that use the real ones, so each test runs on its own.
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class GymOwnerPackageSwitchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The 2026_09_16 reprice migration seeds the basic/scale/pro catalogue
        // rows at migrate time; these tests create their own package rows with
        // those codes.
        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro'])->delete();
    }

    #[Test]
    public function gym_owner_can_upgrade_or_downgrade_package_by_updating_existing_stripe_subscription(): void
    {
        config()->set('services.stripe.billing_enabled', true);
        config()->set('services.stripe.secret', 'sk_test_123');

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
            'features' => [],
            'limits' => [],
        ]);

        $pro = GymPackage::query()->create([
            'code' => 'pro',
            'name' => 'Pro',
            'description' => 'Pro package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 59.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_pro',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $starter->id,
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

        $stripeSubscription = Mockery::mock('alias:Stripe\\Subscription');

        $stripeSubscription
            ->shouldReceive('retrieve')
            ->once()
            ->with('sub_123', ['expand' => ['items']])
            ->andReturn((object) [
                'id' => 'sub_123',
                'status' => 'active',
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
                return ($payload['cancel_at_period_end'] ?? null) === false
                    && array_key_exists('cancel_at', $payload)
                    && $payload['cancel_at'] === null
                    && ($payload['proration_behavior'] ?? null) === 'none'
                    && ($payload['billing_cycle_anchor'] ?? null) === 'now'
                    && ($payload['payment_behavior'] ?? null) === 'error_if_incomplete'
                    && isset($payload['items'][0]['id'])
                    && $payload['items'][0]['id'] === 'si_1'
                    && isset($payload['items'][0]['price'])
                    && $payload['items'][0]['price'] === 'price_pro'
                    && isset($payload['metadata']['gym_id'])
                    && isset($payload['metadata']['package_id']);
            }))
            ->andReturn((object) [
                'id' => 'sub_123',
                'current_period_end' => time() + 3600,
            ]);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig
            ->shouldReceive('resolveConfig')
            ->once()
            ->andReturn([
                'billing_enabled' => true,
                'key' => 'pk_test_123',
                'secret' => 'sk_test_123',
                'webhook_secret' => 'whsec_test_123',
            ]);

        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync
            ->shouldReceive('syncToAdmin')
            ->once()
            ->with(Mockery::type(Gym::class));

        $this->app->instance(GymBillingSyncService::class, $billingSync);

        $this
            ->actingAs($owner)
            ->post(route('settings.billing.checkout'), [
                'package_id' => $pro->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $gym->refresh();
        $this->assertSame((int) $pro->id, (int) $gym->gym_package_id);
        $this->assertSame('active', (string) $gym->subscription_status);
    }

    #[Test]
    public function non_gym_manager_cannot_change_package(): void
    {
        config()->set('services.stripe.billing_enabled', true);
        config()->set('services.stripe.secret', 'sk_test_123');

        $package = GymPackage::query()->create([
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
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $trainer = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_trainer',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $this
            ->actingAs($trainer)
            ->post(route('settings.billing.checkout'), [
                'package_id' => $package->id,
            ])
            ->assertStatus(403);
    }

    #[Test]
    public function package_switch_keeps_existing_plan_when_immediate_charge_fails(): void
    {
        config()->set('services.stripe.billing_enabled', true);
        config()->set('services.stripe.secret', 'sk_test_123');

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
            'features' => [],
            'limits' => [],
        ]);

        $pro = GymPackage::query()->create([
            'code' => 'pro',
            'name' => 'Pro',
            'description' => 'Pro package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 59.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_pro',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $starter->id,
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

        $stripeSubscription = Mockery::mock('alias:Stripe\\Subscription');
        $stripeSubscription
            ->shouldReceive('retrieve')
            ->once()
            ->with('sub_123', ['expand' => ['items']])
            ->andReturn((object) [
                'id' => 'sub_123',
                'status' => 'active',
                'items' => (object) [
                    'data' => [
                        (object) ['id' => 'si_1'],
                    ],
                ],
            ]);

        $stripeSubscription
            ->shouldReceive('update')
            ->once()
            ->andThrow(new \RuntimeException('Payment failed'));

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig
            ->shouldReceive('resolveConfig')
            ->once()
            ->andReturn([
                'billing_enabled' => true,
                'key' => 'pk_test_123',
                'secret' => 'sk_test_123',
                'webhook_secret' => 'whsec_test_123',
            ]);

        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldNotReceive('syncToAdmin');
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        $this
            ->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.checkout'), [
                'package_id' => $pro->id,
            ])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error');

        $gym->refresh();
        $this->assertSame((int) $starter->id, (int) $gym->gym_package_id);
        $this->assertSame('active', (string) $gym->subscription_status);
    }

    #[Test]
    public function yearly_gym_moving_to_a_monthly_plan_is_credited_for_the_unused_part_of_the_year(): void
    {
        [$gym, $owner, $pro] = $this->yearlySwitchFixture(['billing' => ['billing_period' => 'yearly']]);

        $this->expectSwitchWithProration('create_prorations', 'price_pro', (object) ['id' => 'si_1']);

        $this
            ->actingAs($owner)
            ->post(route('settings.billing.checkout'), [
                'package_id' => $pro->id,
                'billing_period' => 'monthly',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $gym->refresh();
        $this->assertSame((int) $pro->id, (int) $gym->gym_package_id);
        $this->assertSame('monthly', data_get($gym->settings, 'billing.billing_period'));
    }

    #[Test]
    public function gym_on_a_yearly_stripe_price_is_credited_when_it_changes_to_another_yearly_plan(): void
    {
        // Nothing local says yearly: the Stripe item's own interval decides.
        [$gym, $owner, $pro] = $this->yearlySwitchFixture([]);

        $this->expectSwitchWithProration('create_prorations', 'price_pro_annual', (object) [
            'id' => 'si_1',
            'price' => (object) [
                'id' => 'price_starter_annual',
                'recurring' => (object) ['interval' => 'year'],
            ],
        ]);

        $this
            ->actingAs($owner)
            ->post(route('settings.billing.checkout'), [
                'package_id' => $pro->id,
                'billing_period' => 'yearly',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $gym->refresh();
        $this->assertSame((int) $pro->id, (int) $gym->gym_package_id);
        $this->assertSame('yearly', data_get($gym->settings, 'billing.billing_period'));
    }

    #[Test]
    public function yearly_gym_with_an_unpaid_renewal_gets_no_credit_when_it_changes_plan(): void
    {
        // The renewal invoice failed, so this year was never paid for. Stripe
        // would still credit it under create_prorations.
        [$gym, $owner, $pro] = $this->yearlySwitchFixture(['billing' => ['billing_period' => 'yearly']]);
        $gym->update(['subscription_status' => 'past_due']);

        $this->expectSwitchWithProration('none', 'price_pro', (object) [
            'id' => 'si_1',
            'price' => (object) [
                'id' => 'price_starter_annual',
                'recurring' => (object) ['interval' => 'year'],
            ],
        ], 'past_due');

        $this
            ->actingAs($owner)
            ->post(route('settings.billing.checkout'), [
                'package_id' => $pro->id,
                'billing_period' => 'monthly',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $gym->refresh();
        $this->assertSame((int) $pro->id, (int) $gym->gym_package_id);
    }

    /**
     * @return array{0: Gym, 1: User, 2: GymPackage}
     */
    private function yearlySwitchFixture(array $gymSettings): array
    {
        config()->set('services.stripe.billing_enabled', true);
        config()->set('services.stripe.secret', 'sk_test_123');

        $package = fn (string $code, float $price, float $annual): GymPackage => GymPackage::query()->create([
            'code' => $code,
            'name' => ucfirst($code),
            'description' => ucfirst($code).' package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => $price,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_'.$code,
            'annual_price' => $annual,
            'annual_stripe_price_id' => 'price_'.$code.'_annual',
            'features' => [],
            'limits' => [],
        ]);

        $starter = $package('starter', 149.00, 1490.00);
        $pro = $package('pro', 249.00, 2490.00);

        $gym = Gym::factory()->create([
            'gym_package_id' => $starter->id,
            'billing_currency' => 'GBP',
            'stripe_customer_id' => 'cus_123',
            'stripe_subscription_id' => 'sub_123',
            'subscription_status' => 'active',
            'settings' => $gymSettings,
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_123',
            'secret' => 'sk_test_123',
            'webhook_secret' => 'whsec_test_123',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->once()->with(Mockery::type(Gym::class));
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        return [$gym, $owner, $pro];
    }

    private function expectSwitchWithProration(
        string $prorationBehavior,
        string $newPriceId,
        object $currentItem,
        string $stripeStatus = 'active',
    ): void {
        $stripeSubscription = Mockery::mock('alias:Stripe\\Subscription');

        $stripeSubscription
            ->shouldReceive('retrieve')
            ->once()
            ->with('sub_123', ['expand' => ['items']])
            ->andReturn((object) [
                'id' => 'sub_123',
                'status' => $stripeStatus,
                'items' => (object) ['data' => [$currentItem]],
            ]);

        $stripeSubscription
            ->shouldReceive('update')
            ->once()
            ->with('sub_123', Mockery::on(function (array $payload) use ($prorationBehavior, $newPriceId) {
                return ($payload['proration_behavior'] ?? null) === $prorationBehavior
                    && ($payload['billing_cycle_anchor'] ?? null) === 'now'
                    && ($payload['payment_behavior'] ?? null) === 'error_if_incomplete'
                    && ($payload['items'][0]['id'] ?? null) === 'si_1'
                    && ($payload['items'][0]['price'] ?? null) === $newPriceId;
            }))
            ->andReturn((object) [
                'id' => 'sub_123',
                'current_period_end' => time() + 3600,
            ]);
    }
}
