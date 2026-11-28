<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskAddonPresentationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function global_kiosk_settings_offer_rfid_when_the_gym_is_entitled(): void
    {
        $gym = $this->gymWithRfidEntitlement();

        $html = view('settings.kiosk', [
            'gym' => $gym,
            'kioskSettings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code', 'rfid'],
            ],
        ])->render();

        $this->assertStringContainsString('value="rfid"', $html);
        $this->assertStringContainsString('RFID', $html);
        $this->assertStringNotContainsString('value="rfid"'."\n".'                                        disabled', $html);
    }

    #[Test]
    public function kiosk_link_method_labels_render_rfid_as_uppercase_when_allowed(): void
    {
        $gym = $this->gymWithRfidEntitlement();
        $link = KioskLink::factory()
            ->for($gym)
            ->type(KioskLink::TYPE_CHECK_IN)
            ->create([
                'settings' => [
                    'check_in_methods' => ['pin', 'rfid'],
                ],
            ]);

        $html = view('settings.kiosk-links', [
            'gym' => $gym,
            'errors' => new ViewErrorBag,
            'kioskLinkRows' => [[
                'type' => KioskLink::TYPE_CHECK_IN,
                'enabled' => true,
                'license_limit' => 1,
                'active_links_count' => 1,
                'plus_available' => false,
                'links' => [[
                    'id' => $link->id,
                    'link' => $link,
                    'is_plus' => false,
                    'settings' => $link->settings,
                    'allowed_methods' => ['pin', 'qr_code', 'fingerprint', 'rfid'],
                    'urls' => [[
                        'label' => 'Sign-in',
                        'url' => 'https://example.test/kiosk',
                        'qr_svg' => '',
                    ]],
                ]],
            ]],
        ])->render();

        $this->assertStringContainsString('value="rfid"', $html);
        $this->assertStringContainsString('RFID', $html);
        $this->assertStringNotContainsString('>Rfid</span>', $html);
    }

    private function gymWithRfidEntitlement(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'rfid-package',
            'name' => 'RFID Package',
            'description' => 'Package with kiosk RFID access',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk_signin_register_enabled' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
                'fingerprint' => true,
                'kiosk_rfid' => true,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 1,
            ],
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);
    }
}
