<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\KioskLink;
use App\Services\PackageAddonConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskMethodGatingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function disabled_pin_method_rejects_check_in_and_check_out(): void
    {
        $gym = $this->createGymWithKioskPackage([
            'kiosk' => true,
            'kiosk_pin' => true,
            'kiosk_qr_code' => true,
            'fingerprint' => true,
        ]);

        $gym->update([
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['qr_code', 'fingerprint'],
            ],
        ]);

        $checkInLink = $this->createLink($gym, KioskLink::TYPE_CHECK_IN);
        $checkOutLink = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        $checkInResponse = $this->postJson(
            '/api/kiosk/'.$checkInLink->token().'/check-in/pin',
            ['pin' => '12345'],
            ['X-Kiosk-Secret' => (string) $checkInLink->secret(), 'X-Terminal-Id' => 'kiosk-1']
        );

        $checkOutResponse = $this->postJson(
            '/api/kiosk/'.$checkOutLink->token().'/check-out/pin',
            ['pin' => '12345'],
            ['X-Kiosk-Secret' => (string) $checkOutLink->secret(), 'X-Terminal-Id' => 'kiosk-1']
        );

        $checkInResponse->assertStatus(403)->assertJson([
            'success' => false,
            'message' => 'PIN check-in is not enabled for this gym.',
        ]);

        $checkOutResponse->assertStatus(403)->assertJson([
            'success' => false,
            'message' => 'PIN check-out is not enabled for this gym.',
        ]);
    }

    #[Test]
    public function disabled_qr_method_rejects_check_in_and_check_out(): void
    {
        $gym = $this->createGymWithKioskPackage([
            'kiosk' => true,
            'kiosk_pin' => true,
            'kiosk_qr_code' => true,
            'fingerprint' => true,
        ]);

        $gym->update([
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'fingerprint'],
            ],
        ]);

        $checkInLink = $this->createLink($gym, KioskLink::TYPE_CHECK_IN);
        $checkOutLink = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        $checkInResponse = $this->postJson(
            '/api/kiosk/'.$checkInLink->token().'/check-in/qr',
            ['qr_code' => 'placeholder'],
            ['X-Kiosk-Secret' => (string) $checkInLink->secret(), 'X-Terminal-Id' => 'kiosk-1']
        );

        $checkOutResponse = $this->postJson(
            '/api/kiosk/'.$checkOutLink->token().'/check-out/qr',
            ['qr_code' => 'placeholder'],
            ['X-Kiosk-Secret' => (string) $checkOutLink->secret(), 'X-Terminal-Id' => 'kiosk-1']
        );

        $checkInResponse->assertStatus(403)->assertJson([
            'success' => false,
            'message' => 'QR check-in is not enabled for this gym.',
        ]);

        $checkOutResponse->assertStatus(403)->assertJson([
            'success' => false,
            'message' => 'QR check-out is not enabled for this gym.',
        ]);
    }

    #[Test]
    public function disabled_fingerprint_method_rejects_check_in_and_check_out(): void
    {
        $gym = $this->createGymWithKioskPackage([
            'kiosk' => true,
            'kiosk_pin' => true,
            'kiosk_qr_code' => true,
            'fingerprint' => true,
        ]);

        $gym->update([
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $checkInLink = $this->createLink($gym, KioskLink::TYPE_CHECK_IN);
        $checkOutLink = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);
        $template = base64_encode(str_repeat('A', 200));

        $checkInResponse = $this->postJson(
            '/api/kiosk/'.$checkInLink->token().'/check-in/fingerprint',
            ['fingerprint_data' => $template],
            ['X-Kiosk-Secret' => (string) $checkInLink->secret(), 'X-Terminal-Id' => 'kiosk-1']
        );

        $checkOutResponse = $this->postJson(
            '/api/kiosk/'.$checkOutLink->token().'/check-out/fingerprint',
            ['fingerprint_data' => $template],
            ['X-Kiosk-Secret' => (string) $checkOutLink->secret(), 'X-Terminal-Id' => 'kiosk-1']
        );

        $checkInResponse->assertStatus(403)->assertJson([
            'success' => false,
            'message' => 'Fingerprint check-in is not enabled for this gym.',
        ]);

        $checkOutResponse->assertStatus(403)->assertJson([
            'success' => false,
            'message' => 'Fingerprint check-out is not enabled for this gym.',
        ]);
    }

    #[Test]
    public function fingerprint_method_can_run_on_standard_terminal_when_plus_is_enabled(): void
    {
        $gym = $this->createGymWithKioskPackage([
            'kiosk' => true,
            'kiosk_pin' => true,
            'kiosk_qr_code' => true,
            'fingerprint' => true,
        ]);

        $gym->update([
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code', 'fingerprint'],
            ],
        ]);

        $checkInLink = $this->createLink($gym, KioskLink::TYPE_CHECK_IN);
        $checkInLink->forceFill([
            'settings' => [
                'enabled' => true,
                'plus_enabled' => true,
                'check_in_methods' => ['fingerprint'],
            ],
        ])->save();
        $template = base64_encode(str_repeat('A', 200));

        $response = $this->postJson(
            '/api/kiosk/'.$checkInLink->token().'/check-in/fingerprint',
            ['fingerprint_data' => $template],
            ['X-Kiosk-Secret' => (string) $checkInLink->secret(), 'X-Terminal-Id' => 'kiosk-1']
        );

        $this->assertNotSame(403, $response->getStatusCode());
    }

    #[Test]
    public function fingerprint_requires_plus_mode_on_the_specific_terminal_license(): void
    {
        $gym = $this->createGymWithKioskPackage([
            'kiosk' => true,
            'kiosk_pin' => true,
            'kiosk_qr_code' => true,
            'fingerprint' => true,
            'kiosk_signin_register_enabled' => true,
            'kiosk_signin_register_plus_enabled' => true,
        ]);

        $standardLink = $this->createLink($gym, KioskLink::TYPE_CHECK_IN);
        $standardLink->forceFill([
            'settings' => [
                'enabled' => true,
                'plus_enabled' => false,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ])->save();

        $plusLink = $this->createLink($gym, KioskLink::TYPE_CHECK_IN);
        $plusLink->forceFill([
            'settings' => [
                'enabled' => true,
                'plus_enabled' => true,
                'check_in_methods' => ['fingerprint'],
            ],
        ])->save();

        $template = base64_encode(str_repeat('A', 200));

        $standardResponse = $this->postJson(
            '/api/kiosk/'.$standardLink->token().'/check-in/fingerprint',
            ['fingerprint_data' => $template],
            ['X-Kiosk-Secret' => (string) $standardLink->secret(), 'X-Terminal-Id' => 'kiosk-standard']
        );
        $standardResponse->assertStatus(403);

        $plusResponse = $this->postJson(
            '/api/kiosk/'.$plusLink->token().'/check-in/fingerprint',
            ['fingerprint_data' => $template],
            ['X-Kiosk-Secret' => (string) $plusLink->secret(), 'X-Terminal-Id' => 'kiosk-plus']
        );
        $this->assertNotSame(403, $plusResponse->getStatusCode());
    }

    #[Test]
    public function package_including_all_access_methods_allows_fingerprint_on_standard_terminal(): void
    {
        $gym = $this->createGymWithKioskPackage([
            'kiosk' => true,
            'kiosk_pin' => true,
            'kiosk_qr_code' => true,
            'fingerprint' => true,
            'kiosk_rfid' => true,
            'kiosk_signin_register_enabled' => true,
            'kiosk_signin_register_plus_enabled' => false,
        ]);

        $link = $this->createLink($gym, KioskLink::TYPE_CHECK_IN);
        $link->forceFill([
            'settings' => [
                'enabled' => true,
                'plus_enabled' => false,
                'check_in_methods' => ['fingerprint'],
            ],
        ])->save();

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/fingerprint',
            ['fingerprint_data' => base64_encode(str_repeat('A', 200))],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-advanced-access']
        );

        $this->assertNotSame(403, $response->getStatusCode());
    }

    private function createGymWithKioskPackage(array $features): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Kiosk test package',
            'description' => 'Kiosk test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => $features,
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);
    }

    private function createLink(Gym $gym, string $type, string $tier = KioskLink::TIER_STANDARD): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => $type,
            'license_tier' => $tier,
        ]);
    }

    private function activateAddon(Gym $gym, string $key): void
    {
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => $key,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 1000,
            'currency' => 'GBP',
            'stripe_price_id' => "price_{$key}",
            'stripe_subscription_item_id' => "si_{$key}",
            'activated_at' => now()->subDay(),
        ]);
    }
}
