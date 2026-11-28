<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskQrSignInOptionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function check_in_payload_offers_qr_when_qr_is_enabled(): void
    {

        $gym = $this->createGymWithKioskPackage([
            'kiosk' => true,
            'kiosk_qr_code' => true,
            'fingerprint' => false,
        ]);

        $gym->update([
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['qr_code'],
            ],
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $response = $this->withHeaders([
            'X-Kiosk-Secret' => (string) $link->secret(),
        ])->get(route('kiosk.index', ['token' => $link->token()]));

        $response->assertOk();
        $response->assertSee('"qr_code":true', false);
    }

    #[Test]
    public function check_in_payload_leaves_qr_as_the_only_method_when_it_is_the_only_one_enabled(): void
    {
        $gym = $this->createGymWithKioskPackage([
            'kiosk' => true,
            'kiosk_qr_code' => true,
            'fingerprint' => false,
        ]);

        $gym->update([
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['qr_code'],
            ],
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $response = $this->withHeaders([
            'X-Kiosk-Secret' => (string) $link->secret(),
        ])->get(route('kiosk.index', ['token' => $link->token()]));

        $response->assertOk();
        $response->assertSee('"methods":{"pin":false,"qr_code":true,"fingerprint":false,"rfid":false}', false);
    }

    #[Test]
    public function check_in_payload_disables_every_method_when_all_methods_are_disabled(): void
    {

        $gym = $this->createGymWithKioskPackage([
            'kiosk' => true,
            'kiosk_qr_code' => true,
            'fingerprint' => true,
        ]);

        $gym->update([
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => [],
            ],
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $response = $this->withHeaders([
            'X-Kiosk-Secret' => (string) $link->secret(),
        ])->get(route('kiosk.index', ['token' => $link->token()]));

        $response->assertOk();
        $response->assertSee('"methods":{"pin":false,"qr_code":false,"fingerprint":false,"rfid":false}', false);
    }

    private function createGymWithKioskPackage(array $features): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(Str::random(8)),
            'name' => 'Kiosk UI package',
            'description' => 'Kiosk UI package',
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
}
