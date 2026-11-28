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

class KioskRegistrationFingerprintCollectionSettingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function registration_does_not_require_fingerprint_when_collection_is_disabled(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'test-fingerprint-setting',
            'name' => 'Fingerprint setting package',
            'description' => 'Fingerprint setting package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'fingerprint' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'kiosk_settings' => [
                'registration_collect_fingerprint' => false,
                'registration_fingerprint_precheck' => false,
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
                'plus_enabled' => true,
                'check_in_methods' => ['fingerprint'],
                'registration_collect_fingerprint' => false,
                'registration_fingerprint_precheck' => false,
            ],
        ]);

        $token = $link->token();
        $secret = (string) $link->secret();
        $this->assertNotEmpty($secret);

        $payload = [
            'first_name' => 'Jane',
            'last_name' => 'NoFingerprint',
            'email' => 'jane.nofingerprint@example.com',
            'phone' => '+447700900000',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'John Doe',
            'emergency_contact_phone' => '+447700900001',
            'transactional_consent' => true,
            'marketing_consent' => false,
            'waiver_accepted' => true,
            'membership_plan_id' => $plan->id,
            'photo_data' => 'data:image/jpeg;base64,'.base64_encode('fake-image-bytes'),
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
        $this->assertFalse((bool) $member->has_biometric_enrolled);
        $this->assertNull($member->biometric_template);
    }

    #[Test]
    public function registration_stops_asking_for_a_fingerprint_when_the_gym_turns_the_method_off(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'test-fingerprint-method-off',
            'name' => 'Fingerprint method package',
            'description' => 'Fingerprint method package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'fingerprint' => true,
            ],
            'limits' => [],
        ]);

        // The package still sells fingerprint and collection is left on; the gym
        // has simply stopped offering fingerprint as a way to sign in.
        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'kiosk_settings' => [
                'check_in_methods' => ['pin', 'qr_code'],
                'registration_collect_fingerprint' => true,
                'registration_fingerprint_precheck' => true,
            ],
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
            'settings' => ['plus_enabled' => true],
        ]);

        $response = $this->withHeaders([
            'X-Kiosk-Secret' => (string) $link->secret(),
        ])->get('/kiosk/'.$link->token().'/register');

        $response->assertOk();

        $flags = $response->viewData('kioskReactPayload')['data']['registrationFlowFlags'] ?? [];

        $this->assertFalse($flags['fingerprint_collection_enabled']);
        $this->assertFalse($flags['duplicate_precheck_enabled']);
    }

    /** Pull out the fingerprint-collection checkbox so we can see how it renders. */
    private function fingerprintCollectionToggle(string $html): string
    {
        $needle = 'type="checkbox" name="registration_collect_fingerprint"';
        $start = strpos($html, $needle);
        $this->assertNotFalse($start, 'The fingerprint collection toggle is missing.');

        return substr($html, $start, 200);
    }

    private function packageSellingFingerprint(string $code): GymPackage
    {
        return GymPackage::query()->create([
            'code' => $code,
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
                'fingerprint' => true,
            ],
            'limits' => [],
        ]);
    }

    #[Test]
    public function kiosk_settings_grey_out_fingerprint_collection_when_fingerprint_is_not_a_check_in_method(): void
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->packageSellingFingerprint('test-fp-greyed')->id,
        ]);

        $html = view('settings.kiosk', [
            'gym' => $gym,
            'kioskSettings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
                'registration_collect_fingerprint' => true,
            ],
        ])->render();

        $this->assertStringContainsString('disabled', $this->fingerprintCollectionToggle($html));
        $this->assertStringContainsString('Switch fingerprint on under Check-in Methods', $html);

        // A disabled checkbox posts nothing, so the hidden field has to carry the
        // stored choice through — saving the page must not quietly clear it.
        $this->assertStringContainsString(
            '<input type="hidden" name="registration_collect_fingerprint" value="1">',
            $html
        );
    }

    #[Test]
    public function kiosk_settings_leave_fingerprint_collection_alone_when_fingerprint_is_a_check_in_method(): void
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => $this->packageSellingFingerprint('test-fp-live')->id,
        ]);

        $html = view('settings.kiosk', [
            'gym' => $gym,
            'kioskSettings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code', 'fingerprint'],
                'registration_collect_fingerprint' => true,
            ],
        ])->render();

        $this->assertStringNotContainsString('disabled', $this->fingerprintCollectionToggle($html));
        $this->assertStringNotContainsString('Switch fingerprint on under Check-in Methods', $html);
    }
}
