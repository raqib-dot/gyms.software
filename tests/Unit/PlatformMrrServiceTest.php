<?php

namespace Tests\Unit;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Services\PlatformMrrService;
use Tests\TestCase;

/**
 * MRR estimates must price each gym in its billing currency (packages carry a
 * different price per currency) and never add unlike currencies together.
 */
class PlatformMrrServiceTest extends TestCase
{
    private PlatformMrrService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new PlatformMrrService;
    }

    private function makePackage(array $attributes = []): GymPackage
    {
        $package = new GymPackage;
        $package->forceFill(array_merge([
            'name' => 'Pro',
            'currency' => 'GBP',
            'price' => 120.0,
            'billing_period' => 'monthly',
            'prices' => [
                'USD' => ['price' => 149.0, 'stripe_price_id' => 'price_usd'],
                'EUR' => ['price' => 139.0, 'stripe_price_id' => 'price_eur'],
            ],
        ], $attributes));

        return $package;
    }

    private function makeGym(GymPackage $package, ?string $billingCurrency): Gym
    {
        $gym = new Gym;
        $gym->forceFill(['billing_currency' => $billingCurrency]);
        $gym->setRelation('gymPackage', $package);

        return $gym;
    }

    private function skipBilling(Gym $gym): Gym
    {
        $gym->forceFill(['settings' => [
            'billing' => [
                'skipped' => [
                    'skipped_by_user_id' => 1,
                    'skipped_at' => '2026-09-01T09:00:00+00:00',
                ],
            ],
        ]]);

        return $gym;
    }

    public function test_gym_billed_in_usd_uses_the_usd_price_not_the_base_price(): void
    {
        $monthly = $this->service->gymMonthlyMinor($this->makeGym($this->makePackage(), 'USD'));

        $this->assertSame(['currency' => 'USD', 'minor' => 14900], $monthly);
    }

    public function test_gym_without_billing_currency_uses_the_base_price(): void
    {
        $monthly = $this->service->gymMonthlyMinor($this->makeGym($this->makePackage(), null));

        $this->assertSame(['currency' => 'GBP', 'minor' => 12000], $monthly);
    }

    public function test_currency_without_configured_price_falls_back_to_base(): void
    {
        $package = $this->makePackage(['prices' => []]);

        $monthly = $this->service->gymMonthlyMinor($this->makeGym($package, 'USD'));

        $this->assertSame(['currency' => 'GBP', 'minor' => 12000], $monthly);
    }

    public function test_yearly_packages_count_at_one_twelfth(): void
    {
        $package = $this->makePackage(['billing_period' => 'yearly', 'price' => 1200.0, 'prices' => []]);

        $monthly = $this->service->gymMonthlyMinor($this->makeGym($package, null));

        $this->assertSame(['currency' => 'GBP', 'minor' => 10000], $monthly);
    }

    public function test_gym_without_package_returns_null(): void
    {
        $gym = new Gym;
        $gym->forceFill(['billing_currency' => 'USD', 'gym_package_id' => null]);
        $gym->setRelation('gymPackage', null);

        $this->assertNull($this->service->gymMonthlyMinor($gym));
    }

    public function test_gym_on_skipped_billing_is_not_counted(): void
    {
        $gym = $this->skipBilling($this->makeGym($this->makePackage(), 'GBP'));

        $this->assertNull($this->service->gymMonthlyMinor($gym));
    }

    public function test_skipped_gym_counts_again_once_stripe_bills_its_package(): void
    {
        $gym = $this->skipBilling($this->makeGym($this->makePackage(), 'GBP'));
        $gym->forceFill(['stripe_subscription_id' => 'sub_platform_1']);

        $this->assertSame(['currency' => 'GBP', 'minor' => 12000], $this->service->gymMonthlyMinor($gym));
    }

    public function test_by_currency_leaves_skipped_gyms_out_of_the_bucket(): void
    {
        $package = $this->makePackage();

        $buckets = $this->service->byCurrency([
            $this->makeGym($package, 'GBP'),
            $this->skipBilling($this->makeGym($package, 'GBP')),
        ]);

        $this->assertSame([
            ['currency' => 'GBP', 'amountMinor' => 12000, 'gyms' => 1],
        ], $buckets);
    }

    public function test_by_currency_buckets_per_currency_and_sorts_largest_first(): void
    {
        $package = $this->makePackage();

        $buckets = $this->service->byCurrency([
            $this->makeGym($package, 'USD'),
            $this->makeGym($package, 'USD'),
            $this->makeGym($package, 'GBP'),
            $this->makeGym($package, 'EUR'),
        ]);

        $this->assertSame([
            ['currency' => 'USD', 'amountMinor' => 29800, 'gyms' => 2],
            ['currency' => 'EUR', 'amountMinor' => 13900, 'gyms' => 1],
            ['currency' => 'GBP', 'amountMinor' => 12000, 'gyms' => 1],
        ], $buckets);
    }

    public function test_gym_billed_yearly_on_a_monthly_package_counts_the_annual_price(): void
    {
        $package = $this->makePackage(['annual_price' => 1080.0, 'annual_stripe_price_id' => 'price_gbp_year']);
        $gym = $this->makeGym($package, 'GBP');
        $gym->forceFill(['settings' => ['billing' => ['billing_period' => 'yearly']]]);

        $this->assertSame(['currency' => 'GBP', 'minor' => 9000], $this->service->gymMonthlyMinor($gym));
    }

    public function test_yearly_signup_in_another_currency_counts_that_currencys_annual_price(): void
    {
        $package = $this->makePackage(['prices' => [
            'USD' => [
                'price' => 149.0,
                'stripe_price_id' => 'price_usd',
                'annual_price' => 1440.0,
                'annual_stripe_price_id' => 'price_usd_year',
            ],
        ]]);
        $gym = $this->makeGym($package, 'USD');
        $gym->forceFill(['settings' => ['onboarding' => ['initial_payment' => ['billing_period' => 'yearly']]]]);

        $this->assertSame(['currency' => 'USD', 'minor' => 12000], $this->service->gymMonthlyMinor($gym));
    }

    public function test_gym_billed_monthly_keeps_the_monthly_price_when_an_annual_price_exists(): void
    {
        $package = $this->makePackage(['annual_price' => 1080.0]);
        $gym = $this->makeGym($package, 'GBP');
        $gym->forceFill(['settings' => ['billing' => ['billing_period' => 'monthly']]]);

        $this->assertSame(['currency' => 'GBP', 'minor' => 12000], $this->service->gymMonthlyMinor($gym));
    }

    public function test_yearly_billing_without_an_annual_price_falls_back_to_the_package_price(): void
    {
        $gym = $this->makeGym($this->makePackage(), 'GBP');
        $gym->forceFill(['settings' => ['billing' => ['billing_period' => 'yearly']]]);

        $this->assertSame(['currency' => 'GBP', 'minor' => 12000], $this->service->gymMonthlyMinor($gym));
    }
}
