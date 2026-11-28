<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PricingReactPayloadTest extends TestCase
{
    #[Test]
    public function react_pricing_receives_real_catalogue_prices_and_features(): void
    {
        $package = new GymPackage;
        $package->forceFill([
            'id' => 991, 'code' => 'scale', 'name' => 'Custom Scale',
            'description' => 'A custom catalogue description',
            'is_active' => true, 'is_public' => true, 'currency' => 'GBP',
            'price' => 125, 'annual_price' => 1200, 'billing_period' => 'monthly',
            'features' => ['classes' => true, 'reports' => true],
            'limits' => ['max_members' => 321, 'monthly_email_limit' => 600],
        ]);

        $payload = $this->payload(collect([$package]));
        $plan = $payload['plans'][0];
        $this->assertSame('Custom Scale', $plan['name']);
        $this->assertSame('A custom catalogue description', $plan['summary']);
        $this->assertSame('125', $plan['monthly']);
        $this->assertSame('100', $plan['annual']);
        $this->assertSame('£', $plan['symbol']);
        $this->assertSame('321', $plan['features']['members']);
        $this->assertTrue($plan['popular']);
        $this->assertStringContainsString('package=991', $plan['signupUrl']);
        $this->assertCount(10, $payload['currencies']);
        // React reads .length and .map off this, so a JSON object would leave
        // the visitor with no way to switch currency.
        $this->assertTrue(array_is_list($payload['currencies']));
        $this->assertSame(
            ['GBP', 'EUR', 'USD', 'CAD', 'AED', 'AUD', 'NZD', 'SGD', 'HKD', 'INR'],
            array_column($payload['currencies'], 'code')
        );
    }

    #[Test]
    public function missing_annual_prices_stay_unavailable_and_custom_tiers_link_to_sales(): void
    {
        $packages = collect([75, 0])->map(function ($price, $index) {
            $package = new GymPackage;
            $package->forceFill([
                'id' => 990 + $index, 'code' => 'tier-'.$index, 'name' => 'Tier '.$index,
                'is_active' => true, 'is_public' => true, 'currency' => 'GBP',
                'price' => $price, 'annual_price' => null, 'billing_period' => 'monthly',
                'features' => [], 'limits' => [],
            ]);
            return $package;
        });
        $payload = $this->payload($packages);
        $this->assertNull($payload['plans'][0]['annual']);
        $this->assertTrue($payload['plans'][1]['custom']);
        $this->assertSame($payload['urls']['contact'], $payload['plans'][1]['signupUrl']);
    }

    private function payload($packages): array
    {
        $this->withoutVite();
        $html = view('plans', ['publicMarketingPackages' => $packages, 'pricingCurrency' => 'GBP'])->render();
        $this->assertStringContainsString('id="marketing-pricing-root"', $html);
        preg_match('/<script id="marketing-pricing-props"[^>]*>(.*?)<\/script>/s', $html, $matches);
        $this->assertNotEmpty($matches, 'The pricing page must expose its resolved data to React.');
        return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
    }
}
