<?php

namespace Tests\Feature\Settings;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\User;
use App\Services\StripeConnectedAccountService;
use App\Support\Payments\GymPaymentMethods;
use App\Support\Payments\PaymentMethodAvailabilityService;
use App\Support\Payments\PaymentSurface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

class PaymentIntegrationTestActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        // The Stripe SDK keeps its HTTP client in a static.
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    public function test_owner_can_toggle_stripe_integration_enabled_state(): void
    {
        $owner = $this->createOwner([
            'integrations' => [
                'stripe' => [
                    'enabled' => true,
                    'environment' => 'sandbox',
                ],
            ],
            'payments' => [
                'providers' => [
                    'stripe' => [
                        'enabled' => true,
                    ],
                ],
                'surfaces' => [
                    'public_website' => [
                        'methods' => [],
                    ],
                    'member_portal' => [
                        'methods' => [],
                    ],
                ],
            ],
        ]);

        $disableResponse = $this->actingAs($owner)->put(route('settings.integrations.stripe.update'), [
            'enabled' => '0',
            'environment' => 'sandbox',
        ]);
        $disableResponse->assertRedirect();

        $gym = Gym::query()->findOrFail($owner->gym_id);
        $this->assertFalse((bool) $gym->getSetting('integrations.stripe.enabled', true));
        $this->assertFalse((bool) data_get($gym->settings, 'payments.providers.stripe.enabled', true));
        $this->assertSame([], data_get($gym->settings, 'payments.surfaces.public_website.methods', []));
        $this->assertSame([], data_get($gym->settings, 'payments.surfaces.member_portal.methods', []));

        $enableResponse = $this->actingAs($owner)->put(route('settings.integrations.stripe.update'), [
            'enabled' => '1',
            'environment' => 'sandbox',
        ]);
        $enableResponse->assertRedirect();

        $gym = Gym::query()->findOrFail($owner->gym_id);
        $this->assertTrue((bool) $gym->getSetting('integrations.stripe.enabled', false));
        $this->assertTrue((bool) data_get($gym->settings, 'payments.providers.stripe.enabled', false));
        $this->assertContains('stripe', data_get($gym->settings, 'payments.surfaces.public_website.methods', []));
        $this->assertContains('stripe', data_get($gym->settings, 'payments.surfaces.member_portal.methods', []));
    }

    public function test_owner_can_toggle_gocardless_integration_enabled_state(): void
    {
        $owner = $this->createOwner([
            'integrations' => [
                'gocardless' => [
                    'enabled' => true,
                ],
            ],
            'payments' => [
                'providers' => [
                    'gocardless' => [
                        'enabled' => true,
                    ],
                ],
                'surfaces' => [
                    'public_website' => [
                        'methods' => [],
                    ],
                    'member_portal' => [
                        'methods' => [],
                    ],
                ],
            ],
        ]);

        $disableResponse = $this->actingAs($owner)->put(route('settings.integrations.gocardless.update'), [
            'enabled' => '0',
        ]);
        $disableResponse->assertRedirect();

        $gym = Gym::query()->findOrFail($owner->gym_id);
        $this->assertFalse((bool) $gym->getSetting('integrations.gocardless.enabled', true));
        $this->assertFalse((bool) data_get($gym->settings, 'payments.providers.gocardless.enabled', true));
        $this->assertSame([], data_get($gym->settings, 'payments.surfaces.public_website.methods', []));
        $this->assertSame([], data_get($gym->settings, 'payments.surfaces.member_portal.methods', []));

        $enableResponse = $this->actingAs($owner)->put(route('settings.integrations.gocardless.update'), [
            'enabled' => '1',
        ]);
        $enableResponse->assertRedirect();

        $gym = Gym::query()->findOrFail($owner->gym_id);
        $this->assertTrue((bool) $gym->getSetting('integrations.gocardless.enabled', false));
        $this->assertTrue((bool) data_get($gym->settings, 'payments.providers.gocardless.enabled', false));
        $this->assertContains('gocardless', data_get($gym->settings, 'payments.surfaces.public_website.methods', []));
        $this->assertContains('gocardless', data_get($gym->settings, 'payments.surfaces.member_portal.methods', []));
    }

    public function test_saving_one_provider_switch_keeps_the_other_connected_provider_on_the_website(): void
    {
        // Neither gym has saved a switch before, so the website and member
        // portal have no saved method list and offer whatever is connected.
        // The first save writes that list and must not leave the other
        // provider out of it.
        foreach (['stripe' => 'gocardless', 'gocardless' => 'stripe'] as $saved => $other) {
            $owner = $this->createOwner();
            $this->connectStripeAndGoCardless((int) $owner->gym_id);

            $this->actingAs($owner)->put(route('settings.integrations.'.$saved.'.update'), [
                'enabled' => '1',
            ])->assertRedirect();

            $gym = Gym::query()->findOrFail($owner->gym_id);
            $availability = app(PaymentMethodAvailabilityService::class);

            foreach ([PaymentSurface::PUBLIC_WEBSITE, PaymentSurface::MEMBER_PORTAL] as $surface) {
                $this->assertTrue($availability->methodIsAvailable($gym, $surface, $saved));
                $this->assertTrue(
                    $availability->methodIsAvailable($gym, $surface, $other),
                    sprintf('Saving the %s switch took %s off %s.', $saved, $other, $surface)
                );
            }
        }
    }

    public function test_owner_can_update_paypal_environment_setting(): void
    {
        $owner = $this->createOwner([
            'integrations' => [
                'paypal' => [
                    'enabled' => true,
                    'client_id' => 'client_before',
                    'secret' => 'secret_before',
                    'environment' => 'sandbox',
                ],
            ],
        ]);

        $response = $this->actingAs($owner)->put(route('settings.integrations.paypal.update'), [
            'enabled' => '1',
            'client_id' => 'client_live_001',
            'secret' => 'secret_live_001',
            'environment' => 'live',
        ]);

        $response->assertRedirect();

        $gym = Gym::query()->findOrFail($owner->gym_id);
        $this->assertSame('client_live_001', (string) $gym->getSetting('integrations.paypal.client_id', ''));
        $this->assertSame('secret_live_001', (string) $gym->getSetting('integrations.paypal.secret', ''));
        $this->assertSame('live', (string) $gym->getSetting('integrations.paypal.environment', ''));
    }

    public function test_a_paypal_save_without_the_key_fields_keeps_the_saved_keys(): void
    {
        $owner = $this->createOwner([
            'integrations' => [
                'paypal' => [
                    'enabled' => true,
                    'client_id' => 'client_1',
                    'secret' => 'secret_1',
                    'environment' => 'live',
                ],
            ],
        ]);

        // Only the switch is sent, as a client that does not show the key
        // fields would send it.
        $this->actingAs($owner)
            ->put(route('settings.integrations.paypal.update'), ['enabled' => '0'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $gym = Gym::query()->findOrFail($owner->gym_id);
        $this->assertFalse((bool) $gym->getSetting('integrations.paypal.enabled', true));
        $this->assertSame('client_1', $gym->getSetting('integrations.paypal.client_id'));
        $this->assertSame('secret_1', $gym->getSetting('integrations.paypal.secret'));
        $this->assertSame('live', $gym->getSetting('integrations.paypal.environment'));

        // The page's own form always sends both fields; emptied ones still
        // remove the keys.
        $this->actingAs($owner)
            ->put(route('settings.integrations.paypal.update'), ['enabled' => '0', 'client_id' => '', 'secret' => ''])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $gym = Gym::query()->findOrFail($owner->gym_id);
        $this->assertNull($gym->getSetting('integrations.paypal.client_id'));
        $this->assertNull($gym->getSetting('integrations.paypal.secret'));
    }

    public function test_the_paypal_switch_on_integrations_still_works_after_member_payments_was_saved(): void
    {
        // Saving Member Payments stores payments.providers.paypal.enabled,
        // which checkout reads first. The Integrations switch has to write
        // it too, or it stops doing anything from then on.
        $owner = $this->createOwner([
            'integrations' => [
                'paypal' => [
                    'enabled' => true,
                    'client_id' => 'client_1',
                    'secret' => 'secret_1',
                    'environment' => 'sandbox',
                ],
            ],
            'payments' => [
                'providers' => [
                    'paypal' => ['enabled' => true],
                ],
            ],
        ]);
        $availability = app(PaymentMethodAvailabilityService::class);
        $form = ['client_id' => 'client_1', 'secret' => 'secret_1', 'environment' => 'sandbox'];

        $this->actingAs($owner)
            ->put(route('settings.integrations.paypal.update'), ['enabled' => '0'] + $form)
            ->assertRedirect();

        $this->assertSame(
            'PayPal is disabled in Gym Settings > Integrations.',
            $availability->reasonUnavailable(Gym::query()->findOrFail($owner->gym_id), PaymentSurface::PUBLIC_WEBSITE, 'paypal')
        );

        $this->actingAs($owner)
            ->put(route('settings.integrations.paypal.update'), ['enabled' => '1'] + $form)
            ->assertRedirect();

        $this->assertTrue(
            $availability->methodIsAvailable(Gym::query()->findOrFail($owner->gym_id), PaymentSurface::PUBLIC_WEBSITE, 'paypal')
        );
    }

    public function test_switching_a_provider_on_here_restores_its_kiosk_registration_options(): void
    {
        $owner = $this->createOwner();
        $gym = Gym::query()->findOrFail($owner->gym_id);

        // Member Payments saved with both providers off: the kiosk options are
        // stored as off.
        app(GymPaymentMethods::class)->apply($gym, [GymPaymentMethods::CASH]);

        $this->actingAs($owner)
            ->put(route('settings.integrations.stripe.update'), ['enabled' => '1', 'environment' => 'sandbox'])
            ->assertRedirect();
        $this->actingAs($owner)
            ->put(route('settings.integrations.gocardless.update'), ['enabled' => '1'])
            ->assertRedirect();

        $gym = Gym::query()->findOrFail($owner->gym_id);
        $this->assertEqualsCanonicalizing(
            ['card_present', 'gocardless_handoff'],
            data_get($gym->settings, 'payments.surfaces.kiosk_registration.methods')
        );
        $this->assertTrue(data_get($gym->settings, 'payments.surfaces.kiosk_registration.phone_handoff.gocardless'));
        $this->assertTrue((bool) data_get($gym->settings, 'payments.surfaces.kiosk_registration.pay_at_reception'));

        $this->actingAs($owner)
            ->put(route('settings.integrations.stripe.update'), ['enabled' => '0', 'environment' => 'sandbox'])
            ->assertRedirect();
        $this->actingAs($owner)
            ->put(route('settings.integrations.gocardless.update'), ['enabled' => '0'])
            ->assertRedirect();

        $gym = Gym::query()->findOrFail($owner->gym_id);
        $this->assertSame([], data_get($gym->settings, 'payments.surfaces.kiosk_registration.methods'));
        $this->assertFalse(data_get($gym->settings, 'payments.surfaces.kiosk_registration.phone_handoff.gocardless'));
    }

    public function test_switching_a_provider_here_leaves_kiosk_options_alone_until_they_have_been_saved(): void
    {
        $owner = $this->createOwner();

        $this->actingAs($owner)
            ->put(route('settings.integrations.stripe.update'), ['enabled' => '1', 'environment' => 'sandbox'])
            ->assertRedirect();
        $this->actingAs($owner)
            ->put(route('settings.integrations.gocardless.update'), ['enabled' => '1'])
            ->assertRedirect();

        // A gym that never saved its kiosk options keeps using the terminal
        // settings; nothing is written for it here.
        $gym = Gym::query()->findOrFail($owner->gym_id);
        $this->assertNull(data_get($gym->settings, 'payments.surfaces.kiosk_registration.methods'));
        $this->assertNull(data_get($gym->settings, 'payments.surfaces.kiosk_registration.phone_handoff.gocardless'));
    }

    public function test_owner_can_run_stripe_integration_test(): void
    {
        Http::fake([
            'https://api.stripe.com/v1/account' => Http::response([
                'id' => 'acct_test_123',
                'object' => 'account',
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => [
                    'currently_due' => [],
                    'disabled_reason' => null,
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();

        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_test_123',
            'access_token' => 'stripe_access_token',
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => ['currently_due' => []],
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $response = $this->actingAs($owner)->post(route('settings.integrations.stripe.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('success');

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.stripe.com/v1/account'
                && ((string) ($request->header('Authorization')[0] ?? '')) === 'Bearer stripe_access_token';
        });
    }

    public function test_owner_stripe_test_fails_when_connected_token_resolves_to_different_account(): void
    {
        Http::fake([
            'https://api.stripe.com/v1/account' => Http::response([
                'id' => 'acct_other_999',
                'object' => 'account',
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => [
                    'currently_due' => [],
                    'disabled_reason' => null,
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();

        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_test_123',
            'access_token' => 'stripe_access_token',
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => ['currently_due' => []],
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $response = $this->actingAs($owner)->post(route('settings.integrations.stripe.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('error');
    }

    public function test_the_stripe_test_passes_for_an_account_the_platform_created(): void
    {
        // The platform key charges an account the platform created, so the
        // row holds no access token and never will.
        $owner = $this->createOwner();
        $this->connectPlatformStripeAccount((int) $owner->gym_id);

        $stripe = FakeStripeHttpClient::install();
        $stripe->stub('GET', '/v2/core/accounts/acct_platform_123', $this->platformAccountBody(ready: true));

        $response = $this->actingAs($owner)->post(route('settings.integrations.stripe.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionMissing('error');
        $this->assertStringContainsString('acct_platform_123', (string) session('success'));
        $stripe->assertCalled('GET', '/v2/core/accounts/acct_platform_123');
    }

    public function test_the_stripe_test_for_a_platform_account_reports_what_stripe_says_now(): void
    {
        // The stored copy says ready; Stripe has since switched charges off.
        $owner = $this->createOwner();
        $this->connectPlatformStripeAccount((int) $owner->gym_id);

        FakeStripeHttpClient::install()
            ->stub('GET', '/v2/core/accounts/acct_platform_123', $this->platformAccountBody(ready: false));

        $response = $this->actingAs($owner)->post(route('settings.integrations.stripe.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionMissing('success');
        $error = (string) session('error');
        $this->assertStringContainsString(__('settings.integration.verification_messages.stripe_incomplete_setup'), $error);
        $this->assertStringNotContainsString('token is missing', $error);
        $this->assertStringNotContainsString('Reconnect', $error);
    }

    public function test_the_stripe_test_for_a_platform_account_fails_when_stripe_cannot_be_read(): void
    {
        $owner = $this->createOwner();
        $this->connectPlatformStripeAccount((int) $owner->gym_id);

        FakeStripeHttpClient::install()
            ->stubError('GET', '/v2/core/accounts/acct_platform_123', [
                'code' => 'not_found',
                'message' => 'No such account: acct_platform_123',
            ], 404);

        $response = $this->actingAs($owner)->post(route('settings.integrations.stripe.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionMissing('success');
        $error = (string) session('error');
        $this->assertStringStartsWith('Stripe test failed: ', $error);
        $this->assertStringContainsString('No such account: acct_platform_123', $error);
        $this->assertStringNotContainsString('token is missing', $error);
        $this->assertStringNotContainsString('Reconnect', $error);
    }

    public function test_owner_can_run_paypal_integration_test_using_live_environment_endpoint(): void
    {
        config([
            'services.paypal.base_url_sandbox' => 'https://sandbox.paypal.test',
            'services.paypal.base_url_live' => 'https://live.paypal.test',
        ]);

        Http::fake([
            'https://live.paypal.test/v1/oauth2/token' => Http::response([
                'access_token' => 'live-token',
                'token_type' => 'Bearer',
            ], 200),
        ]);

        $owner = $this->createOwner([
            'integrations' => [
                'paypal' => [
                    'enabled' => true,
                    'client_id' => 'paypal-live-client',
                    'secret' => 'paypal-live-secret',
                    'environment' => 'live',
                ],
            ],
        ]);

        $response = $this->actingAs($owner)->post(route('settings.integrations.paypal.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('success');

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://live.paypal.test/v1/oauth2/token');
    }

    public function test_owner_can_run_gocardless_integration_test_when_connected(): void
    {
        config([
            'services.gocardless.api_base_sandbox' => 'https://api-sandbox.gocardless.test',
            'services.gocardless.api_base_live' => 'https://api.gocardless.test',
        ]);

        Http::fake([
            'https://api-sandbox.gocardless.test/creditors/CR_TEST_123' => Http::response([
                'creditors' => [
                    'id' => 'CR_TEST_123',
                    'verification_status' => 'successful',
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();

        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'gc_access_token',
            'provider_creditor_id' => 'CR_TEST_123',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('success');

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api-sandbox.gocardless.test/creditors/CR_TEST_123'
                && $request->hasHeader('Authorization')
                && $request->hasHeader('GoCardless-Version');
        });
    }

    public function test_owner_gocardless_test_action_repairs_missing_creditor_id_before_health_check(): void
    {
        config([
            'services.gocardless.api_base_sandbox' => 'https://api-sandbox.gocardless.test',
            'services.gocardless.api_base_live' => 'https://api.gocardless.test',
        ]);

        Http::fake([
            'https://api-sandbox.gocardless.test/creditors/CR_DISCOVERED_123' => Http::response([
                'creditors' => [
                    'id' => 'CR_DISCOVERED_123',
                    'verification_status' => 'successful',
                ],
            ], 200),
            'https://api-sandbox.gocardless.test/creditors*' => Http::response([
                'creditors' => [
                    [
                        'id' => 'CR_DISCOVERED_123',
                    ],
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();

        $connection = GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'gc_access_token',
            'provider_organisation_id' => 'ORG_DISCOVERY_1',
            'provider_creditor_id' => null,
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('success');

        $this->assertSame(
            'CR_DISCOVERED_123',
            (string) ($connection->fresh()?->provider_creditor_id ?? '')
        );

        Http::assertSent(function (HttpRequest $request): bool {
            return str_starts_with($request->url(), 'https://api-sandbox.gocardless.test/creditors')
                && $request->hasHeader('Authorization')
                && $request->hasHeader('GoCardless-Version');
        });
    }

    private function connectStripeAndGoCardless(int $gymId): void
    {
        GymPaymentConnection::query()->create([
            'gym_id' => $gymId,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_test_'.$gymId,
            'access_token' => 'stripe_access_token',
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => ['currently_due' => []],
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gymId,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'sandbox_token',
            'provider_creditor_id' => 'CR_TEST_'.$gymId,
            'metadata' => ['creditor_verification_status' => 'successful'],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    private function connectPlatformStripeAccount(int $gymId): GymPaymentConnection
    {
        config()->set('services.stripe.secret', 'sk_test_platform');

        return GymPaymentConnection::query()->create([
            'gym_id' => $gymId,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM,
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_platform_123',
            'metadata' => [
                'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM,
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => ['currently_due' => []],
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function platformAccountBody(bool $ready): array
    {
        $status = $ready ? 'active' : 'restricted';

        return [
            'id' => 'acct_platform_123',
            'object' => 'v2.core.account',
            'dashboard' => 'full',
            'identity' => ['country' => 'GB'],
            'defaults' => ['currency' => 'gbp'],
            'configuration' => [
                'merchant' => [
                    'applied' => true,
                    'capabilities' => [
                        'card_payments' => ['status' => $status],
                        'stripe_balance' => ['payouts' => ['status' => $status]],
                    ],
                ],
            ],
            'requirements' => ['entries' => []],
        ];
    }

    private function createOwner(array $gymSettings = []): User
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . fake()->unique()->bothify('??##??'),
            'name' => 'Integration Test Package',
            'description' => 'Integration Test Package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'settings' => $gymSettings,
        ]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }
}
