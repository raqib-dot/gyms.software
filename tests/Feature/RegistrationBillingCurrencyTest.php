<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\PackageAddon;
use App\Models\User;
use App\Services\BillingCurrencyResolver;
use App\Services\GymBillingSyncService;
use App\Services\GymPackageCatalogService;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * American gyms are priced and billed in USD, British gyms in GBP and
 * European gyms in EUR — from the package picker through to the Stripe
 * subscription.
 */
// Alias mocks replace real Stripe classes for the rest of the process, which
// breaks later tests that use the real ones, so each test runs on its own.
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class RegistrationBillingCurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'security.proxy.trust_cloudflare_headers' => true,
        ]);

        // CF-IPCountry only counts on a request from a Cloudflare edge.
        $this->withServerVariables(['REMOTE_ADDR' => '172.68.10.11']);

        // The 2026_09_16 reprice migration seeds the basic/scale/pro catalogue
        // rows at migrate time; these tests create their own package rows with
        // those codes.
        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro'])->delete();

        // The shipped catalogue is priced in USD alone, so this add-on is
        // given a GBP base and its own per-currency entries: what is under
        // test is that a configured price in the visitor's currency wins.
        PackageAddon::query()->where('key', PackageAddonConfigService::EXTRA_KIOSK)->update([
            'currency' => 'GBP',
            'stripe_price_id' => 'price_kiosk_gbp',
            'unit_amount_pence' => 2900,
            'prices' => [
                'USD' => ['unit_amount_minor' => 3500, 'stripe_price_id' => 'price_kiosk_usd'],
                'EUR' => ['unit_amount_minor' => 3300, 'stripe_price_id' => 'price_kiosk_eur'],
            ],
        ]);
    }

    private function createPackage(array $overrides = []): GymPackage
    {
        return GymPackage::query()->create(array_merge([
            'code' => 'growth',
            'name' => 'Growth',
            'description' => 'Growth package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 149.00,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_growth_gbp',
            'prices' => [
                'USD' => ['price' => 179.00, 'stripe_price_id' => 'price_growth_usd'],
                'EUR' => ['price' => 169.00, 'stripe_price_id' => 'price_growth_eur'],
            ],
            'features' => ['kiosk_signin_register_enabled' => true],
            'limits' => ['kiosk_licenses' => 2],
        ], $overrides));
    }

    private function preOnboardingOwner(array $gymAttributes = []): User
    {
        $gym = Gym::factory()->create(array_merge([
            'gym_package_id' => null,
            'stripe_customer_id' => null,
            'stripe_subscription_id' => null,
            'billing_currency' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
        ], $gymAttributes));

        return User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => now(),
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
            'approved_at' => null,
        ]);
    }

    /**
     * One add-on tile: from its data-addon-row to the next tile, or to the
     * checkout summary that follows the add-ons section.
     */
    private function addonTile(string $html, string $addonKey): string
    {
        $start = strpos($html, 'data-addon-row="'.$addonKey.'"');
        $this->assertNotFalse($start, "Add-on tile [{$addonKey}] was not rendered.");

        $next = strpos($html, 'data-addon-row="', $start + 1);
        $end = $next === false ? strpos($html, 'data-checkout-addons', $start) : $next;
        $this->assertNotFalse($end, "Add-on tile end for [{$addonKey}] was not found.");

        return substr($html, $start, $end - $start);
    }

    #[Test]
    public function an_american_visitor_sees_packages_and_addons_priced_in_usd(): void
    {
        $this->createPackage();
        $owner = $this->preOnboardingOwner();

        $response = $this->actingAs($owner)
            ->withHeaders(['CF-IPCountry' => 'US'])
            ->get(route('register.packages.show'));

        $response->assertOk()
            ->assertSee('data-currency="USD"', false)
            ->assertSee('$179.00')
            ->assertSee('Pay $13.99 and start trial')
            ->assertDontSee('£149.00')
            // The switcher lists every supported platform currency; the
            // visitor's own one is pre-selected rather than hidden.
            ->assertSee('data-billing-currency-option="USD"', false)
            ->assertSee('data-billing-currency-option="EUR"', false)
            ->assertSee('data-billing-currency-option="GBP"', false)
            ->assertSee('data-billing-currency-option="INR"', false);

        // The extra-kiosk tile prices one kiosk, in the visitor's currency.
        $kioskTile = $this->addonTile($response->getContent(), PackageAddonConfigService::EXTRA_KIOSK);
        $this->assertStringContainsString('data-monthly="$35/month"', $kioskTile);
        $this->assertStringContainsString('per kiosk', $kioskTile);
        $this->assertStringContainsString('>Optional<', $kioskTile);
    }

    #[Test]
    public function a_european_visitor_sees_eur_and_a_british_visitor_sees_gbp(): void
    {
        $this->createPackage();
        $owner = $this->preOnboardingOwner();

        $european = $this->actingAs($owner)
            ->withHeaders(['CF-IPCountry' => 'DE'])
            ->get(route('register.packages.show'));

        $european->assertOk()
            ->assertSee('data-currency="EUR"', false)
            ->assertSee('€169.00');

        $kioskTile = $this->addonTile($european->getContent(), PackageAddonConfigService::EXTRA_KIOSK);
        $this->assertStringContainsString('data-monthly="€33/month"', $kioskTile);
        $this->assertStringContainsString('per kiosk', $kioskTile);

        $british = $this->actingAs($owner)
            ->withHeaders(['CF-IPCountry' => 'GB'])
            ->get(route('register.packages.show'));

        $british->assertOk()
            ->assertSee('data-currency="GBP"', false)
            ->assertSee('£149.00')
            ->assertSee('Pay £9.99 and start trial');

        $kioskTile = $this->addonTile($british->getContent(), PackageAddonConfigService::EXTRA_KIOSK);
        $this->assertStringContainsString('data-monthly="£29/month"', $kioskTile);
        $this->assertStringContainsString('per kiosk', $kioskTile);

        // The seeded add-ons carry a GBP amount but no Stripe price, so the
        // page says up front that they cannot be bought in GBP yet.
        $websiteTile = $this->addonTile($british->getContent(), PackageAddonConfigService::CUSTOM_WEBSITE);
        $this->assertMatchesRegularExpression('/data-monthly="£\d+\/month"/u', $websiteTile);
        $this->assertStringContainsString('Not available in GBP yet', $websiteTile);
    }

    #[Test]
    public function the_currency_switch_overrides_the_region_and_is_remembered(): void
    {
        $this->createPackage();
        $owner = $this->preOnboardingOwner();

        $this->actingAs($owner)
            ->withHeaders(['CF-IPCountry' => 'US'])
            ->get(route('register.packages.show', ['currency' => 'eur']))
            ->assertOk()
            ->assertSee('data-currency="EUR"', false)
            ->assertSessionHas(BillingCurrencyResolver::SESSION_KEY, 'EUR');

        $this->actingAs($owner)
            ->withHeaders(['CF-IPCountry' => 'US'])
            ->get(route('register.packages.show'))
            ->assertOk()
            ->assertSee('data-currency="EUR"', false);
    }

    #[Test]
    public function the_page_drops_back_to_gbp_when_a_package_has_no_price_in_the_visitors_currency(): void
    {
        $this->createPackage();
        $this->createPackage(['code' => 'scale', 'name' => 'Scale', 'price' => 279, 'display_order' => 2, 'stripe_price_id' => 'price_scale_gbp', 'prices' => null]);
        $owner = $this->preOnboardingOwner();

        $this->actingAs($owner)
            ->withHeaders(['CF-IPCountry' => 'US'])
            ->get(route('register.packages.show'))
            ->assertOk()
            ->assertSee('data-currency="GBP"', false)
            ->assertSee('£149.00')
            ->assertSee('£279.00')
            ->assertDontSee('$179.00');
    }

    #[Test]
    public function a_gym_already_billed_in_usd_stays_in_usd_and_cannot_switch(): void
    {
        $this->createPackage();
        $owner = $this->preOnboardingOwner(['billing_currency' => 'USD']);

        $this->actingAs($owner)
            ->withHeaders(['CF-IPCountry' => 'GB'])
            ->get(route('register.packages.show', ['currency' => 'GBP']))
            ->assertOk()
            ->assertSee('data-currency="USD"', false)
            ->assertSee('Your account is billed in USD ($).')
            ->assertDontSee('data-billing-currency-option="GBP"', false)
            ->assertDontSee('data-billing-currency-option="USD"', false);
    }

    #[Test]
    public function checkout_is_refused_before_payment_when_the_package_has_no_stripe_price_in_the_checkout_currency(): void
    {
        // A USD amount with no USD Stripe price: the success callback could
        // never subscribe the gym, so the commitment fee must not be taken.
        $package = $this->createPackage([
            'prices' => [
                'USD' => ['price' => 179.00, 'stripe_price_id' => ''],
            ],
        ]);
        $owner = $this->preOnboardingOwner();

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test',
            'secret' => 'sk_test',
            'webhook_secret' => 'whsec_test',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPublicPackageById')->once()->with((int) $package->id)->andReturn($package);
        $catalog->shouldReceive('publicPackages')->andReturn(collect([$package]));
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        // No Stripe call may happen: a Checkout Session created here would be
        // the bug. The alias mock makes any call an unexpected-method failure.
        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldNotReceive('create');
        $checkout->shouldNotReceive('retrieve');

        $this->actingAs($owner)
            ->withHeaders(['CF-IPCountry' => 'US'])
            ->from(route('register.packages.show'))
            ->post(route('register.packages.checkout'), ['package_id' => $package->id])
            ->assertRedirect(route('register.packages.show'))
            ->assertSessionHas('error', 'This package cannot be bought in USD yet. Please choose another package or contact support.');

        $this->assertNull($owner->gym->fresh()->stripe_customer_id);
    }

    #[Test]
    public function checkout_success_in_usd_subscribes_to_the_usd_prices_and_locks_the_gym_to_usd(): void
    {
        Mail::fake();

        $package = $this->createPackage();
        $owner = $this->preOnboardingOwner([
            'settings' => [
                'onboarding' => [
                    'initial_payment' => [
                        'selected_addons' => [
                            ['key' => PackageAddonConfigService::EXTRA_KIOSK, 'quantity' => 2],
                        ],
                    ],
                ],
            ],
        ]);
        $gym = $owner->gym;

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test',
            'secret' => 'sk_test',
            'webhook_secret' => 'whsec_test',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPublicPackageById')->once()->with((int) $package->id)->andReturn($package);
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldReceive('retrieve')->once()->andReturn((object) [
            'status' => 'complete',
            'payment_status' => 'paid',
            'metadata' => (object) [
                'user_id' => (string) $owner->id,
                'gym_id' => (string) $gym->id,
                'package_id' => (string) $package->id,
                'package_name' => 'Growth',
                'package_currency' => 'USD',
            ],
            'customer' => (object) ['id' => 'cus_usd'],
            'payment_intent' => (object) [
                'id' => 'pi_usd',
                'payment_method' => (object) ['id' => 'pm_usd'],
            ],
            'invoice' => (object) ['id' => 'in_usd', 'number' => 'GS-USD-1', 'status' => 'paid', 'invoice_pdf' => '', 'hosted_invoice_url' => ''],
        ]);

        $retrievedPaymentMethod = Mockery::mock();
        $retrievedPaymentMethod->customer = null;
        $retrievedPaymentMethod->shouldReceive('attach')->once()->andReturn((object) ['id' => 'pm_usd', 'customer' => 'cus_usd']);
        $paymentMethod = Mockery::mock('alias:Stripe\\PaymentMethod');
        $paymentMethod->shouldReceive('retrieve')->once()->with('pm_usd')->andReturn($retrievedPaymentMethod);

        $customer = Mockery::mock('alias:Stripe\\Customer');
        $customer->shouldReceive('update')->once();

        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('create')
            ->once()
            ->with(Mockery::on(function (array $payload): bool {
                return data_get($payload, 'items.0.price') === 'price_growth_usd'
                    && data_get($payload, 'items.1.price') === 'price_kiosk_usd'
                    && (int) data_get($payload, 'items.1.quantity') === 2;
            }))
            ->andReturn((object) [
                'id' => 'sub_usd',
                'status' => 'trialing',
                'current_period_end' => now()->addDays(14)->timestamp,
                'items' => (object) [
                    'data' => [
                        (object) ['id' => 'si_pkg', 'price' => (object) ['id' => 'price_growth_usd'], 'metadata' => (object) []],
                        (object) ['id' => 'si_kiosk', 'price' => (object) ['id' => 'price_kiosk_usd'], 'metadata' => (object) ['addon' => PackageAddonConfigService::EXTRA_KIOSK]],
                    ],
                ],
            ]);

        $addonBilling = Mockery::mock(PackageAddonBillingService::class);
        $addonBilling->shouldReceive('activateLocalSignupSelection')
            ->once()
            ->with(Mockery::type(Gym::class), PackageAddonConfigService::EXTRA_KIOSK, 2, 'si_kiosk')
            ->andReturn(new \App\Models\GymPackageAddon);
        $this->app->instance(PackageAddonBillingService::class, $addonBilling);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->once();
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        $this->actingAs($owner)
            ->get(route('register.packages.success', ['session_id' => 'cs_usd']))
            ->assertRedirect(route('owner.onboarding.show'));

        $gym->refresh();

        $this->assertSame('USD', $gym->billing_currency);
        $this->assertSame('USD', $gym->resolvedBillingCurrency());
        $this->assertSame('sub_usd', $gym->stripe_subscription_id);
        $this->assertSame('USD', data_get($gym->settings, 'onboarding.package_snapshot.currency'));
        $this->assertSame('179.00', data_get($gym->settings, 'onboarding.package_snapshot.price'));
        $this->assertSame('price_growth_usd', data_get($gym->settings, 'onboarding.subscription_price_id'));
    }
}
