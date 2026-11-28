<?php

namespace Tests\Feature\Settings;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Services\GoCardlessPartnerService;
use App\Services\StripeConnectedAccountService;
use App\Services\StripePartnerService;
use App\Support\Payments\GymPaymentMethods;
use App\Support\Payments\PaymentMethodAvailabilityService;
use App\Support\Payments\PaymentSurface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Saving Member Payments, or flipping a switch on the Finance > Payments
 * ledger, writes all three methods. Done before Stripe or GoCardless is
 * connected, that stores the provider as off. Connecting it afterwards has to
 * switch it on, or the gym is told it connected and still cannot take a payment.
 */
class PaymentProviderSwitchedOnWhenConnectedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        GymPaymentConnection::flushStorageReadyMemo();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    public function test_stripe_connected_by_sign_in_after_a_cash_only_save_is_switched_on(): void
    {
        $gym = $this->gymSavedWithCashOnly();

        app(StripePartnerService::class)->persistConnection($gym, 'sandbox', $this->stripeTokenPayload());

        // Capability state normally arrives with the first status refresh.
        $connection = GymPaymentConnection::query()->where('gym_id', $gym->id)->where('provider', 'stripe')->sole();
        $connection->forceFill(['metadata' => array_merge($connection->metadata, ['requirements' => []])])->save();

        $gym = $gym->fresh();
        $this->assertTrue((bool) data_get($gym->settings, 'payments.providers.stripe.enabled'));
        $this->assertTrue((bool) data_get($gym->settings, 'integrations.stripe.enabled'));
        $this->assertTrue(app(GymPaymentMethods::class)->enabledMap($gym)[GymPaymentMethods::STRIPE]);

        $availability = app(PaymentMethodAvailabilityService::class);
        $this->assertNull($availability->reasonUnavailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'stripe'));
        $this->assertNull($availability->reasonUnavailable($gym, PaymentSurface::MEMBER_PORTAL, 'stripe'));
        $this->assertNull($availability->reasonUnavailable($gym, PaymentSurface::KIOSK_REGISTRATION, 'card_present'));

        // The methods that were on stay on, and GoCardless stays off.
        $this->assertTrue((bool) data_get($gym->settings, 'payments.surfaces.kiosk_registration.pay_at_reception'));
        $this->assertFalse((bool) data_get($gym->settings, 'payments.providers.gocardless.enabled'));
    }

    public function test_a_stripe_account_created_by_the_platform_after_a_cash_only_save_is_switched_on(): void
    {
        config()->set('services.stripe_accounts.enabled', true);
        config()->set('services.stripe.secret', 'sk_test_platform');

        $stripe = FakeStripeHttpClient::install();
        $stripe->stub('POST', '/v2/core/accounts', [
            'id' => 'acct_test_123',
            'object' => 'v2.core.account',
            'dashboard' => 'full',
            'identity' => ['country' => 'GB'],
            'defaults' => ['currency' => 'gbp'],
            'configuration' => [
                'merchant' => [
                    'applied' => true,
                    'capabilities' => [
                        'card_payments' => ['status' => 'active'],
                        'stripe_balance' => ['payouts' => ['status' => 'active']],
                    ],
                ],
            ],
            'requirements' => ['entries' => []],
        ]);

        $gym = $this->gymSavedWithCashOnly();

        app(StripeConnectedAccountService::class)->createAccountForGym($gym);

        $gym = $gym->fresh();
        $this->assertTrue((bool) data_get($gym->settings, 'payments.providers.stripe.enabled'));
        $this->assertContains('stripe', data_get($gym->settings, 'payments.surfaces.public_website.methods'));
        $this->assertContains('card_present', data_get($gym->settings, 'payments.surfaces.kiosk_registration.methods'));
    }

    public function test_gocardless_connected_after_a_cash_only_save_is_switched_on(): void
    {
        Http::fake([
            'https://api-sandbox.gocardless.com/creditors/cr_sandbox_123' => Http::response([
                'creditors' => [
                    'id' => 'cr_sandbox_123',
                    'verification_status' => 'successful',
                ],
            ], 200),
            'https://api-sandbox.gocardless.com/*' => Http::response([], 200),
        ]);

        $gym = $this->gymSavedWithCashOnly();

        app(GoCardlessPartnerService::class)->persistConnection($gym, 'sandbox', [
            'access_token' => 'gc_sandbox_access',
            'refresh_token' => 'gc_sandbox_refresh',
            'organisation_id' => 'org_sandbox_123',
            'creditor_id' => 'cr_sandbox_123',
        ]);

        $gym = $gym->fresh();
        $this->assertTrue((bool) data_get($gym->settings, 'payments.providers.gocardless.enabled'));
        $this->assertTrue(app(GymPaymentMethods::class)->enabledMap($gym)[GymPaymentMethods::GOCARDLESS]);
        $this->assertContains('gocardless', data_get($gym->settings, 'payments.surfaces.public_website.methods'));
        $this->assertContains('gocardless', data_get($gym->settings, 'payments.surfaces.member_portal.methods'));
        $this->assertTrue((bool) data_get($gym->settings, 'payments.surfaces.kiosk_registration.phone_handoff.gocardless'));

        $this->assertNotSame(
            'GoCardless is disabled in Gym Settings > Integrations.',
            app(PaymentMethodAvailabilityService::class)->reasonUnavailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'gocardless')
        );
        $this->assertFalse((bool) data_get($gym->settings, 'payments.providers.stripe.enabled'));
    }

    public function test_signing_in_again_leaves_a_connected_provider_the_owner_switched_off_alone(): void
    {
        $gym = Gym::factory()->create(['country' => 'GB']);
        $partner = app(StripePartnerService::class);

        $partner->persistConnection($gym, 'sandbox', $this->stripeTokenPayload());
        app(GymPaymentMethods::class)->toggle($gym, GymPaymentMethods::STRIPE, false);

        $partner->persistConnection($gym->fresh(), 'sandbox', $this->stripeTokenPayload());

        $gym = $gym->fresh();
        $this->assertFalse((bool) data_get($gym->settings, 'payments.providers.stripe.enabled'));
        $this->assertFalse(app(GymPaymentMethods::class)->enabledMap($gym)[GymPaymentMethods::STRIPE]);
    }

    public function test_connecting_before_any_save_writes_no_payment_settings(): void
    {
        $gym = Gym::factory()->create(['country' => 'GB']);

        app(StripePartnerService::class)->persistConnection($gym, 'sandbox', $this->stripeTokenPayload());

        $gym = $gym->fresh();
        $this->assertNull(data_get($gym->settings, 'payments.providers'));
        $this->assertNull(data_get($gym->settings, 'payments.surfaces'));
        $this->assertTrue(app(GymPaymentMethods::class)->enabledMap($gym)[GymPaymentMethods::STRIPE]);
    }

    /**
     * What both screens do when the owner saves with nothing connected.
     */
    private function gymSavedWithCashOnly(): Gym
    {
        $gym = Gym::factory()->create([
            'country' => 'GB',
            'email' => 'owner@theirgym.test',
        ]);

        $methods = app(GymPaymentMethods::class);
        $methods->toggle($gym, GymPaymentMethods::CASH, true);

        $this->assertFalse($methods->enabledMap($gym->fresh())[GymPaymentMethods::STRIPE]);

        return $gym->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function stripeTokenPayload(): array
    {
        return [
            'stripe_user_id' => 'acct_owner_own',
            'access_token' => 'sk_test_owner_token',
            'token_type' => 'bearer',
            'scope' => 'read_write',
            'livemode' => false,
            'stripe_user' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
            ],
        ];
    }
}
