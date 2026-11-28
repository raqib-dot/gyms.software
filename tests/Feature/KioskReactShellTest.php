<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskReactShellTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function kiosk_pages_render_react_shell_and_payload(): void
    {

        $gym = $this->createGymWithKioskPackage();

        $routes = [
            'check-in' => [KioskLink::TYPE_CHECK_IN, 'kiosk.index'],
            'check-out' => [KioskLink::TYPE_CHECK_OUT, 'kiosk.checkout'],
            'registration' => [KioskLink::TYPE_REGISTRATION, 'kiosk.registration'],
            'member-registration' => [KioskLink::TYPE_REGISTRATION, 'kiosk.register'],
            'guest-registration' => [KioskLink::TYPE_REGISTRATION, 'kiosk.register.guest'],
            'classes' => [KioskLink::TYPE_CLASSES, 'kiosk.classes'],
            'pos' => [KioskLink::TYPE_POS, 'kiosk.pos'],
        ];

        foreach ($routes as $screen => [$type, $routeName]) {
            $link = KioskLink::factory()->create([
                'gym_id' => $gym->id,
                'type' => $type,
                'settings' => [
                    'check_in_methods' => ['pin', 'qr_code', 'fingerprint'],
                ],
            ]);

            $response = $this->withHeaders([
                'X-Kiosk-Secret' => (string) $link->secret(),
            ])->get(route($routeName, ['token' => $link->token()]));

            $response->assertOk();
            $response->assertSee('id="kiosk-react-root"', false);
            $response->assertSee('data-kiosk-screen="'.$screen.'"', false);
            $response->assertSee('id="kiosk-react-payload"', false);
            $response->assertSee('"screen":"'.$screen.'"', false);
            $response->assertSee('"apiBase":"\/api\/kiosk\/'.$link->token().'"', false);
            $response->assertDontSee('vue.global.prod.js', false);
            $response->assertDontSee('<header class="kiosk-shell-header', false);
            $response->assertDontSee('<footer class="kiosk-shell-footer', false);
        }
    }

    #[Test]
    public function the_kiosk_shop_screen_is_told_the_gyms_currency(): void
    {
        // The shop screen priced everything in pounds whatever the gym traded
        // in, while the sale was recorded in the gym's own currency.
        $gym = $this->createGymWithKioskPackage();
        $gym->forceFill(['currency' => 'eur'])->save();

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
        ]);

        $this->withHeaders(['X-Kiosk-Secret' => (string) $link->secret()])
            ->get(route('kiosk.pos', ['token' => $link->token()]))
            ->assertOk()
            ->assertSee('"currency":"EUR"', false);
    }

    #[Test]
    public function feedback_route_renders_react_shell_with_checkout_return_url(): void
    {

        $gym = $this->createGymWithKioskPackage();
        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
        ]);

        $response = $this->withHeaders([
            'X-Kiosk-Secret' => (string) $link->secret(),
        ])->get(route('kiosk.feedback', ['token' => $link->token()]));

        $response->assertOk();
        $response->assertSee('data-kiosk-screen="feedback"', false);
        $response->assertSee('"screen":"feedback"', false);
        $response->assertSee('"checkout"', false);
    }

    #[Test]
    public function react_check_in_bundle_contains_static_kiosk_sign_in_surface_markers(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);
        $this->assertStringContainsString('kiosk-signin-shell', $source);
        $this->assertStringContainsString('kiosk-content', $source);
        $this->assertStringContainsString('kiosk-header-brand-name', $source);
        $this->assertStringContainsString('kiosk-grid', $source);
        $this->assertStringContainsString('kiosk-tile is-primary', $source);
        $this->assertStringContainsString('Fastest sign-in', $source);
        $this->assertStringContainsString('Member QR', $source);
        $this->assertStringContainsString('digit member PIN', $source);
        $this->assertStringContainsString('Sign up here', $source);
        $this->assertStringNotContainsString('Theme: Galaxy', $source);
        $this->assertStringNotContainsString('kiosk-galaxy-shell', $source);
    }

    #[Test]
    public function react_check_in_auto_submits_pin_after_final_digit(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);
        $this->assertStringContainsString('PIN_LENGTH = 5', $source);
        $this->assertStringContainsString("onSubmit={(nextPin) => submit('pin', { pin: nextPin })}", $source);
        $this->assertStringContainsString('The last digit is the sign-in', $source);
    }

    #[Test]
    public function react_check_in_uses_pin_overlay_for_galaxy_sign_in(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);
        $this->assertStringContainsString('const PinEntryOverlay', $source);
        $this->assertStringContainsString('data-kiosk-pin-overlay', $source);
        $this->assertStringContainsString('role="dialog"', $source);
        $this->assertStringContainsString("staticKioskMethodOrder: StaticKioskMethodId[] = ['fingerprint', 'qr_code', 'pin']", $source);
        $this->assertStringContainsString('onClick={() => openMethodOverlay(id)}', $source);
        $this->assertStringNotContainsString('Open PIN keypad', $source);
    }

    #[Test]
    public function react_check_in_uses_overlays_for_all_galaxy_sign_in_methods(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);
        $this->assertStringContainsString('const QrEntryOverlay', $source);
        $this->assertStringContainsString('const FingerprintEntryOverlay', $source);
        $this->assertStringContainsString('data-kiosk-qr-overlay', $source);
        $this->assertStringContainsString('data-kiosk-fingerprint-overlay', $source);
        $this->assertStringContainsString("label: 'Member QR'", $source);
        $this->assertStringContainsString("label: 'Fingerprint'", $source);
        $this->assertStringContainsString('onClick={() => openMethodOverlay(id)}', $source);
        $this->assertStringContainsString('createPortal(children, document.body)', $source);
        $this->assertStringNotContainsString('Scan your QR code', $source);
    }

    #[Test]
    public function react_qr_overlay_opens_tablet_camera_preview_and_auto_scans_when_supported(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);
        $this->assertStringContainsString('data-kiosk-qr-camera-preview', $source);
        $this->assertStringContainsString('navigator.mediaDevices.getUserMedia', $source);
        // Scanner, photo steps and the silent check-in capture share one
        // camera, pointed at whoever is standing at the kiosk.
        $this->assertStringContainsString("facingMode: { ideal: 'user' }", $source);
        $this->assertStringContainsString('kioskCamera.show(videoRef.current)', $source);
        $this->assertStringContainsString('BarcodeDetector', $source);
        $this->assertStringContainsString('track.stop()', $source);
        $this->assertStringContainsString('onDetected(rawValue)', $source);
        // A camera-detected code is tagged as a scan: normalizeQrEntryMode
        // persists it into failed-attempt audit context, which was permanently
        // 'manual' and so could not tell a mis-scan from a mistyped code.
        $this->assertStringContainsString('submit(\'qr_code\', { qrCode: code, qrEntryMode: \'scanner\' })', $source);
    }

    #[Test]
    public function react_check_in_success_shows_member_identity_like_legacy_kiosk(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);
        $this->assertStringContainsString('const CheckInSuccessOverlay', $source);
        $this->assertStringContainsString('data-kiosk-success-screen', $source);
        $this->assertStringContainsString('data-member-identity-card', $source);
        $this->assertStringContainsString('Welcome back!', $source);
        $this->assertStringContainsString('member.photo_url', $source);
        $this->assertStringContainsString('visit_count', $source);
        $this->assertStringContainsString('upcoming_class', $source);
        $this->assertStringContainsString('Redirecting in', $source);
        $this->assertStringContainsString('showCheckInSuccess(data)', $source);
        $this->assertStringContainsString('OverlayPortal', $source);
    }

    private function createGymWithKioskPackage(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'kiosk-react-'.strtolower(Str::random(8)),
            'name' => 'Kiosk React package',
            'description' => 'Kiosk React package',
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
                'fingerprint' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signout_enabled' => true,
                'kiosk_register_enabled' => true,
                'kiosk_pos_enabled' => true,
                'classes' => true,
                'classes_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 8,
                'kiosk_pos_licenses' => 1,
            ],
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'allow_guest_checkin' => true,
                'require_waiver' => true,
                'show_feedback_prompt' => true,
                'check_in_methods' => ['pin', 'qr_code', 'fingerprint'],
            ],
        ]);
    }
}
