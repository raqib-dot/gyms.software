<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskRegistrationPhotoCollectionSettingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function registration_does_not_require_photo_when_collection_is_disabled(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'test-photo-setting',
            'name' => 'Photo setting package',
            'description' => 'Photo setting package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'fingerprint' => false,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'kiosk_settings' => [
                'registration_collect_photo' => false,
            ],
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 0,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'registration_collect_photo' => false,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $token = $link->token();
        $secret = (string) $link->secret();
        $this->assertNotEmpty($secret);

        $payload = [
            'first_name' => 'Jane',
            'last_name' => 'NoPhoto',
            'email' => 'jane.nophoto@example.com',
            'phone' => '+447700900000',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'John Doe',
            'emergency_contact_phone' => '+447700900001',
            'transactional_consent' => true,
            'marketing_consent' => false,
            'waiver_accepted' => true,
            'membership_plan_id' => $plan->id,
        ];

        $response = $this->postJson(
            "/api/kiosk/{$token}/register/member",
            $payload,
            ['X-Kiosk-Secret' => $secret]
        );

        $response->assertCreated();
        $response->assertJson([
            'success' => true,
        ]);

        $member = User::query()->where('email', $payload['email'])->firstOrFail();
        $this->assertNull($member->photo_path);
        $this->assertNull($member->photo_captured_at);
    }

    #[Test]
    public function member_registration_page_disables_photo_step_when_collection_is_disabled(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'test-photo-page-setting',
            'name' => 'Photo page setting package',
            'description' => 'Photo page setting package',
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
                'kiosk_signin_register_enabled' => true,
                'kiosk_register_enabled' => true,
                'fingerprint' => false,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 0,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'enabled' => true,
                'registration_collect_photo' => false,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $this->withHeaders([
            'X-Kiosk-Secret' => (string) $link->secret(),
        ])->get(route('kiosk.register', ['token' => (string) $link->token()]))
            ->assertOk()
            ->assertSee('"photo_capture_enabled":false', false);
    }
}
