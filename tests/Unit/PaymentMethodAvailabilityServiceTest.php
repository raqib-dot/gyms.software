<?php

namespace Tests\Unit;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Support\Payments\PaymentSurface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentMethodAvailabilityServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_gocardless_is_available_for_remote_surfaces_and_kiosk_handoff_but_not_direct_kiosk_execution(): void
    {
        $serviceClass = 'App\\Support\\Payments\\PaymentMethodAvailabilityService';

        $this->assertTrue(class_exists($serviceClass), sprintf('Expected service [%s] to exist.', $serviceClass));

        $gym = Gym::factory()->create([
            'settings' => [
                'payments' => [
                    'providers' => [
                        'gocardless' => ['enabled' => true],
                    ],
                    'surfaces' => [
                        'public_website' => ['methods' => ['gocardless']],
                        'member_portal' => ['methods' => ['gocardless']],
                        'kiosk_registration' => [
                            'methods' => ['card_present'],
                            'phone_handoff' => ['gocardless' => true],
                            'pay_at_reception' => true,
                        ],
                    ],
                ],
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'sandbox_token',
            'provider_creditor_id' => 'CR_TEST_1',
            'metadata' => [
                'creditor_verification_status' => 'successful',
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $service = app($serviceClass);

        $this->assertTrue($service->methodIsAvailable($gym, 'public_website', 'gocardless'));
        $this->assertTrue($service->methodIsAvailable($gym, 'member_portal', 'gocardless'));
        $this->assertTrue($service->methodIsAvailable($gym, 'kiosk_registration_handoff', 'gocardless'));
        $this->assertFalse($service->methodIsAvailable($gym, 'kiosk_registration', 'gocardless'));
    }

    public function test_cash_only_setup_keeps_pay_at_reception_available_without_online_providers(): void
    {
        $serviceClass = 'App\\Support\\Payments\\PaymentMethodAvailabilityService';

        $this->assertTrue(class_exists($serviceClass), sprintf('Expected service [%s] to exist.', $serviceClass));

        $gym = Gym::factory()->create([
            'settings' => [
                'payments' => [
                    'providers' => [
                        'stripe' => ['enabled' => false],
                        'gocardless' => ['enabled' => false],
                    ],
                    'surfaces' => [
                        'public_website' => ['methods' => []],
                        'member_portal' => ['methods' => []],
                        'kiosk_registration' => [
                            'methods' => [],
                            'phone_handoff' => ['gocardless' => false],
                            'pay_at_reception' => true,
                        ],
                    ],
                ],
            ],
        ]);

        $service = app($serviceClass);

        $this->assertTrue($service->methodIsAvailable($gym, PaymentSurface::KIOSK_REGISTRATION, 'pay_at_reception'));
        $this->assertFalse($service->methodIsAvailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'stripe'));
        $this->assertFalse($service->methodIsAvailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'gocardless'));
    }

    public function test_stripe_with_revoked_access_is_not_available_despite_healthy_capability_metadata(): void
    {
        $serviceClass = 'App\\Support\\Payments\\PaymentMethodAvailabilityService';

        $gym = Gym::factory()->create([
            'settings' => [
                'payments' => [
                    'providers' => [
                        'stripe' => ['enabled' => true],
                    ],
                    'surfaces' => [
                        'public_website' => ['methods' => ['stripe']],
                    ],
                ],
            ],
        ]);

        $connection = GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_revoked_avail_1',
            'access_token' => 'stripe_token_revoked_avail_1',
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => ['currently_due' => [], 'disabled_reason' => null],
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $this->assertTrue(app($serviceClass)->methodIsAvailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'stripe'));

        $metadata = $connection->metadata;
        $metadata['access_revoked'] = ['reason' => 'token_revoked', 'detected_at' => now()->toIso8601String()];
        $connection->forceFill(['metadata' => $metadata])->save();

        // Fresh service instance: readiness verdicts are memoised per request.
        $this->assertFalse(app($serviceClass)->methodIsAvailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'stripe'));
    }

    public function test_paypal_is_not_available_for_kiosk_registration(): void
    {
        $serviceClass = 'App\\Support\\Payments\\PaymentMethodAvailabilityService';

        $this->assertTrue(class_exists($serviceClass), sprintf('Expected service [%s] to exist.', $serviceClass));

        $gym = Gym::factory()->create([
            'settings' => [
                'payments' => [
                    'providers' => [
                        'paypal' => ['enabled' => true],
                    ],
                    'surfaces' => [
                        'kiosk_registration' => [
                            'methods' => ['paypal'],
                            'pay_at_reception' => true,
                        ],
                    ],
                ],
            ],
        ]);

        $service = app($serviceClass);

        $this->assertFalse($service->methodIsAvailable($gym, 'kiosk_registration', 'paypal'));
        $this->assertSame(
            'PayPal is not offered on kiosk registration terminals.',
            $service->reasonUnavailable($gym, 'kiosk_registration', 'paypal')
        );
    }

    public function test_paypal_stays_available_on_the_website_and_member_portal_once_their_method_lists_are_saved(): void
    {
        // Every screen that saves these lists writes Stripe and GoCardless
        // only. PayPal follows its own switch, not the lists.
        $settings = [
            'integrations' => [
                'paypal' => ['enabled' => true, 'client_id' => 'client_1', 'secret' => 'secret_1'],
            ],
            'payments' => [
                'providers' => [
                    'paypal' => ['enabled' => true],
                ],
                'surfaces' => [
                    'public_website' => ['methods' => ['stripe']],
                    'member_portal' => ['methods' => []],
                ],
            ],
        ];

        $gym = Gym::factory()->create(['settings' => $settings]);
        $service = app(\App\Support\Payments\PaymentMethodAvailabilityService::class);

        $this->assertTrue($service->methodIsAvailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'paypal'));
        $this->assertTrue($service->methodIsAvailable($gym, PaymentSurface::MEMBER_PORTAL, 'paypal'));
        $this->assertFalse($service->methodIsAvailable($gym, PaymentSurface::POS, 'paypal'));

        data_set($settings, 'payments.providers.paypal.enabled', false);
        $gym->forceFill(['settings' => $settings])->save();

        $this->assertSame(
            'PayPal is disabled in Gym Settings > Integrations.',
            $service->reasonUnavailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'paypal')
        );
    }

    public function test_paypal_switched_off_on_integrations_stays_off_when_the_member_payments_flag_still_says_on(): void
    {
        // Reachable on live data: Member Payments saved with PayPal ticked
        // (both flags true), then PayPal switched off on Integrations, which
        // used to store only its own flag. The owner's last action was off.
        $gym = Gym::factory()->create(['settings' => [
            'integrations' => [
                'paypal' => ['enabled' => false, 'client_id' => 'client_1', 'secret' => 'secret_1'],
            ],
            'payments' => [
                'providers' => [
                    'paypal' => ['enabled' => true],
                ],
                'surfaces' => [
                    'public_website' => ['methods' => ['stripe']],
                    'member_portal' => ['methods' => ['stripe']],
                ],
            ],
        ]]);
        $service = app(\App\Support\Payments\PaymentMethodAvailabilityService::class);

        $this->assertSame(
            'PayPal is disabled in Gym Settings > Integrations.',
            $service->reasonUnavailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'paypal')
        );
        $this->assertSame(
            'PayPal is disabled in Gym Settings > Integrations.',
            $service->reasonUnavailable($gym, PaymentSurface::MEMBER_PORTAL, 'paypal')
        );
        $this->assertFalse((bool) data_get($service->forGym($gym), 'providers.paypal.enabled'));
    }

    public function test_paypal_is_not_available_for_kiosk_renewal_surfaces(): void
    {
        $serviceClass = 'App\\Support\\Payments\\PaymentMethodAvailabilityService';

        $this->assertTrue(class_exists($serviceClass), sprintf('Expected service [%s] to exist.', $serviceClass));

        $gym = Gym::factory()->create([
            'settings' => [
                'payments' => [
                    'providers' => [
                        'stripe' => ['enabled' => true],
                        'paypal' => ['enabled' => true],
                    ],
                    'surfaces' => [
                        'kiosk_renewal' => [
                            'methods' => ['card_present', 'paypal'],
                            'pay_at_reception' => true,
                        ],
                    ],
                ],
                'integrations' => [
                    'paypal' => ['enabled' => true, 'client_id' => 'paypal-client', 'secret' => 'paypal-secret'],
                ],
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_test_renewal',
            'access_token' => 'stripe_access_token',
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => [
                    'currently_due' => [],
                ],
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $service = app($serviceClass);

        $this->assertTrue($service->methodIsAvailable($gym, 'kiosk_renewal', 'card_present'));
        $this->assertFalse($service->methodIsAvailable($gym, 'kiosk_renewal', 'paypal'));
        $this->assertSame(
            'PayPal is not offered on kiosk terminals.',
            $service->reasonUnavailable($gym, 'kiosk_renewal', 'paypal')
        );
    }

    public function test_stripe_requires_connected_account_record_when_normalized_settings_are_missing(): void
    {
        $serviceClass = 'App\\Support\\Payments\\PaymentMethodAvailabilityService';

        $this->assertTrue(class_exists($serviceClass), sprintf('Expected service [%s] to exist.', $serviceClass));

        $gym = Gym::factory()->create([
            'settings' => [
                'payments' => [
                    'providers' => [
                        'stripe' => ['enabled' => true],
                    ],
                    'surfaces' => [
                        'public_website' => ['methods' => ['stripe']],
                        'kiosk_registration' => ['methods' => ['card_present']],
                    ],
                ],
                'integrations' => [
                    'stripe' => ['enabled' => true, 'account_id' => 'acct_test_1'],
                    'paypal' => ['enabled' => true, 'client_id' => 'paypal-client', 'secret' => 'paypal-secret'],
                ],
            ],
            'kiosk_settings' => [
                'registration_payment_methods' => ['stripe', 'paypal'],
                'registration_pay_at_reception' => true,
            ],
        ]);

        $service = app($serviceClass);

        $this->assertFalse($service->methodIsAvailable($gym, 'kiosk_registration', 'card_present'));
        $this->assertSame(
            'Stripe checkout is unavailable. Connect Stripe in Gym Settings > Integrations and complete account setup.',
            $service->reasonUnavailable($gym, 'kiosk_registration', 'card_present')
        );
        $this->assertFalse($service->methodIsAvailable($gym, 'public_website', 'stripe'));
        $this->assertFalse($service->methodIsAvailable($gym, 'kiosk_registration', 'paypal'));
        // PayPal is on and has credentials. The saved website list holds
        // Stripe only, as every saved list does, and that no longer hides it.
        $this->assertTrue($service->methodIsAvailable($gym, 'public_website', 'paypal'));
    }

    public function test_stripe_is_available_on_customer_not_present_surfaces_when_enabled_and_healthy(): void
    {
        $serviceClass = 'App\\Support\\Payments\\PaymentMethodAvailabilityService';

        $this->assertTrue(class_exists($serviceClass), sprintf('Expected service [%s] to exist.', $serviceClass));

        $gym = Gym::factory()->create([
            'settings' => [
                'payments' => [
                    'providers' => [
                        'stripe' => ['enabled' => true],
                    ],
                    'surfaces' => [
                        'public_website' => ['methods' => ['stripe']],
                        'member_portal' => ['methods' => ['stripe']],
                        'kiosk_registration' => ['methods' => ['card_present']],
                    ],
                ],
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_test_public_1',
            'access_token' => 'stripe_access_token',
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => [
                    'currently_due' => [],
                ],
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $service = app($serviceClass);

        $this->assertTrue($service->methodIsAvailable($gym, 'public_website', 'stripe'));
        $this->assertTrue($service->methodIsAvailable($gym, 'member_portal', 'stripe'));
        $this->assertFalse($service->methodIsAvailable($gym, 'kiosk_registration', 'stripe'));
        $this->assertTrue($service->methodIsAvailable($gym, 'kiosk_registration', 'card_present'));
    }

    public function test_stripe_remote_availability_refreshes_missing_capability_metadata_when_enabled(): void
    {
        $serviceClass = 'App\\Support\\Payments\\PaymentMethodAvailabilityService';

        $this->assertTrue(class_exists($serviceClass), sprintf('Expected service [%s] to exist.', $serviceClass));

        config()->set('services.stripe.secret', 'sk_test_platform');

        Http::fake([
            'https://api.stripe.com/v1/accounts/acct_refresh_1' => Http::response([
                'id' => 'acct_refresh_1',
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => [
                    'currently_due' => [],
                    'disabled_reason' => null,
                ],
            ], 200),
        ]);

        $gym = Gym::factory()->create([
            'settings' => [
                'payments' => [
                    'providers' => [
                        'stripe' => ['enabled' => true],
                    ],
                    'surfaces' => [
                        'public_website' => ['methods' => ['stripe']],
                        'member_portal' => ['methods' => ['stripe']],
                    ],
                ],
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_refresh_1',
            'access_token' => 'stripe_access_token',
            'metadata' => [],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $service = app($serviceClass);

        $this->assertTrue($service->methodIsAvailable($gym, 'public_website', 'stripe'));
        $this->assertTrue($service->methodIsAvailable($gym, 'member_portal', 'stripe'));

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.stripe.com/v1/accounts/acct_refresh_1';
        });
    }

    public function test_stripe_remote_availability_refreshes_capabilities_using_connected_token_when_platform_secret_missing(): void
    {
        $serviceClass = 'App\\Support\\Payments\\PaymentMethodAvailabilityService';

        $this->assertTrue(class_exists($serviceClass), sprintf('Expected service [%s] to exist.', $serviceClass));

        config()->set('services.stripe.secret', '');

        Http::fake([
            'https://api.stripe.com/v1/account' => Http::response([
                'id' => 'acct_refresh_token_1',
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => [
                    'currently_due' => [],
                    'disabled_reason' => null,
                ],
            ], 200),
        ]);

        $gym = Gym::factory()->create([
            'settings' => [
                'payments' => [
                    'providers' => [
                        'stripe' => ['enabled' => true],
                    ],
                    'surfaces' => [
                        'public_website' => ['methods' => ['stripe']],
                        'member_portal' => ['methods' => ['stripe']],
                    ],
                ],
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_refresh_token_1',
            'access_token' => 'acct_token_refresh_1',
            'metadata' => [],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $service = app($serviceClass);

        $this->assertTrue($service->methodIsAvailable($gym, 'public_website', 'stripe'));
        $this->assertTrue($service->methodIsAvailable($gym, 'member_portal', 'stripe'));

        Http::assertSent(function (HttpRequest $request): bool {
            $authorization = (string) ($request->header('Authorization')[0] ?? '');

            return $request->url() === 'https://api.stripe.com/v1/account'
                && $authorization === 'Bearer acct_token_refresh_1';
        });
    }

    public function test_gocardless_requires_a_healthy_connection_even_when_enabled_in_settings(): void
    {
        $serviceClass = 'App\\Support\\Payments\\PaymentMethodAvailabilityService';

        $this->assertTrue(class_exists($serviceClass), sprintf('Expected service [%s] to exist.', $serviceClass));

        $gym = Gym::factory()->create([
            'settings' => [
                'payments' => [
                    'providers' => [
                        'gocardless' => ['enabled' => true],
                    ],
                    'surfaces' => [
                        'public_website' => ['methods' => ['gocardless']],
                    ],
                ],
            ],
        ]);

        $service = app($serviceClass);

        $this->assertFalse($service->methodIsAvailable($gym, 'public_website', 'gocardless'));
        $this->assertSame(
            'GoCardless is not connected for this gym.',
            $service->reasonUnavailable($gym, 'public_website', 'gocardless')
        );
    }

    public function test_gocardless_is_unavailable_when_creditor_verification_requires_action(): void
    {
        $serviceClass = 'App\\Support\\Payments\\PaymentMethodAvailabilityService';

        $this->assertTrue(class_exists($serviceClass), sprintf('Expected service [%s] to exist.', $serviceClass));

        $gym = Gym::factory()->create([
            'settings' => [
                'payments' => [
                    'providers' => [
                        'gocardless' => ['enabled' => true],
                    ],
                    'surfaces' => [
                        'public_website' => ['methods' => ['gocardless']],
                    ],
                ],
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'sandbox_token',
            'provider_creditor_id' => 'CR_TEST_1',
            'metadata' => [
                'creditor_verification_status' => 'action_required',
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $service = app($serviceClass);

        $this->assertFalse($service->methodIsAvailable($gym, 'public_website', 'gocardless'));
        $this->assertSame(
            'GoCardless account setup is incomplete. Complete verification in Gym Settings > Integrations.',
            $service->reasonUnavailable($gym, 'public_website', 'gocardless')
        );
    }

    public function test_gocardless_is_unavailable_while_creditor_verification_is_in_review(): void
    {
        $serviceClass = 'App\\Support\\Payments\\PaymentMethodAvailabilityService';

        $this->assertTrue(class_exists($serviceClass), sprintf('Expected service [%s] to exist.', $serviceClass));

        $gym = Gym::factory()->create([
            'settings' => [
                'payments' => [
                    'providers' => [
                        'gocardless' => ['enabled' => true],
                    ],
                    'surfaces' => [
                        'public_website' => ['methods' => ['gocardless']],
                    ],
                ],
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'sandbox_token',
            'provider_creditor_id' => 'CR_TEST_2',
            'metadata' => [
                'creditor_verification_status' => 'in_review',
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $service = app($serviceClass);

        $this->assertFalse($service->methodIsAvailable($gym, 'public_website', 'gocardless'));
        $this->assertSame(
            'GoCardless account verification is in review. Payments will be available once verification is approved.',
            $service->reasonUnavailable($gym, 'public_website', 'gocardless')
        );
    }

    public function test_gocardless_is_unavailable_when_creditor_verification_state_is_unknown(): void
    {
        $serviceClass = 'App\\Support\\Payments\\PaymentMethodAvailabilityService';

        $this->assertTrue(class_exists($serviceClass), sprintf('Expected service [%s] to exist.', $serviceClass));

        $gym = Gym::factory()->create([
            'settings' => [
                'payments' => [
                    'providers' => [
                        'gocardless' => ['enabled' => true],
                    ],
                    'surfaces' => [
                        'public_website' => ['methods' => ['gocardless']],
                    ],
                ],
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'sandbox_token',
            'provider_creditor_id' => 'CR_TEST_3',
            'metadata' => [
                'creditor_verification_status' => 'unknown',
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $service = app($serviceClass);

        $this->assertFalse($service->methodIsAvailable($gym, 'public_website', 'gocardless'));
        $this->assertSame(
            'GoCardless account verification status is pending. Finish setup in GoCardless before taking payments.',
            $service->reasonUnavailable($gym, 'public_website', 'gocardless')
        );
    }

    public function test_gocardless_is_unavailable_when_custom_payment_pages_are_disabled(): void
    {
        $serviceClass = 'App\\Support\\Payments\\PaymentMethodAvailabilityService';

        $this->assertTrue(class_exists($serviceClass), sprintf('Expected service [%s] to exist.', $serviceClass));

        $gym = Gym::factory()->create([
            'settings' => [
                'payments' => [
                    'providers' => [
                        'gocardless' => ['enabled' => true],
                    ],
                    'surfaces' => [
                        'public_website' => ['methods' => ['gocardless']],
                    ],
                ],
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'sandbox_token',
            'provider_creditor_id' => 'CR_TEST_4',
            'metadata' => [
                'creditor_verification_status' => 'successful',
                'creditor_custom_payment_pages_enabled' => false,
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $service = app($serviceClass);

        $this->assertFalse($service->methodIsAvailable($gym, 'public_website', 'gocardless'));
        $this->assertSame(
            'GoCardless account setup is incomplete. Complete verification in Gym Settings > Integrations.',
            $service->reasonUnavailable($gym, 'public_website', 'gocardless')
        );
    }

    public function test_gocardless_is_unavailable_when_no_active_scheme_identifiers_are_present(): void
    {
        $serviceClass = 'App\\Support\\Payments\\PaymentMethodAvailabilityService';

        $this->assertTrue(class_exists($serviceClass), sprintf('Expected service [%s] to exist.', $serviceClass));

        $gym = Gym::factory()->create([
            'settings' => [
                'payments' => [
                    'providers' => [
                        'gocardless' => ['enabled' => true],
                    ],
                    'surfaces' => [
                        'public_website' => ['methods' => ['gocardless']],
                    ],
                ],
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'sandbox_token',
            'provider_creditor_id' => 'CR_TEST_5',
            'metadata' => [
                'creditor_verification_status' => 'successful',
                'creditor_scheme_identifier_total' => 0,
                'creditor_active_scheme_identifier_count' => 0,
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $service = app($serviceClass);

        $this->assertFalse($service->methodIsAvailable($gym, 'public_website', 'gocardless'));
        $this->assertSame(
            'GoCardless account setup is incomplete. Complete verification in Gym Settings > Integrations.',
            $service->reasonUnavailable($gym, 'public_website', 'gocardless')
        );
    }
}
