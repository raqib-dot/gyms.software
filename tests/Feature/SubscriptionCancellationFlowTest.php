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
class SubscriptionCancellationFlowTest extends TestCase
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
    public function gym_owner_can_schedule_subscription_cancellation_for_period_end(): void
    {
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
            'features' => ['classes' => true],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_cancel_123',
            'stripe_subscription_id' => 'sub_cancel_123',
            'subscription_status' => 'active',
            'subscription_ends_at' => null,
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_cancel',
            'secret' => 'sk_test_cancel',
            'webhook_secret' => 'whsec_test_cancel',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->once()->with(Mockery::type(Gym::class));
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        $periodEnd = now()->addDays(14)->timestamp;

        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('update')->once()->with('sub_cancel_123', [
            'cancel_at_period_end' => true,
        ])->andReturn((object) [
            'id' => 'sub_cancel_123',
            'current_period_end' => $periodEnd,
        ]);

        $this->actingAs($owner)
            ->post(route('settings.billing.cancel-subscription'))
            ->assertRedirect()
            ->assertSessionHas('success', 'Subscription will be cancelled at the end of the current billing period.');

        $gym->refresh();
        $this->assertSame('cancelling', (string) $gym->subscription_status);
        $this->assertNotNull($gym->subscription_ends_at);
        $this->assertSame($periodEnd, $gym->subscription_ends_at?->timestamp);
        $this->assertSame((int) $package->id, (int) $gym->gym_package_id);
    }

    #[Test]
    public function billing_page_shows_cancel_subscription_button_for_active_subscription(): void
    {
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
            'stripe_customer_id' => 'cus_ui_cancel_123',
            'stripe_subscription_id' => 'sub_ui_cancel_123',
            'subscription_status' => 'active',
            'subscription_ends_at' => now()->addDays(20),
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('publicPackages')->once()->andReturn(collect([$package]));
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_cancel_ui',
            'secret' => 'sk_test_cancel_ui',
            'webhook_secret' => 'whsec_test_cancel_ui',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('Cancel subscription')
            ->assertSee('Cancellation is available at the end of the current billing period.')
            ->assertSee(route('settings.billing.cancel-subscription'));
    }

    #[Test]
    public function billing_page_gracefully_handles_unexpected_package_catalog_exceptions(): void
    {
        $gym = Gym::factory()->create([
            'subscription_status' => 'none',
            'stripe_subscription_id' => null,
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('publicPackages')->once()->andThrow(new \Exception('Connection reset by peer'));
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => false,
            'key' => '',
            'secret' => '',
            'webhook_secret' => '',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSessionHas('error', 'Unable to load packages from Gyms Software right now. Please try again shortly.');
    }

    #[Test]
    public function stripe_subscription_deleted_webhook_moves_gym_to_no_active_plan(): void
    {
        config()->set('services.stripe.webhook_secret', 'whsec_test_cancelled');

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
            'features' => [
                'classes' => true,
                'reports' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_webhook_123',
            'stripe_subscription_id' => 'sub_webhook_123',
            'subscription_status' => 'cancelling',
            'subscription_ends_at' => now()->addDay(),
            // The copy of the package that subscribing leaves in settings.
            'settings' => ['package_assignment' => [
                'gym_package_id' => $package->id,
                'gym_network_package_id' => null,
                'effective_package_id' => $package->id,
            ]],
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $webhook = Mockery::mock('alias:Stripe\\Webhook');
        $webhook->shouldReceive('constructEvent')->once()->andReturn((object) [
            'id' => 'evt_subscription_deleted',
            'type' => 'customer.subscription.deleted',
            'data' => (object) [
                'object' => (object) [
                    'id' => 'sub_webhook_123',
                    'current_period_end' => now()->timestamp,
                    'metadata' => (object) [
                        'gym_id' => $gym->id,
                    ],
                ],
            ],
        ]);

        $this->withHeaders([
            'Stripe-Signature' => 't=1,v1=testsig',
        ])->post(route('webhooks.stripe'))
            ->assertOk()
            ->assertSee('OK');

        $gym->refresh();
        $this->assertSame('cancelled', (string) $gym->subscription_status);
        $this->assertNull($gym->gym_package_id);
        $this->assertNull($gym->stripe_subscription_id);
        $this->assertFalse($gym->hasCurrentPlan());
        // The ended package must not come back when billing is skipped later.
        $this->assertNull(Gym::query()->findOrFail($gym->id)->effectiveGymPackage());

        $this->actingAs($owner)
            ->get('/members')
            ->assertRedirect(route('settings.billing'));
    }

    #[Test]
    public function invoice_paid_webhook_restores_active_status_when_subscription_is_not_cancelling_on_stripe(): void
    {
        config()->set('services.stripe.webhook_secret', 'whsec_test_invoice_paid');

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
            'stripe_customer_id' => 'cus_invoice_123',
            'stripe_subscription_id' => 'sub_invoice_123',
            'subscription_status' => 'cancelling',
        ]);

        $webhook = Mockery::mock('alias:Stripe\\Webhook');
        $webhook->shouldReceive('constructEvent')->once()->andReturn((object) [
            'id' => 'evt_invoice_paid_1',
            'type' => 'invoice.paid',
            'data' => (object) [
                'object' => (object) [
                    'id' => 'in_123',
                    'subscription' => 'sub_invoice_123',
                    'amount_paid' => 9900,
                ],
            ],
        ]);

        $stripeSubscription = Mockery::mock('alias:Stripe\\Subscription');
        $stripeSubscription
            ->shouldReceive('retrieve')
            ->once()
            ->with('sub_invoice_123')
            ->andReturn((object) [
                'id' => 'sub_invoice_123',
                'cancel_at_period_end' => false,
            ]);

        $this->withHeaders([
            'Stripe-Signature' => 't=1,v1=testsig',
        ])->post(route('webhooks.stripe'))
            ->assertOk()
            ->assertSee('OK');

        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
    }

    #[Test]
    public function stale_subscription_updated_webhook_does_not_revert_active_subscription_to_cancelling(): void
    {
        config()->set('services.stripe.webhook_secret', 'whsec_test_stale_update');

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
            'stripe_customer_id' => 'cus_stale_123',
            'stripe_subscription_id' => 'sub_stale_123',
            'subscription_status' => 'active',
            'updated_at' => now(),
        ]);

        $staleCreated = now()->subMinute()->timestamp;

        $webhook = Mockery::mock('alias:Stripe\\Webhook');
        $webhook->shouldReceive('constructEvent')->once()->andReturn((object) [
            'id' => 'evt_subscription_updated_stale',
            'type' => 'customer.subscription.updated',
            'created' => $staleCreated,
            'data' => (object) [
                'object' => (object) [
                    'id' => 'sub_stale_123',
                    'status' => 'active',
                    'cancel_at_period_end' => true,
                    'current_period_end' => now()->addMonth()->timestamp,
                    'metadata' => (object) [
                        'gym_id' => $gym->id,
                        'package_id' => $package->id,
                    ],
                ],
            ],
        ]);

        $this->withHeaders([
            'Stripe-Signature' => 't=1,v1=testsig',
        ])->post(route('webhooks.stripe'))
            ->assertOk()
            ->assertSee('OK');

        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertSame((int) $package->id, (int) $gym->gym_package_id);
    }

    #[Test]
    public function subscription_updated_webhook_uses_subscription_item_price_when_package_metadata_is_stale(): void
    {
        config()->set('services.stripe.webhook_secret', 'whsec_test_price_package_sync');

        $basic = GymPackage::query()->create([
            'code' => 'basic',
            'name' => 'Basic',
            'description' => 'Basic package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_basic',
            'features' => [],
            'limits' => [],
        ]);
        $business = GymPackage::query()->create([
            'code' => 'business',
            'name' => 'Business',
            'description' => 'Business package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 799,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_business',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $basic->id,
            'stripe_customer_id' => 'cus_price_sync_123',
            'stripe_subscription_id' => 'sub_price_sync_123',
            'subscription_status' => 'active',
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $basic->id,
                    'effective_package_id' => $basic->id,
                ],
            ],
        ]);

        $webhook = Mockery::mock('alias:Stripe\\Webhook');
        $webhook->shouldReceive('constructEvent')->once()->andReturn((object) [
            'id' => 'evt_subscription_updated_price_sync',
            'type' => 'customer.subscription.updated',
            'created' => now()->addSecond()->timestamp,
            'data' => (object) [
                'object' => (object) [
                    'id' => 'sub_price_sync_123',
                    'status' => 'active',
                    'cancel_at_period_end' => false,
                    'current_period_end' => now()->addMonth()->timestamp,
                    'metadata' => (object) [
                        'gym_id' => $gym->id,
                        'package_id' => $basic->id,
                    ],
                    'items' => (object) [
                        'data' => [
                            (object) [
                                'id' => 'si_base_business',
                                'price' => (object) ['id' => 'price_business'],
                                'metadata' => (object) [],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $this->withHeaders([
            'Stripe-Signature' => 't=1,v1=testsig',
        ])->post(route('webhooks.stripe'))
            ->assertOk()
            ->assertSee('OK');

        $gym->refresh();
        $this->assertSame((int) $business->id, (int) $gym->gym_package_id);
        $this->assertSame((int) $business->id, (int) data_get($gym->settings, 'package_assignment.gym_package_id'));
        $this->assertSame((int) $business->id, (int) data_get($gym->settings, 'package_assignment.effective_package_id'));
    }
}
