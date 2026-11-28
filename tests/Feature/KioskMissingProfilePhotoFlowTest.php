<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\MemberCsvService;
use App\Support\MemberQrPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskMissingProfilePhotoFlowTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function successful_sign_in_flags_missing_or_invalid_member_photo_for_capture(): void
    {
        Storage::fake('local');

        [, $member, $link, $qrPayload] = $this->makeQrCheckInScenario([
            'photo_path' => MemberCsvService::REQUEST_ON_NEXT_SIGNON_TOKEN,
            'phone' => '+447700900123',
            'email' => 'member.one@example.com',
        ]);

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/qr',
            ['qr_code' => $qrPayload],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-photo-required-1']
        );

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('photo_capture_required', true)
            ->assertJsonPath('member.id', $member->id)
            ->assertJsonPath('member.photo_url', null)
            // Scanning their QR code proved who they are: no phone/email challenge,
            // and with phone + email on file nothing else is asked for.
            ->assertJsonPath('member.verification.identity_verified', true)
            ->assertJsonPath('member.verification.challenge', null)
            ->assertJsonPath('member.verification.phone.mode', 'known')
            ->assertJsonPath('member.verification.email.mode', 'known')
            ->assertJsonPath('member.missing_required_fields', []);
    }

    #[Test]
    public function successful_sign_in_does_not_require_photo_capture_when_member_has_valid_photo_file(): void
    {
        Storage::fake('local');

        $photoPath = 'member-photos/999/photo_valid.jpg';
        Storage::disk('local')->put($photoPath, 'valid-photo-bytes');

        [$gym, $member, $link, $qrPayload] = $this->makeQrCheckInScenario([
            'photo_path' => $photoPath,
            'phone' => '+447700900321',
        ]);

        // Ensure the test photo path aligns with the member's gym path convention.
        $member->update([
            'photo_path' => 'member-photos/' . $gym->id . '/photo_valid.jpg',
        ]);
        Storage::disk('local')->put('member-photos/' . $gym->id . '/photo_valid.jpg', 'valid-photo-bytes');

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/qr',
            ['qr_code' => $qrPayload],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-photo-required-2']
        );

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('photo_capture_required', false)
            ->assertJsonPath('member.id', $member->id);

        $this->assertNotNull($response->json('member.photo_url'));
    }

    #[Test]
    public function kiosk_can_capture_member_photo_and_confirm_phone_after_successful_sign_in(): void
    {
        Storage::fake('local');

        [, $member, $link, $qrPayload] = $this->makeQrCheckInScenario([
            'photo_path' => null,
            'phone' => null,
            'email' => 'verify.addphone@example.com',
        ]);

        $checkInResponse = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/qr',
            ['qr_code' => $qrPayload],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-photo-required-3']
        );

        $checkInResponse->assertOk()
            ->assertJsonPath('success', true)
            // Only the genuinely missing detail is requested — no email challenge.
            ->assertJsonPath('member.verification.challenge', null)
            ->assertJsonPath('member.verification.phone.mode', 'add')
            ->assertJsonPath('member.verification.email.mode', 'known')
            ->assertJsonPath('member.missing_required_fields.0.key', 'phone')
            ->assertJsonCount(1, 'member.missing_required_fields');
        $checkInId = (int) $checkInResponse->json('check_in_id');
        $this->assertGreaterThan(0, $checkInId);

        $newPhone = '+447700900999';
        $photoPayload = 'data:image/jpeg;base64,' . base64_encode('new-profile-photo');

        $captureResponse = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/member-profile-photo',
            [
                'check_in_id' => $checkInId,
                'member_id' => $member->id,
                'phone' => $newPhone,
                'photo_data' => $photoPayload,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-photo-required-3']
        );

        $captureResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('member.id', $member->id)
            ->assertJsonPath('member.verification.challenge', null)
            ->assertJsonPath('member.verification.phone.mode', 'known')
            ->assertJsonPath('member.missing_required_fields', []);

        $member->refresh();

        $this->assertSame($newPhone, $member->phone);
        $this->assertSame('verify.addphone@example.com', $member->email);
        $this->assertNotNull($member->photo_path);
        $this->assertNotSame(MemberCsvService::REQUEST_ON_NEXT_SIGNON_TOKEN, $member->photo_path);
        Storage::disk('local')->assertExists((string) $member->photo_path);
    }

    #[Test]
    public function kiosk_captures_the_photo_alone_when_a_signed_in_member_only_lacks_a_photo(): void
    {
        Storage::fake('local');

        [, $member, $link, $qrPayload] = $this->makeQrCheckInScenario([
            'photo_path' => null,
            'phone' => '+447700900777',
            'email' => 'last4.member@example.com',
        ]);

        $checkInResponse = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/qr',
            ['qr_code' => $qrPayload],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-photo-required-4']
        );

        $checkInResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('member.verification.challenge', null)
            ->assertJsonPath('member.missing_required_fields', []);

        $checkInId = (int) $checkInResponse->json('check_in_id');
        $this->assertGreaterThan(0, $checkInId);

        // Just the photo: no phone digits, no email letters.
        $captureResponse = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/member-profile-photo',
            [
                'check_in_id' => $checkInId,
                'member_id' => $member->id,
                'photo_data' => 'data:image/jpeg;base64,' . base64_encode('photo-only'),
            ],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-photo-required-4']
        );

        $captureResponse->assertOk()->assertJsonPath('success', true);

        $member->refresh();
        $this->assertSame('+447700900777', $member->phone);
        $this->assertSame('last4.member@example.com', $member->email);
        $this->assertNotNull($member->photo_path);
    }

    #[Test]
    public function photo_capture_after_a_check_in_that_did_not_authenticate_the_member_still_needs_the_phone_challenge(): void
    {
        Storage::fake('local');

        [$gym, $member, $link] = $this->makeQrCheckInScenario([
            'photo_path' => null,
            'phone' => '+447700900222',
            'email' => 'verify.member@example.com',
        ]);

        // A staff/manual check-in: the member did not prove who they are at the kiosk.
        $checkIn = CheckIn::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_method' => 'manual',
            'status' => 'success',
            'is_valid' => true,
            'validation_status' => 'valid',
        ]);

        $wrong = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/member-profile-photo',
            [
                'check_in_id' => $checkIn->id,
                'member_id' => $member->id,
                'phone_last4' => '9999',
                'photo_data' => 'data:image/jpeg;base64,' . base64_encode('photo-fail-last4'),
            ],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-photo-required-5']
        );
        $wrong->assertStatus(422)->assertJsonPath('success', false);

        $right = $this->postJson(
            '/api/kiosk/' . $link->token() . '/check-in/member-profile-photo',
            [
                'check_in_id' => $checkIn->id,
                'member_id' => $member->id,
                'phone_last4' => '0222',
                'photo_data' => 'data:image/jpeg;base64,' . base64_encode('photo-ok-last4'),
            ],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-photo-required-5']
        );
        $right->assertOk()->assertJsonPath('success', true);
    }

    /**
     * @param  array<string, mixed>  $memberAttributes
     * @return array{Gym, User, KioskLink, string}
     */
    private function makeQrCheckInScenario(array $memberAttributes = []): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(Str::random(8)),
            'name' => 'Kiosk photo capture package',
            'description' => 'Kiosk photo capture package',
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

        $member = User::factory()->member()->create(array_merge([
            'gym_id' => $gym->id,
            'is_active' => true,
            'phone' => '+447700900111',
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

        $qrPayload = MemberQrPayload::build(
            memberId: (int) $member->id,
            gymId: (int) $gym->id,
        );

        return [$gym, $member, $link, $qrPayload];
    }
}
