<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WelcomePricingPackagesSyncTest extends TestCase
{
    #[Test]
    public function marketing_home_uses_gym_login_surface_for_guest_sign_in_links(): void
    {
        $html = view('welcome', [
            'publicMarketingPackages' => collect(),
        ])->render();

        $this->assertSame(2, substr_count($html, 'href="' . route('gym.login') . '"'));
        $this->assertSame(0, substr_count($html, 'href="' . route('login') . '"'));
    }

    #[Test]
    public function welcome_pricing_section_renders_cards_from_admin_package_data(): void
    {
        $starter = new GymPackage();
        $starter->forceFill([
            'id' => 101,
            'code' => 'starter-sync',
            'name' => 'Starter Sync Package',
            'description' => 'Starter plan synced from admin package catalog',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 59.00,
            'billing_period' => 'monthly',
            'features' => [
                'classes' => true,
                'epos' => true,
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => false,
                'reports' => true,
                'fingerprint' => false,
            ],
            'limits' => [
                'max_members' => 300,
                'max_gyms' => 1,
                'max_classes' => 15,
                'max_staff_seats' => 8,
                'max_pos_terminals' => 2,
            ],
        ]);

        $growth = new GymPackage();
        $growth->forceFill([
            'id' => 102,
            'code' => 'growth-sync',
            'name' => 'Growth Sync Package',
            'description' => 'Growth plan synced from admin package catalog',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 129.00,
            'billing_period' => 'monthly',
            'features' => [
                'classes' => true,
                'epos' => true,
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
                'reports' => true,
                'fingerprint' => true,
            ],
            'limits' => [
                'max_members' => null,
                'max_gyms' => 3,
                'max_classes' => null,
                'max_staff_seats' => null,
                'max_pos_terminals' => null,
            ],
        ]);

        $html = view('welcome', [
            'publicMarketingPackages' => collect([$starter, $growth]),
            'trialPriceLabel' => '£0.99',
        ])->render();

        $this->assertStringContainsString('Starter Sync Package', $html);
        $this->assertStringContainsString('Growth Sync Package', $html);
        $this->assertStringContainsString('£59', $html);
        $this->assertStringContainsString('£129', $html);
        $this->assertStringNotContainsString('£59.00', $html);
        $this->assertStringNotContainsString('£129.00', $html);
        $this->assertStringContainsString('Start on Starter Sync Package', $html);
        $this->assertStringContainsString('Start on Growth Sync Package', $html);
        $this->assertStringContainsString('Feature breakdown', $html);

        $this->assertStringNotContainsString('Pricing is being updated', $html);
        $this->assertStringNotContainsString('Package review', $html);
    }

    #[Test]
    public function welcome_pricing_section_shows_nothing_when_no_packages_are_available(): void
    {
        $html = view('welcome', [
            'publicMarketingPackages' => collect(),
        ])->render();

        $this->assertStringNotContainsString('Package review', $html);
        $this->assertStringNotContainsString('Book package review', $html);
        $this->assertStringNotContainsString('Pricing is being updated', $html);
    }
}
