<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminPackageTerminalModesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function admin_can_set_plus_mode_per_terminal_slot_from_license_count(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $package = GymPackage::query()->create([
            'code' => 'pkg-terminal-modes',
            'name' => 'Terminal modes',
            'description' => 'Test package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.99,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signin_register_plus_enabled' => false,
                'kiosk_signout_enabled' => false,
                'kiosk_signout_plus_enabled' => false,
                'kiosk_register_enabled' => false,
                'kiosk_register_plus_enabled' => false,
                'kiosk_pos_enabled' => false,
                'reports_enabled' => true,
            ],
            'limits' => [
                'max_members' => null,
                'max_gyms' => 1,
                'max_classes' => 1,
                'max_trainers' => 1,
                'kiosk_licenses' => 1,
                'kiosk_signin_register_licenses' => 1,
                'kiosk_signin_register_plus_licenses' => 0,
                'kiosk_signout_licenses' => 0,
                'kiosk_signout_plus_licenses' => 0,
                'kiosk_register_licenses' => 0,
                'kiosk_register_plus_licenses' => 0,
                'kiosk_pos_licenses' => 0,
            ],
        ]);

        $payload = [
            'code' => 'pkg-terminal-modes',
            'name' => 'Terminal modes',
            'description' => 'Test package',
            'display_order' => 1,
            'is_active' => 1,
            'is_public' => 1,
            'currency' => 'GBP',
            'price' => 49.99,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => 1,
                'kiosk_signin_register_enabled' => 1,
                'kiosk_signout_enabled' => 0,
                'kiosk_register_enabled' => 0,
                'kiosk_pos_enabled' => 0,
                'reports_enabled' => 1,
            ],
            'limits' => [
                'max_members' => '',
                'max_gyms' => 1,
                'max_classes' => 1,
                'max_trainers' => 1,
                'kiosk_licenses' => 3,
                'kiosk_signin_register_licenses' => 3,
                'kiosk_signout_licenses' => 0,
                'kiosk_register_licenses' => 0,
                'kiosk_pos_licenses' => 0,
            ],
            'terminal_modes' => [
                'signin_register' => [
                    1 => 'standard',
                    2 => 'plus',
                    3 => 'plus',
                ],
            ],
        ];

        $this->actingAs($admin)
            ->put(route('admin.packages.update', $package), $payload)
            ->assertRedirect(route('admin.packages.edit', $package));

        $package->refresh();

        $features = is_array($package->features) ? $package->features : [];
        $limits = is_array($package->limits) ? $package->limits : [];

        $this->assertTrue((bool) data_get($features, 'kiosk_signin_register_plus_enabled', false));
        $this->assertSame(3, (int) data_get($limits, 'kiosk_licenses', 0));
        $this->assertSame(2, (int) data_get($limits, 'kiosk_signin_register_plus_licenses', 0));
        $this->assertSame(3, (int) data_get($limits, 'kiosk_signin_register_licenses', 0));
    }
}
