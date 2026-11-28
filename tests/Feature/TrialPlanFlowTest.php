<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\User;
use App\Services\BillingInvoicePdfService;
use App\Services\GymPackageCatalogService;
use App\Services\PackageAddonConfigService;
use App\Services\StripeBillingConfigService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

// Alias mocks replace real Stripe classes for the rest of the process, which
// breaks later tests that use the real ones, so each test runs on its own.
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class TrialPlanFlowTest extends TestCase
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
    public function registration_creates_gym_without_plan_and_sends_owner_to_package_selection(): void
    {
        Carbon::setTestNow('2026-02-13 10:00:00');

        config()->set('cluster.node_role', 'admin');

        $response = $this->withSession([
            'registration_wizard.verified_email' => 'alice.owner@example.test',
            'registration_wizard.verified_at' => now()->toIso8601String(),
            'registration_wizard.transactional_consent' => true,
        ])->post(route('register.details'), [
            'gym_name' => 'Alice Fitness',
            'first_name' => 'Alice',
            'last_name' => 'Owner',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response->assertRedirect(route('register.packages.show'));

        $gym = Gym::query()
            ->where('name', 'Alice Fitness')
            ->firstOrFail();

        // Self-signup no longer grants a trial up front — the owner picks a
        // package (or starts a trial) on the next wizard step.
        $this->assertSame('none', (string) $gym->subscription_status);
        $this->assertNull($gym->gym_package_id);
        $this->assertNull($gym->trial_ends_at);
        $this->assertFalse((bool) $gym->is_active);

        $owner = User::query()->where('email', 'alice.owner@example.test')->firstOrFail();
        $this->assertSame('gym_owner', (string) $owner->role);
        $this->assertSame((int) $gym->id, (int) $owner->gym_id);
        $this->assertNotNull($owner->registration_email_otp_verified_at);

        Carbon::setTestNow();
    }

    #[Test]
    public function admin_created_gym_uses_trial_package_slug_and_one_month_trial(): void
    {
        Carbon::setTestNow('2026-02-13 11:00:00');

        $trialPackage = GymPackage::query()->create([
            'code' => 'trial',
            'name' => 'Trial Plan',
            'description' => 'Trial package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'stripe_price_id' => '',
            'features' => [],
            'limits' => [],
        ]);

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.store'), [
                'name' => 'Trial Slug Gym',
                'owner_name' => 'Trial Owner',
                'owner_email' => 'trial.owner@example.test',
                'owner_password' => 'password123',
                'transactional_consent' => '1',
            ]);

        $response->assertRedirect(route('admin.gyms.index'));

        $gym = Gym::query()->where('name', 'Trial Slug Gym')->firstOrFail();

        $this->assertSame('trial', (string) $gym->subscription_status);
        $this->assertSame((int) $trialPackage->id, (int) $gym->gym_package_id);
        $this->assertNotNull($gym->trial_ends_at);
        $this->assertTrue($gym->trial_ends_at->equalTo(now()->addMonthNoOverflow()));

        Carbon::setTestNow();
    }

    #[Test]
    public function gym_creation_defaults_to_one_month_trial_when_trial_end_date_is_missing(): void
    {
        Carbon::setTestNow('2026-02-13 12:00:00');

        $gym = Gym::factory()->create([
            'subscription_status' => 'trial',
            'trial_ends_at' => null,
        ]);

        $this->assertNotNull($gym->trial_ends_at);
        $this->assertTrue($gym->trial_ends_at->equalTo(now()->addMonthNoOverflow()));

        Carbon::setTestNow();
    }

    #[Test]
    public function billing_page_prompts_upgrade_when_trial_has_expired(): void
    {
        $trialPackage = GymPackage::query()->create([
            'code' => 'trial',
            'name' => 'Trial Plan',
            'description' => 'Trial package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'stripe_price_id' => '',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->subDay(),
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('publicPackages')->once()->andReturn(collect([$trialPackage]));
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => false,
            'key' => '',
            'secret' => '',
            'webhook_secret' => '',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('Trial Plan')
            ->assertSee('£0.99')
            ->assertSee('1-month trial ended on')
            ->assertSee('switch to a paid plan')
            ->assertSee('No active paid plan');
    }

    #[Test]
    public function billing_page_shows_launch_trial_renewal_date_after_paid_signup_package(): void
    {
        Carbon::setTestNow('2026-05-10 10:00:00');

        $growthPackage = GymPackage::query()->create([
            'code' => 'growth',
            'name' => 'Growth',
            'description' => 'Growth package',
            'display_order' => 2,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 279,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_growth',
            'features' => ['classes' => true, 'reports' => true],
            'limits' => ['max_members' => 1000],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $growthPackage->id,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'subscription_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'initial_payment' => [
                        'status' => 'paid',
                        'paid_at' => '2026-05-01T09:30:00+00:00',
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('publicPackages')->once()->andReturn(collect([$growthPackage]));
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => false,
            'key' => '',
            'secret' => '',
            'webhook_secret' => '',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('Growth')
            ->assertSee('May 15, 2026')
            ->assertDontSee('Not scheduled');

        Carbon::setTestNow();
    }

    #[Test]
    public function billing_page_shows_signup_initial_payment_in_recent_invoices(): void
    {
        Carbon::setTestNow('2026-05-10 10:00:00');

        $growthPackage = GymPackage::query()->create([
            'code' => 'growth',
            'name' => 'Growth',
            'description' => 'Growth package',
            'display_order' => 2,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 279,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_growth',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $growthPackage->id,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'subscription_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'initial_payment' => [
                        'status' => 'paid',
                        'amount' => '9.99',
                        'currency' => 'GBP',
                        'paid_at' => '2026-05-01T09:30:00+00:00',
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('publicPackages')->once()->andReturn(collect([$growthPackage]));
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => false,
            'key' => '',
            'secret' => '',
            'webhook_secret' => '',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('Launch trial commitment payment')
            ->assertSee('£9.99')
            ->assertSee(route('settings.billing.invoice', [
                'invoiceKey' => BillingInvoicePdfService::SIGNUP_INITIAL_PAYMENT_KEY,
            ]))
            ->assertSee('Download PDF')
            ->assertDontSee('No invoices found yet for this gym.');

        Carbon::setTestNow();
    }

    #[Test]
    public function signup_initial_payment_invoice_pdf_uses_brand_template_with_package_and_addon_breakdown(): void
    {
        Carbon::setTestNow('2026-05-10 10:00:00');

        $growthPackage = GymPackage::query()->create([
            'code' => 'growth',
            'name' => 'Growth',
            'description' => 'Powerful tools to scale your gym.',
            'display_order' => 2,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 279,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_growth',
            'features' => [
                'classes_enabled' => true,
                'reports_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_pos_enabled' => true,
            ],
            'limits' => [
                'max_members' => 1000,
                'max_classes' => 80,
                'max_trainers' => 12,
                'kiosk_signin_register_licenses' => 3,
                'kiosk_pos_licenses' => 1,
            ],
        ]);

        $gym = Gym::factory()->create([
            'name' => 'SH Gym',
            'gym_package_id' => $growthPackage->id,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'subscription_ends_at' => null,
            'timezone' => 'Europe/London',
            'stripe_customer_id' => 'cus_invoice_signup',
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'selected_addons' => [
                        [
                            'key' => PackageAddonConfigService::EXTRA_KIOSK,
                            'quantity' => 2,
                        ],
                        [
                            'key' => PackageAddonConfigService::POS,
                            'quantity' => 1,
                        ],
                    ],
                    'initial_payment' => [
                        'status' => 'paid',
                        'amount' => '9.99',
                        'currency' => 'GBP',
                        'package_id' => $growthPackage->id,
                        'payment_intent_id' => 'pi_signup_invoice',
                        'payment_method_id' => 'pm_signup_invoice',
                        'paid_at' => '2026-05-01T09:30:00+00:00',
                    ],
                ],
            ],
        ]);

        // Switched on at signup in pounds, as the wizard requires: an add-on
        // with no price in the subscription's currency cannot be bought.
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 9900,
            'currency' => 'GBP',
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $invoice = app(BillingInvoicePdfService::class)->signupInitialPaymentInvoice($gym->fresh());

        $this->assertNotNull($invoice);
        $this->assertSame('gyms.software', data_get($invoice, 'brand.name'));
        $this->assertSame('Growth', data_get($invoice, 'package.name'));
        $this->assertSame('GBP 9.99', data_get($invoice, 'payment.amount_label'));
        $this->assertSame('May 1, 2026 10:30 AM BST', data_get($invoice, 'invoice.issued_at_label'));
        $this->assertSame('May 15, 2026', data_get($invoice, 'totals.recurring_starts_label'));
        // The POS add-on is priced from the gym's own add-on, in pounds: the
        // test catalogue has no pound price for it.
        $this->assertSame('GBP 416.00', data_get($invoice, 'totals.recurring_monthly_label'));
        $this->assertTrue(collect(data_get($invoice, 'addons'))->contains(fn (array $addon) => $addon['title'] === 'Extra Kiosks' && $addon['quantity'] === 2));
        $this->assertTrue(collect(data_get($invoice, 'addons'))->contains(fn (array $addon) => $addon['title'] === 'POS Terminal' && $addon['quantity'] === 1));

        $response = $this->actingAs($owner)
            ->get(route('settings.billing.invoice', [
                'invoiceKey' => BillingInvoicePdfService::SIGNUP_INITIAL_PAYMENT_KEY,
            ]));

        $response->assertOk();
        $this->assertStringStartsWith('application/pdf', (string) $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', (string) $response->baseResponse->getContent());

        Carbon::setTestNow();
    }

    #[Test]
    public function signup_initial_payment_invoice_uses_effective_signup_kiosk_quantity_and_recurring_breakdown(): void
    {
        Carbon::setTestNow('2026-05-10 10:00:00');

        $basicPackage = GymPackage::query()->create([
            'code' => 'basic',
            'name' => 'Basic',
            'description' => 'Everything you need to get started.',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_basic',
            'features' => [
                'kiosk_signin_register_enabled' => true,
            ],
            'limits' => [
                'max_members' => 100,
                'monthly_email_limit' => 500,
                'max_classes' => 0,
                'max_trainers' => 0,
                'max_gyms' => 1,
                'kiosk_licenses' => 1,
            ],
        ]);

        $gym = Gym::factory()->create([
            'name' => 'SH Gym',
            'gym_package_id' => $basicPackage->id,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'subscription_ends_at' => null,
            'timezone' => 'Europe/London',
            'stripe_customer_id' => 'cus_invoice_signup_basic',
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'selected_addons' => [
                        [
                            'key' => PackageAddonConfigService::EXTRA_KIOSK,
                            'quantity' => 2,
                        ],
                        [
                            'key' => PackageAddonConfigService::QR_ACCESS,
                            'quantity' => 1,
                        ],
                        [
                            'key' => PackageAddonConfigService::FINGERPRINT_ACCESS,
                            'quantity' => 1,
                        ],
                    ],
                    'initial_payment' => [
                        'status' => 'paid',
                        'amount' => '9.99',
                        'currency' => 'GBP',
                        'package_id' => $basicPackage->id,
                        'payment_intent_id' => 'pi_signup_invoice_basic',
                        'payment_method_id' => 'pm_signup_invoice_basic',
                        'paid_at' => '2026-05-10T16:13:56+00:00',
                    ],
                ],
            ],
        ]);

        $invoice = app(BillingInvoicePdfService::class)->signupInitialPaymentInvoice($gym->fresh());

        $this->assertNotNull($invoice);
        $this->assertSame('GBP 119.00', data_get($invoice, 'totals.recurring_monthly_label'));

        $features = collect(data_get($invoice, 'package.features', []))->pluck('label');
        $this->assertFalse($features->contains('Sign-in/register terminals'));
        $this->assertFalse($features->contains('Sign-in/register biometric add-on'));
        $this->assertFalse($features->contains('Sign-out terminals'));
        $this->assertFalse($features->contains('Sign-out biometric add-on'));
        $this->assertFalse($features->contains('Registration terminals'));
        $this->assertFalse($features->contains('Registration biometric add-on'));

        $limits = collect(data_get($invoice, 'package.limits', []))->keyBy('label');
        $this->assertSame('3', data_get($limits->get('Shared kiosk limit'), 'value'));
        $this->assertFalse($limits->has('Sign-in/register terminal licences'));

        $recurringItems = collect(data_get($invoice, 'recurring_items', []))
            ->mapWithKeys(fn (array $item): array => [$item['description'] => $item['monthly_total_label']]);

        $this->assertSame('GBP 49.00', $recurringItems->get('Basic package subscription'));
        $this->assertSame('GBP 38.00', $recurringItems->get('Extra Kiosks'));
        $this->assertSame('GBP 16.00', $recurringItems->get('QR Access'));
        $this->assertSame('GBP 16.00', $recurringItems->get('Fingerprint Access'));

        Carbon::setTestNow();
    }

    #[Test]
    public function signup_initial_payment_invoice_uses_stored_package_snapshot_when_package_lookup_is_missing(): void
    {
        Carbon::setTestNow('2026-05-10 10:00:00');

        $gym = Gym::factory()->create([
            'name' => 'SH Gym',
            'gym_package_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'subscription_ends_at' => null,
            'timezone' => 'Europe/London',
            'stripe_customer_id' => 'cus_invoice_signup_snapshot',
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'selected_addons' => [
                        [
                            'key' => PackageAddonConfigService::EXTRA_KIOSK,
                            'quantity' => 2,
                        ],
                    ],
                    'initial_payment' => [
                        'status' => 'paid',
                        'amount' => '9.99',
                        'currency' => 'GBP',
                        'package_id' => 999999,
                        'package_name' => 'Basic',
                        'package_price' => '49.00',
                        'package_currency' => 'GBP',
                        'package_billing_period' => 'monthly',
                        'package_description' => 'Everything you need to get started.',
                        'payment_intent_id' => 'pi_signup_invoice_snapshot',
                        'payment_method_id' => 'pm_signup_invoice_snapshot',
                        'paid_at' => '2026-05-01T09:30:00+00:00',
                    ],
                ],
            ],
        ]);

        $invoice = app(BillingInvoicePdfService::class)->signupInitialPaymentInvoice($gym->fresh());

        $this->assertNotNull($invoice);
        $this->assertSame('Basic', data_get($invoice, 'package.name'));
        $this->assertSame('GBP 49.00', data_get($invoice, 'package.monthly_amount_label'));
        $this->assertSame('GBP 87.00', data_get($invoice, 'totals.recurring_monthly_label'));
        $this->assertSame('Basic package trial access', data_get($invoice, 'line_items.1.description'));

        Carbon::setTestNow();
    }

    #[Test]
    public function invoice_pdf_native_fallback_renders_when_dompdf_is_unavailable(): void
    {
        $invoice = [
            'invoice' => [
                'number' => 'GS-8-SIGNUP-20260501103000',
                'status' => 'Paid',
                'issued_at_label' => 'May 1, 2026 10:30 AM BST',
                'generated_at_label' => 'May 10, 2026 10:00 AM BST',
                'filename' => 'sh-gym-gs-8-signup-20260501103000.pdf',
            ],
            'brand' => [
                'name' => 'gyms.software',
                'logo_data_uri' => null,
                'email' => 'billing@gyms.software',
                'website' => 'gyms.software',
            ],
            'customer' => [
                'gym_name' => 'SH Gym',
                'owner_name' => 'Saqib Hussain',
                'owner_email' => 'saqib@example.test',
                'address' => 'London, United Kingdom',
            ],
            'payment' => [
                'description' => 'Launch trial commitment payment',
                'amount_label' => 'GBP 9.99',
            ],
            'trial' => [
                'days' => 14,
                'starts_at_label' => 'May 1, 2026 10:30 AM BST',
                'ends_at_label' => 'May 15, 2026 10:30 AM BST',
            ],
            'package' => [
                'name' => 'Growth',
                'monthly_amount_label' => 'GBP 279.00',
                'billing_period' => 'monthly',
                'features' => [
                    ['label' => 'Classes & scheduling', 'enabled' => true],
                    ['label' => 'Reports', 'enabled' => true],
                ],
                'limits' => [
                    ['label' => 'Max Members', 'value' => '1,000'],
                    ['label' => 'Sign-in/register terminal licences', 'value' => '3'],
                ],
            ],
            'addons' => [
                [
                    'title' => 'Extra Kiosks',
                    'quantity' => 2,
                    'unit_amount_label' => 'GBP 29.00/month/kiosk',
                    'monthly_total_label' => 'GBP 58.00',
                    'status' => 'Selected at signup',
                ],
            ],
            'recurring_items' => [
                [
                    'description' => 'Growth package subscription',
                    'details' => 'Starts after the launch trial.',
                    'quantity' => 1,
                    'unit_amount_label' => 'GBP 279.00',
                    'monthly_total_label' => 'GBP 279.00',
                ],
                [
                    'description' => 'Extra Kiosks',
                    'details' => 'Starts after the launch trial.',
                    'quantity' => 2,
                    'unit_amount_label' => 'GBP 29.00/month/kiosk',
                    'monthly_total_label' => 'GBP 58.00',
                ],
            ],
            'line_items' => [
                [
                    'description' => 'Launch trial commitment payment',
                    'details' => 'Paid today to unlock the 14-day full access trial.',
                    'quantity' => 1,
                    'unit_amount_label' => 'GBP 9.99',
                    'total_label' => 'GBP 9.99',
                ],
            ],
            'totals' => [
                'paid_today_label' => 'GBP 9.99',
                'recurring_monthly_label' => 'GBP 337.00',
                'recurring_starts_label' => 'May 15, 2026',
            ],
        ];

        $service = new class(app(PackageAddonConfigService::class)) extends BillingInvoicePdfService
        {
            protected function canUseDompdf(): bool
            {
                return false;
            }
        };

        $pdf = $service->render($invoice);

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertStringNotContainsString('Native gyms.software invoice renderer', $pdf);
        $this->assertStringContainsString('Upcoming Recurring Breakdown', $pdf);
        $this->assertStringContainsString('Growth', $pdf);
        $this->assertStringContainsString('Extra Kiosks', $pdf);
    }

    #[Test]
    public function checkout_rejects_trial_package_after_signup_to_prevent_recurring_trial_charge(): void
    {
        $trialPackage = GymPackage::query()->create([
            'code' => 'trial',
            'name' => 'Trial Plan',
            'description' => 'Trial package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_trial_099',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->subDay(),
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPublicPackageById')->once()->with((int) $trialPackage->id)->andReturn($trialPackage);
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_trial',
            'secret' => 'sk_test_trial',
            'webhook_secret' => 'whsec_trial',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.checkout'), [
                'package_id' => $trialPackage->id,
            ])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'The £0.99 trial is only available once per gym. Please choose a paid plan.');
    }

    #[Test]
    public function no_plan_gym_can_start_the_paid_trial_checkout_once(): void
    {
        $trialPackage = GymPackage::query()->create([
            'code' => 'trial',
            'name' => 'Trial Plan',
            'description' => 'Trial package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_trial_099',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'stripe_customer_id' => 'cus_trial_test',
            'stripe_subscription_id' => null,
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPublicPackageById')->once()->with((int) $trialPackage->id)->andReturn($trialPackage);
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_trial',
            'secret' => 'sk_test_trial',
            'webhook_secret' => 'whsec_trial',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldReceive('create')->once()->with(Mockery::on(function (array $payload) use ($trialPackage, $gym) {
            return ($payload['line_items'][0]['price'] ?? null) === $trialPackage->stripe_price_id
                && ($payload['mode'] ?? null) === 'subscription'
                && (($payload['metadata']['gym_id'] ?? null) === $gym->id);
        }))->andReturn((object) [
            'url' => 'https://checkout.example.test/session',
        ]);

        $this->actingAs($owner)
            ->post(route('settings.billing.checkout'), [
                'package_id' => $trialPackage->id,
            ])
            ->assertRedirect('https://checkout.example.test/session');
    }

    #[Test]
    public function successful_trial_checkout_marks_subscription_as_non_renewing_and_sets_trial_status(): void
    {
        $trialPackage = GymPackage::query()->create([
            'code' => 'trial',
            'name' => 'Trial Plan',
            'description' => 'Trial package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_trial_099',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'stripe_customer_id' => null,
            'stripe_subscription_id' => null,
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_trial',
            'secret' => 'sk_test_trial',
            'webhook_secret' => 'whsec_trial',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $billingSync = Mockery::mock(\App\Services\GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->once()->with(Mockery::type(Gym::class));
        $this->app->instance(\App\Services\GymBillingSyncService::class, $billingSync);

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldReceive('retrieve')->once()->with(['id' => 'cs_trial_success', 'expand' => ['subscription', 'customer']])->andReturn((object) [
            'status' => 'complete',
            'payment_status' => 'paid',
            'metadata' => (object) [
                'gym_id' => $gym->id,
                'package_id' => $trialPackage->id,
            ],
            'customer' => (object) ['id' => 'cus_trial_live'],
            'subscription' => (object) [
                'id' => 'sub_trial_live',
                'status' => 'active',
                'current_period_end' => now()->addMonthNoOverflow()->timestamp,
            ],
        ]);

        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('update')->once()->with('sub_trial_live', Mockery::on(function (array $payload) {
            return ($payload['cancel_at_period_end'] ?? false) === true;
        }))->andReturn((object) ['id' => 'sub_trial_live']);

        $this->actingAs($owner)
            ->get(route('settings.billing.success', ['session_id' => 'cs_trial_success']))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success', 'Subscription activated successfully!');

        $gym->refresh();
        $this->assertSame('trial', (string) $gym->subscription_status);
        $this->assertNotNull($gym->trial_ends_at);
        $this->assertSame('sub_trial_live', (string) $gym->stripe_subscription_id);
        // Kept after the trial ends, so checkout can sell the trial only once.
        $this->assertNotEmpty(data_get($gym->settings, 'billing.trial_used_at'));
    }

    #[Test]
    public function expired_trial_without_paid_plan_disables_package_features(): void
    {
        $trialPackage = GymPackage::query()->create([
            'code' => 'trial',
            'name' => 'Trial Plan',
            'description' => 'Trial package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_trial_099',
            'features' => [
                'classes' => true,
                'reports' => true,
                'epos' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $trialPackage->id,
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->subDay(),
        ]);

        $this->assertFalse($gym->hasFeature('classes'));
        $this->assertFalse($gym->hasFeature('reports'));
        $this->assertFalse($gym->hasFeature('epos'));
    }
}
