<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\User;
use App\Services\BiometricService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskFingerprintPrecheckTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function existing_member_fingerprint_blocks_registration_and_returns_sign_in_link(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'test',
            'name' => 'Test package',
            'description' => 'Test package',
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
                'kiosk_register_enabled' => true,
                'kiosk_register_plus_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 1,
                'kiosk_signin_register_licenses' => 1,
                'kiosk_signin_register_plus_licenses' => 1,
                'kiosk_register_licenses' => 1,
                'kiosk_register_plus_licenses' => 1,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'plus_enabled' => true,
                'check_in_methods' => ['fingerprint'],
            ],
        ]);

        $token = $link->token();
        $secret = (string) $link->secret();
        $this->assertNotEmpty($secret);

        $template = base64_encode(str_repeat('A', 200));

        $biometric = Mockery::mock(BiometricService::class);
        $biometric->shouldReceive('identifyMember')
            ->once()
            ->with((int) $gym->id, $template)
            ->andReturn($member);

        $this->app->instance(BiometricService::class, $biometric);

        $response = $this->postJson(
            "/api/kiosk/{$token}/register/member/fingerprint-precheck",
            ['fingerprint_data' => [$template]],
            ['X-Kiosk-Secret' => $secret]
        );

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'can_register' => false,
            'existing_member' => true,
            'existing_member_id' => $member->id,
        ]);

        $this->assertSame(route('kiosk.registration', ['token' => $token]), $response->json('sign_in_url'));
    }

    #[Test]
    public function disabled_registration_fingerprint_precheck_skips_member_lookup(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'test',
            'name' => 'Test package',
            'description' => 'Test package',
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
                'kiosk_register_enabled' => true,
                'kiosk_register_plus_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 1,
                'kiosk_signin_register_licenses' => 1,
                'kiosk_signin_register_plus_licenses' => 1,
                'kiosk_register_licenses' => 1,
                'kiosk_register_plus_licenses' => 1,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'plus_enabled' => true,
                'check_in_methods' => ['fingerprint'],
                'registration_fingerprint_precheck' => false,
            ],
        ]);

        $token = $link->token();
        $secret = (string) $link->secret();
        $this->assertNotEmpty($secret);

        $template = base64_encode(str_repeat('B', 200));

        $biometric = Mockery::mock(BiometricService::class);
        $biometric->shouldNotReceive('identifyMember');
        $this->app->instance(BiometricService::class, $biometric);

        $response = $this->postJson(
            "/api/kiosk/{$token}/register/member/fingerprint-precheck",
            ['fingerprint_data' => [$template]],
            ['X-Kiosk-Secret' => $secret]
        );

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'can_register' => true,
            'existing_member' => false,
            'precheck_skipped' => true,
        ]);
    }

    #[Test]
    public function disabled_registration_fingerprint_precheck_still_checks_scan_consistency(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'test',
            'name' => 'Test package',
            'description' => 'Test package',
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
                'kiosk_register_enabled' => true,
                'kiosk_register_plus_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 1,
                'kiosk_signin_register_licenses' => 1,
                'kiosk_signin_register_plus_licenses' => 1,
                'kiosk_register_licenses' => 1,
                'kiosk_register_plus_licenses' => 1,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'plus_enabled' => true,
                'check_in_methods' => ['fingerprint'],
                'registration_fingerprint_precheck' => false,
            ],
        ]);

        $token = $link->token();
        $secret = (string) $link->secret();
        $this->assertNotEmpty($secret);

        $templates = [
            base64_encode(str_repeat('A', 200)),
            base64_encode(str_repeat('B', 200)),
        ];

        $biometric = Mockery::mock(BiometricService::class);
        $biometric->shouldReceive('validateEnrollmentConsistency')
            ->once()
            ->with($templates, (int) $gym->id)
            ->andReturnNull();
        $biometric->shouldNotReceive('identifyMember');
        $this->app->instance(BiometricService::class, $biometric);

        $response = $this->postJson(
            "/api/kiosk/{$token}/register/member/fingerprint-precheck",
            ['fingerprint_data' => $templates],
            ['X-Kiosk-Secret' => $secret]
        );

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'can_register' => true,
            'existing_member' => false,
            'precheck_skipped' => true,
        ]);
    }
}
