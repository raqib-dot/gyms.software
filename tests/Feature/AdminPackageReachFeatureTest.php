<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminPackageReachFeatureTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function admin_can_view_and_enable_the_reach_feature_for_a_package(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $package = GymPackage::query()->create([
            'code' => 'pkg-reach',
            'name' => 'Reach',
            'description' => 'Reach package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 29.99,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => true,
                'kiosk_signin_register_enabled' => false,
                'kiosk_signin_register_plus_enabled' => false,
                'kiosk_signout_enabled' => false,
                'kiosk_signout_plus_enabled' => false,
                'kiosk_register_enabled' => false,
                'kiosk_register_plus_enabled' => false,
                'kiosk_pos_enabled' => false,
                'reports_enabled' => true,
                'reach_enabled' => false,
                'website_enabled' => false,
            ],
            'limits' => [
                'max_members' => null,
                'max_gyms' => 1,
                'max_classes' => 1,
                'max_trainers' => 1,
                'kiosk_signin_register_licenses' => 0,
                'kiosk_signin_register_plus_licenses' => 0,
                'kiosk_signout_licenses' => 0,
                'kiosk_signout_plus_licenses' => 0,
                'kiosk_register_licenses' => 0,
                'kiosk_register_plus_licenses' => 0,
                'kiosk_pos_licenses' => 0,
            ],
        ]);

        $this->actingAs($admin)
            ->getJson(route('admin.packages.edit', $package))
            ->assertOk()
            ->assertJsonPath('form.features.reach_enabled', false);

        $payload = [
            'code' => 'pkg-reach',
            'name' => 'Reach',
            'description' => 'Reach package',
            'display_order' => 1,
            'is_active' => 1,
            'is_public' => 1,
            'currency' => 'GBP',
            'price' => 29.99,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => 1,
                'kiosk_signin_register_enabled' => 0,
                'kiosk_signout_enabled' => 0,
                'kiosk_register_enabled' => 0,
                'kiosk_pos_enabled' => 0,
                'reports_enabled' => 1,
                'reach_enabled' => 1,
                'website_enabled' => 0,
            ],
            'limits' => [
                'max_members' => '',
                'max_gyms' => 1,
                'max_classes' => 1,
                'max_trainers' => 1,
                'kiosk_signin_register_licenses' => 0,
                'kiosk_signout_licenses' => 0,
                'kiosk_register_licenses' => 0,
                'kiosk_pos_licenses' => 0,
            ],
        ];

        $this->actingAs($admin)
            ->put(route('admin.packages.update', $package), $payload)
            ->assertRedirect(route('admin.packages.edit', $package));

        $package->refresh();

        $this->assertTrue($package->hasFeature('reach_enabled'));
        $this->assertTrue($package->hasFeature('reach'));
    }
}
