<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Support\MemberQrPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A card number can be typed into the kiosk, and member numbers are printed
 * on cards and sequential, so an RFID sign-in does not prove who someone is.
 * The profile-photo step after it must still ask for the phone or email check.
 */
class KioskRfidPhotoCaptureVerificationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_typed_member_number_does_not_count_as_proof_of_identity(): void
    {
        Storage::fake('local');

        [, $member, $link] = $this->makeRfidScenario([
            'photo_path' => null,
            'phone' => '+447700900456',
            'email' => '',
            'member_number' => 'M-000123',
        ]);

        $headers = ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-rfid-photo-1'];

        $checkIn = $this->postJson('/api/kiosk/'.$link->token().'/check-in/rfid', ['card_id' => 'M-000123'], $headers);

        $checkIn->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('photo_capture_required', true)
            ->assertJsonPath('member.verification.identity_verified', false)
            ->assertJsonPath('member.verification.challenge.method', 'phone_last4')
            // The kiosk never needs the answer; sending it would hand it to whoever holds the tablet.
            ->assertJsonMissingPath('member.verification.challenge.expected_value');

        $checkInId = (int) $checkIn->json('check_in_id');

        // No phone digits: a stranger who only knows the number is refused.
        $this->postJson('/api/kiosk/'.$link->token().'/check-in/member-profile-photo', [
            'check_in_id' => $checkInId,
            'member_id' => $member->id,
            'email' => 'stranger@example.com',
            'photo_data' => 'data:image/jpeg;base64,'.base64_encode('stranger-face'),
        ], $headers)->assertStatus(422)->assertJsonPath('success', false);

        $member->refresh();
        $this->assertNull($member->photo_path);
        $this->assertSame('', (string) $member->email);

        // The real member knows their phone digits and can still add a photo.
        $this->postJson('/api/kiosk/'.$link->token().'/check-in/member-profile-photo', [
            'check_in_id' => $checkInId,
            'member_id' => $member->id,
            'phone_last4' => '0456',
            'email' => 'real.member@example.com',
            'photo_data' => 'data:image/jpeg;base64,'.base64_encode('member-face'),
        ], $headers)->assertOk()->assertJsonPath('success', true);

        $member->refresh();
        $this->assertNotNull($member->photo_path);
        $this->assertSame('real.member@example.com', $member->email);
    }

    #[Test]
    public function repeated_wrong_phone_digits_end_in_a_refusal_even_for_the_right_answer(): void
    {
        Storage::fake('local');

        [, $member, $link] = $this->makeRfidScenario([
            'photo_path' => null,
            'phone' => '+447700900456',
            'member_number' => 'M-000124',
        ]);

        $headers = ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-rfid-photo-2'];
        $checkInId = (int) $this->postJson('/api/kiosk/'.$link->token().'/check-in/rfid', ['card_id' => 'M-000124'], $headers)
            ->assertOk()
            ->json('check_in_id');

        // A stranger working through the 10,000 possible endings.
        foreach (['0000', '0001', '0002', '0003', '0004'] as $guess) {
            $this->postJson('/api/kiosk/'.$link->token().'/check-in/member-profile-photo', [
                'check_in_id' => $checkInId,
                'member_id' => $member->id,
                'phone_last4' => $guess,
                'photo_data' => 'data:image/jpeg;base64,'.base64_encode('stranger-face'),
            ], $headers)->assertStatus(422);
        }

        // Out of tries: even the right digits are turned away now, and the
        // member is sent to reception.
        $this->postJson('/api/kiosk/'.$link->token().'/check-in/member-profile-photo', [
            'check_in_id' => $checkInId,
            'member_id' => $member->id,
            'phone_last4' => '0456',
            'photo_data' => 'data:image/jpeg;base64,'.base64_encode('stranger-face'),
        ], $headers)->assertStatus(429)->assertJsonPath('success', false);

        $this->assertNull($member->fresh()->photo_path);
    }

    #[Test]
    public function the_email_hint_does_not_show_the_rest_of_the_address(): void
    {
        [, , $link] = $this->makeRfidScenario([
            'photo_path' => null,
            'first_name' => 'John',
            'phone' => null,
            'email' => 'john.smith@gmail.com',
            'member_number' => 'M-000125',
        ]);

        $headers = ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-rfid-photo-3'];
        $response = $this->postJson('/api/kiosk/'.$link->token().'/check-in/rfid', ['card_id' => 'M-000125'], $headers)
            ->assertOk()
            ->assertJsonPath('member.verification.challenge.method', 'email_chars');

        $masked = (string) $response->json('member.verification.challenge.masked_value');
        $this->assertStringEndsWith('@gmail.com', $masked);
        $this->assertStringNotContainsString('smith', $masked);
        $this->assertStringNotContainsString('smith', (string) $response->json('member.verification.email.masked_value'));
    }

    #[Test]
    public function a_card_carrying_the_signed_member_code_still_counts_as_proof(): void
    {
        Storage::fake('local');

        [$gym, $member, $link] = $this->makeRfidScenario([
            'photo_path' => null,
            'phone' => '+447700900456',
            'member_number' => 'M-000126',
        ]);

        $headers = ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-rfid-photo-4'];
        $card = MemberQrPayload::build((int) $member->id, (int) $gym->id);

        $checkIn = $this->postJson('/api/kiosk/'.$link->token().'/check-in/rfid', ['card_id' => $card], $headers)
            ->assertOk()
            ->assertJsonPath('member.verification.identity_verified', true)
            ->assertJsonPath('member.verification.challenge', null);

        // No phone digits needed: the signed code cannot be guessed.
        $this->postJson('/api/kiosk/'.$link->token().'/check-in/member-profile-photo', [
            'check_in_id' => (int) $checkIn->json('check_in_id'),
            'member_id' => $member->id,
            'photo_data' => 'data:image/jpeg;base64,'.base64_encode('member-face'),
        ], $headers)->assertOk()->assertJsonPath('success', true);

        $this->assertNotNull($member->fresh()->photo_path);
    }

    /**
     * @param  array<string, mixed>  $memberAttributes
     * @return array{Gym, User, KioskLink}
     */
    private function makeRfidScenario(array $memberAttributes): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Kiosk RFID package',
            'description' => 'Kiosk RFID package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_rfid' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['rfid'],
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

        $member = User::factory()->member()->create(array_merge([
            'gym_id' => $gym->id,
            'is_active' => true,
            'emergency_contact_name' => 'Jane Doe',
            'emergency_contact_phone' => '+447700900222',
        ], $memberAttributes));

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subDays(7)->toDateString(),
            'next_billing_date' => now()->addDays(21)->toDateString(),
            'check_ins_this_period' => 0,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        return [$gym, $member, $link];
    }
}
