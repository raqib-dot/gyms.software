<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

class RepairPlatformTrialsCommandTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripeHttpClient $stripe;

    private GymPackage $trial;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stripe = FakeStripeHttpClient::install();
        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro', 'trial'])->delete();

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_repair',
            'secret' => 'sk_test_repair',
            'webhook_secret' => 'whsec_repair',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $this->trial = GymPackage::query()->create([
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
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_trial_left_renewing_every_month_is_set_to_end_and_recorded(): void
    {
        // An owner who paid for the trial and never came back to the site.
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->trial->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_renewing_trial',
        ]);
        $periodEnd = now()->addDays(12)->startOfSecond();
        $this->stubSubscription('sub_renewing_trial', cancelAtPeriodEnd: false, periodEnd: $periodEnd->timestamp);

        $this->artisan('billing:repair-platform-trials')->assertSuccessful();

        $update = $this->stripe->assertCalled('POST', '/v1/subscriptions/sub_renewing_trial');
        $this->assertSame('true', (string) data_get($update, 'params.cancel_at_period_end'));

        $gym->refresh();
        $this->assertSame('trial', (string) $gym->subscription_status);
        $this->assertSame($periodEnd->timestamp, $gym->trial_ends_at?->timestamp);
        $this->assertNotEmpty(data_get($gym->settings, 'billing.trial_used_at'));

        // A second run finds nothing left to do.
        $this->stripe->requests = [];
        $this->stubSubscription('sub_renewing_trial', cancelAtPeriodEnd: true, periodEnd: $periodEnd->timestamp);
        $usedAt = data_get($gym->settings, 'billing.trial_used_at');

        $this->artisan('billing:repair-platform-trials')->assertSuccessful();

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_renewing_trial');
        $this->assertSame($usedAt, data_get($gym->fresh()->settings, 'billing.trial_used_at'));
    }

    #[Test]
    public function a_dry_run_changes_nothing(): void
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->trial->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_dry_trial',
        ]);
        $this->stubSubscription('sub_dry_trial', cancelAtPeriodEnd: false);

        $this->artisan('billing:repair-platform-trials', ['--dry-run' => true])->assertSuccessful();

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_dry_trial');
        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertEmpty(data_get($gym->settings, 'billing.trial_used_at'));
    }

    #[Test]
    public function a_gym_on_a_paid_plan_is_left_alone(): void
    {
        $paid = GymPackage::query()->create([
            'code' => 'grow',
            'name' => 'Grow',
            'description' => 'Paid package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_grow',
            'features' => [],
            'limits' => [],
        ]);
        $gym = Gym::factory()->create([
            'gym_package_id' => $paid->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_paid',
        ]);

        $this->artisan('billing:repair-platform-trials')->assertSuccessful();

        $this->assertSame([], $this->stripe->requests);
        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertEmpty(data_get($gym->settings, 'billing.trial_used_at'));
    }

    #[Test]
    public function a_gym_whose_trial_already_ended_is_recorded_without_asking_stripe(): void
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->trial->id,
            'subscription_status' => 'cancelled',
            'trial_ends_at' => now()->subWeek(),
            'stripe_subscription_id' => null,
        ]);

        $this->artisan('billing:repair-platform-trials')->assertSuccessful();

        $this->assertSame([], $this->stripe->requests);
        $this->assertNotEmpty(data_get($gym->fresh()->settings, 'billing.trial_used_at'));
    }

    #[Test]
    public function a_paid_subscription_without_package_metadata_is_not_ended_because_the_gym_still_shows_the_trial_package(): void
    {
        // Admin-created gyms start on the trial package, and older or
        // hand-made subscriptions carry no package metadata.
        $this->paidPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->trial->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_paid_no_meta',
        ]);
        $this->stubRawSubscription('sub_paid_no_meta', metadata: [], priceIds: ['price_grow']);

        $this->artisan('billing:repair-platform-trials')->assertSuccessful();

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_paid_no_meta');
        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertNull($gym->trial_ends_at);
    }

    #[Test]
    public function a_subscription_with_no_proof_of_the_trial_is_left_for_a_manual_check(): void
    {
        // A balance-funded subscription bills a price made just for it, and
        // this one names no package at all.
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->trial->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_unknown_price',
        ]);
        $this->stubRawSubscription('sub_unknown_price', metadata: [], priceIds: ['price_made_for_this_gym']);

        $this->artisan('billing:repair-platform-trials')
            ->expectsOutputToContain('Check them by hand')
            ->assertSuccessful();

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_unknown_price');
        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertNull($gym->trial_ends_at);
    }

    #[Test]
    public function a_balance_funded_subscription_for_a_paid_package_is_left_alone(): void
    {
        $paid = $this->paidPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->trial->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_balance_paid',
        ]);
        $this->stubRawSubscription('sub_balance_paid', metadata: ['gym_package_id' => (string) $paid->id], priceIds: ['price_made_for_this_gym']);

        $this->artisan('billing:repair-platform-trials')->assertSuccessful();

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_balance_paid');
        $this->assertSame('active', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function metadata_that_says_trial_is_not_trusted_when_the_price_is_a_paid_plan(): void
    {
        $this->paidPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->trial->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_mixed',
        ]);
        $this->stubRawSubscription('sub_mixed', metadata: ['package_id' => (string) $this->trial->id], priceIds: ['price_grow']);

        $this->artisan('billing:repair-platform-trials')
            ->expectsOutputToContain('Check them by hand')
            ->assertSuccessful();

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_mixed');
        $this->assertSame('active', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function a_subscription_on_the_trial_price_without_metadata_is_set_to_end(): void
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->trial->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_trial_price_only',
        ]);
        $this->stubRawSubscription('sub_trial_price_only', metadata: [], priceIds: ['price_trial_099']);

        $this->artisan('billing:repair-platform-trials')->assertSuccessful();

        $this->stripe->assertCalled('POST', '/v1/subscriptions/sub_trial_price_only');
        $this->assertSame('trial', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function a_resumed_trial_that_renewed_keeps_the_month_it_paid_for(): void
    {
        // The success page set the trial end for month one. The owner then
        // pressed Resume, which set the status to active and left that date,
        // and Stripe renewed the trial for a second month.
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->trial->id,
            'subscription_status' => 'active',
            'trial_ends_at' => now()->subMonth(),
            'stripe_subscription_id' => 'sub_resumed_trial',
        ]);
        $periodEnd = now()->addWeeks(2)->startOfSecond();
        $this->stubSubscription('sub_resumed_trial', cancelAtPeriodEnd: false, periodEnd: $periodEnd->timestamp);

        $this->artisan('billing:repair-platform-trials')->assertSuccessful();

        $this->stripe->assertCalled('POST', '/v1/subscriptions/sub_resumed_trial');
        $gym->refresh();
        $this->assertSame('trial', (string) $gym->subscription_status);
        $this->assertSame($periodEnd->timestamp, $gym->trial_ends_at?->timestamp);
        $this->assertTrue($gym->hasCurrentPlan());
    }

    #[Test]
    public function a_resumed_trial_the_owner_has_since_cancelled_keeps_the_month_it_paid_for(): void
    {
        // Already set to end in Stripe, so the command sends Stripe nothing
        // and no webhook will come to put the date right later.
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->trial->id,
            'subscription_status' => 'cancelling',
            'trial_ends_at' => now()->subMonth(),
            'stripe_subscription_id' => 'sub_cancelled_resumed_trial',
        ]);
        $periodEnd = now()->addWeeks(2)->startOfSecond();
        $this->stubSubscription('sub_cancelled_resumed_trial', cancelAtPeriodEnd: true, periodEnd: $periodEnd->timestamp);

        $this->artisan('billing:repair-platform-trials')->assertSuccessful();

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_cancelled_resumed_trial');
        $gym->refresh();
        $this->assertSame('trial', (string) $gym->subscription_status);
        $this->assertSame($periodEnd->timestamp, $gym->trial_ends_at?->timestamp);
        $this->assertTrue($gym->hasCurrentPlan());
    }

    #[Test]
    public function a_trial_that_is_past_due_in_stripe_is_not_opened_as_a_running_trial(): void
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->trial->id,
            'subscription_status' => 'past_due',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_past_due_trial',
        ]);
        $this->stripe->stub('GET', '/v1/subscriptions/sub_past_due_trial', [
            'id' => 'sub_past_due_trial',
            'object' => 'subscription',
            'status' => 'past_due',
            'cancel_at_period_end' => true,
            'current_period_end' => now()->addWeeks(2)->timestamp,
            'metadata' => ['package_id' => (string) $this->trial->id],
        ]);

        $this->artisan('billing:repair-platform-trials')->assertSuccessful();

        $this->assertSame('past_due', (string) $gym->fresh()->subscription_status);
    }

    private function paidPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'grow',
            'name' => 'Grow',
            'description' => 'Paid package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_grow',
            'features' => [],
            'limits' => [],
        ]);
    }

    /**
     * @param  array<string, string>  $metadata
     * @param  array<int, string>  $priceIds
     */
    private function stubRawSubscription(string $id, array $metadata, array $priceIds): void
    {
        $subscription = [
            'id' => $id,
            'object' => 'subscription',
            'status' => 'active',
            'cancel_at_period_end' => false,
            'current_period_end' => now()->addMonthNoOverflow()->timestamp,
            'metadata' => $metadata,
            'items' => [
                'object' => 'list',
                'data' => array_map(static fn (string $price, int $i): array => [
                    'id' => 'si_' . $id . '_' . $i,
                    'object' => 'subscription_item',
                    'price' => ['id' => $price, 'object' => 'price'],
                ], $priceIds, array_keys($priceIds)),
            ],
        ];

        $this->stripe->stub('GET', '/v1/subscriptions/' . $id, $subscription);
        $this->stripe->stub('POST', '/v1/subscriptions/' . $id, ['cancel_at_period_end' => true] + $subscription);
    }

    private function stubSubscription(string $id, bool $cancelAtPeriodEnd, ?int $periodEnd = null): void
    {
        $subscription = [
            'id' => $id,
            'object' => 'subscription',
            'status' => 'active',
            'cancel_at_period_end' => $cancelAtPeriodEnd,
            'current_period_end' => $periodEnd ?? now()->addMonthNoOverflow()->timestamp,
            'metadata' => ['package_id' => (string) $this->trial->id],
        ];

        $this->stripe->stub('GET', '/v1/subscriptions/' . $id, $subscription);
        $this->stripe->stub('POST', '/v1/subscriptions/' . $id, ['cancel_at_period_end' => true] + $subscription);
    }
}
