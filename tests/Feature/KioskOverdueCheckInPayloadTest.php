<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Exceptions\CheckInException;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\CheckInService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class KioskOverdueCheckInPayloadTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function overdue_check_in_failures_return_renewal_payload_for_pin_and_fingerprint(): void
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
                'kiosk_signin_register_plus_enabled' => true,
                'fingerprint' => true,
                'epos' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 49.99,
            'currency' => 'GBP',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'auto_renew' => true,
            'next_billing_date' => now()->subDay()->toDateString(),
        ]);

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'plus_enabled' => true,
                'check_in_methods' => ['pin', 'fingerprint'],
            ],
        ]);

        $token = $checkInLink->token();
        $secret = (string) $checkInLink->secret();
        $this->assertNotEmpty($secret);

        $checkInService = Mockery::mock(CheckInService::class);
        $checkInService->shouldReceive('checkInByPin')
            ->once()
            ->andThrow(CheckInException::membershipInvalid('membership_overdue', $member->id));

        $checkInService->shouldReceive('checkInByFingerprint')
            ->once()
            ->andThrow(CheckInException::membershipInvalid('membership_overdue', $member->id));

        $this->app->instance(CheckInService::class, $checkInService);

        $pinResponse = $this->postJson(
            "/api/kiosk/{$token}/check-in/pin",
            ['pin' => '12345'],
            ['X-Kiosk-Secret' => $secret, 'X-Terminal-Id' => 'kiosk-1']
        );

        $pinResponse->assertStatus(400);
        $pinResponse->assertJson([
            'success' => false,
            'failure_reason' => 'membership_overdue',
            'requires_renewal' => true,
            'member' => [
                'id' => $member->id,
            ],
            'renewal' => [
                'membership' => [
                    'id' => $membership->id,
                ],
            ],
        ]);

        $this->assertNull($pinResponse->json('renewal.kiosk_pos_url'));

        $template = base64_encode(str_repeat('A', 200));
        $fingerprintResponse = $this->postJson(
            "/api/kiosk/{$token}/check-in/fingerprint",
            ['fingerprint_data' => $template],
            ['X-Kiosk-Secret' => $secret, 'X-Terminal-Id' => 'kiosk-1']
        );

        $fingerprintResponse->assertStatus(400);
        $fingerprintResponse->assertJson([
            'success' => false,
            'failure_reason' => 'membership_overdue',
            'requires_renewal' => true,
            'member' => [
                'id' => $member->id,
            ],
            'renewal' => [
                'membership' => [
                    'id' => $membership->id,
                ],
            ],
        ]);
    }

    #[Test]
    public function a_pay_at_gym_renewal_sends_no_message_so_the_kiosk_asks_for_a_plan(): void
    {
        // The kiosk says "You do not have valid membership. Please select a
        // plan and pay." The server used to send "Your month is up" here, and
        // the panel showed that instead, whatever plan was on screen.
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
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 30,
            'currency' => 'GBP',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'auto_renew' => false,
            // A membership paid at the gym falls due on its end date.
            'end_date' => now()->subDay()->toDateString(),
        ]);

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin'],
            ],
        ]);

        $checkInService = Mockery::mock(CheckInService::class);
        $checkInService->shouldReceive('checkInByPin')
            ->once()
            ->andThrow(CheckInException::membershipInvalid('membership_overdue', $member->id));
        $this->app->instance(CheckInService::class, $checkInService);

        $response = $this->postJson(
            "/api/kiosk/{$checkInLink->token()}/check-in/pin",
            ['pin' => '12345'],
            ['X-Kiosk-Secret' => (string) $checkInLink->secret(), 'X-Terminal-Id' => 'kiosk-1']
        );

        $response->assertStatus(400)
            ->assertJsonPath('requires_renewal', true)
            ->assertJsonPath('renewal.membership.id', $membership->id)
            ->assertJsonPath('renewal.membership.renewal_mode', Membership::RENEWAL_MODE_AT_GYM)
            ->assertJsonPath('renewal.payment_failed', false)
            ->assertJsonPath('renewal.message', null);
    }
}
