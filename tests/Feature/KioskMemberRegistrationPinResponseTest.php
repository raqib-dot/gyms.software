<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Mail\KioskRegistrationEmailConfirmationMail;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class KioskMemberRegistrationPinResponseTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function kiosk_member_registration_keeps_pin_private_and_stores_it_for_email_delivery(): void
    {
        Mail::fake();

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
                'kiosk_register_enabled' => true,
                // Disable so controller does not require/enroll fingerprint during this test.
                'fingerprint' => false,
            ],
            'limits' => [
                'non_pos_kiosk_licenses' => 1,
                'kiosk_register_licenses' => 1,
            ],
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
        ]);

        $token = $link->token();
        $secret = (string) $link->secret();
        $this->assertNotEmpty($secret);

        $payload = [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane.doe@example.com',
            'phone' => '+447700900000',
            'date_of_birth' => '1990-01-01',
            'address_line_1' => '1 Kiosk Street',
            'address_line_2' => 'Suite 4',
            'city' => 'London',
            'county' => 'Greater London',
            'postcode' => 'SW1A 1AA',
            'country' => 'United Kingdom',
            'emergency_contact_name' => 'John Doe',
            'emergency_contact_phone' => '+447700900001',
            'transactional_consent' => true,
            'marketing_consent' => false,
            'waiver_accepted' => true,
            'membership_plan_id' => $plan->id,
            'photo_data' => 'data:image/jpeg;base64,' . base64_encode('fake-image-bytes'),
        ];

        $resp = $this->postJson("/api/kiosk/{$token}/register/member", $payload, ['X-Kiosk-Secret' => $secret]);

        $resp->assertCreated();
        $resp->assertJson([
            'success' => true,
            'pin_delivery' => [
                'method' => 'email_confirmation',
                'status' => 'confirmation_required',
            ],
        ]);
        $resp->assertJsonMissingPath('pin');

        $user = User::query()->where('email', 'jane.doe@example.com')->firstOrFail();
        $this->assertMatchesRegularExpression('/^\\d{5}$/', (string) $user->revealed_pin);
        Mail::assertSent(KioskRegistrationEmailConfirmationMail::class, function (KioskRegistrationEmailConfirmationMail $mail) use ($user): bool {
            return $mail->member->is($user)
                && $mail->hasTo($user->email);
        });
        $this->assertSame('1 Kiosk Street', $user->address_line_1);
        $this->assertSame('Suite 4', $user->address_line_2);
        $this->assertSame('London', $user->city);
        $this->assertSame('Greater London', $user->county);
        $this->assertSame('SW1A 1AA', $user->postcode);
        $this->assertSame('United Kingdom', $user->country);
    }

    #[Test]
    public function existing_member_without_active_membership_gets_recovery_payload_instead_of_duplicate_registration(): void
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
                'kiosk_register_enabled' => true,
                'fingerprint' => false,
            ],
            'limits' => [
                'non_pos_kiosk_licenses' => 1,
                'kiosk_register_licenses' => 1,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 0,
        ]);

        $existingMember = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'email' => 'jane.doe@example.com',
            'first_name' => 'Jane',
            'last_name' => 'Doe',
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $token = $link->token();
        $secret = (string) $link->secret();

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
            'photo_data' => 'data:image/jpeg;base64,' . base64_encode('fake-image-bytes'),
        ];

        $resp = $this->postJson("/api/kiosk/{$token}/register/member", $payload, ['X-Kiosk-Secret' => $secret]);

        $resp->assertUnprocessable();
        $resp->assertJson([
            'success' => false,
            'can_register' => false,
            'existing_member' => true,
            'requires_renewal' => false,
            'renewal' => null,
        ]);
        // A typed email proves nothing about who is at the screen, so the
        // reply does not say whose account it is.
        $resp->assertJsonMissingPath('existing_member_id');
        $resp->assertJsonMissingPath('member');

        $this->assertSame($this->app['url']->to(route('kiosk.index', ['token' => $token], false)), $resp->json('sign_in_url'));
        $this->assertSame(1, User::query()->where('gym_id', $gym->id)->where('email', 'jane.doe@example.com')->count());
    }
}
