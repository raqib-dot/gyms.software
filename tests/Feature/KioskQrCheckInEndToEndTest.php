<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Support\MemberQrPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskQrCheckInEndToEndTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function valid_qr_can_check_member_in_and_out_end_to_end(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(Str::random(8)),
            'name' => 'QR e2e package',
            'description' => 'QR e2e package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_qr_code' => true,
                'fingerprint' => false,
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

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'has_24_7_access' => true,
            'visit_limit_per_period' => null,
            'max_access_per_day' => null,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
        ]);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => now()->subDays(5)->toDateString(),
            'next_billing_date' => now()->addDays(10)->toDateString(),
            'check_ins_this_period' => 0,
        ]);

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $checkOutLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
        ]);

        $qrPayload = MemberQrPayload::build(
            memberId: (int) $member->id,
            gymId: (int) $gym->id,
        );

        $checkInResponse = $this->postJson(
            '/api/kiosk/' . $checkInLink->token() . '/check-in/qr',
            ['qr_code' => $qrPayload],
            ['X-Kiosk-Secret' => (string) $checkInLink->secret(), 'X-Terminal-Id' => 'kiosk-1']
        );

        $checkInResponse->assertOk();
        $checkInResponse->assertJson([
            'success' => true,
            'member' => [
                'id' => $member->id,
            ],
        ]);

        $checkInId = (int) $checkInResponse->json('check_in_id');
        $this->assertGreaterThan(0, $checkInId);

        $checkOutResponse = $this->postJson(
            '/api/kiosk/' . $checkOutLink->token() . '/check-out/qr',
            ['qr_code' => $qrPayload],
            ['X-Kiosk-Secret' => (string) $checkOutLink->secret(), 'X-Terminal-Id' => 'kiosk-1']
        );

        $checkOutResponse->assertOk();
        $checkOutResponse->assertJson([
            'success' => true,
            'member' => [
                'id' => $member->id,
            ],
        ]);

        $this->assertSame($checkInId, (int) $checkOutResponse->json('check_in.id'));

        $checkIn = CheckIn::query()->findOrFail($checkInId);
        $this->assertNotNull($checkIn->checked_out_at);
    }
}
