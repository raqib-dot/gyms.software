<?php

namespace Tests\Feature\Settings;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every terminal licence is issued with its own copy of the four switches on
 * Settings → Access, and the kiosk reads that copy before the gym's. A rule
 * changed on the page has to land on those copies, and the guest sign-in
 * endpoint has to answer the way the terminal's own screen does.
 */
class AccessRulesReachTerminalsTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class]);
        Http::preventStrayRequests();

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
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signout_enabled' => true,
                'kiosk_register_enabled' => true,
            ],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin'],
            ],
        ]);
        $this->owner = User::factory()->gymOwner()->create(['gym_id' => $this->gym->id]);
    }

    #[Test]
    public function a_rule_changed_on_the_access_page_changes_on_every_terminal_that_holds_its_own_copy(): void
    {
        $checkIn = $this->link(KioskLink::TYPE_CHECK_IN, $this->issuedSnapshot());
        $registration = $this->link(KioskLink::TYPE_REGISTRATION, $this->issuedSnapshot());

        $this->save([
            'allow_guest_checkin' => false,
            'registration_fingerprint_precheck' => false,
            'registration_require_email_otp' => true,
            'registration_collect_photo' => false,
        ]);

        foreach ([$checkIn, $registration] as $link) {
            $settings = $link->fresh()->settings;

            $this->assertFalse($settings['allow_guest_checkin']);
            $this->assertFalse($settings['registration_fingerprint_precheck']);
            $this->assertTrue($settings['registration_require_email_otp']);
            $this->assertFalse($settings['registration_collect_photo']);

            // Nothing else on the terminal moves.
            $this->assertSame(['pin'], $settings['check_in_methods']);
            $this->assertSame(90, $settings['idle_timeout']);
        }
    }

    #[Test]
    public function guests_switched_off_on_the_access_page_are_off_on_the_terminal_screen_and_at_submit(): void
    {
        $link = $this->link(KioskLink::TYPE_CHECK_IN, $this->issuedSnapshot());

        $this->guest($link)->assertOk()->assertJsonPath('success', true);

        $this->save(['allow_guest_checkin' => false]);

        // The same value drives the guest tiles, so the form is never offered
        // only to be refused once it is filled in.
        $this->assertFalse($link->fresh()->settings['allow_guest_checkin']);
        $this->guest($link)->assertStatus(403)->assertJsonPath('success', false);
    }

    #[Test]
    public function a_rule_left_as_it_was_does_not_overwrite_a_terminal_set_differently(): void
    {
        $link = $this->link(KioskLink::TYPE_REGISTRATION, array_merge($this->issuedSnapshot(), [
            'registration_require_email_otp' => true,
            'registration_collect_photo' => false,
        ]));

        // Only the lockout changes; the four switches go back as they were.
        $this->save(['pin_max_attempts' => 8]);

        $settings = $link->fresh()->settings;
        $this->assertTrue($settings['registration_require_email_otp']);
        $this->assertFalse($settings['registration_collect_photo']);
    }

    #[Test]
    public function a_terminal_with_no_copy_of_a_rule_and_a_revoked_licence_are_left_alone(): void
    {
        // A check-out card drops the guest switch when it is saved, so the
        // gym's value already reaches it.
        $checkOut = $this->link(KioskLink::TYPE_CHECK_OUT, ['enabled' => true, 'check_in_methods' => ['pin']]);
        $legacy = $this->link(KioskLink::TYPE_CHECK_IN, null);
        $revoked = $this->link(KioskLink::TYPE_CHECK_IN, $this->issuedSnapshot(), revoked: true);

        $this->save(['allow_guest_checkin' => false]);

        $this->assertSame(['enabled' => true, 'check_in_methods' => ['pin']], $checkOut->fresh()->settings);
        $this->assertNull($legacy->fresh()->settings);
        $this->assertTrue($revoked->fresh()->settings['allow_guest_checkin']);
    }

    #[Test]
    public function a_terminal_switched_on_for_guests_takes_them_while_the_gym_default_is_off(): void
    {
        $this->gym->forceFill([
            'kiosk_settings' => array_merge($this->gym->kiosk_settings, ['allow_guest_checkin' => false]),
        ])->save();

        $link = $this->link(KioskLink::TYPE_CHECK_IN, array_merge($this->issuedSnapshot(), [
            'allow_guest_checkin' => true,
        ]));

        $this->guest($link)->assertOk()->assertJsonPath('success', true);

        $this->assertSame(1, CheckIn::query()->where('gym_id', $this->gym->id)->where('status', 'success')->count());
    }

    #[Test]
    public function a_terminal_switched_off_for_guests_refuses_them_while_the_gym_default_is_on(): void
    {
        $link = $this->link(KioskLink::TYPE_CHECK_IN, array_merge($this->issuedSnapshot(), [
            'allow_guest_checkin' => false,
        ]));

        $this->guest($link)->assertStatus(403)->assertJsonPath('success', false);
    }

    #[Test]
    public function the_migration_switches_guests_off_on_terminals_of_gyms_that_already_had_them_off(): void
    {
        // Until now the gym's switch refused the guest at submit whatever the
        // terminal said, so these terminals keep refusing.
        $this->gym->forceFill([
            'kiosk_settings' => array_merge($this->gym->kiosk_settings, ['allow_guest_checkin' => false]),
        ])->save();
        $off = $this->link(KioskLink::TYPE_CHECK_IN, $this->issuedSnapshot());
        $revoked = $this->link(KioskLink::TYPE_CHECK_IN, $this->issuedSnapshot(), revoked: true);

        $otherGym = Gym::factory()->create(['kiosk_settings' => ['allow_guest_checkin' => true]]);
        $on = KioskLink::factory()->create(['gym_id' => $otherGym->id, 'settings' => $this->issuedSnapshot()]);

        $unsetGym = Gym::factory()->create(['kiosk_settings' => null]);
        $unset = KioskLink::factory()->create(['gym_id' => $unsetGym->id, 'settings' => $this->issuedSnapshot()]);

        $migration = require database_path('migrations/2026_10_03_210000_switch_guest_sign_in_off_on_terminals_of_gyms_that_have_it_off.php');
        $migration->up();

        $settings = $off->fresh()->settings;
        $this->assertFalse($settings['allow_guest_checkin']);
        $this->assertSame(90, $settings['idle_timeout']);
        $this->assertTrue($settings['registration_collect_photo']);

        $this->assertTrue($revoked->fresh()->settings['allow_guest_checkin']);
        $this->assertTrue($on->fresh()->settings['allow_guest_checkin']);
        $this->assertTrue($unset->fresh()->settings['allow_guest_checkin']);

        $this->guest($off)->assertStatus(403);
    }

    /**
     * What a licence holds straight after it is issued, as far as this page
     * is concerned: its own copy of all four switches, plus the rest.
     *
     * @return array<string, mixed>
     */
    private function issuedSnapshot(): array
    {
        return [
            'enabled' => true,
            'allow_guest_checkin' => true,
            'require_waiver' => true,
            'registration_fingerprint_precheck' => true,
            'registration_require_email_otp' => false,
            'registration_collect_photo' => true,
            'idle_timeout' => 90,
            'check_in_methods' => ['pin'],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $settings
     */
    private function link(string $type, ?array $settings, bool $revoked = false): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $this->gym->id,
            'type' => $type,
            'settings' => $settings,
            'revoked_at' => $revoked ? now() : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function save(array $rules): void
    {
        $this->actingAs($this->owner)
            ->putJson(route('settings.access.update'), [
                'relay' => [
                    'name' => 'Front turnstile',
                    'location' => '',
                    'relay_driver' => 'mqtt_gateway',
                    'relay_gateway_url' => 'http://127.0.0.1:8787',
                    'relay_gateway_token' => 'change-me',
                    'mqtt_topic_prefix' => '/dingtian/relay100',
                    'relay_channel' => 1,
                    'relay_pulse_ms' => 1000,
                    'relay_contact_mode' => 'normally_open',
                    'kiosk_terminal_ids' => 'front-kiosk-1',
                ],
                'rules' => array_merge([
                    'pin_max_attempts' => 5,
                    'pin_lockout_minutes' => 5,
                    'allow_guest_checkin' => true,
                    'registration_fingerprint_precheck' => true,
                    'registration_require_email_otp' => false,
                    'registration_collect_photo' => true,
                ], $rules),
            ])
            ->assertOk();
    }

    private function guest(KioskLink $link): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/kiosk/'.$link->token().'/check-in/guest', [
            'name' => 'Vera Visitor '.Str::random(4),
            'transactional_consent' => 1,
            'waiver_accepted' => 1,
        ], ['X-Kiosk-Secret' => (string) $link->secret()]);
    }
}
