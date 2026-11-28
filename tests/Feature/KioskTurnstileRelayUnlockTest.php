<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Terminal;
use App\Models\User;
use App\Services\CheckInService;
use App\Services\TurnstileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskTurnstileRelayUnlockTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function successful_pin_check_in_triggers_configured_turnstile_unlock(): void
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

        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $checkIn = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_method' => 'pin',
        ]);
        $turnstile = Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front turnstile',
            'device_type' => 'turnstile_controller',
            'status' => 'online',
            'settings' => [
                'relay_driver' => 'mqtt_gateway',
                'kiosk_terminal_ids' => ['front-kiosk-1'],
            ],
        ]);
        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $checkInService = Mockery::mock(CheckInService::class);
        $checkInService->shouldReceive('checkInByPin')
            ->once()
            ->with($gym->id, '12345')
            ->andReturn($checkIn);
        $checkInService->shouldReceive('getCurrentOccupancy')
            ->once()
            ->with($gym->id)
            ->andReturn($this->occupancyPayload());
        $this->app->instance(CheckInService::class, $checkInService);

        $turnstileService = Mockery::mock(TurnstileService::class);
        $turnstileService->shouldReceive('requestUnlock')
            ->once()
            ->with($gym->id, $turnstile->id, $member->id, $checkIn->id)
            ->andReturn(true);
        $this->app->instance(TurnstileService::class, $turnstileService);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/pin',
            ['pin' => '12345'],
            [
                'X-Kiosk-Secret' => (string) $link->secret(),
                'X-Terminal-Id' => 'front-kiosk-1',
            ],
        );

        $response->assertOk()->assertJson(['success' => true]);
    }

    #[Test]
    public function successful_fingerprint_check_in_triggers_configured_turnstile_unlock(): void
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

        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $checkIn = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_method' => 'fingerprint',
        ]);
        $turnstile = Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front turnstile',
            'device_type' => 'turnstile_controller',
            'status' => 'online',
            'settings' => [
                'relay_driver' => 'mqtt_gateway',
                'kiosk_terminal_ids' => ['front-kiosk-1'],
            ],
        ]);
        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'plus_enabled' => true,
                'check_in_methods' => ['fingerprint'],
            ],
        ]);

        $template = base64_encode(str_repeat('A', 200));
        $checkInService = Mockery::mock(CheckInService::class);
        $checkInService->shouldReceive('checkInByFingerprint')
            ->once()
            ->with($gym->id, $template)
            ->andReturn($checkIn);
        $checkInService->shouldReceive('getCurrentOccupancy')
            ->once()
            ->with($gym->id)
            ->andReturn($this->occupancyPayload());
        $this->app->instance(CheckInService::class, $checkInService);

        $turnstileService = Mockery::mock(TurnstileService::class);
        $turnstileService->shouldReceive('requestUnlock')
            ->once()
            ->with($gym->id, $turnstile->id, $member->id, $checkIn->id)
            ->andReturn(true);
        $this->app->instance(TurnstileService::class, $turnstileService);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/fingerprint',
            ['fingerprint_data' => $template],
            [
                'X-Kiosk-Secret' => (string) $link->secret(),
                'X-Terminal-Id' => 'front-kiosk-1',
            ],
        );

        $response->assertOk()->assertJson(['success' => true]);
    }

    #[Test]
    public function successful_qr_check_in_does_not_trigger_turnstile_unlock_by_default(): void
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

        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $checkIn = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_method' => 'qr_code',
        ]);
        Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front turnstile',
            'device_type' => 'turnstile_controller',
            'status' => 'online',
            'settings' => [
                'relay_driver' => 'mqtt_gateway',
                'kiosk_terminal_ids' => ['front-kiosk-1'],
            ],
        ]);
        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $checkInService = Mockery::mock(CheckInService::class);
        $checkInService->shouldReceive('checkInByQrCode')
            ->once()
            ->andReturn($checkIn);
        $checkInService->shouldReceive('getCurrentOccupancy')
            ->once()
            ->with($gym->id)
            ->andReturn($this->occupancyPayload());
        $this->app->instance(CheckInService::class, $checkInService);

        $turnstileService = Mockery::mock(TurnstileService::class);
        $turnstileService->shouldNotReceive('requestUnlock');
        $this->app->instance(TurnstileService::class, $turnstileService);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/qr',
            ['qr_code' => 'signed-code-not-used-by-mock'],
            [
                'X-Kiosk-Secret' => (string) $link->secret(),
                'X-Terminal-Id' => 'front-kiosk-1',
            ],
        );

        $response->assertOk()->assertJson(['success' => true]);
    }

    private function createGymWithKioskPackage(array $features): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Kiosk relay package',
            'description' => 'Kiosk relay package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => $features,
            'limits' => [
                'kiosk_licenses' => 1,
            ],
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);
    }

    /**
     * @return array{current_count: int, max_capacity: int, capacity_percentage: float, active_members: array<int, mixed>}
     */
    private function occupancyPayload(): array
    {
        return [
            'current_count' => 1,
            'max_capacity' => 100,
            'capacity_percentage' => 1.0,
            'active_members' => [],
        ];
    }
}
