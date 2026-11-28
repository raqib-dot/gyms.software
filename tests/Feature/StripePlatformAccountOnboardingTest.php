<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\User;
use App\Services\StripeApplicationFeeService;
use App\Services\StripeConnectedAccountService;
use App\Services\StripePartnerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * The gym owner presses one button, the platform creates a Stripe account for
 * the gym, and Stripe collects the business details it needs before the
 * account can take a payment.
 */
class StripePlatformAccountOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        GymPaymentConnection::flushStorageReadyMemo();

        $this->stripe = FakeStripeHttpClient::install();

        config()->set('services.stripe_accounts.enabled', true);
        config()->set('services.stripe.secret', 'sk_test_platform');
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    public function test_it_creates_the_account_and_sends_the_owner_to_stripe(): void
    {
        $owner = $this->createOwner();

        $this->stripe
            ->stub('POST', '/v2/core/accounts', $this->accountBody(chargesEnabled: false, outstanding: ['Confirm your business address']))
            ->stub('POST', '/v2/core/account_links', ['url' => 'https://connect.stripe.com/setup/e/acct_test_123/abc']);

        $response = $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($owner)
            ->post(route('settings.integrations.stripe.account.start'));

        $response->assertRedirect('https://connect.stripe.com/setup/e/acct_test_123/abc');

        $connection = GymPaymentConnection::query()
            ->where('gym_id', $owner->gym_id)
            ->where('provider', 'stripe')
            ->firstOrFail();

        $this->assertSame(StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM, $connection->connection_type);
        $this->assertSame('acct_test_123', $connection->provider_account_id);
        $this->assertSame('connected', $connection->status);
        $this->assertNull($connection->access_token, 'The platform key charges this account, so no token should be stored.');
        $this->assertFalse((bool) $connection->metadata['charges_enabled']);
        $this->assertSame(['Confirm your business address'], $connection->metadata['requirements']['currently_due']);
    }

    public function test_the_account_it_asks_stripe_for_can_take_cards_and_hold_a_balance(): void
    {
        $owner = $this->createOwner();
        $gym = Gym::findOrFail($owner->gym_id);

        $this->stripe
            ->stub('POST', '/v2/core/accounts', $this->accountBody())
            ->stub('POST', '/v2/core/account_links', ['url' => 'https://connect.stripe.com/setup/e/acct_test_123/abc']);

        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($owner)
            ->post(route('settings.integrations.stripe.account.start'));

        $params = $this->stripe->assertCalled('POST', '/v2/core/accounts')['params'];

        $this->assertSame($gym->name, $params['display_name']);
        $this->assertSame($gym->email, $params['contact_email']);
        $this->assertSame('full', $params['dashboard']);
        $this->assertSame(strtoupper($gym->country), $params['identity']['country']);
        $this->assertTrue($params['configuration']['merchant']['capabilities']['card_payments']['requested']);
        $this->assertTrue($params['configuration']['recipient']['capabilities']['stripe_balance']['stripe_transfers']['requested']);
        $this->assertSame('stripe', $params['defaults']['responsibilities']['losses_collector']);
        $this->assertSame('stripe', $params['defaults']['responsibilities']['fees_collector']);
        $this->assertSame((string) $gym->id, $params['metadata']['gym_id']);

        $link = $this->stripe->assertCalled('POST', '/v2/core/account_links')['params'];

        $this->assertSame('acct_test_123', $link['account']);
        $this->assertSame('account_onboarding', $link['use_case']['type']);
        $this->assertSame(['merchant', 'customer'], $link['use_case']['account_onboarding']['configurations']);
        $this->assertStringContainsString('/settings/integrations/stripe/account/return', $link['use_case']['account_onboarding']['return_url']);
        $this->assertStringContainsString('/settings/integrations/stripe/account/refresh', $link['use_case']['account_onboarding']['refresh_url']);
    }

    public function test_a_test_mode_key_accepts_stripes_terms_on_the_accounts_behalf_and_a_live_key_does_not(): void
    {
        $owner = $this->createOwner();

        $this->stripe
            ->stub('POST', '/v2/core/accounts', $this->accountBody())
            ->stub('POST', '/v2/core/account_links', ['url' => 'https://connect.stripe.com/setup/x']);

        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($owner)
            ->post(route('settings.integrations.stripe.account.start'));

        $params = $this->stripe->assertCalled('POST', '/v2/core/accounts')['params'];
        $this->assertTrue($params['configuration']['merchant']['simulate_accept_tos_obo']);

        // A live key must never accept terms for someone else.
        config()->set('services.stripe.secret', 'sk_live_platform');
        $accounts = app(StripeConnectedAccountService::class);
        $this->assertFalse($accounts->isTestMode());
        $this->assertSame('live', $accounts->environment());
    }

    public function test_returning_from_stripe_reads_the_new_capabilities_back(): void
    {
        $owner = $this->createOwner();
        $this->connectPlatformAccount($owner->gym_id, chargesEnabled: false);

        $this->stripe->stub('GET', '/v2/core/accounts/acct_test_123', $this->accountBody(chargesEnabled: true));

        $response = $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($owner)
            ->get(route('settings.integrations.stripe.account.finish'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('success');

        $connection = GymPaymentConnection::query()->where('gym_id', $owner->gym_id)->firstOrFail();

        $this->assertTrue((bool) $connection->metadata['charges_enabled']);
        $this->assertTrue((bool) $connection->metadata['details_submitted']);
        $this->assertSame('active', $connection->metadata['merchant_capability_status']);
    }

    public function test_returning_before_stripe_is_satisfied_says_what_is_still_missing(): void
    {
        $owner = $this->createOwner();
        $this->connectPlatformAccount($owner->gym_id, chargesEnabled: false);

        $this->stripe->stub('GET', '/v2/core/accounts/acct_test_123', $this->accountBody(
            chargesEnabled: false,
            outstanding: ['Upload a proof of address']
        ));

        $response = $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($owner)
            ->get(route('settings.integrations.stripe.account.finish'));

        $response->assertRedirect(route('settings.integrations'));
        $this->assertStringContainsString('Upload a proof of address', (string) session('warning'));
    }

    public function test_a_gym_on_its_own_stripe_account_is_not_given_a_second_one(): void
    {
        $owner = $this->createOwner();

        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_OAUTH,
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_owner_owned',
            'access_token' => 'sk_test_owner_token',
            'connected_at' => now(),
        ]);

        $response = $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($owner)
            ->post(route('settings.integrations.stripe.account.start'));

        $response->assertRedirect(route('settings.integrations'));
        $this->assertStringContainsString('account of its own', (string) session('error'));
        $this->stripe->assertNotCalled('POST', '/v2/core/accounts');
    }

    public function test_a_disconnected_platform_account_is_reconnected_rather_than_replaced(): void
    {
        $owner = $this->createOwner();
        $connection = $this->connectPlatformAccount($owner->gym_id, chargesEnabled: true);
        $connection->forceFill(['status' => 'disconnected'])->save();

        $this->stripe
            ->stub('GET', '/v2/core/accounts/acct_test_123', $this->accountBody())
            ->stub('POST', '/v2/core/account_links', ['url' => 'https://connect.stripe.com/setup/again']);

        $response = $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($owner)
            ->post(route('settings.integrations.stripe.account.start'));

        $response->assertRedirect('https://connect.stripe.com/setup/again');
        $this->stripe->assertNotCalled('POST', '/v2/core/accounts');

        $this->assertSame('connected', GymPaymentConnection::query()->where('gym_id', $owner->gym_id)->value('status'));
        $this->assertSame(1, GymPaymentConnection::query()->where('gym_id', $owner->gym_id)->count());
    }

    public function test_it_refuses_while_the_platform_has_stripe_accounts_switched_off(): void
    {
        config()->set('services.stripe_accounts.enabled', false);
        $owner = $this->createOwner();

        $response = $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($owner)
            ->post(route('settings.integrations.stripe.account.start'));

        $response->assertRedirect(route('settings.integrations'));
        $this->assertNotEmpty(session('error'));
        $this->stripe->assertNotCalled('POST', '/v2/core/accounts');
    }

    public function test_gym_staff_who_cannot_manage_the_gym_are_refused(): void
    {
        $owner = $this->createOwner();
        $member = User::factory()->create([
            'gym_id' => $owner->gym_id,
            'role' => 'member',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($member)
            ->post(route('settings.integrations.stripe.account.start'))
            ->assertForbidden();
    }

    public function test_the_integrations_page_offers_the_owner_a_button_to_start(): void
    {
        $owner = $this->createOwner();

        $connect = $this->stripeConnectPayload($owner);

        $this->assertSame(
            route('settings.integrations.stripe.account.start', [], false),
            $connect['managedOnboarding']['action']
        );
        $this->assertNotEmpty($connect['managedOnboarding']['label']);
    }

    public function test_a_half_finished_account_is_offered_a_way_back_to_stripe(): void
    {
        $owner = $this->createOwner();
        $this->connectPlatformAccount($owner->gym_id, chargesEnabled: false);

        $this->stripe->stub('GET', '/v2/core/accounts/acct_test_123', $this->accountBody(
            chargesEnabled: false,
            outstanding: ['Confirm your business address']
        ));

        $connect = $this->stripeConnectPayload($owner);

        $this->assertArrayNotHasKey('managedOnboarding', $connect, 'The account already exists, so it must not be offered again.');
        $this->assertContains(
            route('settings.integrations.stripe.account.refresh', [], false),
            array_column($connect['links'], 'href')
        );
    }

    public function test_a_platform_created_account_is_not_reported_as_missing_an_access_token(): void
    {
        $owner = $this->createOwner();
        $this->connectPlatformAccount($owner->gym_id, chargesEnabled: true);

        $this->stripe->stub('GET', '/v2/core/accounts/acct_test_123', $this->accountBody(chargesEnabled: true));

        $payload = $this->integrationsPayload($owner);
        $stripeCard = collect($payload['payments']['cards'])->firstWhere('key', 'stripe');

        $this->assertNotContains(
            __('settings.integration.issues.stripe_missing_access_token'),
            $stripeCard['issues']
        );
    }

    public function test_an_owner_who_disconnected_their_own_account_can_have_the_platform_create_one(): void
    {
        $owner = $this->createOwner();

        // What Disconnect leaves behind: the row and the old account id stay.
        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_OAUTH,
            'environment' => 'sandbox',
            'status' => 'disconnected',
            'provider_account_id' => 'acct_owner_old',
            'access_token' => null,
            'connected_at' => now()->subMonth(),
            'metadata' => ['token_type' => 'bearer', 'scope' => 'read_write'],
        ]);

        $this->stripe
            ->stub('POST', '/v2/core/accounts', $this->accountBody(chargesEnabled: false))
            ->stub('POST', '/v2/core/account_links', ['url' => 'https://connect.stripe.com/setup/e/acct_test_123/new']);

        $response = $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($owner)
            ->post(route('settings.integrations.stripe.account.start'));

        $response->assertRedirect('https://connect.stripe.com/setup/e/acct_test_123/new');
        $this->stripe->assertCalled('POST', '/v2/core/accounts');

        $connection = GymPaymentConnection::query()->where('gym_id', $owner->gym_id)->sole();
        $this->assertSame(StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM, $connection->connection_type);
        $this->assertSame('acct_test_123', $connection->provider_account_id);
        $this->assertSame('connected', $connection->status);
        $this->assertArrayNotHasKey('token_type', $connection->metadata);
    }

    public function test_signing_in_to_an_own_account_after_a_platform_one_stops_the_platform_fee(): void
    {
        config()->set('services.stripe_accounts.application_fee_enabled', true);
        config()->set('services.stripe_accounts.application_fee_percent', 2.0);
        $owner = $this->createOwner();
        $this->connectPlatformAccount($owner->gym_id, chargesEnabled: true);
        $gym = Gym::query()->findOrFail($owner->gym_id);

        $this->assertTrue(app(StripeApplicationFeeService::class)->appliesToGym($gym));

        app(StripePartnerService::class)->persistConnection($gym, 'sandbox', [
            'stripe_user_id' => 'acct_owner_own',
            'access_token' => 'sk_test_owner_token',
            'token_type' => 'bearer',
            'scope' => 'read_write',
            'livemode' => false,
        ]);

        $connection = GymPaymentConnection::query()->where('gym_id', $gym->id)->sole();
        $this->assertSame(StripeConnectedAccountService::CONNECTION_TYPE_OAUTH, $connection->connection_type);
        $this->assertSame('acct_owner_own', $connection->provider_account_id);
        $this->assertFalse(app(StripeApplicationFeeService::class)->appliesToGym($gym));
    }

    public function test_signing_in_to_the_account_the_platform_created_keeps_it_the_platforms(): void
    {
        config()->set('services.stripe_accounts.application_fee_enabled', true);
        config()->set('services.stripe_accounts.application_fee_percent', 2.0);
        $owner = $this->createOwner();
        $this->connectPlatformAccount($owner->gym_id, chargesEnabled: true);
        $gym = Gym::query()->findOrFail($owner->gym_id);

        // The platform gives these accounts the full Stripe dashboard, so the
        // owner can sign in to the same account through Connect with Stripe,
        // and can pick "sandbox" on the form whatever mode the account is in.
        app(StripePartnerService::class)->persistConnection($gym, 'live', [
            'stripe_user_id' => 'acct_test_123',
            'access_token' => 'sk_test_owner_token',
            'token_type' => 'bearer',
            'scope' => 'read_write',
            'livemode' => false,
        ]);

        $connection = GymPaymentConnection::query()->where('gym_id', $gym->id)->sole();
        $this->assertSame(StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM, $connection->connection_type);
        $this->assertSame('acct_test_123', $connection->provider_account_id);
        $this->assertSame('sandbox', $connection->environment);
        $this->assertSame(StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM, $connection->metadata['connection_type'] ?? null);
        $this->assertTrue(app(StripeApplicationFeeService::class)->appliesToGym($gym));
    }

    public function test_the_repair_relabels_own_accounts_left_marked_as_platform_created(): void
    {
        $owner = $this->createOwner();
        $otherGym = Gym::factory()->create();

        // An owner sign-in that kept the old label: it has a token.
        $mislabelled = GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM,
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_owner_mislabelled',
            'access_token' => 'sk_test_owner_token',
            'connected_at' => now(),
            'metadata' => ['token_type' => 'bearer', 'scope' => 'read_write'],
        ]);
        $platform = $this->connectPlatformAccount($otherGym->id, chargesEnabled: true);

        $migration = require database_path('migrations/2026_09_27_120000_mark_owner_connected_stripe_accounts_as_their_own.php');
        $migration->up();
        $migration->up();

        $this->assertSame(StripeConnectedAccountService::CONNECTION_TYPE_OAUTH, $mislabelled->fresh()->connection_type);
        $this->assertSame(StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM, $platform->fresh()->connection_type);
    }

    /**
     * @return array<string, mixed>
     */
    private function stripeConnectPayload(User $owner): array
    {
        $payload = $this->integrationsPayload($owner);
        $card = collect($payload['payments']['cards'])->firstWhere('key', 'stripe');

        return $card['connect'];
    }

    /**
     * @return array<string, mixed>
     */
    private function integrationsPayload(User $owner): array
    {
        $response = $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($owner)
            ->get(route('settings.integrations'));

        $response->assertOk();

        $matched = preg_match(
            '/<script[^>]*id="settings-integrations-props"[^>]*>(.*?)<\/script>/s',
            $response->getContent(),
            $matches
        );

        $this->assertSame(1, $matched, 'The integrations page did not render its props.');

        return json_decode(html_entity_decode($matches[1]), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<int, string>  $outstanding
     * @return array<string, mixed>
     */
    private function accountBody(bool $chargesEnabled = true, array $outstanding = []): array
    {
        return [
            'id' => 'acct_test_123',
            'object' => 'v2.core.account',
            'dashboard' => 'full',
            'identity' => ['country' => 'GB'],
            'defaults' => ['currency' => 'gbp'],
            'configuration' => [
                'merchant' => [
                    'applied' => true,
                    'capabilities' => [
                        'card_payments' => ['status' => $chargesEnabled ? 'active' : 'pending'],
                        'stripe_balance' => [
                            'payouts' => ['status' => $chargesEnabled ? 'active' : 'pending'],
                        ],
                    ],
                ],
            ],
            'requirements' => [
                'entries' => array_map(
                    static fn (string $description): array => [
                        'awaiting_action_from' => 'account',
                        'description' => $description,
                    ],
                    $outstanding
                ),
            ],
        ];
    }

    private function connectPlatformAccount(int $gymId, bool $chargesEnabled): GymPaymentConnection
    {
        return GymPaymentConnection::query()->create([
            'gym_id' => $gymId,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM,
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_test_123',
            'connected_at' => now(),
            'last_verified_at' => now(),
            'metadata' => [
                'charges_enabled' => $chargesEnabled,
                'payouts_enabled' => $chargesEnabled,
                'details_submitted' => $chargesEnabled,
                'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM,
            ],
        ]);
    }

    private function createOwner(): User
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(Str::random(8)),
            'name' => 'Stripe Accounts Package',
            'description' => 'Stripe Accounts Package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 79,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'country' => 'GB',
            'email' => 'owner@theirgym.test',
            'phone' => '02079460000',
        ]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }
}
