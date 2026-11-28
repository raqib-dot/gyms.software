<?php

namespace Tests\Unit;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Services\PackageAddonBillingService;
use App\Services\SignupSubscriptionProvisioningService;
use App\Services\StripeBillingConfigService;
use Mockery;
use Tests\TestCase;

#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class AnnualSignupRecoveryTest extends TestCase
{
    public function test_recovery_keeps_an_existing_subscription_price_for_the_same_package(): void
    {
        $stripe = Mockery::mock('alias:Stripe\\Subscription');
        $stripe->shouldNotReceive('update');
        $billing = Mockery::mock(PackageAddonBillingService::class);
        $billing->shouldReceive('gymBillingPeriod')->andReturn('yearly');
        $service = new SignupSubscriptionProvisioningService(Mockery::mock(StripeBillingConfigService::class), $billing);
        $gym = new Gym(['billing_currency' => 'GBP']);
        $package = new GymPackage(['currency' => 'GBP', 'annual_price' => 500, 'annual_stripe_price_id' => 'price_new']);
        $package->id = 12;
        $subscription = (object) ['id' => 'sub_existing', 'metadata' => (object) ['package_id' => '12'], 'items' => (object) ['data' => [(object) ['id' => 'si_existing', 'price' => (object) ['id' => 'price_old']]]]];
        $result = (new \ReflectionMethod($service, 'repairRecoveredSubscriptionBasePackage'))->invoke($service, $gym, $package, $subscription, 'price_old');
        $this->assertSame('price_old', data_get($result, 'items.data.0.price.id'));
    }

    public function test_recovery_recognizes_archived_price_without_package_metadata(): void
    {
        $stripe = Mockery::mock('alias:Stripe\\Subscription');
        $stripe->shouldNotReceive('update');
        $billing = Mockery::mock(PackageAddonBillingService::class);
        $billing->shouldReceive('gymBillingPeriod')->andReturn('yearly');
        $service = new SignupSubscriptionProvisioningService(Mockery::mock(StripeBillingConfigService::class), $billing);
        $gym = new Gym(['billing_currency' => 'GBP']);
        $package = new GymPackage(['currency' => 'GBP', 'annual_price' => 500, 'annual_stripe_price_id' => 'price_new']);
        $package->id = 12;
        $package->forceFill(['legacy_stripe_price_ids' => ['GBP' => ['price_old']]]);
        $subscription = (object) ['id' => 'sub_existing', 'metadata' => (object) [], 'items' => (object) ['data' => [(object) ['id' => 'si_existing', 'price' => (object) ['id' => 'price_old']]]]];
        $result = (new \ReflectionMethod($service, 'repairRecoveredSubscriptionBasePackage'))->invoke($service, $gym, $package, $subscription, 'price_old');
        $this->assertSame('price_old', data_get($result, 'items.data.0.price.id'));
    }
}
