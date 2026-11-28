<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\User;
use App\Services\GymBillingSyncService;
use App\Services\StripeBillingConfigService;
use App\Services\StripeSubscriptionLinkResetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\InvalidRequestException;
use Tests\TestCase;

class StripeSubscriptionLinkResetTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function link_is_reset_when_stripe_no_longer_knows_the_subscription(): void
    {
        [$gym, $package] = $this->gymWithSubscription();

        $service = $this->fakeService([
            'sub_dead' => $this->missingResource('No such subscription: sub_dead'),
        ], [
            'cus_dead' => $this->missingResource('No such customer: cus_dead'),
        ]);

        $result = $service->resetIfUnusable($gym, $this->stripeConfig());

        $this->assertTrue($result['reset']);
        $this->assertSame(StripeSubscriptionLinkResetService::REASON_SUBSCRIPTION_MISSING, $result['reason']);

        $gym->refresh();
        $this->assertNull($gym->stripe_subscription_id);
        $this->assertNull($gym->stripe_customer_id);
        $this->assertNull($gym->gym_package_id);
        $this->assertSame('none', (string) $gym->subscription_status);
        $this->assertNull($gym->subscription_ends_at);
        $this->assertNull($gym->trial_ends_at);
        $this->assertNull($gym->effectiveGymPackage());
        $this->assertFalse($gym->hasCurrentPlan());
        $this->assertSame(
            StripeSubscriptionLinkResetService::REASON_SUBSCRIPTION_MISSING,
            data_get($gym->settings, 'billing.stripe_link_reset.reason')
        );
        $this->assertSame('sub_dead', data_get($gym->settings, 'billing.stripe_link_reset.subscription_id'));

        // The stale package assignment must go too, or the gym cannot re-buy the same plan.
        $this->assertNull(data_get($gym->settings, 'package_assignment.gym_package_id'));
        $this->assertNull(data_get($gym->settings, 'package_assignment.effective_package_id'));
        $this->assertTrue(GymPackage::query()->whereKey($package->id)->exists());
    }

    #[Test]
    public function link_is_reset_when_the_subscription_has_ended_but_the_customer_survives(): void
    {
        [$gym] = $this->gymWithSubscription();

        $service = $this->fakeService([
            'sub_dead' => (object) ['id' => 'sub_dead', 'status' => 'canceled'],
        ], [
            'cus_dead' => (object) ['id' => 'cus_dead'],
        ]);

        $result = $service->resetIfUnusable($gym, $this->stripeConfig());

        $this->assertTrue($result['reset']);
        $this->assertSame(StripeSubscriptionLinkResetService::REASON_SUBSCRIPTION_ENDED, $result['reason']);

        $gym->refresh();
        $this->assertNull($gym->stripe_subscription_id);
        $this->assertSame('cus_dead', (string) $gym->stripe_customer_id);
    }

    #[Test]
    public function active_subscription_is_left_alone(): void
    {
        [$gym, $package] = $this->gymWithSubscription();

        $service = $this->fakeService([
            'sub_dead' => (object) ['id' => 'sub_dead', 'status' => 'active'],
        ]);

        $result = $service->resetIfUnusable($gym, $this->stripeConfig());

        $this->assertFalse($result['reset']);

        $gym->refresh();
        $this->assertSame('sub_dead', (string) $gym->stripe_subscription_id);
        $this->assertSame((int) $package->id, (int) $gym->gym_package_id);
        $this->assertSame('active', (string) $gym->subscription_status);
    }

    #[Test]
    public function a_stripe_outage_never_resets_a_gym(): void
    {
        [$gym, $package] = $this->gymWithSubscription();

        $service = $this->fakeService([
            'sub_dead' => new ApiConnectionException('Could not connect to Stripe'),
        ]);

        $result = $service->resetIfUnusable($gym, $this->stripeConfig());

        $this->assertFalse($result['reset']);

        $gym->refresh();
        $this->assertSame('sub_dead', (string) $gym->stripe_subscription_id);
        $this->assertSame((int) $package->id, (int) $gym->gym_package_id);
    }

    #[Test]
    public function reset_releases_add_ons_that_belonged_to_the_dead_subscription(): void
    {
        [$gym] = $this->gymWithSubscription();

        if (! GymPackageAddon::storageReady()) {
            $this->markTestSkipped('Package add-on storage is not available on this connection.');
        }

        $addon = GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => 'pos',
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 1000,
            'currency' => 'GBP',
            'stripe_price_id' => 'price_pos_old',
            'stripe_subscription_item_id' => 'si_dead',
            'activated_at' => now(),
        ]);

        $service = $this->fakeService([
            'sub_dead' => $this->missingResource('No such subscription: sub_dead'),
        ], [
            'cus_dead' => $this->missingResource('No such customer: cus_dead'),
        ]);

        $service->resetIfUnusable($gym, $this->stripeConfig());

        $addon->refresh();
        $this->assertSame('inactive', (string) $addon->status);
        $this->assertSame(0, (int) $addon->quantity);
        $this->assertNull($addon->stripe_subscription_item_id);
    }

    #[Test]
    public function resetting_a_gym_part_way_through_the_trial_records_that_it_had_the_trial(): void
    {
        GymPackage::query()->where('code', 'trial')->delete();
        $trial = GymPackage::query()->create([
            'code' => 'trial',
            'name' => 'Trial Plan',
            'description' => 'Trial package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_trial_099',
            'features' => [],
            'limits' => [],
        ]);

        // A trial started before the success page kept a record of it.
        $gym = Gym::factory()->create([
            'gym_package_id' => $trial->id,
            'stripe_customer_id' => 'cus_dead',
            'stripe_subscription_id' => 'sub_dead',
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addDays(10),
            'settings' => [],
        ]);

        $service = $this->fakeService([
            'sub_dead' => $this->missingResource('No such subscription: sub_dead'),
        ], [
            'cus_dead' => (object) ['id' => 'cus_dead'],
        ]);

        $this->assertTrue($service->resetIfUnusable($gym, $this->stripeConfig())['reset']);

        $gym->refresh();
        $this->assertNull($gym->trial_ends_at);
        $this->assertSame('none', (string) $gym->subscription_status);
        // Everything checkout used to look at is cleared, so this is what
        // stops the gym buying the trial a second time.
        $this->assertNotEmpty(data_get($gym->settings, 'billing.trial_used_at'));
    }

    #[Test]
    public function resetting_a_paid_gym_leaves_the_trial_available(): void
    {
        [$gym] = $this->gymWithSubscription();

        $service = $this->fakeService([
            'sub_dead' => $this->missingResource('No such subscription: sub_dead'),
        ], [
            'cus_dead' => (object) ['id' => 'cus_dead'],
        ]);

        $service->resetIfUnusable($gym, $this->stripeConfig());

        $this->assertEmpty(data_get($gym->fresh()->settings, 'billing.trial_used_at'));
    }

    #[Test]
    public function billing_page_resets_the_link_and_tells_the_owner(): void
    {
        [$gym] = $this->gymWithSubscription();

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn($this->stripeConfig());
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $this->app->instance(
            StripeSubscriptionLinkResetService::class,
            $this->fakeService([
                'sub_dead' => $this->missingResource('No such subscription: sub_dead'),
            ], [
                'cus_dead' => $this->missingResource('No such customer: cus_dead'),
            ])
        );

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'billing link has been reset'));

        $gym->refresh();
        $this->assertNull($gym->stripe_subscription_id);
        $this->assertSame('none', (string) $gym->subscription_status);
    }

    /**
     * @return array{0: Gym, 1: GymPackage}
     */
    private function gymWithSubscription(): array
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
            'stripe_price_id' => 'price_starter_new',
            'features' => ['classes' => true],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_dead',
            'stripe_subscription_id' => 'sub_dead',
            'subscription_status' => 'active',
            'subscription_ends_at' => now()->addDays(20),
            'trial_ends_at' => null,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => (int) $package->id,
                    'effective_package_id' => (int) $package->id,
                ],
            ],
        ]);

        return [$gym, $package];
    }

    /**
     * @return array{billing_enabled: bool, key: string, secret: string, webhook_secret: string}
     */
    private function stripeConfig(): array
    {
        return [
            'billing_enabled' => true,
            'key' => 'pk_test_new_account',
            'secret' => 'sk_test_new_account',
            'webhook_secret' => 'whsec_test_new_account',
        ];
    }

    private function missingResource(string $message): InvalidRequestException
    {
        return InvalidRequestException::factory($message, 404, null, null, null, 'resource_missing');
    }

    /**
     * @param  array<string, object|\Throwable>  $subscriptions
     * @param  array<string, object|\Throwable>  $customers
     */
    private function fakeService(array $subscriptions, array $customers = []): FakeStripeSubscriptionLinkResetService
    {
        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->zeroOrMoreTimes();

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->zeroOrMoreTimes()->andReturn($this->stripeConfig());

        return new FakeStripeSubscriptionLinkResetService(
            $stripeConfig,
            $billingSync,
            $subscriptions,
            $customers,
        );
    }
}

class FakeStripeSubscriptionLinkResetService extends StripeSubscriptionLinkResetService
{
    /**
     * @param  array<string, object|\Throwable>  $subscriptions
     * @param  array<string, object|\Throwable>  $customers
     */
    public function __construct(
        StripeBillingConfigService $stripeBillingConfig,
        GymBillingSyncService $billingSync,
        private readonly array $subscriptions,
        private readonly array $customers,
    ) {
        parent::__construct($stripeBillingConfig, $billingSync);
    }

    protected function fetchSubscription(string $subscriptionId): object
    {
        return $this->resolve($this->subscriptions, $subscriptionId, 'subscription');
    }

    protected function fetchCustomer(string $customerId): object
    {
        return $this->resolve($this->customers, $customerId, 'customer');
    }

    /**
     * @param  array<string, object|\Throwable>  $stubs
     */
    private function resolve(array $stubs, string $id, string $label): object
    {
        $stub = $stubs[$id] ?? InvalidRequestException::factory(
            "No such {$label}: {$id}",
            404,
            null,
            null,
            null,
            'resource_missing'
        );

        if ($stub instanceof \Throwable) {
            throw $stub;
        }

        return $stub;
    }
}
