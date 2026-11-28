<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskRegistrationPaymentMethodControlsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        config([
            'app.soft_maintenance_mode' => false,
            'app.url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
            'services.stripe.secret' => 'sk_test_registration',
        ]);
    }

    #[Test]
    public function setup_payments_controls_payment_options_in_the_member_registration_payload(): void
    {

        [, , $link] = $this->createSetupPaymentsOverrideScenario(
            [
                'methods' => ['card_present', 'gocardless_handoff'],
                'pay_at_reception' => true,
            ],
            [
                'registration_payment_methods' => [],
                'registration_pay_at_reception' => false,
            ]
        );

        $response = $this->withHeaders([
            'X-Kiosk-Secret' => (string) $link->secret(),
        ])->get(route('kiosk.register', ['token' => (string) $link->token()]));

        $response->assertOk();
        $response->assertSee('id="kiosk-react-payload"', false);
        $response->assertSee('"paymentOptions":{"registration":', false);
        $response->assertSee('"card_present_enabled":true', false);
        $response->assertSee('"gocardless_handoff_enabled":true', false);
        $response->assertSee('"pay_at_reception_enabled":true', false);
    }

    #[Test]
    public function setup_payments_allows_cash_and_gocardless_handoff_when_terminal_payment_settings_disable_them(): void
    {
        [, $plan, $link] = $this->createSetupPaymentsOverrideScenario(
            [
                'methods' => ['gocardless_handoff'],
                'pay_at_reception' => true,
            ],
            [
                'registration_payment_methods' => [],
                'registration_pay_at_reception' => false,
            ]
        );

        $handoff = $this->postJson(
            '/api/kiosk/' . $link->token() . '/register/member/payment-session',
            [
                'provider' => 'gocardless_handoff',
                'membership_plan_id' => $plan->id,
                'name' => 'Jordan Setup',
                'email' => 'jordan.setup@example.test',
                'phone' => '+447700900111',
                'transactional_consent' => true,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $handoff->assertOk()->assertJson([
            'success' => true,
            'provider' => 'gocardless_handoff',
        ]);

        $registration = $this->postJson(
            '/api/kiosk/' . $link->token() . '/register/member',
            $this->memberRegistrationPayload($plan, [
                'email' => 'cash.' . strtolower(Str::random(6)) . '@example.test',
                'pay_at_reception' => true,
            ]),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $registration->assertCreated()->assertJson([
            'success' => true,
        ]);
    }

    #[Test]
    public function setup_payments_disables_cash_even_when_terminal_payment_settings_enable_it(): void
    {
        [, $plan, $link] = $this->createSetupPaymentsOverrideScenario(
            [
                'methods' => [],
                'pay_at_reception' => false,
            ],
            [
                'registration_payment_methods' => ['card_present', 'gocardless_handoff'],
                'registration_pay_at_reception' => true,
            ]
        );

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/register/member',
            $this->memberRegistrationPayload($plan, [
                'email' => 'blocked.cash.' . strtolower(Str::random(6)) . '@example.test',
                'pay_at_reception' => true,
            ]),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422)->assertJson([
            'success' => false,
            'message' => 'Pay at reception is disabled in Gym Settings > Member Payments.',
        ]);

        $form = $this->withHeaders([
            'X-Kiosk-Secret' => (string) $link->secret(),
        ])->get(route('kiosk.register', ['token' => (string) $link->token()]));

        $form->assertOk();
        $form->assertDontSee('id="pay-at-reception-btn"', false);
        $form->assertSee('"pay_at_reception_enabled":false', false);
    }

    #[Test]
    public function react_member_registration_uses_setup_payment_options_for_payment_controls(): void
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);
        $this->assertStringContainsString('const registrationPaymentOptions = payload.paymentOptions?.registration || {};', $source);
        $this->assertStringContainsString('const cardPaymentEnabled = Boolean', $source);
        $this->assertStringContainsString('const goCardlessHandoffEnabled = Boolean(registrationPaymentOptions.gocardless_handoff_enabled);', $source);
        $this->assertStringContainsString('const payAtReceptionEnabled = registrationPaymentOptions.pay_at_reception_enabled !== false;', $source);
        $this->assertStringContainsString("provider: 'gocardless_handoff'", $source);
        $this->assertStringContainsString('setHandoff(null);', $source);
        // A card captured on the Stripe return settles the plan, so the member
        // must not also be filed as owing at the desk — that billed them twice.
        $this->assertStringContainsString('pay_at_reception: hasPaidPlan && !cardPaid && payAtReceptionEnabled', $source);
        $this->assertStringContainsString('body.payment_provider = payment.provider;', $source);
        // One pay button now, and the availability flags choose which payment it
        // starts. The reader wins wherever there is one: it keeps the member on
        // this page, so the photo and fingerprints they just gave are still in
        // hand when the payment lands.
        $this->assertStringContainsString("const payMethod: 'none' | 'reader' | 'card' | 'reception' = !hasPaidPlan", $source);
        $this->assertStringContainsString(': cardReaderEnabled', $source);
        $this->assertStringContainsString("? 'reader'", $source);
        $this->assertStringContainsString(': cardPaymentEnabled', $source);
        $this->assertStringContainsString('goCardlessHandoffEnabled && !handoff', $source);
    }

    #[Test]
    public function payment_session_rejects_provider_disabled_for_the_specific_kiosk_terminal(): void
    {
        config(['services.stripe.secret' => 'sk_test_registration']);

        $gym = $this->createGymWithRegistrationKioskPackage([
            'integrations' => [
                'stripe' => [
                    'enabled' => true,
                    'account_id' => 'acct_test_kiosk',
                ],
            ],
        ]);
        $this->connectStripe($gym, 'acct_test_kiosk');

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 19.99,
            'currency' => 'GBP',
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'enabled' => true,
                'registration_payment_methods' => ['paypal'],
                'registration_pay_at_reception' => true,
            ],
        ]);

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/register/member/payment-session',
            [
                'provider' => 'stripe',
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422)->assertJson([
            'success' => false,
            'message' => 'Stripe checkout is disabled for this kiosk terminal in Gym Settings > Terminals.',
        ]);
    }

    #[Test]
    public function payment_session_rejects_provider_when_globally_disabled_in_integrations(): void
    {
        config(['services.stripe.secret' => 'sk_test_registration']);

        $gym = $this->createGymWithRegistrationKioskPackage([
            'integrations' => [
                'stripe' => [
                    'enabled' => false,
                    'account_id' => 'acct_test_kiosk',
                ],
            ],
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 24.99,
            'currency' => 'GBP',
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'enabled' => true,
                'registration_payment_methods' => ['stripe'],
                'registration_pay_at_reception' => true,
            ],
        ]);

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/register/member/payment-session',
            [
                'provider' => 'stripe',
                'membership_plan_id' => $plan->id,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422)->assertJson([
            'success' => false,
            'message' => 'Stripe checkout is disabled in Gym Settings > Integrations.',
        ]);
    }

    #[Test]
    public function paid_registration_rejects_pay_at_reception_when_disabled_for_the_kiosk_terminal(): void
    {
        $gym = $this->createGymWithRegistrationKioskPackage();

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 29.99,
            'currency' => 'GBP',
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'enabled' => true,
                'registration_payment_methods' => ['stripe'],
                'registration_pay_at_reception' => false,
            ],
        ]);

        $payload = [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'no.reception.' . strtolower(Str::random(6)) . '@example.com',
            'phone' => '+447700900000',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'John Doe',
            'emergency_contact_phone' => '+447700900001',
            'marketing_consent' => false,
            'transactional_consent' => true,
            'waiver_accepted' => true,
            'membership_plan_id' => $plan->id,
            'photo_data' => 'data:image/jpeg;base64,' . base64_encode('fake-image-bytes'),
            'pay_at_reception' => true,
        ];

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/register/member',
            $payload,
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422)->assertJson([
            'success' => false,
            'message' => 'Pay at reception is disabled for this kiosk terminal in Gym Settings > Terminals.',
        ]);
    }

    #[Test]
    public function kiosk_link_settings_update_persists_registration_payment_methods(): void
    {
        $gym = $this->createGymWithRegistrationKioskPackage([
            'payments' => [
                'providers' => [
                    'gocardless' => ['enabled' => true],
                    'stripe' => ['enabled' => true],
                ],
            ],
            'integrations' => [
                'stripe' => [
                    'enabled' => true,
                    'account_id' => 'acct_kiosk_test',
                ],
            ],
        ]);
        $this->connectGoCardless($gym);
        $this->connectStripe($gym, 'acct_kiosk_test');

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'enabled' => true,
                'allow_guest_checkin' => true,
                'require_waiver' => true,
                'show_feedback_prompt' => true,
                'registration_payment_methods' => ['card_present', 'gocardless_handoff'],
                'registration_pay_at_reception' => true,
                'check_in_methods' => ['pin', 'qr_code'],
                'idle_timeout' => 60,
                'theme' => 'dark',
            ],
        ]);

        $this->actingAs($owner)->put(
            route('settings.kiosk.links.settings.update', ['type' => KioskLink::TYPE_REGISTRATION]),
            [
                '__terminal_type' => KioskLink::TYPE_REGISTRATION,
                'link_id' => $link->id,
                'enabled' => 1,
                'plus_enabled' => 0,
                'allow_guest_checkin' => 1,
                'require_waiver' => 1,
                'show_feedback_prompt' => 1,
                'registration_fingerprint_precheck' => 1,
                'registration_require_email_otp' => 0,
                'registration_collect_fingerprint' => 0,
                'registration_collect_photo' => 0,
                'registration_payment_methods_present' => 1,
                'registration_payment_methods' => ['card_present', 'gocardless_handoff'],
                'registration_pay_at_reception' => 0,
                'idle_timeout' => 90,
                'theme' => 'dark',
                'check_in_methods' => ['pin', 'qr_code'],
            ]
        )->assertRedirect();

        $link->refresh();
        $settings = is_array($link->settings) ? $link->settings : [];

        $this->assertSame(['card_present', 'gocardless_handoff'], array_values($settings['registration_payment_methods'] ?? []));
        $this->assertFalse((bool) ($settings['registration_pay_at_reception'] ?? true));
        $this->assertFalse((bool) ($settings['registration_collect_photo'] ?? true));
    }

    #[Test]
    public function kiosk_link_settings_page_uses_card_and_gocardless_language_without_paypal(): void
    {
        $gym = $this->createGymWithRegistrationKioskPackage([
            'payments' => [
                'providers' => [
                    'gocardless' => ['enabled' => true],
                    'stripe' => ['enabled' => true],
                    'paypal' => ['enabled' => true],
                ],
            ],
            'integrations' => [
                'stripe' => [
                    'enabled' => true,
                    'account_id' => 'acct_kiosk_test',
                ],
            ],
        ]);
        $this->connectGoCardless($gym);
        $this->connectStripe($gym, 'acct_kiosk_test');

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'enabled' => true,
                'allow_guest_checkin' => true,
                'require_waiver' => true,
                'show_feedback_prompt' => true,
                'registration_payment_methods' => ['card_present', 'gocardless_handoff'],
                'registration_pay_at_reception' => true,
                'check_in_methods' => ['pin', 'qr_code'],
                'idle_timeout' => 60,
                'theme' => 'dark',
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.kiosk.links.index'));

        $response->assertOk();
        $response->assertSeeText('Card payment');
        $response->assertSeeText('Send GoCardless payment setup to member phone');
        $response->assertSeeText('Pay at reception');
        $response->assertDontSeeText('PayPal');
    }

    #[Test]
    public function kiosk_link_settings_update_filters_out_globally_disabled_payment_methods(): void
    {
        $gym = $this->createGymWithRegistrationKioskPackage([
            'payments' => [
                'providers' => [
                    'gocardless' => ['enabled' => false],
                    'stripe' => ['enabled' => false],
                ],
            ],
            'integrations' => [
                'stripe' => ['enabled' => false],
            ],
        ]);
        $this->connectGoCardless($gym);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'enabled' => true,
                'allow_guest_checkin' => true,
                'require_waiver' => true,
                'show_feedback_prompt' => true,
                'registration_payment_methods' => ['card_present'],
                'registration_pay_at_reception' => true,
                'check_in_methods' => ['pin', 'qr_code'],
                'idle_timeout' => 60,
                'theme' => 'dark',
            ],
        ]);

        $this->actingAs($owner)->put(
            route('settings.kiosk.links.settings.update', ['type' => KioskLink::TYPE_REGISTRATION]),
            [
                '__terminal_type' => KioskLink::TYPE_REGISTRATION,
                'link_id' => $link->id,
                'enabled' => 1,
                'plus_enabled' => 0,
                'allow_guest_checkin' => 1,
                'require_waiver' => 1,
                'show_feedback_prompt' => 1,
                'registration_fingerprint_precheck' => 0,
                'registration_require_email_otp' => 0,
                'registration_collect_fingerprint' => 0,
                'registration_payment_methods_present' => 1,
                'registration_payment_methods' => ['card_present', 'gocardless_handoff'],
                'registration_pay_at_reception' => 1,
                'idle_timeout' => 90,
                'theme' => 'dark',
                'check_in_methods' => ['pin', 'qr_code'],
            ]
        )->assertRedirect();

        $link->refresh();
        $settings = is_array($link->settings) ? $link->settings : [];

        $this->assertSame([], array_values($settings['registration_payment_methods'] ?? []));
    }

    #[Test]
    public function issuing_a_check_in_terminal_license_does_not_crash_when_gocardless_storage_is_missing(): void
    {
        $gym = $this->createGymWithRegistrationKioskPackage();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        Schema::dropIfExists('gym_payment_connections');
        // storageReady memoizes "yes" per process; the setup above may already
        // have asked, so the drop must forget that answer.
        GymPaymentConnection::flushStorageReadyMemo();

        $response = $this->actingAs($owner)->post(
            route('settings.kiosk.links.rotate', ['type' => KioskLink::TYPE_CHECK_IN])
        );

        $response->assertRedirect();
        $response->assertSessionHas('success', 'Terminal license issued.');

        $this->assertNotNull(
            KioskLink::query()
                ->where('gym_id', $gym->id)
                ->where('type', KioskLink::TYPE_CHECK_IN)
                ->whereNull('revoked_at')
                ->first()
        );
    }

    /**
     * @return array{0: Gym, 1: MembershipPlan, 2: KioskLink}
     */
    private function createSetupPaymentsOverrideScenario(array $surfaceSettings, array $terminalSettings): array
    {
        $gym = $this->createGymWithRegistrationKioskPackage([
            'payments' => [
                'providers' => [
                    'gocardless' => ['enabled' => true],
                    'stripe' => ['enabled' => true],
                ],
                'surfaces' => [
                    'kiosk_registration' => $surfaceSettings,
                ],
            ],
            'integrations' => [
                'stripe' => [
                    'enabled' => true,
                    'account_id' => 'acct_setup_payments',
                ],
            ],
        ]);
        $this->connectGoCardless($gym);
        $this->connectStripe($gym, 'acct_setup_payments');

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 20,
            'currency' => 'GBP',
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => array_merge([
                'enabled' => true,
                'registration_payment_methods' => [],
                'registration_pay_at_reception' => false,
            ], $terminalSettings),
        ]);

        return [$gym, $plan, $link];
    }

    private function memberRegistrationPayload(MembershipPlan $plan, array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Jane',
            'last_name' => 'Setup',
            'email' => 'setup.' . strtolower(Str::random(6)) . '@example.test',
            'phone' => '+447700900000',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'John Setup',
            'emergency_contact_phone' => '+447700900001',
            'marketing_consent' => false,
            'transactional_consent' => true,
            'waiver_accepted' => true,
            'membership_plan_id' => $plan->id,
            'photo_data' => 'data:image/jpeg;base64,' . base64_encode('fake-image-bytes'),
            'pay_at_reception' => false,
        ], $overrides);
    }

    private function createGymWithRegistrationKioskPackage(array $settings = []): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(Str::random(8)),
            'name' => 'Registration package',
            'description' => 'Registration package',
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
                'kiosk_register_enabled' => true,
                'fingerprint' => false,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 1,
                'kiosk_register_licenses' => 1,
            ],
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'settings' => $settings,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);
    }

    private function connectGoCardless(Gym $gym): void
    {
        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'sandbox_token',
            'provider_creditor_id' => 'CR_TEST_1',
            'metadata' => [
                'creditor_verification_status' => 'successful',
                'creditor_custom_payment_pages_enabled' => true,
                'creditor_scheme_identifier_total' => 1,
                'creditor_active_scheme_identifier_count' => 1,
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    private function connectStripe(Gym $gym, string $providerAccountId): void
    {
        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => $providerAccountId,
            'access_token' => 'stripe_access_token',
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => [
                    'currently_due' => [],
                    'disabled_reason' => null,
                ],
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }
}
