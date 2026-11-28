<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Exceptions\BiometricException;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\MembershipPlan;
use App\Services\BiometricService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class KioskMemberRegistrationPhotoPersistenceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_does_not_persist_member_photo_if_registration_fails_partway_through(): void
    {
        Storage::fake('local');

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
                // Needed for kiosk token routes.
                'kiosk' => true,
                // Enable so the controller will attempt enrollment and hit our mocked failure.
                'fingerprint' => true,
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
            // Free plan so MembershipService doesn't attempt direct-debit setup.
            'price' => 0,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'plus_enabled' => true,
                'check_in_methods' => ['fingerprint'],
                'registration_collect_fingerprint' => true,
            ],
        ]);

        $token = $link->token();
        $secret = (string) $link->secret();
        $this->assertNotEmpty($secret);

        $template = base64_encode(str_repeat('A', 200));

        $biometric = Mockery::mock(BiometricService::class);
        $biometric->shouldReceive('chooseEnrollmentTemplate')
            ->once()
            ->andReturn($template);
        $biometric->shouldReceive('enrollFingerprint')
            ->once()
            ->andThrow(BiometricException::apiError('Biometric enrollment failed', 503));

        $this->app->instance(BiometricService::class, $biometric);

        $payload = [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane.doe@example.com',
            'phone' => '+447700900000',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'John Doe',
            'emergency_contact_phone' => '+447700900001',
            'transactional_consent' => true,
            'marketing_consent' => false,
            'waiver_accepted' => true,
            'membership_plan_id' => $plan->id,
            'fingerprint_data' => [$template],
            'photo_data' => 'data:image/jpeg;base64,' . base64_encode('fake-image-bytes'),
        ];

        $resp = $this->postJson("/api/kiosk/{$token}/register/member", $payload, ['X-Kiosk-Secret' => $secret]);

        $resp->assertStatus(503);
        $resp->assertJson([
            'success' => false,
        ]);

        // The controller should delete any stored photo if registration fails.
        $this->assertSame([], Storage::disk('local')->allFiles('member-photos/' . $gym->id));
    }
}
