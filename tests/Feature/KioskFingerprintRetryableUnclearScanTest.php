<?php

namespace Tests\Feature;

use App\Exceptions\CheckInException;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Services\CheckInService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskFingerprintRetryableUnclearScanTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function unclear_fingerprint_match_returns_retryable_payload_without_failed_check_in(): void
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
                'fingerprint' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signin_register_plus_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 1,
                'kiosk_signin_register_licenses' => 1,
                'kiosk_signin_register_plus_licenses' => 1,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['fingerprint'],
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

        $checkInService = Mockery::mock(CheckInService::class);
        $checkInService->shouldReceive('checkInByFingerprint')
            ->once()
            ->andThrow(CheckInException::fingerprintUnclear(0.28553812604172507, 0.7));
        $this->app->instance(CheckInService::class, $checkInService);

        $response = $this->postJson(
            '/api/kiosk/' . $checkInLink->token() . '/check-in/fingerprint',
            ['fingerprint_data' => base64_encode(str_repeat('A', 200))],
            ['X-Kiosk-Secret' => (string) $checkInLink->secret(), 'X-Terminal-Id' => 'kiosk-fingerprint-1']
        );

        $response->assertStatus(422);
        $response->assertJson([
            'success' => false,
            'message' => 'Finger not clear, please place it flat again.',
            'failure_reason' => 'fingerprint_unclear',
            'fingerprint_retryable' => true,
            'match_score' => 0.28553812604172507,
            'threshold' => 0.7,
        ]);
        $response->assertJsonMissingPath('check_in_id');

        $this->assertSame(0, CheckIn::query()->count());
    }
}
