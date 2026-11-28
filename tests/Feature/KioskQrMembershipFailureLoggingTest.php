<?php

namespace Tests\Feature;

use App\Exceptions\CheckInException;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\User;
use App\Services\CheckInService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskQrMembershipFailureLoggingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function qr_membership_failures_keep_member_identity_in_response_and_failed_check_in_log(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-test-qr',
            'name' => 'QR package',
            'description' => 'QR package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_qr_code' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['qr_code'],
            ],
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'first_name' => 'Nadia',
            'last_name' => 'Iqbal',
            'is_active' => true,
        ]);

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'check_in_methods' => ['qr_code'],
            ],
        ]);

        $checkInService = Mockery::mock(CheckInService::class);
        $checkInService->shouldReceive('checkInByQrCode')
            ->once()
            ->andThrow(CheckInException::membershipInvalid('no_membership', $member->id));
        $this->app->instance(CheckInService::class, $checkInService);

        $response = $this->postJson(
            '/api/kiosk/' . $checkInLink->token() . '/check-in/qr',
            ['qr_code' => base64_encode('placeholder')],
            ['X-Kiosk-Secret' => (string) $checkInLink->secret(), 'X-Terminal-Id' => 'kiosk-qr-1']
        );

        $response->assertStatus(400);
        $response->assertJson([
            'success' => false,
            'failure_reason' => 'no_membership',
            'member' => [
                'id' => $member->id,
            ],
        ]);

        $checkInId = (int) $response->json('check_in_id');
        $this->assertGreaterThan(0, $checkInId);

        $checkIn = CheckIn::query()->findOrFail($checkInId);
        $this->assertSame('failed', $checkIn->status);
        $this->assertSame('qr_code', $checkIn->check_in_method);
        $this->assertSame('no_membership', $checkIn->failure_reason);
        $this->assertSame($member->id, $checkIn->user_id);
        $this->assertFalse((bool) $checkIn->is_guest);
    }

    #[Test]
    public function invalid_manual_qr_attempt_resolves_member_identity_and_stores_attempt_context(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-test-qr-manual',
            'name' => 'QR package manual',
            'description' => 'QR package manual',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_qr_code' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['qr_code'],
            ],
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'first_name' => 'Ayesha',
            'last_name' => 'Khan',
            'member_number' => 'MANUAL-001',
            'is_active' => true,
        ]);

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'check_in_methods' => ['qr_code'],
            ],
        ]);

        $checkInService = Mockery::mock(CheckInService::class);
        $checkInService->shouldReceive('checkInByQrCode')
            ->once()
            ->andThrow(CheckInException::invalidQrCode());
        $this->app->instance(CheckInService::class, $checkInService);

        $response = $this->postJson(
            '/api/kiosk/' . $checkInLink->token() . '/check-in/qr',
            [
                'qr_code' => 'MANUAL-001',
                'qr_entry_mode' => 'manual',
            ],
            ['X-Kiosk-Secret' => (string) $checkInLink->secret(), 'X-Terminal-Id' => 'kiosk-qr-2']
        );

        $response->assertStatus(401);
        $response->assertJson([
            'success' => false,
            'failure_reason' => 'invalid_qr_code',
            'member' => [
                'id' => $member->id,
            ],
        ]);

        $checkInId = (int) $response->json('check_in_id');
        $this->assertGreaterThan(0, $checkInId);

        $checkIn = CheckIn::query()->findOrFail($checkInId);
        $this->assertSame('failed', $checkIn->status);
        $this->assertSame('qr_code', $checkIn->check_in_method);
        $this->assertSame('invalid_qr_code', $checkIn->failure_reason);
        $this->assertSame($member->id, $checkIn->user_id);

        $context = json_decode((string) $checkIn->guest_reason_for_visit, true);
        $this->assertIsArray($context);
        $this->assertSame('MANUAL-001', $context['qr_code'] ?? null);
        $this->assertSame('manual', $context['entry_mode'] ?? null);
    }
}
