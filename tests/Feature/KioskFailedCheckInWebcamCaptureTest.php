<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Terminal;
use App\Models\WebcamCapture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskFailedCheckInWebcamCaptureTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function failed_pin_attempt_returns_check_in_id_and_allows_webcam_capture_attachment(): void
    {
        Storage::fake('local');

        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Kiosk PIN package',
            'description' => 'Kiosk PIN package',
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
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $token = $link->token();
        $secret = (string) $link->secret();
        $this->assertNotEmpty($secret);

        // Intentionally use an invalid PIN so we hit the failure path.
        $resp = $this->postJson(
            "/api/kiosk/{$token}/check-in/pin",
            ['pin' => '00000'],
            ['X-Terminal-Id' => 'kiosk-1', 'X-Kiosk-Secret' => $secret]
        );

        $resp->assertStatus(400);
        $resp->assertJson([
            'success' => false,
        ]);

        $checkInId = $resp->json('check_in_id');
        $this->assertNotEmpty($checkInId);

        /** @var CheckIn|null $checkIn */
        $checkIn = CheckIn::query()->find($checkInId);
        $this->assertNotNull($checkIn);
        $this->assertSame('failed', $checkIn->status);

        $capturePayload = 'data:image/jpeg;base64,'.base64_encode('fake-image-bytes');

        // Attach a webcam capture to the failed check-in.
        $resp2 = $this->postJson(
            "/api/kiosk/{$token}/check-in/{$checkInId}/webcam-capture",
            ['webcam_capture' => $capturePayload],
            ['X-Terminal-Id' => 'kiosk-1', 'X-Kiosk-Secret' => $secret]
        );

        $resp2->assertOk();
        $resp2->assertJson([
            'success' => true,
        ]);

        $checkIn->refresh();
        $this->assertNotNull($checkIn->webcam_capture_id);

        /** @var WebcamCapture|null $capture */
        $capture = WebcamCapture::query()->find($checkIn->webcam_capture_id);
        $this->assertNotNull($capture);
        $this->assertSame($gym->id, (int) $capture->gym_id);
        $this->assertSame('failed_pin', $capture->reason);
    }

    #[Test]
    public function a_tablet_named_with_a_number_still_saves_its_check_in_photo(): void
    {
        Storage::fake('local');

        [$gym, $token, $secret] = $this->kioskForNewGym();

        // The tablet's name is free text typed in the kiosk app. No terminals
        // row has this id.
        $capture = $this->photographFailedPinAttempt($token, $secret, '987654');

        $this->assertSame($gym->id, (int) $capture->gym_id);
        $this->assertNull($capture->terminal_id);
    }

    #[Test]
    public function a_tablet_named_with_a_number_is_not_linked_to_the_terminal_with_that_id(): void
    {
        Storage::fake('local');

        $otherGym = Gym::factory()->create();
        $otherTurnstile = Terminal::query()->create([
            'gym_id' => $otherGym->id,
            'name' => 'Other gym turnstile',
            'device_type' => 'turnstile_controller',
            'status' => 'online',
        ]);

        [$gym, $token, $secret] = $this->kioskForNewGym();

        $capture = $this->photographFailedPinAttempt($token, $secret, (string) $otherTurnstile->id);

        $this->assertSame($gym->id, (int) $capture->gym_id);
        $this->assertNull($capture->terminal_id);
    }

    /**
     * @return array{0: Gym, 1: string, 2: string}
     */
    private function kioskForNewGym(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Kiosk PIN package',
            'description' => 'Kiosk PIN package',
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
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        return [$gym, $link->token(), (string) $link->secret()];
    }

    private function photographFailedPinAttempt(string $token, string $secret, string $terminalName): WebcamCapture
    {
        $headers = ['X-Terminal-Id' => $terminalName, 'X-Kiosk-Secret' => $secret];

        $checkInId = $this->postJson("/api/kiosk/{$token}/check-in/pin", ['pin' => '00000'], $headers)
            ->assertStatus(400)
            ->json('check_in_id');
        $this->assertNotEmpty($checkInId);

        $this->postJson(
            "/api/kiosk/{$token}/check-in/{$checkInId}/webcam-capture",
            ['webcam_capture' => 'data:image/jpeg;base64,'.base64_encode('fake-image-bytes')],
            $headers
        )->assertOk()->assertJson(['success' => true]);

        $capture = WebcamCapture::query()->find(CheckIn::query()->find($checkInId)?->webcam_capture_id);
        $this->assertNotNull($capture);

        return $capture;
    }
}
