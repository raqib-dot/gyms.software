<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskReactMemberRegistrationMockupTest extends TestCase
{
    #[Test]
    public function react_check_in_uses_static_kiosk_sign_in_grid_markers(): void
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
    public function react_kiosk_stage_fills_the_viewport_and_scrolls_a_taller_form(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/kiosk.blade.php'));
        $partial = file_get_contents(resource_path('views/kiosk/partials/react-shell.blade.php'));

        $this->assertIsString($layout);
        $this->assertIsString($partial);
        $this->assertStringContainsString('kiosk-react-body', $layout);
        $this->assertStringContainsString('class="kiosk-react-main flex-1 w-full min-h-0 overflow-hidden"', $layout);
        $this->assertStringContainsString('class="kiosk-react-wrapper h-full w-full"', $layout);

        // html and body are pinned, so the stage is the kiosk's scroll
        // container — without it a registration form runs off the bottom of the
        // screen with no way to reach the rest of it, and the on-screen
        // keyboard has nowhere to reserve its height.
        $this->assertStringContainsString('class="kiosk-react-stage h-full w-full overflow-y-auto overflow-x-hidden"', $partial);
    }

    #[Test]
    public function react_kiosk_payload_is_shared_with_the_parent_layout(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/KioskController.php'));
        $layout = file_get_contents(resource_path('views/layouts/kiosk.blade.php'));

        $this->assertIsString($controller);
        $this->assertIsString($layout);
        $this->assertStringContainsString('$viewData = [', $controller);
        $this->assertStringContainsString("'kioskReactPayload' => \$payload", $controller);
        $this->assertStringContainsString("request()->attributes->set('kiosk_react_view_data', \$viewData);", $controller);
        $this->assertStringContainsString('view()->share($viewData);', $controller);
        $this->assertStringContainsString('return $viewData;', $controller);
        $this->assertStringContainsString("request()->attributes->get('kiosk_react_view_data', [])", $layout);
    }

    #[Test]
    public function react_member_registration_contains_mockup_layout_anchors(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);
        $this->assertStringContainsString('kiosk-react-registration-shell', $source);
        $this->assertStringContainsString('react-registration-stepper', $source);
        $this->assertStringContainsString('react-registration-workspace', $source);
        $this->assertStringContainsString('Tell us about yourself', $source);
        $this->assertStringContainsString('Member photo', $source);
        $this->assertStringContainsString('Fingerprint scan', $source);
        $this->assertStringContainsString('Staff Assistance', $source);
        $this->assertStringContainsString("REGISTRATION_STEP_LABELS = ['Your Details', 'Address', 'Emergency', 'Confirm']", $source);
    }

    #[Test]
    public function react_member_registration_fits_one_screen_without_scrolling(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));
        $css = file_get_contents(resource_path('css/kiosk-surface.css'));

        $this->assertIsString($source);
        $this->assertIsString($css);

        // The shell is exactly as tall as the stage and its rows share that
        // height. Adding the keyboard's height back is what stops the form
        // being squeezed into half a screen while someone is typing.
        $this->assertStringContainsString('grid-template-rows: auto minmax(0, 1fr) auto;', $css);
        $this->assertStringContainsString('height: calc(100% + var(--kiosk-keyboard-height, 0px));', $css);
        // The camera preview gives way before anything is pushed off screen.
        $this->assertMatchesRegularExpression('/\.kreg-camera \{\s*position: relative; flex: 1 1 0;/', $css);
        // Nothing on the form blurs: these boards repaint a backdrop-filter slowly.
        $kregCss = substr($css, (int) strpos($css, 'MEMBER REGISTRATION'));
        $this->assertStringNotContainsString('backdrop-filter:', $kregCss);

        // Notices replace the form rather than stacking under it.
        $this->assertStringContainsString('{step === 1 && !existingMember ? (', $source);
    }

    #[Test]
    public function react_member_registration_marks_required_fields(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);
        $this->assertStringContainsString('<RegRequiredMark /> = Required', $source);

        // What the server requires, the form marks. Address stays unmarked:
        // every address rule on KioskController::registerMember is nullable.
        foreach (['First name', 'Last name', 'Email address', 'Phone number', 'Contact name', 'Contact phone'] as $label) {
            $this->assertMatchesRegularExpression(
                '/<RegField label="'.preg_quote($label, '/').'" name="\w+" required /',
                $source,
                "{$label} lost its required mark"
            );
        }
        $this->assertStringContainsString('className="kreg-span-2" required disabled={detailsSectionLocked}', $source);
        // Gender is only required where it decides which plans are offered.
        $this->assertStringContainsString('label="Gender" name="gender" required={gymHasGenderedPlans}', $source);
        $this->assertDoesNotMatchRegularExpression('/<RegField[^>]*label="Address Line 1"[^>]* required /', $source);
    }

    #[Test]
    public function react_member_registration_shows_the_gym_logo_or_the_gym_software_mark(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));
        $controller = file_get_contents(app_path('Http/Controllers/KioskController.php'));

        $this->assertIsString($source);
        $this->assertIsString($controller);
        $this->assertStringContainsString("const DEFAULT_KIOSK_LOGO = '/images/logo-black.png';", $source);
        $this->assertStringContainsString('src={String(payload.gym?.logoUrl || DEFAULT_KIOSK_LOGO)}', $source);
        $this->assertStringContainsString('onError={fallBackToDefaultLogo}', $source);
        // The logo route serves the gym's Settings logo, or the black mark when
        // the gym has not uploaded one.
        $this->assertStringContainsString("public_path('images/logo-black.png')", $controller);
    }

    #[Test]
    public function react_member_registration_places_capture_panels_before_form(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);

        $workspaceStart = strpos($source, '<main className={workspaceGridClass}>');
        $captureColumn = strpos($source, '{showBiometricSidePanel ? (', $workspaceStart);
        $formColumn = strpos($source, '<section className="kreg-card kreg-form">', $workspaceStart);

        $this->assertNotFalse($workspaceStart);
        $this->assertNotFalse($captureColumn);
        $this->assertNotFalse($formColumn);
        $this->assertLessThan($formColumn, $captureColumn);
    }

    #[Test]
    public function react_member_registration_address_step_uses_location_panel_without_biometrics(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);
        $this->assertStringContainsString('step === 1 && hasCapturePanels', $source);
        $this->assertStringContainsString('Address details', $source);
        $this->assertStringContainsString('Used only for membership records, billing receipts and safety support.', $source);
        $this->assertStringContainsString('Where are you located?', $source);
        $this->assertStringContainsString('Country / Region', $source);
        $this->assertStringContainsString('County / State / Region', $source);
        $this->assertStringContainsString('Find Address', $source);
        $this->assertStringContainsString('Enter manually', $source);
        $this->assertStringContainsString('addressCountryLabels', $source);
        $this->assertStringNotContainsString('const showFooterContinue = step > 1 && step < 4;', $source);
    }

    #[Test]
    public function react_member_registration_resets_to_home_after_idle_timeout(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);
        // The register pages run on their own shorter clock; the constant this
        // used to name was replaced in 3d5b7374, and tests/js/kiosk-idle-countdown
        // asserts the old name never comes back.
        $this->assertStringContainsString('REGISTER_IDLE_REDIRECT_MS = REGISTER_IDLE_ACTIVE_MS + REGISTER_IDLE_WARNING_MS', $source);
        $this->assertStringContainsString('resetRegistrationState', $source);
        $this->assertStringContainsString("['pointerdown', 'pointermove', 'keydown', 'touchstart', 'click']", $source);
        $this->assertStringContainsString('window.setTimeout(() => {', $source);
        $this->assertStringContainsString('resetRegistrationState();', $source);
        // The idle return switches in place via kioskGo since the SPA screen
        // routing landed; a hard window.location.assign here would be the
        // ~1.3s reload the routing exists to avoid.
        $this->assertStringContainsString('kioskGo(registrationHomeUrl);', $source);
    }

    #[Test]
    public function react_member_registration_success_screen_keeps_pin_private(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);
        $this->assertStringNotContainsString('registrationResult.pin ?', $source);
        $this->assertStringNotContainsString('Your access PIN', $source);
        $this->assertStringContainsString('Please confirm your email address', $source);
        $this->assertStringContainsString('receive your PIN by email', $source);
        $this->assertStringContainsString('REGISTRATION_SUCCESS_RETURN_MS', $source);
    }

    #[Test]
    public function react_member_registration_fingerprint_scan_circles_stay_inside_cards(): void
    {
        $css = file_get_contents(resource_path('css/kiosk-surface.css'));

        $this->assertIsString($css);
        // Three equal tracks that may shrink, tiles that clip rather than
        // spill, and a circle sized off the viewport instead of a fixed box.
        $this->assertStringContainsString('.kreg-scans { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr));', $css);
        $this->assertMatchesRegularExpression('/\.kreg-scan \{[^}]*min-width: 0; overflow: hidden;/', $css);
        $this->assertMatchesRegularExpression('/\.kreg-scan-icon \{[^}]*width: clamp\(36px, 5\.7vh, 54px\); height: clamp\(36px, 5\.7vh, 54px\);/', $css);
    }

    #[Test]
    public function react_member_registration_guides_all_three_fingerprint_scans(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);
        $this->assertStringContainsString('RegistrationFingerprintGuide', $source);
        $this->assertStringContainsString('while (collected.length < 3)', $source);
        $this->assertStringContainsString('FINGERPRINT_READER_INITIALIZE_DELAY_MS', $source);
        $this->assertStringContainsString('Place finger on scanner', $source);
        $this->assertStringContainsString('Raise finger', $source);
        $this->assertStringContainsString('captureFingerprint(payload, () => {', $source);
        $this->assertStringContainsString('Start guided scan', $source);
    }
}
