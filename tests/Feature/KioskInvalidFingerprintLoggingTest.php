<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskInvalidFingerprintLoggingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function invalid_fingerprint_payload_still_creates_failed_check_in_record(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(Str::random(8)),
            'name' => 'Fingerprint package',
            'description' => 'Fingerprint package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
                'fingerprint' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signin_register_plus_enabled' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code', 'fingerprint'],
            ],
        ]);

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'plus_enabled' => true,
                'check_in_methods' => ['fingerprint'],
            ],
        ]);

        $response = $this->postJson(
            '/api/kiosk/' . $checkInLink->token() . '/check-in/fingerprint',
            ['fingerprint_data' => 'invalid-template'],
            ['X-Kiosk-Secret' => (string) $checkInLink->secret(), 'X-Terminal-Id' => 'kiosk-fingerprint-1']
        );

        $response->assertStatus(422);
        $response->assertJson([
            'success' => false,
            'failure_reason' => 'fingerprint_not_recognized',
        ]);
        $this->assertNotNull($response->json('check_in_id'));

        $checkIn = CheckIn::query()->find($response->json('check_in_id'));
        $this->assertNotNull($checkIn);
        $this->assertSame('failed', $checkIn->status);
        $this->assertSame('fingerprint_not_recognized', $checkIn->failure_reason);
        $this->assertTrue((bool) $checkIn->is_guest);
        $this->assertSame('Invalid Fingerprint', $checkIn->guest_name);
    }
}
