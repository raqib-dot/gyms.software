<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Services\SignupSubscriptionProvisioningService;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Opening the billing portal or changing an add-on during the signup trial
 * tidies the signup subscription. It used to compare the subscription with
 * the package's monthly price only, so an owner who chose yearly billing was
 * quietly moved onto the monthly price.
 */
// Alias mocks replace the real Stripe classes for the rest of the process.
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class SignupSubscriptionBillingPeriodTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_yearly_signup_keeps_its_annual_price(): void
    {
        $gym = $this->yearlySignupGym();

        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('retrieve')
            ->once()
            ->with('sub_yearly', ['expand' => ['items']])
            ->andReturn($this->subscriptionOn('price_growth_gbp_annual'));
        $subscription->shouldNotReceive('update');

        $result = app(SignupSubscriptionProvisioningService::class)->alignExistingSignupSubscriptionPackage($gym);

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
        $this->assertSame('price_growth_gbp_annual', data_get($gym->fresh()->settings, 'onboarding.subscription_price_id'));
    }

    #[Test]
    public function a_yearly_signup_is_never_moved_to_monthly_even_when_its_settings_say_monthly(): void
    {
        // The period in settings can be stale; the subscription already
        // carries this package, so only the owner may change its period.
        $gym = $this->yearlySignupGym('monthly');

        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('retrieve')->once()->andReturn($this->subscriptionOn('price_growth_gbp_annual'));
        $subscription->shouldNotReceive('update');

        $result = app(SignupSubscriptionProvisioningService::class)->alignExistingSignupSubscriptionPackage($gym);

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
        $this->assertSame('price_growth_gbp_annual', data_get($gym->fresh()->settings, 'onboarding.subscription_price_id'));
    }

    #[Test]
    public function a_yearly_signup_on_the_wrong_package_is_moved_to_the_annual_price(): void
    {
        $gym = $this->yearlySignupGym();

        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('retrieve')->once()->andReturn($this->subscriptionOn('price_other_package'));
        $subscription->shouldReceive('update')
            ->once()
            ->with('sub_yearly', Mockery::on(fn (array $payload): bool => data_get($payload, 'items.0.id') === 'si_base'
                && data_get($payload, 'items.0.price') === 'price_growth_gbp_annual'))
            ->andReturn($this->subscriptionOn('price_growth_gbp_annual'));

        $result = app(SignupSubscriptionProvisioningService::class)->alignExistingSignupSubscriptionPackage($gym);

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
    }

    private function yearlySignupGym(string $period = 'yearly'): Gym
    {
        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test',
            'secret' => 'sk_test',
            'webhook_secret' => 'whsec_test',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $package = GymPackage::query()->create([
            'code' => 'growth-yearly-test',
            'name' => 'Growth',
            'description' => 'Growth package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 199.00,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_growth_gbp',
            'annual_price' => 1990.00,
            'annual_stripe_price_id' => 'price_growth_gbp_annual',
            'features' => [],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'billing_currency' => 'GBP',
            'stripe_customer_id' => 'cus_yearly',
            'stripe_subscription_id' => 'sub_yearly',
            'subscription_status' => 'trialing',
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'subscription_price_id' => 'price_growth_gbp_annual',
                    'initial_payment' => [
                        'status' => 'paid',
                        'paid_at' => now()->subDay()->toIso8601String(),
                        'billing_period' => $period,
                    ],
                ],
            ],
        ]);
    }

    private function subscriptionOn(string $basePriceId): object
    {
        return (object) [
            'id' => 'sub_yearly',
            'status' => 'trialing',
            'current_period_end' => now()->addDays(13)->timestamp,
            'items' => (object) [
                'data' => [
                    (object) [
                        'id' => 'si_base',
                        'price' => (object) ['id' => $basePriceId],
                        'metadata' => (object) [],
                    ],
                ],
            ],
        ];
    }
}
