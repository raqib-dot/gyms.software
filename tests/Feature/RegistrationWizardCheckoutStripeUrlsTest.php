<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\PackageAddon;
use App\Models\User;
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

// Alias mocks replace real Stripe classes for the rest of the process, which
// breaks later tests that use the real ones, so each test runs on its own.
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class RegistrationWizardCheckoutStripeUrlsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The 2026_09_16 reprice migration seeds the basic/scale/pro catalogue
        // rows at migrate time; these tests create their own package rows with
        // those codes.
        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro'])->delete();
    }

    #[Test]
    public function onboarding_package_picker_renders_without_a_comparison_table_or_mojibake(): void
    {
        config()->set('cluster.node_role', 'admin');
        // Branded app keeps its blank Stripe price: the page has to say it
        // cannot be bought yet rather than fail after Pay is clicked.
        $this->setAddonCatalogue([
            'extra_kiosk' => ['unit_amount_pence' => 3100, 'stripe_price_id' => 'price_extra_kiosk'],
            'pos' => ['unit_amount_pence' => 10100],
            'custom_website' => ['stripe_price_id' => 'price_custom_website'],
            'qr_access' => ['unit_amount_pence' => 1100, 'stripe_price_id' => 'price_qr_access'],
            'fingerprint_access' => ['unit_amount_pence' => 1200, 'stripe_price_id' => 'price_fingerprint_access'],
            'rfid_access' => ['unit_amount_pence' => 1300, 'stripe_price_id' => 'price_rfid_access'],
            'branded_app' => ['unit_amount_pence' => 15100],
        ]);
        $addonLabels = PackageAddon::query()->pluck('label', 'key');
        $addonDescriptions = PackageAddon::query()->pluck('description', 'key');

        $packages = collect([
            $this->createPackage([
                'code' => 'starter',
                'name' => 'Starter',
                'price' => 49.00,
                'stripe_price_id' => 'price_starter',
                'display_order' => 1,
                'features' => [
                    'classes_enabled' => true,
                    'reports_enabled' => true,
                    'kiosk_signin_register_enabled' => true,
                ],
                'limits' => [
                    'max_members' => 250,
                    'max_gyms' => 1,
                    'max_classes' => 30,
                    'max_trainers' => 3,
                    'kiosk_licenses' => 2,
                    'kiosk_signin_register_licenses' => 99,
                ],
            ]),
            $this->createPackage([
                'code' => 'growth-plus',
                'name' => 'Growth Plus',
                'price' => 99.00,
                'stripe_price_id' => 'price_growth_plus',
                'display_order' => 2,
                'features' => [
                    'classes_enabled' => true,
                    'reports_enabled' => true,
                    'kiosk_signin_register_enabled' => true,
                    'kiosk_signout_enabled' => true,
                    'kiosk_pos_enabled' => true,
                    'website_enabled' => true,
                ],
                'limits' => [
                    'max_members' => 750,
                    'max_gyms' => 2,
                    'max_classes' => 100,
                    'max_trainers' => 10,
                    'kiosk_licenses' => 3,
                    'kiosk_signin_register_licenses' => 99,
                    'kiosk_signout_licenses' => 99,
                    'kiosk_pos_licenses' => 1,
                ],
            ]),
            $this->createPackage([
                'code' => 'scale',
                'name' => 'Scale',
                'price' => 199.00,
                'stripe_price_id' => 'price_scale',
                'display_order' => 3,
                'features' => [
                    'classes_enabled' => true,
                    'reports_enabled' => true,
                    'kiosk_signin_register_enabled' => true,
                    'kiosk_signout_enabled' => true,
                    'kiosk_register_enabled' => true,
                    'kiosk_pos_enabled' => true,
                    'kiosk_qr_code' => true,
                    'fingerprint' => true,
                    'kiosk_rfid' => true,
                    'website_enabled' => true,
                    'reach_enabled' => true,
                ],
                'limits' => [
                    'max_members' => null,
                    'max_gyms' => 5,
                    'max_classes' => null,
                    'max_trainers' => null,
                    'kiosk_licenses' => 8,
                    'kiosk_signin_register_licenses' => 99,
                    'kiosk_signout_licenses' => 99,
                    'kiosk_register_licenses' => 99,
                    'kiosk_pos_licenses' => 2,
                ],
            ]),
        ]);

        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => now(),
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
            'approved_at' => null,
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('publicPackages')->once()->andReturn($packages);
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_onboarding',
            'secret' => 'sk_test_onboarding',
            'webhook_secret' => 'whsec_test_onboarding',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $response = $this->actingAs($owner)->get(route('register.packages.show'));
        $html = $response->getContent();
        $starterCard = $this->packageCard($html, 'Starter');
        $growthPlusCard = $this->packageCard($html, 'Growth Plus');
        $scaleCard = $this->packageCard($html, 'Scale');
        $scaleAutomationRow = $this->packageFeatureRow($scaleCard, 'marketing-reach');
        $starterText = $this->visibleText($starterCard);
        $extraKioskAddonRow = $this->checkoutAddonRow($html, 'extra_kiosk');
        $customWebsiteAddonRow = $this->checkoutAddonRow($html, 'custom_website');
        $brandedAppAddonRow = $this->checkoutAddonRow($html, 'branded_app');
        $telephoneAppAddonRow = $this->checkoutAddonRow($html, 'telephone_app');

        $response
            ->assertOk()
            ->assertSee('data-registration-package-mockup', false)
            ->assertSee('data-package-selection-shell', false)
            ->assertSee('data-package-theme-toggle', false)
            ->assertSee('data-onboarding-package-grid', false)
            ->assertSee('data-checkout-addons', false)
            ->assertSee('data-package-trust-strip="top"', false)
            ->assertSee('data-checkout-summary-card', false)
            ->assertSee('data-addons-section', false)
            ->assertSee('data-help-band', false)
            ->assertSee('data-package-summary-perks', false)
            ->assertDontSee('data-checkout-timeline', false)
            ->assertDontSee('data-more-addons-button', false)
            ->assertDontSee('data-hardware-note', false)
            ->assertSee('Starter')
            ->assertSee('Growth Plus')
            ->assertSee('Scale')
            ->assertSee('data-package-feature="marketing-reach"', false)
            ->assertSee('Selected Plan')
            ->assertSee('Growth Plus')
            ->assertSee('$99.00')
            ->assertSee('Billed monthly')
            ->assertSee('Add-ons (optional)')
            ->assertSee('None selected')
            ->assertSee('$31/month/kiosk')
            ->assertSee('$151/month')
            ->assertSee('Subtotal (Monthly)')
            ->assertSee('Trial (14 days)')
            ->assertSee('14-day trial for $13.99')
            ->assertSee('Today\'s Payment', false)
            ->assertSee('Pay $13.99 and start trial')
            ->assertSee('Priority support')
            ->assertSee('Need help choosing?')
            ->assertSee('href="'.route('contact', absolute: false).'"', false)
            ->assertDontSee('Software add-ons')
            ->assertDontSee('Add more add-ons')
            ->assertDontSee('Kiosk amount')
            ->assertDontSee('Hardware & kiosk options', false)
            ->assertDontSee('Hardware &amp; kiosk options', false)
            ->assertDontSee('free trial')
            ->assertDontSee('Free trial')
            // No plan here has an annual price, so there is no period switch
            // and nothing to save.
            ->assertDontSee('data-billing-toggle="yearly"', false)
            ->assertDontSee('data-savings-badge', false)
            ->assertDontSee('Save up to')
            ->assertDontSee('data-no-buyable-plan-notice', false)
            ->assertDontSee('data-package-trust-strip="bottom"', false)
            ->assertDontSee('data-package-sales-help', false)
            ->assertDontSee('Support You Can Rely On')
            ->assertDontSee('<table', false)
            ->assertDontSee('</table>', false)
            ->assertDontSee('Terminal allocation')
            ->assertDontSee('POS terminals')
            ->assertDontSee('Â', false);
        // Tiles print the catalogue's own label and description.
        $this->assertStringContainsString('data-addon-title="extra_kiosk"', $extraKioskAddonRow);
        $this->assertSame('Extra Kiosks Including POS', $addonLabels['extra_kiosk']);
        $this->assertStringContainsString(e($addonLabels['extra_kiosk']), $extraKioskAddonRow);
        $this->assertStringContainsString('data-addon-copy="extra_kiosk"', $extraKioskAddonRow);
        $this->assertStringContainsString(e($addonDescriptions['extra_kiosk']), $extraKioskAddonRow);
        $this->assertStringContainsString('data-monthly="$31/month"', $extraKioskAddonRow);
        $this->assertStringContainsString('per kiosk', $extraKioskAddonRow);
        $this->assertStringContainsString('data-addon-quantity-controls="extra_kiosk"', $extraKioskAddonRow);
        $this->assertStringContainsString('data-addon-quantity-step="extra_kiosk"', $extraKioskAddonRow);
        $this->assertStringContainsString('data-addon-quantity-delta="-1"', $extraKioskAddonRow);
        $this->assertStringContainsString('data-addon-quantity-delta="1"', $extraKioskAddonRow);
        $this->assertStringContainsString('name="addon_quantities[extra_kiosk]"', $extraKioskAddonRow);
        $this->assertStringContainsString('data-addon-quantity="extra_kiosk"', $extraKioskAddonRow);
        $this->assertStringContainsString('max="99"', $extraKioskAddonRow);
        $this->assertAddonCheckbox($extraKioskAddonRow, 'extra_kiosk', 3100);

        $this->assertStringContainsString('data-addon-title="branded_app"', $brandedAppAddonRow);
        $this->assertStringContainsString(e($addonLabels['branded_app']), $brandedAppAddonRow);
        $this->assertStringContainsString('data-addon-copy="branded_app"', $brandedAppAddonRow);
        $this->assertStringContainsString(e($addonDescriptions['branded_app']), $brandedAppAddonRow);
        $this->assertStringContainsString('data-monthly="$151/month"', $brandedAppAddonRow);
        $this->assertStringNotContainsString('per kiosk', $brandedAppAddonRow);
        $this->assertStringNotContainsString('name="addon_quantities[', $brandedAppAddonRow);
        $this->assertStringContainsString('max="1"', $brandedAppAddonRow);

        // custom_website used to render as a tick box the checkout refused.
        $this->assertStringContainsString('data-addon-title="custom_website"', $customWebsiteAddonRow);
        $this->assertSame('Your own domain + Pick a design', $addonLabels['custom_website']);
        $this->assertStringContainsString(e($addonLabels['custom_website']), $customWebsiteAddonRow);
        $this->assertStringContainsString(e($addonDescriptions['custom_website']), $customWebsiteAddonRow);
        $this->assertStringContainsString('data-addon-quantity-controls="custom_website"', $customWebsiteAddonRow);
        $this->assertStringNotContainsString('name="addon_quantities[', $customWebsiteAddonRow);
        $this->assertAddonCheckbox($customWebsiteAddonRow, 'custom_website');

        $this->assertStringContainsString('data-addon-title="telephone_app"', $telephoneAppAddonRow);
        $this->assertStringContainsString(e($addonLabels['telephone_app']), $telephoneAppAddonRow);

        // POS and Classes are not sold at signup.
        $this->assertStringNotContainsString('data-addon-row="pos"', $html);
        $this->assertStringNotContainsString('data-addon-row="classes"', $html);

        // Tile status for the plan that starts selected (Growth Plus).
        $this->assertSame('Optional', $this->addonStatus($html, 'extra_kiosk'));
        $this->assertSame('Not available in USD yet', $this->addonStatus($html, 'branded_app'));

        // "Most Popular" sits on the middle-priced plan, which starts selected.
        $this->assertStringContainsString('Most Popular', $growthPlusCard);
        $this->assertStringNotContainsString('Most Popular', $starterCard);
        $this->assertStringNotContainsString('Most Popular', $scaleCard);
        $this->assertSame(1, substr_count($html, 'data-most-popular'));
        $this->assertPackageRadioChecked($html, $packages[1]->id);
        $this->assertPackageRadioNotChecked($html, $packages[0]->id);
        $this->assertPackageRadioNotChecked($html, $packages[2]->id);
        $this->assertSame(3, substr_count($html, 'data-buyable-monthly="1"'));
        $this->assertStringContainsString('Choose Growth Plus', $growthPlusCard);
        $this->assertStringContainsString('After your 14-day trial.', $growthPlusCard);

        // What is charged after the trial, and when.
        $recurringNote = $this->visibleText($this->elementByAttribute($html, 'data-recurring-note'));
        $this->assertSame('Then $99.00 every month, from '.now()->addDays(14)->format('j M Y').'.', $recurringNote);
        $this->assertSame('$13.99', $this->visibleText($this->elementByAttribute($html, 'data-today-payment')));
        $this->assertSame('$13.99', $this->visibleText($this->elementByAttribute($html, 'data-trial-fee')));
        $this->assertSame('$0.00', $this->visibleText($this->elementByAttribute($html, 'data-addons-total')));
        $this->assertSame('$99.00', $this->visibleText($this->elementByAttribute($html, 'data-monthly-subtotal')));
        $this->assertDoesNotMatchRegularExpression('/<button\b(?=[^>]*data-checkout-submit)(?=[^>]*\sdisabled)[^>]*>/s', $html);

        $this->assertStringContainsString('data-view-all-features-link', $starterCard);
        $this->assertStringContainsString('href="'.route('pricing', absolute: false).'#plans-grid"', $starterCard);

        // POS is not sold on its own at signup: it comes with extra kiosks.
        $this->assertStringNotContainsString('POS Included', $starterText);
        $this->assertSame('Add-on – $31/month/kiosk', $this->packageSummaryValue($starterCard, 'POS'));
        $this->assertStringNotContainsString('$101/month', $html);
        $this->assertSame('2', $this->packageSummaryValue($starterCard, 'Kiosks'));
        $this->assertSame('Not included', $this->packageSummaryValue($starterCard, 'Automations'));
        $this->assertStringContainsString('QR Access', $html);
        $this->assertStringContainsString('Fingerprint Access', $html);
        $this->assertStringContainsString('RFID Access', $html);
        $this->assertStringContainsString('$11/month', $html);
        $this->assertStringContainsString('$12/month', $html);
        $this->assertStringContainsString('$13/month', $html);
        $this->assertStringNotContainsString('QR + Fingerprint + RFID', $html);

        $this->assertStringContainsString('POS', $growthPlusCard);
        $this->assertStringContainsString('Included', $growthPlusCard);
        $this->assertSame('Included', $this->packageSummaryValue($growthPlusCard, 'POS'));
        $this->assertStringNotContainsString('QR Access', $growthPlusCard);
        $this->assertStringNotContainsString('Fingerprint Access', $growthPlusCard);
        $this->assertStringNotContainsString('RFID Access', $growthPlusCard);
        $this->assertSame('3', $this->packageSummaryValue($growthPlusCard, 'Kiosks'));
        $this->assertSame('Not included', $this->packageSummaryValue($growthPlusCard, 'Automations'));

        $this->assertStringContainsString('POS', $scaleCard);
        $this->assertStringContainsString('Included', $scaleCard);
        $this->assertStringNotContainsString('QR Access', $scaleCard);
        $this->assertStringNotContainsString('Fingerprint Access', $scaleCard);
        $this->assertStringNotContainsString('RFID Access', $scaleCard);
        $this->assertSame('8', $this->packageSummaryValue($scaleCard, 'Kiosks'));
        $this->assertSame('Included', $this->packageSummaryValue($scaleCard, 'Automations'));
        $this->assertStringNotContainsString('data-package-feature="marketing-reach"', $starterCard);
        $this->assertStringNotContainsString('data-package-feature="marketing-reach"', $growthPlusCard);
        $this->assertStringContainsString('Automations', $scaleAutomationRow);
        $this->assertStringContainsString('Included', $scaleAutomationRow);
    }

    #[Test]
    public function onboarding_package_picker_preselects_requested_signup_package(): void
    {
        config()->set('cluster.node_role', 'admin');

        $starter = $this->createPackage([
            'code' => 'starter',
            'name' => 'Starter',
            'price' => 49.00,
            'display_order' => 1,
        ]);

        $growth = $this->createPackage([
            'code' => 'growth',
            'name' => 'Growth',
            'price' => 279.00,
            'display_order' => 2,
        ]);

        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => now(),
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
            'approved_at' => null,
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('publicPackages')->once()->andReturn(collect([$starter, $growth]));
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_onboarding',
            'secret' => 'sk_test_onboarding',
            'webhook_secret' => 'whsec_test_onboarding',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $response = $this->actingAs($owner)
            ->get(route('register.packages.show', ['package' => $starter->id]));

        $html = $response->getContent();

        $response->assertOk();
        $this->assertPackageRadioChecked($html, $starter->id);
        $this->assertPackageRadioNotChecked($html, $growth->id);
        $this->assertStringContainsString('data-selected-plan-name>Starter</span>', $html);
        $this->assertStringContainsString('data-selected-plan-price>$49.00</span>', $html);

        // The requested plan also carries the "Most Popular" pill.
        $this->assertStringContainsString('Most Popular', $this->packageCard($html, 'Starter'));
        $this->assertStringNotContainsString('Most Popular', $this->packageCard($html, 'Growth'));

        // Neither plan has a Stripe price, so the page says so before Pay is
        // clicked: both cards are marked and the Pay button is off.
        $response
            ->assertSee('data-no-buyable-plan-notice', false)
            ->assertSee('No plan can be bought in USD yet. Pick another currency above or contact support.')
            ->assertDontSee('data-buyable-monthly="1"', false);
        $this->assertSame(2, substr_count($html, 'data-buyable-monthly="0"'));
        $this->assertStringContainsString('Not available in USD yet', $this->packageCard($html, 'Starter'));
        $this->assertStringNotContainsString('Choose Starter<', $this->packageCard($html, 'Starter'));
        $this->assertMatchesRegularExpression('/<button\b(?=[^>]*data-checkout-submit)(?=[^>]*\sdisabled)[^>]*>/s', $html);

        // No charge is promised next to a Pay button that is off, and a plan
        // that cannot be bought at all is not called "Monthly only".
        $this->assertSame('', $this->visibleText($this->elementByAttribute($html, 'data-recurring-note')));
        $this->assertStringNotContainsString('data-yearly="Monthly only"', $html);

        // The checkout is posted in the currency the prices were shown in.
        $this->assertStringContainsString('<input type="hidden" name="currency" value="USD">', $html);
    }

    #[Test]
    public function onboarding_checkout_uses_absolute_success_and_cancel_urls_for_stripe_checkout(): void
    {
        config()->set('cluster.node_role', 'admin');
        $this->setAddonCatalogue([
            'extra_kiosk' => ['stripe_price_id' => 'price_extra_kiosk'],
            'pos' => ['stripe_price_id' => 'price_pos'],
            'qr_access' => ['stripe_price_id' => 'price_qr_access'],
            'fingerprint_access' => ['stripe_price_id' => 'price_fingerprint_access'],
        ]);

        $package = $this->createPackage([
            'code' => 'starter',
            'name' => 'Starter',
            'description' => 'Starter package',
            'display_order' => 1,
            'currency' => 'USD',
            'price' => 49.00,
            'billing_period' => 'monthly',
            // Checkout refuses a package with no recurring Stripe price (the
            // success callback could never subscribe the gym), so give the
            // fixture one like any sellable package has.
            'stripe_price_id' => 'price_starter',
            'features' => [
                'kiosk_signin_register_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 2,
            ],
        ]);

        $gym = Gym::factory()->create([
            'stripe_customer_id' => 'cus_onboarding_test',
            // A gym with a Stripe customer is locked to its billing currency,
            // and checkout refuses a package priced in a different one. The
            // platform price list is USD, so this gym is billed in USD.
            'billing_currency' => 'USD',
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => now(),
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
            'approved_at' => null,
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPublicPackageById')
            ->once()
            ->with((int) $package->id)
            ->andReturn($package);
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_onboarding',
            'secret' => 'sk_test_onboarding',
            'webhook_secret' => 'whsec_test_onboarding',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        // No earlier signup checkout was paid, so a new one is opened.
        $checkout->shouldReceive('all')
            ->once()
            ->with([
                'customer' => 'cus_onboarding_test',
                'status' => 'complete',
                'limit' => 20,
                'expand' => ['data.payment_intent.latest_charge'],
            ])
            ->andReturn((object) ['data' => []]);
        $checkout->shouldReceive('create')
            ->once()
            ->with(Mockery::on(function (array $payload): bool {
                $successUrl = (string) ($payload['success_url'] ?? '');
                $cancelUrl = (string) ($payload['cancel_url'] ?? '');
                $initialLineItem = data_get($payload, 'line_items.0', []);
                $unitAmount = (int) data_get($initialLineItem, 'price_data.unit_amount', 0);
                $currency = strtolower((string) data_get($initialLineItem, 'price_data.currency', ''));
                $mode = (string) ($payload['mode'] ?? '');
                $setupFutureUsage = (string) data_get($payload, 'payment_intent_data.setup_future_usage', '');
                $invoiceCreationEnabled = (bool) data_get($payload, 'invoice_creation.enabled', false);
                $invoiceDescription = (string) data_get($payload, 'invoice_creation.invoice_data.description', '');

                $successIsAbsolute = str_starts_with($successUrl, 'https://') || str_starts_with($successUrl, 'http://');
                $cancelIsAbsolute = str_starts_with($cancelUrl, 'https://') || str_starts_with($cancelUrl, 'http://');

                return $successIsAbsolute
                    && $cancelIsAbsolute
                    && $mode === 'payment'
                    && $setupFutureUsage === 'off_session'
                    && $invoiceCreationEnabled
                    && str_contains($invoiceDescription, 'USD 13.99')
                    && $unitAmount === 1399
                    && $currency === 'usd'
                    && str_contains($successUrl, '/register/packages/success')
                    && str_contains($successUrl, 'session_id={CHECKOUT_SESSION_ID}')
                    && str_contains($cancelUrl, '/register/packages');
            }))
            ->andReturn((object) [
                'url' => 'https://checkout.example.test/onboarding-session',
            ]);

        $this->actingAs($owner)
            ->post(route('register.packages.checkout'), [
                'package_id' => $package->id,
                'addons' => [
                    'extra_kiosk',
                    'pos',
                    'fingerprint_access',
                ],
                'addon_quantities' => [
                    'extra_kiosk' => 3,
                ],
            ])
            ->assertRedirect('https://checkout.example.test/onboarding-session');

        $gym->refresh();

        $this->assertSame([
            [
                'key' => 'extra_kiosk',
                'quantity' => 3,
            ],
            [
                'key' => 'pos',
                'quantity' => 1,
            ],
            [
                'key' => 'fingerprint_access',
                'quantity' => 1,
            ],
        ], data_get($gym->settings, 'onboarding.initial_payment.selected_addons'));
        $this->assertSame('Starter', data_get($gym->settings, 'onboarding.initial_payment.package_name'));
        $this->assertSame('49.00', data_get($gym->settings, 'onboarding.initial_payment.package_price'));
        $this->assertSame('monthly', data_get($gym->settings, 'onboarding.initial_payment.package_billing_period'));
    }

    #[Test]
    public function registration_checkout_success_creates_subscription_and_activates_selected_addons(): void
    {
        Mail::fake();
        $this->setAddonCatalogue([
            'extra_kiosk' => ['stripe_price_id' => 'price_extra_kiosk', 'unit_amount_pence' => 2900],
        ]);

        $package = $this->createPackage([
            'code' => 'growth',
            'name' => 'Growth',
            'price' => 279.00,
            'stripe_price_id' => 'price_growth_279',
            'features' => [
                'kiosk_signin_register_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 2,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'stripe_customer_id' => null,
            'stripe_subscription_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'initial_payment' => [
                        'selected_addons' => [
                            [
                                'key' => PackageAddonConfigService::EXTRA_KIOSK,
                                'quantity' => 2,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => now(),
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
            'approved_at' => null,
        ]);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_onboarding',
            'secret' => 'sk_test_onboarding',
            'webhook_secret' => 'whsec_test_onboarding',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPublicPackageById')->once()->with((int) $package->id)->andReturn($package);
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        // The id goes inside the array. Given as a second argument, stripe-php
        // reads the array as request options and drops "expand" from it.
        $checkout->shouldReceive('retrieve')->once()->with([
            'id' => 'cs_signup_success',
            'expand' => ['payment_intent', 'customer', 'payment_intent.payment_method', 'payment_intent.latest_charge', 'invoice'],
        ])->andReturn((object) [
            'status' => 'complete',
            'payment_status' => 'paid',
            'metadata' => (object) [
                'user_id' => (string) $owner->id,
                'gym_id' => (string) $gym->id,
                'package_id' => (string) $package->id,
                'package_name' => 'Growth',
                'package_currency' => 'USD',
            ],
            'customer' => (object) ['id' => 'cus_signup_success'],
            'payment_intent' => (object) [
                'id' => 'pi_signup_success',
                'payment_method' => (object) ['id' => 'pm_signup_success'],
            ],
            'invoice' => (object) [
                'id' => 'in_signup_initial_999',
                'number' => 'GS-TEST-999',
                'status' => 'paid',
                'invoice_pdf' => 'https://stripe.example.test/invoices/in_signup_initial_999.pdf',
                'hosted_invoice_url' => 'https://stripe.example.test/invoices/in_signup_initial_999',
            ],
        ]);

        $retrievedPaymentMethod = Mockery::mock();
        $retrievedPaymentMethod->customer = null;
        $retrievedPaymentMethod->shouldReceive('attach')
            ->once()
            ->with(['customer' => 'cus_signup_success'])
            ->andReturn((object) [
                'id' => 'pm_signup_success',
                'customer' => 'cus_signup_success',
            ]);

        $paymentMethod = Mockery::mock('alias:Stripe\\PaymentMethod');
        $paymentMethod->shouldReceive('retrieve')
            ->once()
            ->with('pm_signup_success')
            ->andReturn($retrievedPaymentMethod);

        $customer = Mockery::mock('alias:Stripe\\Customer');
        $customer->shouldReceive('update')->once()->with('cus_signup_success', [
            'invoice_settings' => [
                'default_payment_method' => 'pm_signup_success',
            ],
        ]);

        $trialEndsAt = now()->addDays(14)->timestamp;
        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('create')
            ->once()
            ->with(Mockery::on(function (array $payload) use ($package): bool {
                return ($payload['customer'] ?? null) === 'cus_signup_success'
                    && ($payload['default_payment_method'] ?? null) === 'pm_signup_success'
                    && data_get($payload, 'items.0.price') === $package->stripe_price_id
                    && data_get($payload, 'items.1.price') === 'price_extra_kiosk'
                    && (int) data_get($payload, 'items.1.quantity') === 2
                    && data_get($payload, 'items.1.metadata.addon') === PackageAddonConfigService::EXTRA_KIOSK
                    && (int) ($payload['trial_period_days'] ?? 0) === 14
                    && data_get($payload, 'metadata.flow') === 'gym_owner_registration';
            }))
            ->andReturn((object) [
                'id' => 'sub_signup_success',
                'status' => 'trialing',
                'current_period_end' => $trialEndsAt,
                'items' => (object) [
                    'data' => [
                        (object) [
                            'id' => 'si_package',
                            'price' => (object) ['id' => 'price_growth_279'],
                            'metadata' => (object) [],
                        ],
                        (object) [
                            'id' => 'si_extra_kiosk',
                            'price' => (object) ['id' => 'price_extra_kiosk'],
                            'metadata' => (object) ['addon' => PackageAddonConfigService::EXTRA_KIOSK],
                        ],
                    ],
                ],
            ]);

        $addonBilling = Mockery::mock(PackageAddonBillingService::class);
        $addonBilling->shouldReceive('activateLocalSignupSelection')
            ->once()
            ->with(Mockery::type(Gym::class), PackageAddonConfigService::EXTRA_KIOSK, 2, 'si_extra_kiosk')
            ->andReturn(new \App\Models\GymPackageAddon);
        $this->app->instance(PackageAddonBillingService::class, $addonBilling);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->once()->with(Mockery::type(Gym::class));
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        $this->actingAs($owner)
            ->get(route('register.packages.success', ['session_id' => 'cs_signup_success']))
            ->assertRedirect(route('owner.onboarding.show'));

        $gym->refresh();
        $owner->refresh();

        $this->assertSame(User::ACCOUNT_STATUS_ONBOARDING, (string) $owner->account_status);
        $this->assertNotNull($owner->approved_at);
        $this->assertNotNull($owner->onboarding_checkout_completed_at);
        $this->assertTrue((bool) $owner->is_active);
        $this->assertSame('sub_signup_success', (string) $gym->stripe_subscription_id);
        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE_TRIAL, (string) $gym->subscription_status);
        $this->assertNotNull($gym->trial_ends_at);
        $this->assertSame('active', data_get($gym->settings, 'onboarding.package_addons.status'));
        $this->assertSame('in_signup_initial_999', data_get($gym->settings, 'onboarding.initial_payment.stripe_invoice_id'));
        $this->assertSame('https://stripe.example.test/invoices/in_signup_initial_999.pdf', data_get($gym->settings, 'onboarding.initial_payment.stripe_invoice_pdf_url'));
    }

    /**
     * The owner paid an earlier checkout but the return page never finished.
     * Choosing different options must not open a second paid checkout: the
     * owner is sent to finish the one already paid.
     */
    #[Test]
    public function checkout_finishes_an_earlier_paid_signup_checkout_instead_of_charging_again(): void
    {
        config()->set('cluster.node_role', 'admin');

        $package = $this->createPackage([
            'code' => 'starter',
            'name' => 'Starter',
            'stripe_price_id' => 'price_starter',
        ]);

        $gym = Gym::factory()->create([
            'stripe_customer_id' => 'cus_paid_before',
            'billing_currency' => 'USD',
            'settings' => [
                'onboarding' => [
                    'initial_payment' => [
                        'status' => 'pending',
                        'checkout_session_id' => 'cs_opened_later',
                        'package_id' => 999,
                        'billing_period' => 'yearly',
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => now(),
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
            'approved_at' => null,
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPublicPackageById')->once()->with((int) $package->id)->andReturn($package);
        $catalog->shouldReceive('publicPackages')->andReturn(collect([$package]));
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_onboarding',
            'secret' => 'sk_test_onboarding',
            'webhook_secret' => 'whsec_test_onboarding',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldReceive('all')
            ->once()
            ->with([
                'customer' => 'cus_paid_before',
                'status' => 'complete',
                'limit' => 20,
                'expand' => ['data.payment_intent.latest_charge'],
            ])
            ->andReturn((object) [
                'data' => [
                    // Paid by someone else on the same Stripe customer: not ours to finish.
                    (object) [
                        'id' => 'cs_other_owner',
                        'status' => 'complete',
                        'payment_status' => 'paid',
                        'metadata' => (object) [
                            'flow' => 'gym_owner_registration',
                            'gym_id' => (string) $gym->id,
                            'user_id' => (string) ($owner->id + 1000),
                        ],
                    ],
                    (object) [
                        'id' => 'cs_paid_first',
                        'status' => 'complete',
                        'payment_status' => 'paid',
                        'metadata' => (object) [
                            'flow' => 'gym_owner_registration',
                            'gym_id' => (string) $gym->id,
                            'user_id' => (string) $owner->id,
                            'package_currency' => 'USD',
                        ],
                        'payment_intent' => (object) [
                            'id' => 'pi_paid_first',
                            'latest_charge' => (object) ['id' => 'ch_paid_first', 'refunded' => false],
                        ],
                    ],
                ],
            ]);
        $checkout->shouldNotReceive('retrieve');
        $checkout->shouldNotReceive('create');

        $this->actingAs($owner)
            ->post(route('register.packages.checkout'), [
                'package_id' => $package->id,
                'billing_period' => 'monthly',
            ])
            ->assertRedirect(route('register.packages.success', ['session_id' => 'cs_paid_first'], false));

        // What the owner picked now goes with the paid checkout.
        $choice = data_get($gym->fresh()->settings, 'onboarding.initial_payment.paid_checkout_choice');
        $this->assertSame('cs_paid_first', $choice['session_id'] ?? null);
        $this->assertSame((int) $package->id, $choice['package_id'] ?? null);
        $this->assertSame('monthly', $choice['billing_period'] ?? null);
        $this->assertSame('USD', $choice['currency'] ?? null);
    }

    /**
     * Stripe still calls a refunded checkout "paid". The fee was given back,
     * so the owner pays again in a new checkout instead of being sent to a
     * return page that refuses it.
     */
    #[Test]
    public function checkout_opens_a_new_checkout_when_the_paid_one_was_refunded(): void
    {
        config()->set('cluster.node_role', 'admin');

        $package = $this->createPackage([
            'code' => 'starter',
            'name' => 'Starter',
            'stripe_price_id' => 'price_starter',
        ]);

        // What the refunded checkout left behind: gym settings still name it,
        // with the same package, period, currency and add-ons picked again.
        $gym = Gym::factory()->create([
            'stripe_customer_id' => 'cus_refunded_before',
            'billing_currency' => 'USD',
            'settings' => [
                'onboarding' => [
                    'initial_payment' => [
                        'status' => 'pending',
                        'checkout_session_id' => 'cs_refunded',
                        'package_id' => (int) $package->id,
                        'billing_period' => 'monthly',
                        'currency' => 'USD',
                        'selected_addons' => [],
                        'addon_selection_hash' => hash('sha256', '[]'),
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => now(),
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
            'approved_at' => null,
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPublicPackageById')->once()->with((int) $package->id)->andReturn($package);
        $catalog->shouldReceive('publicPackages')->andReturn(collect([$package]));
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_onboarding',
            'secret' => 'sk_test_onboarding',
            'webhook_secret' => 'whsec_test_onboarding',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $refundedSession = (object) [
            'id' => 'cs_refunded',
            'status' => 'complete',
            'payment_status' => 'paid',
            'url' => null,
            'metadata' => (object) [
                'flow' => 'gym_owner_registration',
                'gym_id' => (string) $gym->id,
                'user_id' => (string) $owner->id,
                'package_currency' => 'USD',
            ],
            'payment_intent' => (object) [
                'id' => 'pi_refunded',
                'latest_charge' => (object) ['id' => 'ch_refunded', 'refunded' => true],
            ],
        ];

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        // The charge only comes back when it is asked for in the shape
        // Stripe reads: on the list's own params, or inside the id array.
        $checkout->shouldReceive('all')
            ->once()
            ->with([
                'customer' => 'cus_refunded_before',
                'status' => 'complete',
                'limit' => 20,
                'expand' => ['data.payment_intent.latest_charge'],
            ])
            ->andReturn((object) ['data' => [$refundedSession]]);
        $checkout->shouldReceive('retrieve')
            ->once()
            ->with(['id' => 'cs_refunded', 'expand' => ['payment_intent.latest_charge']])
            ->andReturn($refundedSession);
        $checkout->shouldReceive('create')->once()->andReturn((object) [
            'id' => 'cs_new_after_refund',
            'url' => 'https://checkout.example.test/after-refund',
        ]);

        $this->actingAs($owner)
            ->post(route('register.packages.checkout'), [
                'package_id' => $package->id,
                'billing_period' => 'monthly',
            ])
            ->assertRedirect('https://checkout.example.test/after-refund');

        $settings = $gym->fresh()->settings;
        $this->assertNull(data_get($settings, 'onboarding.initial_payment.paid_checkout_choice'));
        $this->assertSame('cs_new_after_refund', data_get($settings, 'onboarding.initial_payment.checkout_session_id'));
    }

    /**
     * The package on the paid checkout was removed after payment, so its
     * return page could never finish. The owner picked another package and
     * pressed Pay: the paid checkout finishes with that package, and no
     * second fee is taken.
     */
    #[Test]
    public function checkout_success_uses_the_package_picked_after_paying(): void
    {
        Mail::fake();

        $package = $this->createPackage([
            'code' => 'growth',
            'name' => 'Growth',
            'price' => 279.00,
            'stripe_price_id' => 'price_growth_279',
        ]);
        $removedPackageId = (int) $package->id + 500;

        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'stripe_customer_id' => null,
            'stripe_subscription_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'initial_payment' => [
                        'paid_checkout_choice' => [
                            'session_id' => 'cs_paid_removed_package',
                            'package_id' => (int) $package->id,
                            'billing_period' => 'monthly',
                            'currency' => 'USD',
                            'selected_addons' => [],
                        ],
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => now(),
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
            'approved_at' => null,
        ]);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_onboarding',
            'secret' => 'sk_test_onboarding',
            'webhook_secret' => 'whsec_test_onboarding',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPublicPackageById')->once()->with((int) $package->id)->andReturn($package);
        $catalog->shouldNotReceive('findPublicPackageById')->with($removedPackageId);
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldReceive('retrieve')->once()->andReturn((object) [
            'status' => 'complete',
            'payment_status' => 'paid',
            'metadata' => (object) [
                'flow' => 'gym_owner_registration',
                'user_id' => (string) $owner->id,
                'gym_id' => (string) $gym->id,
                'package_id' => (string) $removedPackageId,
                'package_name' => 'Retired',
                'package_currency' => 'USD',
                'billing_period' => 'yearly',
                'selected_addons' => 'extra_kiosk:2',
            ],
            'customer' => (object) ['id' => 'cus_paid_removed'],
            'payment_intent' => (object) [
                'id' => 'pi_paid_removed',
                'payment_method' => (object) ['id' => 'pm_paid_removed'],
                'latest_charge' => (object) ['id' => 'ch_paid_removed', 'refunded' => false],
            ],
            'invoice' => (object) ['id' => 'in_paid_removed', 'number' => 'GS-2', 'status' => 'paid', 'invoice_pdf' => '', 'hosted_invoice_url' => ''],
        ]);
        $checkout->shouldNotReceive('create');

        $retrievedPaymentMethod = Mockery::mock();
        $retrievedPaymentMethod->customer = null;
        $retrievedPaymentMethod->shouldReceive('attach')->once()->andReturn((object) ['id' => 'pm_paid_removed', 'customer' => 'cus_paid_removed']);
        $paymentMethod = Mockery::mock('alias:Stripe\\PaymentMethod');
        $paymentMethod->shouldReceive('retrieve')->once()->with('pm_paid_removed')->andReturn($retrievedPaymentMethod);

        $customer = Mockery::mock('alias:Stripe\\Customer');
        $customer->shouldReceive('update')->once();

        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('create')
            ->once()
            ->with(Mockery::on(function (array $payload) use ($package): bool {
                return data_get($payload, 'items.0.price') === 'price_growth_279'
                    && count((array) ($payload['items'] ?? [])) === 1
                    && data_get($payload, 'metadata.package_id') === (string) $package->id;
            }))
            ->andReturn((object) [
                'id' => 'sub_after_repick',
                'status' => 'trialing',
                'current_period_end' => now()->addDays(14)->timestamp,
                'items' => (object) [
                    'data' => [
                        (object) ['id' => 'si_pkg', 'price' => (object) ['id' => 'price_growth_279'], 'metadata' => (object) []],
                    ],
                ],
            ]);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->once();
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        $this->actingAs($owner)
            ->get(route('register.packages.success', ['session_id' => 'cs_paid_removed_package']))
            ->assertRedirect(route('owner.onboarding.show'));

        $gym->refresh();

        $this->assertSame((int) $package->id, (int) $gym->gym_package_id);
        $this->assertSame('sub_after_repick', (string) $gym->stripe_subscription_id);
        $this->assertSame('monthly', data_get($gym->settings, 'onboarding.initial_payment.billing_period'));
        $this->assertSame([], data_get($gym->settings, 'onboarding.initial_payment.selected_addons'));
    }

    /**
     * A checkout whose fee was refunded in full no longer pays for the
     * signup, whatever Stripe says its payment status is.
     */
    #[Test]
    public function checkout_success_refuses_a_refunded_checkout(): void
    {
        $gym = Gym::factory()->create([
            'stripe_subscription_id' => null,
        ]);
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => now(),
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
            'approved_at' => null,
        ]);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_onboarding',
            'secret' => 'sk_test_onboarding',
            'webhook_secret' => 'whsec_test_onboarding',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        // The charge is only there when it is asked for inside the id array.
        $checkout->shouldReceive('retrieve')->once()->with(Mockery::on(
            fn ($id): bool => is_array($id)
                && ($id['id'] ?? null) === 'cs_refunded'
                && in_array('payment_intent.latest_charge', (array) ($id['expand'] ?? []), true)
        ))->andReturn((object) [
            'status' => 'complete',
            'payment_status' => 'paid',
            'metadata' => (object) [
                'flow' => 'gym_owner_registration',
                'user_id' => (string) $owner->id,
                'gym_id' => (string) $gym->id,
                'package_id' => '1',
                'package_name' => 'Starter',
                'package_currency' => 'USD',
            ],
            'customer' => (object) ['id' => 'cus_refunded'],
            'payment_intent' => (object) [
                'id' => 'pi_refunded',
                'payment_method' => (object) ['id' => 'pm_refunded'],
                'latest_charge' => (object) ['id' => 'ch_refunded', 'refunded' => true],
            ],
        ]);
        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldNotReceive('create');

        $this->actingAs($owner)
            ->get(route('register.packages.success', ['session_id' => 'cs_refunded']))
            ->assertRedirect(route('register.packages.show'))
            ->assertSessionHas('error', 'This payment was refunded. Please choose your package and pay again to continue.');

        $owner->refresh();
        $this->assertNull($owner->onboarding_checkout_completed_at);
        $this->assertSame(User::ACCOUNT_STATUS_PRE_ONBOARDING, (string) $owner->account_status);
    }

    /**
     * The owner paid for Starter, came back, and chose Growth with two extra
     * kiosks. Stripe billing was made for that choice, then turning on the
     * add-on failed. A later try (with yet another pick in between) must give
     * the gym what Stripe bills, not what the checkout was first paid for.
     */
    #[Test]
    public function a_retry_after_billing_exists_keeps_the_plan_and_add_ons_stripe_bills(): void
    {
        Mail::fake();
        config()->set('cluster.node_role', 'admin');
        $this->setAddonCatalogue([
            'extra_kiosk' => ['stripe_price_id' => 'price_extra_kiosk', 'unit_amount_pence' => 2900],
        ]);

        $starter = $this->createPackage([
            'code' => 'starter',
            'name' => 'Starter',
            'price' => 49.00,
            'stripe_price_id' => 'price_starter',
        ]);
        $growth = $this->createPackage([
            'code' => 'growth',
            'name' => 'Growth',
            'price' => 279.00,
            'stripe_price_id' => 'price_growth_279',
            'display_order' => 2,
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'stripe_customer_id' => 'cus_repick',
            'stripe_subscription_id' => null,
            'billing_currency' => 'USD',
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'initial_payment' => [
                        'paid_checkout_choice' => [
                            'session_id' => 'cs_paid_starter',
                            'package_id' => (int) $growth->id,
                            'billing_period' => 'monthly',
                            'currency' => 'USD',
                            'selected_addons' => [
                                ['key' => PackageAddonConfigService::EXTRA_KIOSK, 'quantity' => 2],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => now(),
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
            'approved_at' => null,
        ]);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_onboarding',
            'secret' => 'sk_test_onboarding',
            'webhook_secret' => 'whsec_test_onboarding',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        // Starter is still on sale, so falling back to the paid checkout's
        // own choice would quietly work, and give the gym the wrong plan.
        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPublicPackageById')->with((int) $growth->id)->andReturn($growth);
        $catalog->shouldReceive('findPublicPackageById')->with((int) $starter->id)->andReturn($starter);
        $catalog->shouldReceive('publicPackages')->andReturn(collect([$starter, $growth]));
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $paidSession = (object) [
            'id' => 'cs_paid_starter',
            'status' => 'complete',
            'payment_status' => 'paid',
            'metadata' => (object) [
                'flow' => 'gym_owner_registration',
                'user_id' => (string) $owner->id,
                'gym_id' => (string) $gym->id,
                'package_id' => (string) $starter->id,
                'package_name' => 'Starter',
                'package_currency' => 'USD',
                'billing_period' => 'monthly',
            ],
            'customer' => (object) ['id' => 'cus_repick'],
            'payment_intent' => (object) [
                'id' => 'pi_repick',
                'payment_method' => (object) ['id' => 'pm_repick'],
                'latest_charge' => (object) ['id' => 'ch_repick', 'refunded' => false],
            ],
            'invoice' => (object) ['id' => 'in_repick', 'number' => 'GS-3', 'status' => 'paid', 'invoice_pdf' => '', 'hosted_invoice_url' => ''],
        ];

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldReceive('retrieve')->twice()->andReturn($paidSession);
        $checkout->shouldReceive('all')->once()->andReturn((object) ['data' => [$paidSession]]);
        $checkout->shouldNotReceive('create');

        $retrievedPaymentMethod = Mockery::mock();
        $retrievedPaymentMethod->customer = 'cus_repick';
        $paymentMethod = Mockery::mock('alias:Stripe\\PaymentMethod');
        $paymentMethod->shouldReceive('retrieve')->with('pm_repick')->andReturn($retrievedPaymentMethod);

        $customer = Mockery::mock('alias:Stripe\\Customer');
        $customer->shouldReceive('update');

        // One subscription only, made for Growth with two extra kiosks.
        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('create')
            ->once()
            ->with(Mockery::on(fn (array $payload): bool => data_get($payload, 'items.0.price') === 'price_growth_279'
                && data_get($payload, 'items.1.price') === 'price_extra_kiosk'
                && (int) data_get($payload, 'items.1.quantity') === 2))
            ->andReturn((object) [
                'id' => 'sub_growth_kiosks',
                'status' => 'trialing',
                'current_period_end' => now()->addDays(14)->timestamp,
                'items' => (object) [
                    'data' => [
                        (object) ['id' => 'si_growth', 'price' => (object) ['id' => 'price_growth_279'], 'metadata' => (object) []],
                        (object) ['id' => 'si_kiosks', 'price' => (object) ['id' => 'price_extra_kiosk'], 'metadata' => (object) ['addon' => PackageAddonConfigService::EXTRA_KIOSK]],
                    ],
                ],
            ]);

        $addonBilling = Mockery::mock(PackageAddonBillingService::class);
        $addonBilling->shouldReceive('activateLocalSignupSelection')
            ->once()
            ->andThrow(new \RuntimeException('Database went away.'));
        // The retry turns on the add-on Stripe already bills.
        $addonBilling->shouldReceive('enable')
            ->once()
            ->with(Mockery::type(Gym::class), PackageAddonConfigService::EXTRA_KIOSK, 2)
            ->andReturn(new \App\Models\GymPackageAddon);
        $this->app->instance(PackageAddonBillingService::class, $addonBilling);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->once();
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        // 1. Billing is made, then the add-on fails.
        $this->actingAs($owner)
            ->get(route('register.packages.success', ['session_id' => 'cs_paid_starter']))
            ->assertRedirect(route('register.packages.show'));

        $gym->refresh();
        $this->assertSame('sub_growth_kiosks', (string) $gym->stripe_subscription_id);
        $this->assertSame((int) $growth->id, (int) $gym->gym_package_id);

        // 2. The owner picks Starter with no add-ons and presses Pay. The
        // pick cannot change what Stripe bills, so it is not saved.
        $this->actingAs($owner)
            ->post(route('register.packages.checkout'), [
                'package_id' => $starter->id,
                'billing_period' => 'monthly',
            ])
            ->assertRedirect(route('register.packages.success', ['session_id' => 'cs_paid_starter'], false));
        $this->assertNull(data_get($gym->fresh()->settings, 'onboarding.initial_payment.paid_checkout_choice'));

        // 3. The retry finishes with what Stripe bills.
        $this->actingAs($owner)
            ->get(route('register.packages.success', ['session_id' => 'cs_paid_starter']))
            ->assertRedirect(route('owner.onboarding.show'));

        $gym->refresh();
        $owner->refresh();

        $this->assertNotNull($owner->onboarding_checkout_completed_at);
        $this->assertSame('sub_growth_kiosks', (string) $gym->stripe_subscription_id);
        $this->assertSame((int) $growth->id, (int) $gym->gym_package_id);
        $this->assertSame('monthly', data_get($gym->settings, 'onboarding.initial_payment.billing_period'));
        $this->assertSame([
            ['key' => PackageAddonConfigService::EXTRA_KIOSK, 'quantity' => 2],
        ], data_get($gym->settings, 'onboarding.selected_addons'));
        $this->assertSame('price_growth_279', data_get($gym->settings, 'onboarding.subscription_price_id'));
    }

    /**
     * A reload of the return page waits for the first one, then must see
     * what it saved rather than the signed-in owner it loaded before waiting.
     */
    #[Test]
    public function checkout_success_rechecks_the_owner_before_doing_anything(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => now(),
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
            'approved_at' => null,
        ]);

        // The first request finished while this one waited for the lock.
        User::query()->whereKey($owner->id)->update([
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'onboarding_checkout_completed_at' => now(),
        ]);

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldNotReceive('retrieve');
        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldNotReceive('create');

        $this->actingAs($owner)
            ->get(route('register.packages.success', ['session_id' => 'cs_signup_reload']))
            ->assertOk()
            ->assertViewIs('auth.register-awaiting-approval');
    }

    /**
     * Gym settings hold the last checkout opened (yearly, no add-ons); the
     * owner paid an earlier one (monthly, two extra kiosks). The subscription
     * follows the one that was paid.
     */
    #[Test]
    public function checkout_success_follows_the_choices_on_the_paid_session(): void
    {
        Mail::fake();
        $this->setAddonCatalogue([
            'extra_kiosk' => ['stripe_price_id' => 'price_extra_kiosk', 'unit_amount_pence' => 2900],
        ]);

        $package = $this->createPackage([
            'code' => 'growth',
            'name' => 'Growth',
            'price' => 279.00,
            'stripe_price_id' => 'price_growth_279',
            'annual_price' => 2790.00,
            'annual_stripe_price_id' => 'price_growth_annual',
            'features' => [
                'kiosk_signin_register_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 2,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'stripe_customer_id' => null,
            'stripe_subscription_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'initial_payment' => [
                        'checkout_session_id' => 'cs_opened_later',
                        'billing_period' => 'yearly',
                        'selected_addons' => [],
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => now(),
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
            'approved_at' => null,
        ]);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_onboarding',
            'secret' => 'sk_test_onboarding',
            'webhook_secret' => 'whsec_test_onboarding',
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
                'flow' => 'gym_owner_registration',
                'user_id' => (string) $owner->id,
                'gym_id' => (string) $gym->id,
                'package_id' => (string) $package->id,
                'package_name' => 'Growth',
                'package_currency' => 'USD',
                'billing_period' => 'monthly',
                'selected_addons' => 'extra_kiosk:2',
            ],
            'customer' => (object) ['id' => 'cus_paid_first'],
            'payment_intent' => (object) [
                'id' => 'pi_paid_first',
                'payment_method' => (object) ['id' => 'pm_paid_first'],
            ],
            'invoice' => (object) ['id' => 'in_paid_first', 'number' => 'GS-1', 'status' => 'paid', 'invoice_pdf' => '', 'hosted_invoice_url' => ''],
        ]);

        $retrievedPaymentMethod = Mockery::mock();
        $retrievedPaymentMethod->customer = null;
        $retrievedPaymentMethod->shouldReceive('attach')->once()->andReturn((object) ['id' => 'pm_paid_first', 'customer' => 'cus_paid_first']);
        $paymentMethod = Mockery::mock('alias:Stripe\\PaymentMethod');
        $paymentMethod->shouldReceive('retrieve')->once()->with('pm_paid_first')->andReturn($retrievedPaymentMethod);

        $customer = Mockery::mock('alias:Stripe\\Customer');
        $customer->shouldReceive('update')->once();

        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('create')
            ->once()
            ->with(Mockery::on(function (array $payload): bool {
                return data_get($payload, 'items.0.price') === 'price_growth_279'
                    && data_get($payload, 'items.1.price') === 'price_extra_kiosk'
                    && (int) data_get($payload, 'items.1.quantity') === 2
                    && count((array) ($payload['items'] ?? [])) === 2;
            }))
            ->andReturn((object) [
                'id' => 'sub_paid_first',
                'status' => 'trialing',
                'current_period_end' => now()->addDays(14)->timestamp,
                'items' => (object) [
                    'data' => [
                        (object) ['id' => 'si_pkg', 'price' => (object) ['id' => 'price_growth_279'], 'metadata' => (object) []],
                        (object) ['id' => 'si_kiosk', 'price' => (object) ['id' => 'price_extra_kiosk'], 'metadata' => (object) ['addon' => PackageAddonConfigService::EXTRA_KIOSK]],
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
            ->get(route('register.packages.success', ['session_id' => 'cs_paid_first']))
            ->assertRedirect(route('owner.onboarding.show'));

        $gym->refresh();

        $this->assertSame('sub_paid_first', (string) $gym->stripe_subscription_id);
        $this->assertSame('monthly', data_get($gym->settings, 'onboarding.initial_payment.billing_period'));
        $this->assertSame('cs_paid_first', data_get($gym->settings, 'onboarding.initial_payment.checkout_session_id'));
        $this->assertSame(
            [['key' => PackageAddonConfigService::EXTRA_KIOSK, 'quantity' => 2]],
            data_get($gym->settings, 'onboarding.initial_payment.selected_addons')
        );
    }

    /**
     * The add-on catalogue table (not the legacy settings mirror) is what
     * prices add-ons on an admin node.
     *
     * @param  array<string, array<string, mixed>>  $rowsByKey
     */
    private function setAddonCatalogue(array $rowsByKey): void
    {
        foreach ($rowsByKey as $key => $attributes) {
            PackageAddon::query()->where('key', $key)->update($attributes);
        }
    }

    private function createPackage(array $overrides = []): GymPackage
    {
        return GymPackage::query()->create(array_merge([
            'code' => 'test-package',
            'name' => 'Test Package',
            'description' => 'Package for onboarding tests',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'USD',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'stripe_price_id' => '',
            'features' => [],
            'limits' => [],
        ], $overrides));
    }

    private function packageCard(string $html, string $packageName): string
    {
        $headingPosition = strpos($html, '>'.$packageName.'</h2>');

        $this->assertNotFalse($headingPosition, "Package card heading [{$packageName}] was not rendered.");

        $cardStart = strrpos(substr($html, 0, $headingPosition), '<article');
        $cardEnd = strpos($html, '</article>', $headingPosition);

        $this->assertNotFalse($cardStart, "Package card start for [{$packageName}] was not found.");
        $this->assertNotFalse($cardEnd, "Package card end for [{$packageName}] was not found.");

        return substr($html, $cardStart, $cardEnd - $cardStart);
    }

    private function packageFeatureRow(string $cardHtml, string $feature): string
    {
        $featurePosition = strpos($cardHtml, 'data-package-feature="'.$feature.'"');

        $this->assertNotFalse($featurePosition, "Package feature row [{$feature}] was not rendered.");

        $rowStart = strrpos(substr($cardHtml, 0, $featurePosition), '<div');
        $rowEnd = strpos($cardHtml, '</div>', $featurePosition);

        $this->assertNotFalse($rowStart, "Package feature row start for [{$feature}] was not found.");
        $this->assertNotFalse($rowEnd, "Package feature row end for [{$feature}] was not found.");

        return substr($cardHtml, $rowStart, $rowEnd + strlen('</div>') - $rowStart);
    }

    private function checkoutAddonRow(string $html, string $addonKey): string
    {
        $addonPosition = strpos($html, 'data-addon-row="'.$addonKey.'"');

        $this->assertNotFalse($addonPosition, "Checkout add-on row [{$addonKey}] was not rendered.");

        // A tile runs to the next tile, or to the checkout summary that follows
        // the add-ons section when it is the last one.
        $rowStart = strrpos(substr($html, 0, $addonPosition), '<div');
        $nextRowStart = strpos($html, 'data-addon-row="', $addonPosition + 1);
        $sectionEnd = strpos($html, 'data-checkout-addons', $addonPosition);
        $rowEnd = $nextRowStart === false ? $sectionEnd : $nextRowStart;

        $this->assertNotFalse($rowStart, "Checkout add-on row start for [{$addonKey}] was not found.");
        $this->assertNotFalse($rowEnd, "Checkout add-on row end for [{$addonKey}] was not found.");

        return substr($html, $rowStart, $rowEnd - $rowStart);
    }

    private function packageSummaryValue(string $cardHtml, string $label): string
    {
        $pattern = '/<span class="rp-feature-label">(?:(?!<\/span>).)*?'.preg_quote($label, '/').'\s*<\/span>\s*<span[^>]*>(.*?)<\/span>/s';

        $this->assertSame(
            1,
            preg_match($pattern, $cardHtml, $matches),
            "Package summary row [{$label}] was not rendered."
        );

        return trim(html_entity_decode(strip_tags($matches[1])));
    }

    /**
     * Every tile carries a hidden addons[] tick box that the stepper drives.
     */
    private function assertAddonCheckbox(string $tileHtml, string $addonKey, ?int $unitMinor = null): void
    {
        $this->assertSame(
            1,
            preg_match('/<input\b(?=[^>]*type="checkbox")(?=[^>]*name="addons\[\]")(?=[^>]*value="'.preg_quote($addonKey, '/').'")(?=[^>]*data-addon-checkbox="'.preg_quote($addonKey, '/').'")(?![^>]*\schecked)[^>]*>/s', $tileHtml, $matches),
            "Expected an unticked addons[] tick box for [{$addonKey}]."
        );

        if ($unitMinor !== null) {
            $this->assertStringContainsString('data-addon-price="'.$unitMinor.'"', $matches[0]);
        }
    }

    private function addonStatus(string $html, string $addonKey): string
    {
        return $this->visibleText($this->elementByAttribute($html, 'data-addon-status="'.$addonKey.'"'));
    }

    /**
     * The element that carries the attribute, up to its first closing tag
     * (enough for the leaf elements the summary and tiles are built from).
     */
    private function elementByAttribute(string $html, string $attribute): string
    {
        $position = strpos($html, $attribute);

        $this->assertNotFalse($position, "No element with [{$attribute}] was rendered.");

        $start = strrpos(substr($html, 0, $position), '<');
        $end = strpos($html, '</', $position);

        $this->assertNotFalse($start);
        $this->assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    private function assertPackageRadioChecked(string $html, int|string $packageId): void
    {
        $this->assertSame(
            1,
            preg_match('/<input\b(?=[^>]*name="package_id")(?=[^>]*value="'.preg_quote((string) $packageId, '/').'")(?=[^>]*checked)[^>]*>/s', $html),
            "Expected package [{$packageId}] to be checked."
        );
    }

    private function assertPackageRadioNotChecked(string $html, int|string $packageId): void
    {
        $this->assertSame(
            1,
            preg_match('/<input\b(?=[^>]*name="package_id")(?=[^>]*value="'.preg_quote((string) $packageId, '/').'")(?![^>]*checked)[^>]*>/s', $html),
            "Expected package [{$packageId}] to be unchecked."
        );
    }

    private function terminalCard(string $html, string $heading): string
    {
        $headingPosition = strpos($html, '>'.$heading.'</h3>');

        $this->assertNotFalse($headingPosition, "Terminal card heading [{$heading}] was not rendered.");

        $cardStart = strrpos(substr($html, 0, $headingPosition), '<article');
        $cardEnd = strpos($html, '</article>', $headingPosition);

        $this->assertNotFalse($cardStart, "Terminal card start for [{$heading}] was not found.");
        $this->assertNotFalse($cardEnd, "Terminal card end for [{$heading}] was not found.");

        return substr($html, $cardStart, $cardEnd - $cardStart);
    }

    private function visibleText(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));
    }
}
