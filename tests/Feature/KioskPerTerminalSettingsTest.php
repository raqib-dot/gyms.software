<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\KioskLink;
use App\Models\ServerNode;
use App\Models\Terminal;
use App\Models\User;
use App\Services\PackageAddonConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskPerTerminalSettingsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function kiosk_enabled_setting_is_applied_per_terminal_link(): void
    {
        $gym = $this->createGymWithTerminalPackage();

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => false,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $checkOutLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
            'settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $this->withHeaders([
            'X-Kiosk-Secret' => (string) $checkInLink->secret(),
        ])->get(route('kiosk.index', ['token' => $checkInLink->token()]))
            ->assertStatus(403);

        $this->withHeaders([
            'X-Kiosk-Secret' => (string) $checkOutLink->secret(),
        ])->get(route('kiosk.checkout', ['token' => $checkOutLink->token()]))
            ->assertOk();
    }

    #[Test]
    public function sign_in_payload_carries_the_show_mascot_terminal_setting(): void
    {

        $gym = $this->createGymWithTerminalPackage();

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'show_mascot' => false,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $this->withHeaders([
            'X-Kiosk-Secret' => (string) $checkInLink->secret(),
        ])->get(route('kiosk.index', ['token' => $checkInLink->token()]))
            ->assertOk()
            ->assertSee('"show_mascot":false', false);

        $updatedSettings = is_array($checkInLink->settings) ? $checkInLink->settings : [];
        $updatedSettings['show_mascot'] = true;
        $checkInLink->update([
            'settings' => $updatedSettings,
        ]);

        $this->withHeaders([
            'X-Kiosk-Secret' => (string) $checkInLink->secret(),
        ])->get(route('kiosk.index', ['token' => $checkInLink->token()]))
            ->assertOk()
            ->assertSee('"show_mascot":true', false);
    }

    #[Test]
    public function sign_in_terminal_settings_can_toggle_show_mascot(): void
    {
        $gym = $this->createGymWithTerminalPackage();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'show_mascot' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $this->actingAs($owner)->put(
            route('settings.kiosk.links.settings.update', ['type' => KioskLink::TYPE_CHECK_IN]),
            [
                '__terminal_type' => KioskLink::TYPE_CHECK_IN,
                'link_id' => $checkInLink->id,
                'enabled' => 1,
                'allow_guest_checkin' => 1,
                'require_waiver' => 1,
                'show_mascot' => 0,
                'show_feedback_prompt' => 1,
                'registration_require_email_otp' => 0,
                'registration_pay_at_reception' => 1,
                'idle_timeout' => 60,
                'theme' => 'dark',
                'check_in_methods' => ['pin', 'qr_code'],
            ]
        )->assertRedirect();

        $checkInLink->refresh();
        $settings = is_array($checkInLink->settings) ? $checkInLink->settings : [];

        $this->assertFalse((bool) ($settings['show_mascot'] ?? true));
    }

    /**
     * A card that never shows a switch must not store an answer to it.
     *
     * The check-out card used to post a hidden allow_guest_checkin carrying
     * whatever was already stored, so the first save froze it at false. That
     * false then merged over the gym's own setting, the sign-out screen read
     * guest check-in as off and dropped its Visitor tile, and every site
     * visitor who signed in at reception was left with no way to sign out —
     * with nothing anywhere in the admin UI to explain it or put it back.
     */
    #[Test]
    public function saving_a_check_out_terminal_stores_no_opinion_about_guests(): void
    {
        $gym = $this->createGymWithTerminalPackage();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $checkOutLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
            'settings' => [
                'enabled' => true,
                'allow_guest_checkin' => false,
                'require_waiver' => false,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $this->actingAs($owner)->put(
            route('settings.kiosk.links.settings.update', ['type' => KioskLink::TYPE_CHECK_OUT]),
            [
                '__terminal_type' => KioskLink::TYPE_CHECK_OUT,
                'link_id' => $checkOutLink->id,
                'enabled' => 1,
                'show_mascot' => 1,
                'show_feedback_prompt' => 1,
                'idle_timeout' => 60,
                'theme' => 'dark',
                'check_in_methods' => ['pin', 'qr_code'],
            ]
        )->assertRedirect();

        $settings = is_array($checkOutLink->refresh()->settings) ? $checkOutLink->settings : [];

        $this->assertArrayNotHasKey('allow_guest_checkin', $settings);
        $this->assertArrayNotHasKey('require_waiver', $settings);
    }

    /** The terminals whose card does ask still record what it was told. */
    #[Test]
    public function saving_a_check_in_terminal_still_records_its_guest_switch(): void
    {
        $gym = $this->createGymWithTerminalPackage();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'allow_guest_checkin' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $this->actingAs($owner)->put(
            route('settings.kiosk.links.settings.update', ['type' => KioskLink::TYPE_CHECK_IN]),
            [
                '__terminal_type' => KioskLink::TYPE_CHECK_IN,
                'link_id' => $checkInLink->id,
                'enabled' => 1,
                'allow_guest_checkin' => 0,
                'require_waiver' => 1,
                'show_mascot' => 1,
                'show_feedback_prompt' => 1,
                'idle_timeout' => 60,
                'theme' => 'dark',
                'check_in_methods' => ['pin', 'qr_code'],
            ]
        )->assertRedirect();

        $settings = is_array($checkInLink->refresh()->settings) ? $checkInLink->settings : [];

        $this->assertArrayHasKey('allow_guest_checkin', $settings);
        $this->assertFalse((bool) $settings['allow_guest_checkin']);
        $this->assertTrue((bool) ($settings['require_waiver'] ?? false));
    }

    #[Test]
    public function issued_terminal_licenses_render_the_react_kiosk_and_expose_no_toggle(): void
    {
        $gym = $this->createGymWithTerminalPackage();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        // A licence issued with no kiosk preference of its own.
        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        // React is the only kiosk, so the licence screen offers nothing to switch.
        $this->actingAs($owner)
            ->get(route('settings.kiosk.links.index'))
            ->assertOk()
            ->assertDontSee('React kiosk')
            ->assertDontSee('name="react_enabled"', false);

        $this->withHeaders([
            'X-Kiosk-Secret' => (string) $checkInLink->secret(),
        ])->get(route('kiosk.index', ['token' => $checkInLink->token()]))
            ->assertOk()
            ->assertSee('id="kiosk-react-root"', false)
            ->assertSee('data-kiosk-screen="check-in"', false)
            ->assertSee('id="kiosk-react-payload"', false);
    }

    #[Test]
    public function terminal_camera_rotation_is_saved_per_license_and_sent_to_the_kiosk(): void
    {
        // A kiosk whose camera module is mounted sideways: staff pick the
        // rotation once on the Terminals page and the kiosk turns its
        // previews and captured photos to match.
        $gym = $this->createGymWithTerminalPackage();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => ['enabled' => true, 'check_in_methods' => ['pin', 'qr_code']],
        ]);

        $this->actingAs($owner)
            ->get(route('settings.kiosk.links.index'))
            ->assertOk()
            ->assertSee('Camera rotation')
            ->assertSee('name="camera_rotation"', false);

        $this->actingAs($owner)->put(
            route('settings.kiosk.links.settings.update', ['type' => KioskLink::TYPE_CHECK_IN]),
            [
                '__terminal_type' => KioskLink::TYPE_CHECK_IN,
                'link_id' => $checkInLink->id,
                'enabled' => 1,
                'idle_timeout' => 60,
                'theme' => 'dark',
                'camera_rotation' => 90,
                'check_in_methods' => ['pin', 'qr_code'],
            ]
        )->assertRedirect();

        $this->assertSame(90, (int) data_get($checkInLink->fresh()->settings, 'camera_rotation'));

        $html = $this->withHeaders(['X-Kiosk-Secret' => (string) $checkInLink->secret()])
            ->get(route('kiosk.index', ['token' => $checkInLink->token()]))
            ->assertOk()
            ->getContent();

        preg_match('/<script[^>]*id="kiosk-react-payload"[^>]*>(.*?)<\/script>/s', $html, $m);
        $payload = json_decode(html_entity_decode((string) ($m[1] ?? '')), true);
        $this->assertSame(90, (int) data_get($payload, 'settings.camera_rotation'));

        // Anything that is not a quarter/half turn is refused.
        $this->actingAs($owner)->put(
            route('settings.kiosk.links.settings.update', ['type' => KioskLink::TYPE_CHECK_IN]),
            [
                '__terminal_type' => KioskLink::TYPE_CHECK_IN,
                'link_id' => $checkInLink->id,
                'enabled' => 1,
                'idle_timeout' => 60,
                'theme' => 'dark',
                'camera_rotation' => 45,
                'check_in_methods' => ['pin'],
            ]
        )->assertSessionHasErrors('camera_rotation');
    }

    #[Test]
    public function method_gating_uses_terminal_specific_settings(): void
    {
        $gym = $this->createGymWithTerminalPackage();

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'check_in_methods' => ['qr_code'],
            ],
        ]);

        $pinResponse = $this->postJson(
            '/api/kiosk/'.$checkInLink->token().'/check-in/pin',
            ['pin' => '12345'],
            ['X-Kiosk-Secret' => (string) $checkInLink->secret(), 'X-Terminal-Id' => 'kiosk-1']
        );

        $pinResponse->assertStatus(403)->assertJson([
            'success' => false,
            'message' => 'PIN check-in is not enabled for this gym.',
        ]);

        $qrResponse = $this->postJson(
            '/api/kiosk/'.$checkInLink->token().'/check-in/qr',
            ['qr_code' => base64_encode('invalid')],
            ['X-Kiosk-Secret' => (string) $checkInLink->secret(), 'X-Terminal-Id' => 'kiosk-1']
        );

        $this->assertNotSame(403, $qrResponse->getStatusCode());
    }

    #[Test]
    public function classes_terminal_home_button_points_to_classes_route(): void
    {
        $gym = $this->createGymWithTerminalPackage();

        $classesLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CLASSES,
            'settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'fingerprint'],
            ],
        ]);

        $token = (string) $classesLink->token();
        $expectedHomeUrl = route('kiosk.classes', ['token' => $token]);
        $unexpectedCheckInUrl = route('kiosk.index', ['token' => $token]);

        $this->withHeaders([
            'X-Kiosk-Secret' => (string) $classesLink->secret(),
        ])->get($expectedHomeUrl)
            ->assertOk()
            ->assertSee('href="'.$expectedHomeUrl.'"', false)
            ->assertDontSee('href="'.$unexpectedCheckInUrl.'"', false);
    }

    #[Test]
    public function checkout_terminal_payload_carries_all_enabled_authentication_methods(): void
    {

        $gym = $this->createGymWithTerminalPackage(
            [
                'fingerprint' => true,
                'kiosk_signout_plus_enabled' => true,
            ],
            [
                'kiosk_signout_plus_licenses' => 1,
            ]
        );

        $checkOutLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
            'settings' => [
                'enabled' => true,
                'plus_enabled' => true,
                'check_in_methods' => ['pin', 'qr_code', 'fingerprint'],
            ],
        ]);

        $this->withHeaders([
            'X-Kiosk-Secret' => (string) $checkOutLink->secret(),
        ])->get(route('kiosk.checkout', ['token' => $checkOutLink->token()]))
            ->assertOk()
            ->assertSee('"methods":{"pin":true,"qr_code":true,"fingerprint":true,"rfid":false}', false);
    }

    #[Test]
    public function checkout_terminal_settings_show_included_fingerprint_method_without_plus_warning(): void
    {
        $gym = $this->createGymWithTerminalPackage(
            [
                'fingerprint' => true,
                'kiosk_signin_register_enabled' => false,
                'kiosk_register_enabled' => false,
                'classes_enabled' => false,
                'kiosk_signout_plus_enabled' => true,
            ],
            [
                'kiosk_signout_plus_licenses' => 1,
            ]
        );

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $checkOutLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
            'settings' => [
                'enabled' => true,
                'plus_enabled' => false,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.kiosk.links.index'));

        $response->assertOk()
            ->assertSee('name="link_id" value="'.$checkOutLink->id.'"', false)
            ->assertSee('name="check_in_methods[]" value="fingerprint"', false)
            ->assertDontSee('Fingerprint works only when PLUS biometric mode is enabled on this terminal license.');
    }

    #[Test]
    public function checkout_terminal_settings_can_toggle_authentication_methods_per_license(): void
    {
        $gym = $this->createGymWithTerminalPackage(
            [
                'fingerprint' => true,
                'kiosk_signout_plus_enabled' => true,
            ],
            [
                'kiosk_signout_plus_licenses' => 1,
            ]
        );

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $checkOutLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
            'settings' => [
                'enabled' => true,
                'plus_enabled' => true,
                'check_in_methods' => ['pin', 'qr_code', 'fingerprint'],
                'show_feedback_prompt' => true,
            ],
        ]);

        $this->actingAs($owner)->put(
            route('settings.kiosk.links.settings.update', ['type' => KioskLink::TYPE_CHECK_OUT]),
            [
                '__terminal_type' => KioskLink::TYPE_CHECK_OUT,
                'link_id' => $checkOutLink->id,
                'enabled' => 1,
                'plus_enabled' => 1,
                'show_feedback_prompt' => 1,
                'idle_timeout' => 60,
                'theme' => 'dark',
                'check_in_methods' => ['pin', 'qr_code'],
            ]
        )->assertRedirect();

        $checkOutLink->refresh();
        $settings = is_array($checkOutLink->settings) ? $checkOutLink->settings : [];
        $this->assertSame(['pin', 'qr_code'], array_values($settings['check_in_methods'] ?? []));

        $template = base64_encode(str_repeat('A', 200));

        $this->postJson(
            '/api/kiosk/'.$checkOutLink->token().'/check-out/fingerprint',
            ['fingerprint_data' => $template],
            ['X-Kiosk-Secret' => (string) $checkOutLink->secret(), 'X-Terminal-Id' => 'kiosk-checkout-1']
        )->assertStatus(403)->assertJson([
            'success' => false,
            'message' => 'Fingerprint check-out is not enabled for this gym.',
        ]);
    }

    #[Test]
    public function registration_terminal_member_payload_uses_registration_home_url(): void
    {

        $gym = $this->createGymWithTerminalPackage();

        $registrationLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $token = (string) $registrationLink->token();
        $registrationHomeUrl = route('kiosk.registration', ['token' => $token]);
        $checkInUrl = route('kiosk.index', ['token' => $token]);

        $this->withHeaders([
            'X-Kiosk-Secret' => (string) $registrationLink->secret(),
        ])->get(route('kiosk.register', ['token' => $token]))
            ->assertOk()
            ->assertSee('"home":'.json_encode($registrationHomeUrl), false)
            ->assertDontSee('"home":'.json_encode($checkInUrl), false);
    }

    #[Test]
    public function registration_member_screen_uses_terminal_idle_timeout_values(): void
    {

        $gym = $this->createGymWithTerminalPackage();

        $registrationLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'enabled' => true,
                'idle_timeout' => 120,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $this->withHeaders([
            'X-Kiosk-Secret' => (string) $registrationLink->secret(),
        ])->get(route('kiosk.register', ['token' => (string) $registrationLink->token()]))
            ->assertOk()
            ->assertSee('data-idle-timeout="120"', false);
    }

    #[Test]
    public function kiosk_requests_apply_the_gym_timezone_context(): void
    {
        $originalTimezone = (string) config('app.timezone', 'UTC');
        $originalDefaultTimezone = date_default_timezone_get();

        try {
            config(['app.timezone' => 'UTC']);
            date_default_timezone_set('UTC');

            $gym = $this->createGymWithTerminalPackage();
            $gym->update(['timezone' => 'Australia/Sydney']);

            $checkInLink = KioskLink::factory()->create([
                'gym_id' => $gym->id,
                'type' => KioskLink::TYPE_CHECK_IN,
                'settings' => [
                    'enabled' => true,
                    'check_in_methods' => ['pin'],
                ],
            ]);

            $this->withHeaders([
                'X-Kiosk-Secret' => (string) $checkInLink->secret(),
            ])->getJson('/api/kiosk/'.$checkInLink->token().'/occupancy')
                ->assertOk()
                ->assertJson(['success' => true]);

            $this->assertSame('Australia/Sydney', config('app.timezone'));
            $this->assertSame('Australia/Sydney', date_default_timezone_get());
        } finally {
            config(['app.timezone' => $originalTimezone]);
            date_default_timezone_set($originalDefaultTimezone);
        }
    }

    #[Test]
    public function plus_mode_can_be_set_on_any_terminal_license_for_the_same_type(): void
    {
        $gym = $this->createGymWithTerminalPackage([
            'kiosk_signin_register_plus_enabled' => true,
            'fingerprint' => true,
        ], [
            'kiosk_signin_register_licenses' => 2,
            'kiosk_signin_register_plus_licenses' => 1,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $first = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'plus_enabled' => false,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $second = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'plus_enabled' => false,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $this->actingAs($owner)->put(
            route('settings.kiosk.links.settings.update', ['type' => KioskLink::TYPE_CHECK_IN]),
            [
                '__terminal_type' => KioskLink::TYPE_CHECK_IN,
                'link_id' => $second->id,
                'enabled' => 1,
                'plus_enabled' => 1,
                'allow_guest_checkin' => 1,
                'require_waiver' => 1,
                'show_feedback_prompt' => 1,
                'idle_timeout' => 60,
                'theme' => 'dark',
                'check_in_methods' => ['pin', 'qr_code', 'fingerprint'],
            ]
        )->assertRedirect();

        $first->refresh();
        $second->refresh();

        $this->assertFalse($first->isPlusEnabled());
        $this->assertTrue($second->isPlusEnabled());

        $this->actingAs($owner)->put(
            route('settings.kiosk.links.settings.update', ['type' => KioskLink::TYPE_CHECK_IN]),
            [
                '__terminal_type' => KioskLink::TYPE_CHECK_IN,
                'link_id' => $first->id,
                'enabled' => 1,
                'plus_enabled' => 1,
                'allow_guest_checkin' => 1,
                'require_waiver' => 1,
                'show_feedback_prompt' => 1,
                'idle_timeout' => 60,
                'theme' => 'dark',
                'check_in_methods' => ['pin', 'qr_code', 'fingerprint'],
            ]
        )->assertRedirect();

        $first->refresh();
        $second->refresh();

        $this->assertTrue($first->isPlusEnabled());
        $this->assertTrue($second->isPlusEnabled());
    }

    #[Test]
    public function settings_kiosk_links_shares_basic_kiosk_licences_across_non_pos_terminal_apps(): void
    {
        $gym = $this->createGymWithTerminalPackage([
            'kiosk_signout_enabled' => false,
            'kiosk_register_enabled' => false,
            'classes_enabled' => false,
        ], [
            'kiosk_signout_licenses' => 0,
            'kiosk_register_licenses' => 0,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $response = $this->actingAs($owner)->get(route('settings.kiosk.links.index'));

        $response->assertOk()
            ->assertSee('Sign-in &amp; Registration Terminal', false)
            ->assertSee('POS Terminal')
            ->assertSee('<h2 class="kiosk-terminal-title">Sign-out Terminal</h2>', false)
            ->assertSee('<h2 class="kiosk-terminal-title">Registration Terminal</h2>', false)
            ->assertDontSee('<h2 class="kiosk-terminal-title">Classes Terminal</h2>', false);

        $this->assertTrue($gym->fresh()->canIssueKioskLink(KioskLink::TYPE_CHECK_OUT));
        $this->assertTrue($gym->fresh()->canIssueKioskLink(KioskLink::TYPE_REGISTRATION));

        $signOutCard = $this->terminalSettingsCard($response->getContent(), 'Sign-out Terminal');
        $registrationCard = $this->terminalSettingsCard($response->getContent(), 'Registration Terminal');

        $this->assertStringContainsString('0 of 1 licenses used', $signOutCard);
        $this->assertStringContainsString('0 of 1 licenses used', $registrationCard);
        $this->assertStringContainsString('kiosk-issue-btn-enabled', $signOutCard);
        $this->assertStringContainsString('kiosk-issue-btn-enabled', $registrationCard);
    }

    #[Test]
    public function settings_kiosk_links_keeps_shared_terminal_family_visible_when_legacy_flag_is_disabled(): void
    {
        $gym = $this->createGymWithTerminalPackage([
            'kiosk_signout_enabled' => false,
            'kiosk_register_enabled' => false,
            'classes_enabled' => false,
        ], [
            'kiosk_signout_licenses' => 0,
            'kiosk_register_licenses' => 0,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $orphanedSignoutLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
            'settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.kiosk.links.index'));
        $signOutCard = $this->terminalSettingsCard($response->getContent(), 'Sign-out Terminal');

        $response->assertOk();
        $this->assertStringContainsString('Enabled in package', $signOutCard);
        $this->assertStringContainsString('1 of 1 licenses used', $signOutCard);
        $this->assertStringContainsString('name="link_id" value="'.$orphanedSignoutLink->id.'"', $signOutCard);
    }

    #[Test]
    public function settings_kiosk_links_shows_pos_terminal_when_pos_addon_is_active(): void
    {
        $gym = $this->createGymWithTerminalPackage([
            'kiosk_signout_enabled' => false,
            'kiosk_register_enabled' => false,
            'kiosk_pos_enabled' => false,
            'classes_enabled' => false,
        ], [
            'kiosk_signout_licenses' => 0,
            'kiosk_register_licenses' => 0,
            'kiosk_pos_licenses' => 0,
        ]);
        $this->activatePackageAddon($gym, PackageAddonConfigService::POS);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $response = $this->actingAs($owner)->get(route('settings.kiosk.links.index'));
        $posCard = $this->terminalSettingsCard($response->getContent(), 'POS Terminal');

        $response->assertOk();
        $this->assertStringContainsString('<h2 class="kiosk-terminal-title">POS Terminal</h2>', $posCard);
        $this->assertStringContainsString('0 of 1 licenses used', $posCard);
        $this->assertStringContainsString('kiosk-issue-btn-enabled', $posCard);
    }

    #[Test]
    public function settings_kiosk_links_allows_extra_kiosk_addon_to_issue_from_saturated_terminal_type(): void
    {
        $gym = $this->createGymWithTerminalPackage([
            'kiosk_signout_enabled' => false,
            'kiosk_register_enabled' => false,
            'kiosk_pos_enabled' => false,
            'classes_enabled' => false,
        ], [
            'kiosk_signin_register_licenses' => 1,
            'kiosk_signout_licenses' => 0,
            'kiosk_register_licenses' => 0,
            'kiosk_pos_licenses' => 0,
        ]);
        $this->activatePackageAddon($gym, PackageAddonConfigService::EXTRA_KIOSK);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.kiosk.links.index'));
        $checkInCard = $this->terminalSettingsCard($response->getContent(), 'Sign-in &amp; Registration Terminal');

        $response->assertOk();
        $this->assertTrue($gym->fresh()->canIssueKioskLink(KioskLink::TYPE_CHECK_IN));
        $this->assertStringContainsString('1 of 2 licenses used', $checkInCard);
        $this->assertStringContainsString('Total 2', $checkInCard);
        $this->assertStringContainsString('Unused 1', $checkInCard);
        $this->assertStringContainsString('kiosk-issue-btn-enabled', $checkInCard);
        $this->assertStringNotContainsString('kiosk-issue-btn-disabled', $checkInCard);
    }

    #[Test]
    public function settings_kiosk_links_allows_fingerprint_on_auth_terminal_with_fingerprint_access_addon(): void
    {
        $gym = $this->createGymWithTerminalPackage([
            'fingerprint' => false,
            'kiosk_rfid' => false,
            'kiosk_signout_enabled' => false,
            'kiosk_register_enabled' => false,
            'kiosk_pos_enabled' => false,
            'classes_enabled' => false,
            'kiosk_signin_register_plus_enabled' => false,
        ], [
            'kiosk_signin_register_licenses' => 1,
            'kiosk_signin_register_plus_licenses' => 0,
            'kiosk_signout_licenses' => 0,
            'kiosk_register_licenses' => 0,
            'kiosk_pos_licenses' => 0,
        ]);
        $this->activatePackageAddon($gym, PackageAddonConfigService::FINGERPRINT_ACCESS);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'plus_enabled' => false,
                'check_in_methods' => ['pin'],
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.kiosk.links.index'));
        $checkInCard = $this->terminalSettingsCard($response->getContent(), 'Sign-in &amp; Registration Terminal');

        $response->assertOk();
        $this->assertStringContainsString('name="check_in_methods[]" value="fingerprint"', $checkInCard);
        $this->assertStringContainsString('Fingerprint duplicate check', $checkInCard);
        $this->assertStringContainsString('Fingerprint collection', $checkInCard);

        $this->actingAs($owner)->put(
            route('settings.kiosk.links.settings.update', ['type' => KioskLink::TYPE_CHECK_IN]),
            [
                '__terminal_type' => KioskLink::TYPE_CHECK_IN,
                'link_id' => $checkInLink->id,
                'enabled' => 1,
                'allow_guest_checkin' => 1,
                'require_waiver' => 1,
                'registration_fingerprint_precheck' => 1,
                'registration_collect_fingerprint' => 1,
                'registration_collect_photo' => 1,
                'idle_timeout' => 60,
                'theme' => 'dark',
                'check_in_methods' => ['pin', 'fingerprint'],
            ]
        )->assertRedirect();

        $checkInLink->refresh();
        $settings = is_array($checkInLink->settings) ? $checkInLink->settings : [];

        $this->assertSame(['pin', 'fingerprint'], array_values($settings['check_in_methods'] ?? []));
        $this->assertTrue((bool) ($settings['registration_fingerprint_precheck'] ?? false));
        $this->assertTrue((bool) ($settings['registration_collect_fingerprint'] ?? false));
    }

    #[Test]
    public function settings_kiosk_links_disables_advanced_access_methods_without_package_or_addons(): void
    {
        $gym = $this->createGymWithPricingPackage('basic', [
            'kiosk_qr_code' => true,
            'access_qr' => true,
            'fingerprint' => true,
            'access_fingerprint' => true,
            'kiosk_rfid' => true,
            'access_rfid' => true,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code', 'fingerprint', 'rfid'],
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.kiosk.links.index'));
        $checkInCard = $this->terminalSettingsCard($response->getContent(), 'Sign-in &amp; Registration Terminal');

        $response->assertOk();

        $pinControl = $this->authMethodControl($checkInCard, 'pin');
        $this->assertStringContainsString('data-method-available="1"', $pinControl);
        $this->assertStringNotContainsString('disabled', $pinControl);

        foreach (['qr_code', 'fingerprint', 'rfid'] as $method) {
            $control = $this->authMethodControl($checkInCard, $method);

            $this->assertStringContainsString('data-method-available="0"', $control);
            $this->assertStringContainsString('disabled', $control);
            $this->assertStringContainsString('Plan/add-on required', $control);
        }
    }

    #[Test]
    public function settings_kiosk_links_enables_purchased_advanced_access_method_addons(): void
    {
        $gym = $this->createGymWithPricingPackage('basic');
        $this->activatePackageAddon($gym, PackageAddonConfigService::QR_ACCESS);
        $this->activatePackageAddon($gym, PackageAddonConfigService::FINGERPRINT_ACCESS);
        $this->activatePackageAddon($gym, PackageAddonConfigService::RFID_ACCESS);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin'],
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.kiosk.links.index'));
        $checkInCard = $this->terminalSettingsCard($response->getContent(), 'Sign-in &amp; Registration Terminal');

        $response->assertOk();

        foreach (['qr_code', 'fingerprint', 'rfid'] as $method) {
            $control = $this->authMethodControl($checkInCard, $method);

            $this->assertStringContainsString('data-method-available="1"', $control);
            $this->assertStringNotContainsString('disabled', $control);
            $this->assertStringNotContainsString('Plan/add-on required', $control);
        }
    }

    #[Test]
    public function settings_kiosk_links_render_tenant_host_urls_even_when_opened_from_node_host(): void
    {
        config()->set('app.url', 'https://europe-01.gyms.software');
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        $gym = $this->createGymWithTerminalPackage();
        $gym->update([
            'subdomain' => 'flex-fitness',
            'custom_domain' => null,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $response = $this->actingAs($owner)->get('https://europe-01.gyms.software/settings/kiosk/links');

        $checkInLink->refresh();
        $resolvedToken = (KioskLink::supportsShortCode() ? ($checkInLink->short_code ?: null) : null) ?: $checkInLink->token();
        $this->assertIsString($resolvedToken);
        $this->assertNotSame('', trim($resolvedToken));

        $expectedTenantUrl = 'https://flex-fitness.gyms.software/kiosk/'.$resolvedToken;
        $unexpectedNodeUrl = 'https://europe-01.gyms.software/kiosk/'.$resolvedToken;

        $response->assertOk()
            ->assertSee('value="'.$expectedTenantUrl.'"', false)
            ->assertDontSee('value="'.$unexpectedNodeUrl.'"', false);
    }

    #[Test]
    public function settings_kiosk_links_uses_explicit_terminal_keys_without_legacy_package_fallbacks(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Legacy fallback package',
            'description' => 'Legacy fallback package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk_signin_register_enabled' => true,
                'kiosk_pos_enabled' => true,
                // Legacy umbrella keys are true, but explicit signout/register keys are missing.
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
                'epos' => true,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 1,
                'kiosk_pos_licenses' => 1,
                // signout/register limits are intentionally missing.
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $response = $this->actingAs($owner)->get(route('settings.kiosk.links.index'));

        $response->assertOk()
            ->assertSee('<h2 class="kiosk-terminal-title">Sign-in &amp; Registration Terminal</h2>', false)
            ->assertSee('<h2 class="kiosk-terminal-title">POS Terminal</h2>', false)
            ->assertSee('<h2 class="kiosk-terminal-title">Sign-out Terminal</h2>', false)
            ->assertSee('<h2 class="kiosk-terminal-title">Registration Terminal</h2>', false)
            ->assertDontSee('<h2 class="kiosk-terminal-title">Classes Terminal</h2>', false);
    }

    #[Test]
    public function settings_kiosk_links_uses_catalog_package_when_local_package_row_is_stale(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.admin_url', 'https://admin.example.test');
        config()->set('cluster.node_id', 'client-node-1');
        config()->set('cluster.api_token', 'test-token');
        $this->registerClientCatalogClusterNodes();

        $localPackage = GymPackage::query()->create([
            'code' => 'stale-local-basic-'.strtolower(Str::random(6)),
            'name' => 'Stale local basic',
            'description' => 'Stale local package data',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk_signin_register_enabled' => false,
                'kiosk_signout_enabled' => false,
                'kiosk_register_enabled' => false,
                'kiosk_pos_enabled' => false,
                'classes_enabled' => false,
                'kiosk_signin_register_plus_enabled' => false,
                'kiosk_signout_plus_enabled' => false,
                'kiosk_register_plus_enabled' => false,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 0,
                'kiosk_signout_licenses' => 0,
                'kiosk_register_licenses' => 0,
                'kiosk_pos_licenses' => 0,
            ],
        ]);
        $packageId = (int) $localPackage->id;

        $gym = Gym::factory()->create([
            'gym_package_id' => $packageId,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $packageId,
                    'gym_network_package_id' => null,
                    'effective_package_id' => $packageId,
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        Http::fake([
            'https://admin.example.test/api/internal/packages/'.$packageId.'*' => Http::response([
                'success' => true,
                'package' => [
                    'id' => $packageId,
                    'code' => 'basic-remote',
                    'name' => 'Basic Remote',
                    'description' => 'Remote package',
                    'display_order' => 0,
                    'is_active' => true,
                    'is_public' => true,
                    'currency' => 'GBP',
                    'price' => 0,
                    'billing_period' => 'monthly',
                    'stripe_price_id' => null,
                    'features' => [
                        'kiosk_signin_register_enabled' => true,
                        'kiosk_signout_enabled' => false,
                        'kiosk_register_enabled' => false,
                        'kiosk_pos_enabled' => true,
                        'classes_enabled' => false,
                        'kiosk_signin_register_plus_enabled' => false,
                        'kiosk_signout_plus_enabled' => false,
                        'kiosk_register_plus_enabled' => false,
                    ],
                    'limits' => [
                        'kiosk_signin_register_licenses' => 1,
                        'kiosk_signout_licenses' => 0,
                        'kiosk_register_licenses' => 0,
                        'kiosk_pos_licenses' => 1,
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($owner)->get(route('settings.kiosk.links.index'));

        $response->assertOk()
            ->assertSee('<h2 class="kiosk-terminal-title">Sign-in &amp; Registration Terminal</h2>', false)
            ->assertSee('<h2 class="kiosk-terminal-title">POS Terminal</h2>', false)
            ->assertSee('<h2 class="kiosk-terminal-title">Sign-out Terminal</h2>', false)
            ->assertSee('<h2 class="kiosk-terminal-title">Registration Terminal</h2>', false)
            ->assertDontSee('<h2 class="kiosk-terminal-title">Classes Terminal</h2>', false);
    }

    #[Test]
    public function settings_kiosk_links_prefers_package_assignment_gym_package_over_stale_gym_package_column(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.admin_url', 'https://admin.example.test');
        config()->set('cluster.node_id', 'client-node-1');
        config()->set('cluster.api_token', 'test-token');
        $this->registerClientCatalogClusterNodes();

        $staleLocalPackage = GymPackage::query()->create([
            'code' => 'stale-column-'.strtolower(Str::random(6)),
            'name' => 'Stale Column Package',
            'description' => 'Stale local package data',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk_signin_register_enabled' => false,
                'kiosk_signout_enabled' => false,
                'kiosk_register_enabled' => false,
                'kiosk_pos_enabled' => false,
                'classes_enabled' => false,
                'kiosk_signin_register_plus_enabled' => false,
                'kiosk_signout_plus_enabled' => false,
                'kiosk_register_plus_enabled' => false,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 0,
                'kiosk_signout_licenses' => 0,
                'kiosk_register_licenses' => 0,
                'kiosk_pos_licenses' => 0,
            ],
        ]);

        $remoteAssignedPackageId = 22002;

        $gym = Gym::factory()->create([
            'gym_package_id' => (int) $staleLocalPackage->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $remoteAssignedPackageId,
                    'gym_network_package_id' => null,
                    'effective_package_id' => $remoteAssignedPackageId,
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        Http::fake([
            'https://admin.example.test/api/internal/packages/'.$remoteAssignedPackageId.'*' => Http::response([
                'success' => true,
                'package' => [
                    'id' => $remoteAssignedPackageId,
                    'code' => 'remote-pro',
                    'name' => 'Remote Pro',
                    'description' => 'Remote assigned package',
                    'display_order' => 0,
                    'is_active' => true,
                    'is_public' => true,
                    'currency' => 'GBP',
                    'price' => 0,
                    'billing_period' => 'monthly',
                    'stripe_price_id' => null,
                    'features' => [
                        'kiosk_signin_register_enabled' => true,
                        'kiosk_signout_enabled' => false,
                        'kiosk_register_enabled' => false,
                        'kiosk_pos_enabled' => true,
                        'classes_enabled' => false,
                        'kiosk_signin_register_plus_enabled' => false,
                        'kiosk_signout_plus_enabled' => false,
                        'kiosk_register_plus_enabled' => false,
                    ],
                    'limits' => [
                        'kiosk_signin_register_licenses' => 1,
                        'kiosk_signout_licenses' => 0,
                        'kiosk_register_licenses' => 0,
                        'kiosk_pos_licenses' => 1,
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($owner)->get(route('settings.kiosk.links.index'));

        $response->assertOk()
            ->assertSee('<h2 class="kiosk-terminal-title">Sign-in &amp; Registration Terminal</h2>', false)
            ->assertSee('<h2 class="kiosk-terminal-title">POS Terminal</h2>', false)
            ->assertSee('<h2 class="kiosk-terminal-title">Sign-out Terminal</h2>', false)
            ->assertSee('<h2 class="kiosk-terminal-title">Registration Terminal</h2>', false)
            ->assertDontSee('<h2 class="kiosk-terminal-title">Classes Terminal</h2>', false);
    }

    #[Test]
    public function settings_kiosk_links_prefers_network_package_assignment_metadata_over_gym_package(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.admin_url', 'https://admin.example.test');
        config()->set('cluster.node_id', 'client-node-1');
        config()->set('cluster.api_token', 'test-token');
        $this->registerClientCatalogClusterNodes();

        $localGymPackage = GymPackage::query()->create([
            'code' => 'gym-local-'.strtolower(Str::random(6)),
            'name' => 'Gym Local Package',
            'description' => 'Local package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk_signin_register_enabled' => false,
                'kiosk_signout_enabled' => false,
                'kiosk_register_enabled' => false,
                'kiosk_pos_enabled' => false,
                'classes_enabled' => false,
                'kiosk_signin_register_plus_enabled' => false,
                'kiosk_signout_plus_enabled' => false,
                'kiosk_register_plus_enabled' => false,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 0,
                'kiosk_signout_licenses' => 0,
                'kiosk_register_licenses' => 0,
                'kiosk_pos_licenses' => 0,
            ],
        ]);
        $gymPackageId = (int) $localGymPackage->id;
        $networkPackageId = 12002;

        $gym = Gym::factory()->create([
            'gym_package_id' => $gymPackageId,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $gymPackageId,
                    'gym_network_package_id' => $networkPackageId,
                    'effective_package_id' => $networkPackageId,
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        Http::fake([
            'https://admin.example.test/api/internal/packages/'.$gymPackageId.'*' => Http::response([
                'success' => true,
                'package' => [
                    'id' => $gymPackageId,
                    'code' => 'basic-gym',
                    'name' => 'Gym Package',
                    'description' => 'Gym package',
                    'display_order' => 0,
                    'is_active' => true,
                    'is_public' => true,
                    'currency' => 'GBP',
                    'price' => 0,
                    'billing_period' => 'monthly',
                    'stripe_price_id' => null,
                    'features' => [
                        'kiosk_signin_register_enabled' => true,
                        'kiosk_signout_enabled' => false,
                        'kiosk_register_enabled' => false,
                        'kiosk_pos_enabled' => true,
                        'classes_enabled' => false,
                        'kiosk_signin_register_plus_enabled' => false,
                        'kiosk_signout_plus_enabled' => false,
                        'kiosk_register_plus_enabled' => false,
                    ],
                    'limits' => [
                        'kiosk_signin_register_licenses' => 1,
                        'kiosk_signout_licenses' => 0,
                        'kiosk_register_licenses' => 0,
                        'kiosk_pos_licenses' => 1,
                    ],
                ],
            ], 200),
            'https://admin.example.test/api/internal/packages/'.$networkPackageId.'*' => Http::response([
                'success' => true,
                'package' => [
                    'id' => $networkPackageId,
                    'code' => 'network-override',
                    'name' => 'Network Override',
                    'description' => 'Network package',
                    'display_order' => 0,
                    'is_active' => true,
                    'is_public' => true,
                    'currency' => 'GBP',
                    'price' => 0,
                    'billing_period' => 'monthly',
                    'stripe_price_id' => null,
                    'features' => [
                        'kiosk_signin_register_enabled' => true,
                        'kiosk_signout_enabled' => false,
                        'kiosk_register_enabled' => false,
                        'kiosk_pos_enabled' => false,
                        'classes_enabled' => false,
                        'kiosk_signin_register_plus_enabled' => false,
                        'kiosk_signout_plus_enabled' => false,
                        'kiosk_register_plus_enabled' => false,
                    ],
                    'limits' => [
                        'kiosk_signin_register_licenses' => 1,
                        'kiosk_signout_licenses' => 0,
                        'kiosk_register_licenses' => 0,
                        'kiosk_pos_licenses' => 0,
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($owner)->get(route('settings.kiosk.links.index'));

        $response->assertOk()
            ->assertSee('<h2 class="kiosk-terminal-title">Sign-in &amp; Registration Terminal</h2>', false)
            ->assertDontSee('<h2 class="kiosk-terminal-title">POS Terminal</h2>', false)
            ->assertSee('<h2 class="kiosk-terminal-title">Sign-out Terminal</h2>', false)
            ->assertSee('<h2 class="kiosk-terminal-title">Registration Terminal</h2>', false)
            ->assertDontSee('<h2 class="kiosk-terminal-title">Classes Terminal</h2>', false);
    }

    #[Test]
    public function turnstile_relay_settings_are_shown_on_the_access_page(): void
    {
        $gym = $this->createGymWithTerminalPackage();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front turnstile',
            'location' => 'Reception',
            'device_type' => 'turnstile_controller',
            'status' => 'online',
            'settings' => [
                'relay_driver' => 'mqtt_gateway',
                'relay_gateway_url' => 'http://127.0.0.1:8787',
                'relay_gateway_token' => 'change-me',
                'mqtt_topic_prefix' => '/dingtian/relay100',
                'relay_channel' => 1,
                'relay_pulse_ms' => 1000,
                'relay_contact_mode' => 'normally_open',
                'kiosk_terminal_ids' => ['front-kiosk-1'],
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.access'));

        $response->assertOk()
            ->assertSee('"update":"'.route('settings.access.update').'"', false)
            ->assertSee('"relay_driver":"mqtt_gateway"', false)
            ->assertSee('"relay_gateway_url":"http://127.0.0.1:8787"', false)
            ->assertSee('"relay_gateway_token":"change-me"', false)
            ->assertSee('"mqtt_topic_prefix":"/dingtian/relay100"', false)
            ->assertSee('"relay_channel":1', false)
            ->assertSee('"relay_pulse_ms":1000', false)
            ->assertSee('"relay_contact_mode":"normally_open"', false)
            ->assertSee('front-kiosk-1');

        // The integrations page no longer carries the relay form; it points
        // at the Access page instead.
        $this->actingAs($owner)->get(route('settings.integrations'))
            ->assertOk()
            ->assertDontSee('Turnstile Relay Controller')
            ->assertSee(route('settings.access'));
    }

    #[Test]
    public function turnstile_relay_settings_can_be_saved_to_gym_terminal_settings(): void
    {
        $gym = $this->createGymWithTerminalPackage();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $response = $this->actingAs($owner)->put('/settings/integrations/turnstile-relay', [
            'name' => 'Front turnstile',
            'location' => 'Reception',
            'relay_driver' => 'mqtt_gateway',
            'relay_gateway_url' => 'http://127.0.0.1:8787',
            'relay_gateway_token' => 'change-me',
            'mqtt_topic_prefix' => '/dingtian/relay100',
            'relay_channel' => 1,
            'relay_pulse_ms' => 1000,
            'relay_contact_mode' => 'normally_open',
            'kiosk_terminal_ids' => "front-kiosk-1\nside-kiosk-2",
        ]);

        $response->assertRedirect();

        $terminal = Terminal::query()
            ->where('gym_id', $gym->id)
            ->where('device_type', 'turnstile_controller')
            ->firstOrFail();

        $this->assertSame('Front turnstile', $terminal->name);
        $this->assertSame('Reception', $terminal->location);
        $this->assertSame('online', $terminal->status);

        $settings = is_array($terminal->settings) ? $terminal->settings : [];
        $this->assertSame('mqtt_gateway', $settings['relay_driver'] ?? null);
        $this->assertSame('http://127.0.0.1:8787', $settings['relay_gateway_url'] ?? null);
        $this->assertSame('change-me', $settings['relay_gateway_token'] ?? null);
        $this->assertSame('/dingtian/relay100', $settings['mqtt_topic_prefix'] ?? null);
        $this->assertSame(1, $settings['relay_channel'] ?? null);
        $this->assertSame(1000, $settings['relay_pulse_ms'] ?? null);
        $this->assertSame('normally_open', $settings['relay_contact_mode'] ?? null);
        $this->assertSame(['front-kiosk-1', 'side-kiosk-2'], $settings['kiosk_terminal_ids'] ?? null);
        $this->assertTrue((bool) ($settings['default_for_kiosk'] ?? false));
    }

    #[Test]
    public function turnstile_relay_settings_refuse_a_gateway_address_sent_as_a_list(): void
    {
        $gym = $this->createGymWithTerminalPackage();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        foreach (['/settings/integrations/turnstile-relay', '/settings/kiosk/links/turnstile-relay'] as $uri) {
            $this->actingAs($owner)->from('/settings/integrations')->put($uri, [
                'name' => 'Front turnstile',
                'relay_driver' => 'mqtt_gateway',
                'relay_gateway_url' => ['http://10.0.0.5:8787'],
                'relay_channel' => 1,
                'relay_pulse_ms' => 1000,
                'relay_contact_mode' => 'normally_open',
            ])
                ->assertRedirect('/settings/integrations')
                ->assertSessionHasErrors('relay_gateway_url');
        }
    }

    #[Test]
    public function turnstile_relay_settings_reject_unapproved_network_targets(): void
    {
        $gym = $this->createGymWithTerminalPackage();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $response = $this->actingAs($owner)->from('/settings/integrations')->put(
            '/settings/integrations/turnstile-relay',
            [
                'name' => 'Unsafe turnstile',
                'location' => 'Reception',
                'relay_driver' => 'mqtt_gateway',
                'relay_gateway_url' => 'http://169.254.169.254/latest',
                'relay_gateway_token' => 'must-not-persist',
                'mqtt_topic_prefix' => '/dingtian/relay100',
                'relay_channel' => 1,
                'relay_pulse_ms' => 1000,
                'relay_contact_mode' => 'normally_open',
                'kiosk_terminal_ids' => 'front-kiosk-1',
            ],
        );

        $response->assertRedirect('/settings/integrations')
            ->assertSessionHasErrors('relay_gateway_url');
        $this->assertDatabaseMissing('terminals', [
            'gym_id' => $gym->id,
            'device_type' => 'turnstile_controller',
        ]);
    }

    #[Test]
    public function turnstile_relay_settings_save_with_the_gateway_address_already_on_file(): void
    {
        config(['turnstile.network.relay_allowed_cidrs' => []]);

        $gym = $this->createGymWithTerminalPackage();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $relay = app(\App\Support\Settings\TurnstileRelayConfig::class);
        $terminal = $relay->save($gym, null, 'Front turnstile', 'Reception', array_merge($relay->defaults(), [
            'relay_gateway_url' => 'http://192.168.1.50:8787',
        ]));

        $form = [
            'turnstile_terminal_id' => $terminal->id,
            'name' => 'Front turnstile',
            'location' => 'Reception',
            'relay_driver' => 'mqtt_gateway',
            'relay_gateway_url' => 'http://192.168.1.50:8787',
            'relay_gateway_token' => 'change-me',
            'mqtt_topic_prefix' => '/dingtian/relay100',
            'relay_channel' => 1,
            'relay_pulse_ms' => 1500,
            'relay_contact_mode' => 'normally_open',
            'kiosk_terminal_ids' => 'front-kiosk-1',
        ];

        // The form sends back the stored LAN address; only the pulse changed.
        $this->actingAs($owner)->from('/settings/terminals')
            ->put('/settings/kiosk/links/turnstile-relay', $form)
            ->assertRedirect('/settings/terminals')
            ->assertSessionHasNoErrors();

        $settings = (array) $terminal->fresh()->settings;
        $this->assertSame(1500, $settings['relay_pulse_ms'] ?? null);
        $this->assertSame('http://192.168.1.50:8787', $settings['relay_gateway_url'] ?? null);

        // A new address this server may not reach is still refused.
        $this->actingAs($owner)->from('/settings/terminals')
            ->put('/settings/kiosk/links/turnstile-relay', array_merge($form, [
                'relay_gateway_url' => 'http://192.168.1.51:8787',
            ]))
            ->assertSessionHasErrors('relay_gateway_url');

        $this->assertSame('http://192.168.1.50:8787', $terminal->fresh()->settings['relay_gateway_url'] ?? null);
    }

    private function createGymWithTerminalPackage(array $featureOverrides = [], array $limitOverrides = []): Gym
    {
        $features = array_merge([
            'kiosk' => true,
            'kiosk_pin' => true,
            'kiosk_qr_code' => true,
            'kiosk_signin_register_enabled' => true,
            'kiosk_signout_enabled' => true,
            'kiosk_register_enabled' => true,
            'kiosk_pos_enabled' => true,
            'classes_enabled' => true,
            'fingerprint' => false,
            'kiosk_signin_register_plus_enabled' => false,
            'kiosk_signout_plus_enabled' => false,
            'kiosk_register_plus_enabled' => false,
        ], $featureOverrides);

        $limits = array_merge([
            'kiosk_signin_register_licenses' => 1,
            'kiosk_signin_register_plus_licenses' => 0,
            'kiosk_signout_licenses' => 1,
            'kiosk_signout_plus_licenses' => 0,
            'kiosk_register_licenses' => 1,
            'kiosk_register_plus_licenses' => 0,
            'kiosk_pos_licenses' => 1,
        ], $limitOverrides);

        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Terminal package',
            'description' => 'Terminal package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => $features,
            'limits' => $limits,
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);
    }

    private function createGymWithPricingPackage(string $code, array $featureOverrides = [], array $limitOverrides = []): Gym
    {
        $features = array_merge([
            'kiosk' => true,
            'kiosk_pin' => true,
            'kiosk_qr_code' => false,
            'access_qr' => false,
            'fingerprint' => false,
            'access_fingerprint' => false,
            'kiosk_rfid' => false,
            'access_rfid' => false,
            'kiosk_signin_register_enabled' => true,
            'kiosk_signout_enabled' => true,
            'kiosk_register_enabled' => true,
            'kiosk_pos_enabled' => false,
            'classes_enabled' => true,
            'kiosk_signin_register_plus_enabled' => false,
            'kiosk_signout_plus_enabled' => false,
            'kiosk_register_plus_enabled' => false,
            'reports_enabled' => true,
        ], $featureOverrides);

        $limits = array_merge([
            'kiosk_licenses' => match ($code) {
                'basic' => 1,
                'starter' => 2,
                'growth' => 3,
                'scale' => 8,
                'business' => 15,
                'pro' => 20,
                default => 1,
            },
            'kiosk_signin_register_licenses' => 1,
            'kiosk_signin_register_plus_licenses' => 0,
            'kiosk_signout_licenses' => 1,
            'kiosk_signout_plus_licenses' => 0,
            'kiosk_register_licenses' => 1,
            'kiosk_register_plus_licenses' => 0,
            'kiosk_pos_licenses' => 0,
        ], $limitOverrides);

        // The code has to stay the real catalogue code: PackageAddonConfigService
        // decides which access methods a plan includes from it. The 2026_09_16
        // catalogue reprice migration seeds the basic/scale/pro rows at migrate
        // time; make room when a test uses one of those codes.
        GymPackage::query()->where('code', $code)->delete();

        $package = GymPackage::query()->create([
            'code' => $code,
            'name' => ucfirst($code),
            'description' => ucfirst($code).' package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => match ($code) {
                'basic' => 49,
                'starter' => 149,
                'growth' => 279,
                'scale' => 479,
                'business' => 799,
                'pro' => 1099,
                default => 49,
            },
            'billing_period' => 'monthly',
            'features' => $features,
            'limits' => $limits,
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin'],
            ],
        ]);
    }

    private function activatePackageAddon(Gym $gym, string $key, int $quantity = 1): GymPackageAddon
    {
        return GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => $key,
            'status' => 'active',
            'quantity' => $quantity,
            'unit_amount_pence' => $key === PackageAddonConfigService::EXTRA_KIOSK ? 2900 : 9900,
            'currency' => 'GBP',
            'stripe_price_id' => 'price_'.$key,
            'stripe_subscription_item_id' => 'si_'.$key,
            'activated_at' => now()->subDay(),
        ]);
    }

    private function authMethodControl(string $html, string $method): string
    {
        $needle = 'data-auth-method="'.$method.'"';
        $methodPosition = strpos($html, $needle);

        $this->assertNotFalse($methodPosition, "Authentication method [{$method}] was not rendered.");

        $controlStart = strrpos(substr($html, 0, $methodPosition), '<label');
        $controlEnd = strpos($html, '</label>', $methodPosition);

        $this->assertNotFalse($controlStart, "Authentication method [{$method}] label start was not found.");
        $this->assertNotFalse($controlEnd, "Authentication method [{$method}] label end was not found.");

        return substr($html, $controlStart, $controlEnd + strlen('</label>') - $controlStart);
    }

    private function terminalSettingsCard(string $html, string $heading): string
    {
        $headingPosition = strpos($html, '>'.$heading.'</h2>');

        $this->assertNotFalse($headingPosition, "Terminal settings card heading [{$heading}] was not rendered.");

        $cardStart = strrpos(substr($html, 0, $headingPosition), '<details');
        $cardEnd = strpos($html, '</details>', $headingPosition);

        $this->assertNotFalse($cardStart, "Terminal settings card start for [{$heading}] was not found.");
        $this->assertNotFalse($cardEnd, "Terminal settings card end for [{$heading}] was not found.");

        return substr($html, $cardStart, $cardEnd + strlen('</details>') - $cardStart);
    }

    private function registerClientCatalogClusterNodes(): void
    {
        ServerNode::query()->create([
            'uuid' => 'client-node-1',
            'name' => 'Client Node',
            'url' => 'https://client.example.test',
            'region' => 'test',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        ServerNode::query()->create([
            'uuid' => 'admin-node-1',
            'name' => 'Admin Node',
            'url' => 'https://admin.example.test',
            'region' => 'test',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.admin_node_uuid', 'admin-node-1');
    }
}
