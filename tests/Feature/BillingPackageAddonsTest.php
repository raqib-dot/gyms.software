<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\KioskLink;
use App\Models\PackageAddon;
use App\Models\Setting;
use App\Models\Terminal;
use App\Models\User;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\SignupSubscriptionProvisioningService;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BillingPackageAddonsTest extends TestCase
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
    public function basic_package_shows_pos_addon_card(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
        ]));

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('Add-ons')
            ->assertSee('POS Terminal')
            ->assertSee('$99/month')
            ->assertSee(route('settings.billing.addons.enable', PackageAddonConfigService::POS), false);
    }

    #[Test]
    public function starter_package_shows_pos_addon_card(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'starter',
            'name' => 'Starter',
        ]));

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('POS Terminal')
            ->assertSee('$99/month')
            ->assertSee(route('settings.billing.addons.enable', PackageAddonConfigService::POS), false);
    }

    #[Test]
    public function growth_package_shows_pos_as_included_instead_of_paid_addon(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'growth',
            'name' => 'Growth',
            'features' => ['kiosk_pos_enabled' => true],
        ]));

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('POS Terminal')
            ->assertSee('Included in your package')
            ->assertDontSee('$99/month')
            ->assertDontSee(route('settings.billing.addons.enable', PackageAddonConfigService::POS), false);
    }

    #[Test]
    public function feature_backed_pos_package_shows_pos_as_included_instead_of_hiding_the_row(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'growth-plus',
            'name' => 'Growth Plus',
            'features' => ['kiosk_pos_enabled' => true],
            'limits' => ['kiosk_pos_licenses' => 1],
        ]));

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('POS Terminal')
            ->assertSee('Included in your package')
            ->assertDontSee('$99/month')
            ->assertDontSee(route('settings.billing.addons.enable', PackageAddonConfigService::POS), false);
    }

    #[Test]
    public function package_with_all_access_methods_shows_each_access_addon_as_included(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'access-plus',
            'name' => 'Access Plus',
            'features' => [
                'kiosk_qr_code' => true,
                'kiosk_signin_register_plus_enabled' => true,
                'kiosk_rfid' => true,
            ],
        ]));

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('QR Access')
            ->assertSee('Fingerprint Access')
            ->assertSee('RFID Access')
            ->assertSee('Included in your package')
            ->assertDontSee('Advanced Access Methods')
            ->assertDontSee(route('settings.billing.addons.enable', PackageAddonConfigService::QR_ACCESS), false)
            ->assertDontSee(route('settings.billing.addons.enable', PackageAddonConfigService::FINGERPRINT_ACCESS), false)
            ->assertDontSee(route('settings.billing.addons.enable', PackageAddonConfigService::RFID_ACCESS), false);
    }

    #[Test]
    public function extra_kiosk_addon_quantity_form_appears_for_packages_with_kiosk_access(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'starter',
            'name' => 'Starter',
            'features' => ['kiosk_signin_register_enabled' => true],
            'limits' => ['kiosk_signin_register_licenses' => 1],
        ]));

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('Extra Kiosks')
            ->assertSee('$26/month/kiosk')
            ->assertSee('name="quantity"', false)
            ->assertSee(route('settings.billing.addons.enable', PackageAddonConfigService::EXTRA_KIOSK), false);
    }

    #[Test]
    public function branded_android_and_ios_app_addon_card_appears_for_active_paid_packages(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
        ]));

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('Custom App (Android + iOS + Web)')
            ->assertSee('$337/month')
            ->assertSee(route('settings.billing.addons.enable', PackageAddonConfigService::BRANDED_APP), false);
    }

    #[Test]
    public function billing_page_uses_package_selection_mockup_layout(): void
    {
        $this->configureAddonPrices();

        $this->package([
            'code' => 'starter',
            'name' => 'Starter',
            'display_order' => 2,
            'price' => 149,
            'features' => [
                'kiosk_signin_register_enabled' => true,
                'reports_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 2,
            ],
        ]);

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'display_order' => 1,
            'features' => [
                'kiosk_signin_register_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 1,
            ],
        ]));

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('Choose your plan')
            ->assertSee('Monthly')
            ->assertSee('Yearly')
            ->assertSee('data-billing-toggle="yearly"', false)
            ->assertSee('Kiosks')
            ->assertSee('Add or remove kiosks from your package.')
            ->assertSee('Included in Basic plan')
            ->assertSee('Currently used')
            ->assertSee('Add more kiosks')
            ->assertSee('Usage &amp; limits', false)
            ->assertSee('Plan comparison')
            ->assertSee('Payment method')
            ->assertSee('Current package detail')
            ->assertSee('Recent invoices');
    }

    #[Test]
    public function billing_current_plan_banner_has_local_css_fallbacks(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'features' => [
                'kiosk_signin_register_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 1,
            ],
        ]));

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('billing-current-plan-hero', false)
            ->assertSee('background: linear-gradient', false)
            ->assertSee('billing-current-plan-grid', false)
            ->assertSee('grid-template-columns: minmax(0, 1fr) 340px', false);
    }

    #[Test]
    public function billing_page_rolls_active_addons_into_next_invoice_and_kiosk_capacity(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'price' => 49,
            'features' => [
                'kiosk_signin_register_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 1,
            ],
        ]));

        foreach ([
            PackageAddonConfigService::EXTRA_KIOSK => [2, 2900, 'price_extra_kiosk', 'si_extra_kiosk'],
            PackageAddonConfigService::QR_ACCESS => [1, 3900, 'price_qr_access', 'si_qr_access'],
            PackageAddonConfigService::FINGERPRINT_ACCESS => [1, 4900, 'price_fingerprint_access', 'si_fingerprint_access'],
        ] as $key => [$quantity, $unitAmount, $priceId, $itemId]) {
            GymPackageAddon::query()->create([
                'gym_id' => $gym->id,
                'key' => $key,
                'status' => 'active',
                'quantity' => $quantity,
                'unit_amount_pence' => $unitAmount,
                'currency' => 'USD',
                'stripe_price_id' => $priceId,
                'stripe_subscription_item_id' => $itemId,
                'activated_at' => now()->subMinute(),
            ]);
        }

        $html = $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('$195.00', $html);
        $this->assertStringContainsString('3 total kiosks available', $html);
        $this->assertStringContainsString('2 active extra kiosks', $html);
        $this->assertStringContainsString('Kiosk terminal licences', $html);
        $this->assertStringContainsString('>3</span>', $html);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function billing_page_reconciles_current_plan_from_stripe_subscription_price(): void
    {
        $this->configureAddonPrices();

        $basic = $this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'display_order' => 1,
            'stripe_price_id' => 'price_basic',
        ]);
        $business = $this->package([
            'code' => 'business',
            'name' => 'Business',
            'display_order' => 2,
            'price' => 799,
            'stripe_price_id' => 'price_business',
            'features' => [
                'classes_enabled' => true,
                'kiosk_pos_enabled' => true,
                'reports_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 15,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $basic->id,
            'stripe_customer_id' => null,
            'stripe_subscription_id' => 'sub_business_on_stripe',
            'subscription_status' => 'active',
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $basic->id,
                    'effective_package_id' => $basic->id,
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $stripeSubscription = Mockery::mock('alias:Stripe\Subscription');
        $stripeSubscription
            ->shouldReceive('retrieve')
            ->once()
            ->with('sub_business_on_stripe', ['expand' => ['items']])
            ->andReturn((object) [
                'id' => 'sub_business_on_stripe',
                'status' => 'active',
                'cancel_at_period_end' => false,
                'current_period_end' => now()->addMonth()->timestamp,
                'metadata' => (object) [
                    'gym_id' => (string) $gym->id,
                    'package_id' => (string) $basic->id,
                ],
                'items' => (object) [
                    'data' => [
                        (object) [
                            'id' => 'si_base_business',
                            'price' => (object) ['id' => 'price_business'],
                            'metadata' => (object) [],
                        ],
                    ],
                ],
            ]);

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('Business')
            ->assertSee('Current Plan');

        $gym->refresh();
        $this->assertSame((int) $business->id, (int) $gym->gym_package_id);
        $this->assertSame((int) $business->id, (int) data_get($gym->settings, 'package_assignment.gym_package_id'));
        $this->assertSame((int) $business->id, (int) data_get($gym->settings, 'package_assignment.effective_package_id'));
    }

    #[Test]
    public function billing_page_repairs_active_signup_addons_when_local_rows_are_missing(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'price' => 49,
            'features' => [
                'kiosk_signin_register_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 1,
            ],
        ]));

        $selectedAddons = [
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
        ];

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'onboarding.selected_addons', $selectedAddons);
        data_set($settings, 'onboarding.initial_payment.status', 'paid');
        data_set($settings, 'onboarding.initial_payment.selected_addons', $selectedAddons);
        data_set($settings, 'onboarding.initial_payment.amount', '9.99');
        data_set($settings, 'onboarding.initial_payment.paid_at', now()->subDay()->toIso8601String());
        data_set($settings, 'onboarding.package_addons.status', 'active');
        data_set($settings, 'onboarding.package_addons.activated_at', now()->subDay()->toIso8601String());
        $gym->forceFill(['settings' => $settings])->save();

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service->shouldReceive('activateLocalSignupSelections')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)),
                Mockery::on(fn (array $addons): bool => $addons === $selectedAddons),
            )
            ->andReturnUsing(function (Gym $calledGym, array $addons): void {
                foreach ($addons as $addon) {
                    $key = (string) $addon['key'];
                    $quantity = (int) $addon['quantity'];

                    GymPackageAddon::query()->updateOrCreate(
                        [
                            'gym_id' => $calledGym->id,
                            'key' => $key,
                        ],
                        [
                            'status' => 'active',
                            'quantity' => $quantity,
                            'unit_amount_pence' => match ($key) {
                                PackageAddonConfigService::EXTRA_KIOSK => 2900,
                                PackageAddonConfigService::QR_ACCESS => 3900,
                                PackageAddonConfigService::FINGERPRINT_ACCESS => 4900,
                                default => 0,
                            },
                            'currency' => 'USD',
                            'stripe_price_id' => 'price_'.$key,
                            'stripe_subscription_item_id' => null,
                            'activated_at' => now()->subMinute(),
                        ],
                    );
                }
            });
        $service->shouldReceive('enable')
            ->times(3)
            ->andReturnUsing(function (Gym $calledGym, string $key, int $quantity): GymPackageAddon {
                $addon = GymPackageAddon::query()
                    ->where('gym_id', $calledGym->id)
                    ->where('key', $key)
                    ->firstOrFail();

                $addon->forceFill([
                    'quantity' => $quantity,
                    'stripe_subscription_item_id' => 'si_'.$key,
                    'last_error' => null,
                ])->save();

                return $addon->fresh();
            });
        $this->app->instance(PackageAddonBillingService::class, $service);

        $html = $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('$195.00', $html);
        $this->assertStringContainsString('3 total kiosks available', $html);
        $this->assertStringContainsString('2 active extra kiosks', $html);

        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 2,
            'stripe_subscription_item_id' => 'si_'.PackageAddonConfigService::EXTRA_KIOSK,
        ]);
    }

    #[Test]
    public function billing_usage_counts_card_reader_terminals_for_pos_usage(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'growth',
            'name' => 'Growth',
            'features' => ['kiosk_pos_enabled' => true],
            'limits' => [
                'kiosk_pos_licenses' => 1,
                'max_pos_terminals' => 1,
            ],
        ]));

        Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Reception card reader',
            'device_type' => 'card_reader',
            'status' => 'online',
        ]);

        $html = $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->getContent();

        $posUsageCard = $this->billingUsageCard($html, 'POS terminals');

        $this->assertStringContainsString('1 / 1 used', $posUsageCard);
        $this->assertStringNotContainsString('0 / 1 used', $posUsageCard);
    }

    #[Test]
    public function billing_usage_counts_mixed_card_reader_and_pos_kiosk_link_usage(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'growth',
            'name' => 'Growth',
            'features' => ['kiosk_pos_enabled' => true],
            'limits' => [
                'kiosk_pos_licenses' => 2,
                'max_pos_terminals' => 2,
            ],
        ]));

        Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Reception card reader',
            'device_type' => 'card_reader',
            'status' => 'online',
        ]);

        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
        ]);

        $html = $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->getContent();

        $posUsageCard = $this->billingUsageCard($html, 'POS terminals');

        $this->assertStringContainsString('2 / 2 used', $posUsageCard);
        $this->assertStringNotContainsString('1 / 2 used', $posUsageCard);
    }

    #[Test]
    public function billing_usage_shows_shared_kiosk_terminal_capacity_in_one_row(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'growth',
            'name' => 'Growth',
            'features' => [
                'kiosk_signin_register_enabled' => true,
                'kiosk_signout_enabled' => true,
                'kiosk_register_enabled' => true,
                'classes_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 3,
                'kiosk_signin_register_licenses' => 99,
                'kiosk_signout_licenses' => 99,
                'kiosk_register_licenses' => 99,
            ],
        ]));

        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);
        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
        ]);

        $html = $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->getContent();

        $kioskUsageCard = $this->billingUsageCard($html, 'Kiosk terminals');

        $this->assertStringContainsString('2 / 3 used', $kioskUsageCard);
        $this->assertStringNotContainsString('Sign-in/register terminals', $html);
        $this->assertStringNotContainsString('Sign-out terminals', $html);
        $this->assertStringNotContainsString('Registration terminals', $html);
    }

    #[Test]
    public function billing_plan_comparison_hides_internal_terminal_mode_rows(): void
    {
        $this->configureAddonPrices();

        $this->package([
            'code' => 'growth',
            'name' => 'Growth',
            'display_order' => 2,
            'features' => [
                'classes_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signout_enabled' => true,
                'kiosk_register_enabled' => true,
                'kiosk_signin_register_plus_enabled' => true,
                'kiosk_signout_plus_enabled' => true,
                'kiosk_register_plus_enabled' => true,
                'kiosk_pos_enabled' => true,
                'reports_enabled' => true,
                'reach_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 3,
                'kiosk_signin_register_licenses' => 99,
                'kiosk_signout_licenses' => 99,
                'kiosk_register_licenses' => 99,
                'kiosk_pos_licenses' => 1,
            ],
        ]);

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'display_order' => 1,
            'features' => [
                'kiosk_signin_register_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 1,
                'kiosk_signin_register_licenses' => 99,
            ],
        ]));

        $html = $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Kiosks', $html);
        $this->assertStringContainsString('Kiosk terminal licences', $html);
        $this->assertStringNotContainsString('Sign-in/register terminals', $html);
        $this->assertStringNotContainsString('Sign-in/register biometric add-on', $html);
        $this->assertStringNotContainsString('Sign-out terminals', $html);
        $this->assertStringNotContainsString('Sign-out biometric add-on', $html);
        $this->assertStringNotContainsString('Registration terminals', $html);
        $this->assertStringNotContainsString('Registration biometric add-on', $html);
        $this->assertStringNotContainsString('POS terminals', $html);
    }

    #[Test]
    public function addon_buttons_are_disabled_when_stripe_price_ids_are_missing(): void
    {
        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
        ]));

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('POS Terminal')
            ->assertSee('Stripe price not configured')
            ->assertSee('disabled', false);
    }

    #[Test]
    public function active_addon_row_remains_visible_when_current_package_is_no_longer_addon_eligible(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Retired Basic',
            'is_active' => false,
            'price' => 0,
        ]));

        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 9900,
            'currency' => 'USD',
            'stripe_price_id' => 'price_pos',
            'stripe_subscription_item_id' => 'si_pos',
            'activated_at' => now()->subDay(),
        ]);

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('POS Terminal')
            ->assertSee('Active')
            ->assertSee('Disable add-on')
            ->assertSee(route('settings.billing.addons.disable', PackageAddonConfigService::POS), false);
    }

    #[Test]
    public function billing_page_reconciles_active_signup_addons_when_entitlement_rows_are_missing(): void
    {
        $this->configureAddonPrices();

        // Basic, not Starter: Starter includes QR access, and the page must
        // never bill a gym for an add-on its plan includes.
        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'features' => ['kiosk' => true],
        ]));

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'onboarding.selected_addons', [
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
        ]);
        data_set($settings, 'onboarding.package_addons.status', 'active');
        data_set($settings, 'onboarding.package_addons.activated_at', now()->subMinute()->toIso8601String());
        $gym->forceFill(['settings' => $settings])->save();

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('Extra Kiosks')
            ->assertSee('QR Access')
            ->assertSee('Fingerprint Access');

        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 2,
            'stripe_price_id' => 'price_extra_kiosk',
        ]);
        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::QR_ACCESS,
            'status' => 'active',
            'quantity' => 1,
            'stripe_price_id' => 'price_qr_access',
        ]);
        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::FINGERPRINT_ACCESS,
            'status' => 'active',
            'quantity' => 1,
            'stripe_price_id' => 'price_fingerprint_access',
        ]);
    }

    #[Test]
    public function billing_page_issues_paid_signup_addons_when_activation_status_is_missing(): void
    {
        $this->configureAddonPrices();

        // Basic, not Starter: Starter includes QR access (see above).
        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'features' => ['kiosk' => true],
        ]));

        $selectedAddons = [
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
        ];

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'onboarding.selected_addons', $selectedAddons);
        data_set($settings, 'onboarding.initial_payment.status', 'paid');
        data_set($settings, 'onboarding.initial_payment.selected_addons', $selectedAddons);
        data_set($settings, 'onboarding.initial_payment.amount', '9.99');
        data_set($settings, 'onboarding.initial_payment.paid_at', now()->subMinute()->toIso8601String());
        data_forget($settings, 'onboarding.package_addons.status');
        $gym->forceFill(['settings' => $settings])->save();

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service->shouldReceive('activateLocalSignupSelections')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)),
                Mockery::on(fn (array $addons): bool => $addons === $selectedAddons),
            )
            ->andReturnUsing(function (Gym $calledGym, array $addons): void {
                foreach ($addons as $addon) {
                    $key = (string) $addon['key'];

                    GymPackageAddon::query()->updateOrCreate(
                        [
                            'gym_id' => $calledGym->id,
                            'key' => $key,
                        ],
                        [
                            'status' => 'active',
                            'quantity' => (int) $addon['quantity'],
                            'unit_amount_pence' => match ($key) {
                                PackageAddonConfigService::EXTRA_KIOSK => 2900,
                                PackageAddonConfigService::QR_ACCESS => 3900,
                                default => 0,
                            },
                            'currency' => 'USD',
                            'stripe_price_id' => 'price_'.$key,
                            'activated_at' => now(),
                            'cancelled_at' => null,
                        ]
                    );
                }
            });
        foreach ([
            PackageAddonConfigService::EXTRA_KIOSK => 2,
            PackageAddonConfigService::QR_ACCESS => 1,
            PackageAddonConfigService::FINGERPRINT_ACCESS => 1,
        ] as $addonKey => $quantity) {
            $service->shouldReceive('enable')
                ->once()
                ->with(Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)), $addonKey, $quantity)
                ->andReturnUsing(function (Gym $calledGym, string $key, int $addonQuantity): GymPackageAddon {
                    return GymPackageAddon::query()->updateOrCreate(
                        [
                            'gym_id' => $calledGym->id,
                            'key' => $key,
                        ],
                        [
                            'status' => 'active',
                            'quantity' => $addonQuantity,
                            'unit_amount_pence' => 3900,
                            'currency' => 'USD',
                            'stripe_price_id' => 'price_'.$key,
                            'stripe_subscription_item_id' => 'si_'.$key,
                            'activated_at' => now(),
                            'cancelled_at' => null,
                        ]
                    );
                });
        }
        $this->app->instance(PackageAddonBillingService::class, $service);

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk();

        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 2,
        ]);
        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::QR_ACCESS,
            'status' => 'active',
            'quantity' => 1,
        ]);
        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::FINGERPRINT_ACCESS,
            'status' => 'active',
            'quantity' => 1,
        ]);

        $this->assertSame('active', data_get($gym->fresh()->settings, 'onboarding.package_addons.status'));
    }

    #[Test]
    public function billing_page_keeps_paid_signup_addons_active_when_stripe_item_repair_fails(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'price' => 49,
            'features' => [
                'kiosk_signin_register_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 1,
            ],
        ]));

        $selectedAddons = [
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
        ];

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'onboarding.selected_addons', $selectedAddons);
        data_set($settings, 'onboarding.initial_payment.status', 'paid');
        data_set($settings, 'onboarding.initial_payment.selected_addons', $selectedAddons);
        data_set($settings, 'onboarding.initial_payment.amount', '9.99');
        data_set($settings, 'onboarding.initial_payment.paid_at', now()->subDay()->toIso8601String());
        data_set($settings, 'onboarding.package_addons.status', 'failed');
        data_set($settings, 'onboarding.package_addons.message', 'Previous Stripe add-on activation failed.');
        $gym->forceFill(['settings' => $settings])->save();

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service->shouldReceive('activateLocalSignupSelections')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)),
                Mockery::on(fn (array $addons): bool => $addons === $selectedAddons),
            )
            ->andReturnUsing(function (Gym $calledGym, array $addons): void {
                foreach ($addons as $addon) {
                    $key = (string) $addon['key'];
                    $quantity = (int) $addon['quantity'];

                    GymPackageAddon::query()->updateOrCreate(
                        [
                            'gym_id' => $calledGym->id,
                            'key' => $key,
                        ],
                        [
                            'status' => 'active',
                            'quantity' => $quantity,
                            'unit_amount_pence' => match ($key) {
                                PackageAddonConfigService::EXTRA_KIOSK => 2900,
                                PackageAddonConfigService::QR_ACCESS => 3900,
                                PackageAddonConfigService::FINGERPRINT_ACCESS => 4900,
                                default => 0,
                            },
                            'currency' => 'USD',
                            'stripe_price_id' => 'price_'.$key,
                            'stripe_subscription_item_id' => null,
                            'activated_at' => now()->subMinute(),
                            'cancelled_at' => null,
                        ],
                    );
                }
            });
        $service->shouldReceive('enable')
            ->once()
            ->with(Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)), PackageAddonConfigService::EXTRA_KIOSK, 2)
            ->andThrow(new \RuntimeException('Stripe item repair failed'));
        $this->app->instance(PackageAddonBillingService::class, $service);

        $html = $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('$195.00', $html);
        $this->assertStringContainsString('3 total kiosks available', $html);
        $this->assertStringContainsString('2 active extra kiosks', $html);
        $this->assertSame('failed', data_get($gym->fresh()->settings, 'onboarding.package_addons.status'));
        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 2,
            'stripe_subscription_item_id' => null,
        ]);
    }

    #[Test]
    public function billing_page_reissues_active_signup_addons_when_local_rows_lack_subscription_items(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'starter',
            'name' => 'Starter',
            'features' => ['kiosk' => true],
        ]));

        $selectedAddons = [
            [
                'key' => PackageAddonConfigService::EXTRA_KIOSK,
                'quantity' => 2,
            ],
        ];

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'onboarding.selected_addons', $selectedAddons);
        data_set($settings, 'onboarding.initial_payment.status', 'paid');
        data_set($settings, 'onboarding.initial_payment.selected_addons', $selectedAddons);
        data_set($settings, 'onboarding.initial_payment.amount', '9.99');
        data_set($settings, 'onboarding.initial_payment.paid_at', now()->subMinute()->toIso8601String());
        data_set($settings, 'onboarding.package_addons.status', 'active');
        data_set($settings, 'onboarding.package_addons.activated_at', now()->subMinute()->toIso8601String());
        $gym->forceFill(['settings' => $settings])->save();

        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 2,
            'unit_amount_pence' => 2900,
            'currency' => 'USD',
            'stripe_price_id' => 'price_extra_kiosk',
            'stripe_subscription_item_id' => null,
            'activated_at' => now()->subMinute(),
        ]);

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service->shouldReceive('activateLocalSignupSelections')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)),
                Mockery::on(fn (array $addons): bool => $addons === $selectedAddons),
            );
        $service->shouldReceive('enable')
            ->once()
            ->with(Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)), PackageAddonConfigService::EXTRA_KIOSK, 2)
            ->andReturnUsing(function (Gym $calledGym): GymPackageAddon {
                $addon = GymPackageAddon::query()
                    ->where('gym_id', $calledGym->id)
                    ->where('key', PackageAddonConfigService::EXTRA_KIOSK)
                    ->firstOrFail();

                $addon->forceFill([
                    'stripe_subscription_item_id' => 'si_extra_kiosk_recovered',
                    'last_error' => null,
                ])->save();

                return $addon->fresh();
            });
        $this->app->instance(PackageAddonBillingService::class, $service);

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk();

        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 2,
            'stripe_subscription_item_id' => 'si_extra_kiosk_recovered',
        ]);
    }

    #[Test]
    public function billing_page_recovers_signup_addons_when_paid_signup_only_has_created_at(): void
    {
        $this->configureAddonPrices();

        // Basic, not Starter: Starter includes QR access, and the page must
        // never bill a gym for an add-on its plan includes.
        $package = $this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'features' => ['kiosk' => true],
        ]);

        $selectedAddons = [
            [
                'key' => PackageAddonConfigService::EXTRA_KIOSK,
                'quantity' => 2,
            ],
            [
                'key' => PackageAddonConfigService::QR_ACCESS,
                'quantity' => 1,
            ],
        ];

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_signup_created_at_recovery',
            'stripe_subscription_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'selected_addons' => $selectedAddons,
                    'pending_trial_days' => 14,
                    'initial_payment' => [
                        'status' => 'paid',
                        'amount' => '9.99',
                        'created_at' => now()->subDay()->toIso8601String(),
                        'payment_method_id' => 'pm_signup_created_at_recovery',
                        'selected_addons' => $selectedAddons,
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
            'stripe_payment_method_id' => 'pm_signup_created_at_recovery',
        ]);

        $signupProvisioning = Mockery::mock(SignupSubscriptionProvisioningService::class);
        $signupProvisioning->shouldReceive('ensureForPaidSignup')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)),
                Mockery::on(fn (User $calledOwner): bool => $calledOwner->is($owner)),
                Mockery::on(fn (?GymPackage $calledPackage): bool => $calledPackage?->is($package) ?? false),
            )
            ->andReturnUsing(function (Gym $calledGym): array {
                $calledGym->forceFill(['stripe_subscription_id' => 'sub_signup_created_at_recovery'])->save();

                return ['success' => true, 'subscription_id' => 'sub_signup_created_at_recovery'];
            });
        $this->app->instance(SignupSubscriptionProvisioningService::class, $signupProvisioning);

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service->shouldReceive('activateLocalSignupSelections')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)
                    && (string) $calledGym->stripe_subscription_id === 'sub_signup_created_at_recovery'),
                Mockery::on(fn (array $addons): bool => $addons === $selectedAddons),
            );
        $service->shouldReceive('enable')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)
                    && (string) $calledGym->stripe_subscription_id === 'sub_signup_created_at_recovery'),
                PackageAddonConfigService::EXTRA_KIOSK,
                2,
            )
            ->andReturn(new GymPackageAddon);
        $service->shouldReceive('enable')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)
                    && (string) $calledGym->stripe_subscription_id === 'sub_signup_created_at_recovery'),
                PackageAddonConfigService::QR_ACCESS,
                1,
            )
            ->andReturn(new GymPackageAddon);
        $this->app->instance(PackageAddonBillingService::class, $service);

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk();
    }

    #[Test]
    public function non_manager_cannot_mutate_addons_and_service_is_not_called(): void
    {
        $this->configureAddonPrices();
        $this->mockAddonBillingServiceNeverCalled();

        [$gym] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
        ]));
        $staff = User::factory()->gymManager()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $this->actingAs($staff)
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::POS))
            ->assertForbidden();
    }

    #[Test]
    public function direct_post_for_ineligible_addon_is_rejected_before_service_is_called(): void
    {
        $this->configureAddonPrices();
        $this->mockAddonBillingServiceNeverCalled();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'growth',
            'name' => 'Growth',
            'features' => ['kiosk_pos_enabled' => true],
        ]));

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::POS))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'This add-on is not available for your current package.');
    }

    #[Test]
    public function extra_kiosk_quantity_validation_rejects_less_than_one_before_service_is_called(): void
    {
        $this->configureAddonPrices();
        $this->mockAddonBillingServiceNeverCalled();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'starter',
            'name' => 'Starter',
            'features' => ['kiosk_signin_register_enabled' => true],
            'limits' => ['kiosk_signin_register_licenses' => 1],
        ]));

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::EXTRA_KIOSK), [
                'quantity' => 0,
            ])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHasErrors('quantity');
    }

    #[Test]
    public function missing_stripe_price_config_is_rejected_before_service_is_called(): void
    {
        $this->mockAddonBillingServiceNeverCalled();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
        ]));

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::POS))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'This add-on is missing its Stripe price configuration.');
    }

    #[Test]
    public function missing_stripe_price_config_is_shown_as_info_in_local_environment(): void
    {
        config()->set('app.env', 'local');

        $this->mockAddonBillingServiceNeverCalled();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
        ]));

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::POS))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('info', 'This add-on is missing its Stripe price configuration.')
            ->assertSessionMissing('error');
    }

    #[Test]
    public function unexpected_service_exception_returns_sanitized_error_and_logs_context(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
        ]));

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service
            ->shouldReceive('enable')
            ->once()
            ->andThrow(new \Exception('secret stripe token sk_live_raw should not leak'));
        $this->app->instance(PackageAddonBillingService::class, $service);

        Log::shouldReceive('warning')
            ->once()
            ->with('Package add-on operation failed', Mockery::on(function (array $context) use ($gym): bool {
                return ($context['gym_id'] ?? null) === $gym->id
                    && ($context['addon_key'] ?? null) === PackageAddonConfigService::POS
                    && ($context['operation'] ?? null) === 'enable'
                    && ($context['exception_class'] ?? null) === \Exception::class
                    && ($context['message'] ?? null) === 'secret stripe token [redacted] should not leak';
            }));

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::POS))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'Unable to enable this add-on right now. Please try again.')
            ->assertSessionMissing('secret stripe token sk_live_raw should not leak');
    }

    #[Test]
    public function price_in_another_currency_than_the_subscription_says_so_instead_of_try_again(): void
    {
        $this->configureAddonPrices();

        [, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'basic',
            'name' => 'Basic',
        ]));

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service
            ->shouldReceive('enable')
            ->once()
            ->andThrow(\Stripe\Exception\InvalidRequestException::factory(
                "The price specified only supports `gbp`. This doesn't match the expected currency: `usd`.",
                400,
            ));
        $this->app->instance(PackageAddonBillingService::class, $service);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::POS))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'Your plan is billed in USD, and this add-on is priced in GBP. Contact support to move your plan to GBP.');
    }

    #[Test]
    public function add_on_changes_self_heal_missing_signup_subscription_for_paid_launch_trial(): void
    {
        $this->configureAddonPrices();

        $package = $this->package([
            'code' => 'starter',
            'name' => 'Starter',
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_signup_addon_recovery',
            'stripe_subscription_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'initial_payment' => [
                        'status' => 'paid',
                        'paid_at' => now()->subDays(2)->toIso8601String(),
                        'payment_method_id' => 'pm_signup_addon_recovery',
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
            'stripe_payment_method_id' => 'pm_signup_addon_recovery',
        ]);

        $signupProvisioning = Mockery::mock(SignupSubscriptionProvisioningService::class);
        $signupProvisioning->shouldReceive('ensureForPaidSignup')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)),
                Mockery::on(fn (User $calledOwner): bool => $calledOwner->is($owner)),
                Mockery::on(fn (?GymPackage $calledPackage): bool => $calledPackage?->is($package) ?? false),
                false,
            )
            ->andReturnUsing(function (Gym $calledGym): array {
                $calledGym->forceFill(['stripe_subscription_id' => 'sub_signup_addon_recovery'])->save();

                return ['success' => true, 'subscription_id' => 'sub_signup_addon_recovery'];
            });
        $this->app->instance(SignupSubscriptionProvisioningService::class, $signupProvisioning);

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service->shouldReceive('enable')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)
                    && (string) $calledGym->stripe_subscription_id === 'sub_signup_addon_recovery'),
                PackageAddonConfigService::POS,
                1,
            );
        $this->app->instance(PackageAddonBillingService::class, $service);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::POS))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success', 'Add-on enabled successfully.');
    }

    #[Test]
    public function failed_signup_subscription_recovery_shows_the_specific_reason(): void
    {
        $this->configureAddonPrices();

        $package = $this->package([
            'code' => 'basic',
            'name' => 'Basic',
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_missing_price_message',
            'stripe_subscription_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'initial_payment' => [
                        'status' => 'paid',
                        'paid_at' => now()->subDay()->toIso8601String(),
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $signupProvisioning = Mockery::mock(SignupSubscriptionProvisioningService::class);
        $signupProvisioning->shouldReceive('ensureForPaidSignup')
            ->once()
            ->andReturn([
                'success' => false,
                'message' => 'Selected package is missing Stripe recurring price configuration.',
            ]);
        $this->app->instance(SignupSubscriptionProvisioningService::class, $signupProvisioning);

        $this->mockAddonBillingServiceNeverCalled();

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::RFID_ACCESS))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'Selected package is missing Stripe recurring price configuration.');
    }

    #[Test]
    public function failed_signup_subscription_recovery_shows_setup_issue_as_info_in_local_environment(): void
    {
        config()->set('app.env', 'local');

        $this->configureAddonPrices();

        $package = $this->package([
            'code' => 'basic',
            'name' => 'Basic',
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_missing_price_message_local',
            'stripe_subscription_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'initial_payment' => [
                        'status' => 'paid',
                        'paid_at' => now()->subDay()->toIso8601String(),
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $signupProvisioning = Mockery::mock(SignupSubscriptionProvisioningService::class);
        $signupProvisioning->shouldReceive('ensureForPaidSignup')
            ->once()
            ->andReturn([
                'success' => false,
                'message' => 'Selected package is missing Stripe recurring price configuration.',
            ]);
        $this->app->instance(SignupSubscriptionProvisioningService::class, $signupProvisioning);

        $this->mockAddonBillingServiceNeverCalled();

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::RFID_ACCESS))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('info', 'Selected package is missing Stripe recurring price configuration.')
            ->assertSessionMissing('error');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function rfid_add_on_recovers_existing_stripe_subscription_for_paid_signup_trial(): void
    {
        $this->configureAddonPrices();

        $package = $this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'stripe_price_id' => '',
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_signup_rfid_existing_subscription',
            'stripe_subscription_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'subscription_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'initial_payment' => [
                        'status' => 'paid',
                        'paid_at' => now()->subDay()->toIso8601String(),
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $renewalTimestamp = now()->addDays(13)->timestamp;
        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('all')
            ->once()
            ->with([
                'customer' => 'cus_signup_rfid_existing_subscription',
                'status' => 'all',
                'limit' => 10,
                'expand' => ['data.items'],
            ])
            ->andReturn((object) [
                'data' => [
                    (object) [
                        'id' => 'sub_signup_rfid_existing_subscription',
                        'status' => 'trialing',
                        'current_period_end' => $renewalTimestamp,
                        'metadata' => (object) [
                            'gym_id' => (string) $gym->id,
                        ],
                        'items' => (object) ['data' => []],
                    ],
                ],
            ]);

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service->shouldReceive('enable')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)
                    && (string) $calledGym->stripe_subscription_id === 'sub_signup_rfid_existing_subscription'),
                PackageAddonConfigService::RFID_ACCESS,
                1,
            );
        $this->app->instance(PackageAddonBillingService::class, $service);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::RFID_ACCESS))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success', 'Add-on enabled successfully.');

        $gym->refresh();

        $this->assertSame('sub_signup_rfid_existing_subscription', $gym->stripe_subscription_id);
        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE_TRIAL, $gym->subscription_status);
        $this->assertSame('sub_signup_rfid_existing_subscription', data_get($gym->settings, 'onboarding.subscription_id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function add_on_recovery_repairs_mismatched_stripe_subscription_base_package_price(): void
    {
        $this->configureAddonPrices();

        $package = $this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'stripe_price_id' => 'price_basic_49',
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_signup_wrong_business_plan',
            'stripe_subscription_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'subscription_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'initial_payment' => [
                        'status' => 'paid',
                        'paid_at' => now()->subDay()->toIso8601String(),
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $renewalTimestamp = now()->addDays(13)->timestamp;
        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('all')
            ->once()
            ->with([
                'customer' => 'cus_signup_wrong_business_plan',
                'status' => 'all',
                'limit' => 10,
                'expand' => ['data.items'],
            ])
            ->andReturn((object) [
                'data' => [
                    (object) [
                        'id' => 'sub_signup_wrong_business_plan',
                        'status' => 'trialing',
                        'current_period_end' => $renewalTimestamp,
                        'metadata' => (object) [
                            'gym_id' => (string) $gym->id,
                            'package_id' => '999',
                        ],
                        'items' => (object) [
                            'data' => [
                                (object) [
                                    'id' => 'si_business_base',
                                    'price' => (object) ['id' => 'price_business_799'],
                                    'metadata' => (object) ['package_id' => '999'],
                                ],
                                (object) [
                                    'id' => 'si_existing_extra_kiosk',
                                    'price' => (object) ['id' => 'price_extra_kiosk'],
                                    'metadata' => (object) ['addon' => PackageAddonConfigService::EXTRA_KIOSK],
                                ],
                            ],
                        ],
                    ],
                ],
            ]);
        $subscription->shouldReceive('update')
            ->once()
            ->with('sub_signup_wrong_business_plan', Mockery::on(function (array $payload) use ($gym, $package): bool {
                return ($payload['proration_behavior'] ?? null) === 'none'
                    && data_get($payload, 'items.0.id') === 'si_business_base'
                    && data_get($payload, 'items.0.price') === 'price_basic_49'
                    && data_get($payload, 'metadata.gym_id') === (string) $gym->id
                    && data_get($payload, 'metadata.package_id') === (string) $package->id;
            }))
            ->andReturn((object) [
                'id' => 'sub_signup_wrong_business_plan',
                'status' => 'trialing',
                'current_period_end' => $renewalTimestamp,
                'metadata' => (object) [
                    'gym_id' => (string) $gym->id,
                    'package_id' => (string) $package->id,
                ],
                'items' => (object) ['data' => []],
            ]);

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service->shouldReceive('enable')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)
                    && (string) $calledGym->stripe_subscription_id === 'sub_signup_wrong_business_plan'),
                PackageAddonConfigService::RFID_ACCESS,
                1,
            );
        $this->app->instance(PackageAddonBillingService::class, $service);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::RFID_ACCESS))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success', 'Add-on enabled successfully.');

        $gym->refresh();

        $this->assertSame('sub_signup_wrong_business_plan', $gym->stripe_subscription_id);
        $this->assertSame('price_basic_49', data_get($gym->settings, 'onboarding.subscription_price_id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function add_on_change_repairs_existing_paid_signup_subscription_base_package_price(): void
    {
        $this->configureAddonPrices();

        $package = $this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'stripe_price_id' => 'price_basic_49',
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_existing_wrong_business_plan',
            'stripe_subscription_id' => 'sub_existing_wrong_business_plan',
            'subscription_status' => User::ACCOUNT_STATUS_ACTIVE_TRIAL,
            'trial_ends_at' => now()->addDays(13),
            'subscription_ends_at' => now()->addDays(13),
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'initial_payment' => [
                        'status' => 'paid',
                        'paid_at' => now()->subDay()->toIso8601String(),
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $renewalTimestamp = now()->addDays(13)->timestamp;
        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('retrieve')
            ->once()
            ->with('sub_existing_wrong_business_plan', [
                'expand' => ['items'],
            ])
            ->andReturn((object) [
                'id' => 'sub_existing_wrong_business_plan',
                'status' => 'trialing',
                'current_period_end' => $renewalTimestamp,
                'metadata' => (object) [
                    'gym_id' => (string) $gym->id,
                    'package_id' => '999',
                ],
                'items' => (object) [
                    'data' => [
                        (object) [
                            'id' => 'si_business_base',
                            'price' => (object) ['id' => 'price_business_799'],
                            'metadata' => (object) ['package_id' => '999'],
                        ],
                        (object) [
                            'id' => 'si_existing_extra_kiosk',
                            'price' => (object) ['id' => 'price_extra_kiosk'],
                            'metadata' => (object) ['addon' => PackageAddonConfigService::EXTRA_KIOSK],
                        ],
                    ],
                ],
            ]);
        $subscription->shouldReceive('update')
            ->once()
            ->with('sub_existing_wrong_business_plan', Mockery::on(function (array $payload) use ($gym, $package): bool {
                return ($payload['proration_behavior'] ?? null) === 'none'
                    && data_get($payload, 'items.0.id') === 'si_business_base'
                    && data_get($payload, 'items.0.price') === 'price_basic_49'
                    && data_get($payload, 'metadata.gym_id') === (string) $gym->id
                    && data_get($payload, 'metadata.package_id') === (string) $package->id;
            }))
            ->andReturn((object) [
                'id' => 'sub_existing_wrong_business_plan',
                'status' => 'trialing',
                'current_period_end' => $renewalTimestamp,
                'metadata' => (object) [
                    'gym_id' => (string) $gym->id,
                    'package_id' => (string) $package->id,
                ],
                'items' => (object) ['data' => []],
            ]);

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service->shouldReceive('enable')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)
                    && (string) $calledGym->stripe_subscription_id === 'sub_existing_wrong_business_plan'),
                PackageAddonConfigService::RFID_ACCESS,
                1,
            );
        $this->app->instance(PackageAddonBillingService::class, $service);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::RFID_ACCESS))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success', 'Add-on enabled successfully.');

        $gym->refresh();

        $this->assertSame('sub_existing_wrong_business_plan', $gym->stripe_subscription_id);
        $this->assertSame('price_basic_49', data_get($gym->settings, 'onboarding.subscription_price_id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function billing_portal_repairs_existing_paid_signup_subscription_base_package_price(): void
    {
        $this->mockStripeBillingConfig();

        $package = $this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'stripe_price_id' => 'price_basic_49',
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_portal_wrong_business_plan',
            'stripe_subscription_id' => 'sub_portal_wrong_business_plan',
            'subscription_status' => User::ACCOUNT_STATUS_ACTIVE_TRIAL,
            'trial_ends_at' => now()->addDays(13),
            'subscription_ends_at' => now()->addDays(13),
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'initial_payment' => [
                        'status' => 'paid',
                        'paid_at' => now()->subDay()->toIso8601String(),
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $renewalTimestamp = now()->addDays(13)->timestamp;
        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('retrieve')
            ->once()
            ->with('sub_portal_wrong_business_plan', [
                'expand' => ['items'],
            ])
            ->andReturn((object) [
                'id' => 'sub_portal_wrong_business_plan',
                'status' => 'trialing',
                'current_period_end' => $renewalTimestamp,
                'metadata' => (object) [
                    'gym_id' => (string) $gym->id,
                    'package_id' => '999',
                ],
                'items' => (object) [
                    'data' => [
                        (object) [
                            'id' => 'si_business_base',
                            'price' => (object) ['id' => 'price_business_799'],
                            'metadata' => (object) ['package_id' => '999'],
                        ],
                        (object) [
                            'id' => 'si_existing_extra_kiosk',
                            'price' => (object) ['id' => 'price_extra_kiosk'],
                            'metadata' => (object) ['addon' => PackageAddonConfigService::EXTRA_KIOSK],
                        ],
                    ],
                ],
            ]);
        $subscription->shouldReceive('update')
            ->once()
            ->with('sub_portal_wrong_business_plan', Mockery::on(function (array $payload) use ($gym, $package): bool {
                return ($payload['proration_behavior'] ?? null) === 'none'
                    && data_get($payload, 'items.0.id') === 'si_business_base'
                    && data_get($payload, 'items.0.price') === 'price_basic_49'
                    && data_get($payload, 'metadata.gym_id') === (string) $gym->id
                    && data_get($payload, 'metadata.package_id') === (string) $package->id;
            }))
            ->andReturn((object) [
                'id' => 'sub_portal_wrong_business_plan',
                'status' => 'trialing',
                'current_period_end' => $renewalTimestamp,
                'metadata' => (object) [
                    'gym_id' => (string) $gym->id,
                    'package_id' => (string) $package->id,
                ],
                'items' => (object) ['data' => []],
            ]);

        $portal = Mockery::mock('alias:Stripe\\BillingPortal\\Session');
        $portal->shouldReceive('create')
            ->once()
            ->with([
                'customer' => 'cus_portal_wrong_business_plan',
                'return_url' => route('settings.billing'),
            ])
            ->andReturn((object) [
                'url' => 'https://billing.stripe.test/session',
            ]);

        $this->actingAs($owner)
            ->get(route('settings.billing.portal'))
            ->assertRedirect('https://billing.stripe.test/session');

        $gym->refresh();

        $this->assertSame('sub_portal_wrong_business_plan', $gym->stripe_subscription_id);
        $this->assertSame('price_basic_49', data_get($gym->settings, 'onboarding.subscription_price_id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function rfid_add_on_recovers_attached_customer_card_when_no_default_payment_method_exists(): void
    {
        $this->configureAddonPrices();

        $package = $this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'stripe_price_id' => 'price_basic_customer_card_recovery',
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_signup_customer_card_recovery',
            'stripe_subscription_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'initial_payment' => [
                        'status' => 'paid',
                        'paid_at' => now()->subDay()->toIso8601String(),
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
            'stripe_payment_method_id' => null,
        ]);

        $trialEndsAt = now()->addDays(13)->timestamp;
        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('all')
            ->once()
            ->andReturn((object) ['data' => []]);
        $subscription->shouldReceive('create')
            ->once()
            ->with(Mockery::on(function (array $payload) use ($package, $trialEndsAt): bool {
                return ($payload['customer'] ?? null) === 'cus_signup_customer_card_recovery'
                    && ($payload['default_payment_method'] ?? null) === 'pm_attached_customer_card'
                    && data_get($payload, 'items.0.price') === $package->stripe_price_id
                    && (int) ($payload['trial_end'] ?? 0) === $trialEndsAt;
            }))
            ->andReturn((object) [
                'id' => 'sub_customer_card_recovery',
                'status' => 'trialing',
                'current_period_end' => $trialEndsAt,
            ]);

        $customer = Mockery::mock('alias:Stripe\\Customer');
        $customer->shouldReceive('retrieve')
            ->once()
            ->with('cus_signup_customer_card_recovery', [
                'expand' => ['invoice_settings.default_payment_method'],
            ])
            ->andReturn((object) [
                'id' => 'cus_signup_customer_card_recovery',
                'invoice_settings' => (object) [
                    'default_payment_method' => null,
                ],
            ]);
        $customer->shouldReceive('update')
            ->once()
            ->with('cus_signup_customer_card_recovery', [
                'invoice_settings' => [
                    'default_payment_method' => 'pm_attached_customer_card',
                ],
            ]);

        $paymentMethod = Mockery::mock('alias:Stripe\\PaymentMethod');
        $paymentMethod->shouldReceive('all')
            ->once()
            ->with([
                'customer' => 'cus_signup_customer_card_recovery',
                'type' => 'card',
                'limit' => 1,
            ])
            ->andReturn((object) [
                'data' => [
                    (object) [
                        'id' => 'pm_attached_customer_card',
                        'customer' => 'cus_signup_customer_card_recovery',
                    ],
                ],
            ]);
        $paymentMethod->shouldReceive('retrieve')
            ->once()
            ->with('pm_attached_customer_card')
            ->andReturn((object) [
                'id' => 'pm_attached_customer_card',
                'customer' => 'cus_signup_customer_card_recovery',
            ]);

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service->shouldReceive('enable')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)
                    && (string) $calledGym->stripe_subscription_id === 'sub_customer_card_recovery'),
                PackageAddonConfigService::RFID_ACCESS,
                1,
            );
        $this->app->instance(PackageAddonBillingService::class, $service);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::RFID_ACCESS))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success', 'Add-on enabled successfully.');

        $gym->refresh();
        $owner->refresh();

        $this->assertSame('pm_attached_customer_card', data_get($gym->settings, 'onboarding.initial_payment.payment_method_id'));
        $this->assertSame('pm_attached_customer_card', $owner->stripe_payment_method_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function rfid_add_on_recovers_replacement_customer_card_when_stored_signup_card_is_stale(): void
    {
        $this->configureAddonPrices();

        $package = $this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'stripe_price_id' => 'price_basic_stale_card_recovery',
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_signup_stale_card_recovery',
            'stripe_subscription_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'initial_payment' => [
                        'status' => 'paid',
                        'paid_at' => now()->subDay()->toIso8601String(),
                        'payment_method_id' => 'pm_stale_signup_card',
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
            'stripe_payment_method_id' => 'pm_stale_signup_card',
        ]);

        $trialEndsAt = now()->addDays(13)->timestamp;
        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('all')
            ->once()
            ->andReturn((object) ['data' => []]);
        $subscription->shouldReceive('create')
            ->once()
            ->with(Mockery::on(function (array $payload) use ($package, $trialEndsAt): bool {
                return ($payload['customer'] ?? null) === 'cus_signup_stale_card_recovery'
                    && ($payload['default_payment_method'] ?? null) === 'pm_replacement_signup_card'
                    && data_get($payload, 'items.0.price') === $package->stripe_price_id
                    && (int) ($payload['trial_end'] ?? 0) === $trialEndsAt;
            }))
            ->andReturn((object) [
                'id' => 'sub_replacement_card_recovery',
                'status' => 'trialing',
                'current_period_end' => $trialEndsAt,
            ]);

        $customer = Mockery::mock('alias:Stripe\\Customer');
        $customer->shouldReceive('retrieve')
            ->once()
            ->with('cus_signup_stale_card_recovery', [
                'expand' => ['invoice_settings.default_payment_method'],
            ])
            ->andReturn((object) [
                'id' => 'cus_signup_stale_card_recovery',
                'invoice_settings' => (object) [
                    'default_payment_method' => null,
                ],
            ]);
        $customer->shouldReceive('update')
            ->once()
            ->with('cus_signup_stale_card_recovery', [
                'invoice_settings' => [
                    'default_payment_method' => 'pm_replacement_signup_card',
                ],
            ]);

        $paymentMethod = Mockery::mock('alias:Stripe\\PaymentMethod');
        $paymentMethod->shouldReceive('retrieve')
            ->once()
            ->with('pm_stale_signup_card')
            ->andThrow(new \RuntimeException('No such PaymentMethod: pm_stale_signup_card'));
        $paymentMethod->shouldReceive('all')
            ->once()
            ->with([
                'customer' => 'cus_signup_stale_card_recovery',
                'type' => 'card',
                'limit' => 5,
            ])
            ->andReturn((object) [
                'data' => [
                    (object) [
                        'id' => 'pm_replacement_signup_card',
                        'customer' => 'cus_signup_stale_card_recovery',
                    ],
                ],
            ]);
        $paymentMethod->shouldReceive('retrieve')
            ->once()
            ->with('pm_replacement_signup_card')
            ->andReturn((object) [
                'id' => 'pm_replacement_signup_card',
                'customer' => 'cus_signup_stale_card_recovery',
            ]);

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service->shouldReceive('enable')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)
                    && (string) $calledGym->stripe_subscription_id === 'sub_replacement_card_recovery'),
                PackageAddonConfigService::RFID_ACCESS,
                1,
            );
        $this->app->instance(PackageAddonBillingService::class, $service);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::RFID_ACCESS))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success', 'Add-on enabled successfully.');

        $gym->refresh();
        $owner->refresh();

        $this->assertSame('pm_replacement_signup_card', data_get($gym->settings, 'onboarding.initial_payment.payment_method_id'));
        $this->assertSame('pm_replacement_signup_card', $owner->stripe_payment_method_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function signup_subscription_recovery_uses_stored_onboarding_price_when_package_row_is_stale(): void
    {
        $this->configureAddonPrices();

        $package = $this->package([
            'code' => 'basic',
            'name' => 'Basic',
            'stripe_price_id' => '',
        ]);

        // The signup payment went through in USD, which checkout records.
        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'billing_currency' => 'USD',
            'stripe_customer_id' => 'cus_signup_stored_price',
            'stripe_subscription_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'subscription_price_id' => 'price_stored_signup_basic',
                    'initial_payment' => [
                        'status' => 'paid',
                        'paid_at' => now()->subDay()->toIso8601String(),
                        'payment_method_id' => 'pm_stored_price_recovery',
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
            'stripe_payment_method_id' => 'pm_stored_price_recovery',
        ]);

        $trialEndsAt = now()->addDays(13)->timestamp;
        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('all')
            ->once()
            ->andReturn((object) ['data' => []]);
        $subscription->shouldReceive('create')
            ->once()
            ->with(Mockery::on(function (array $payload) use ($trialEndsAt): bool {
                return ($payload['customer'] ?? null) === 'cus_signup_stored_price'
                    && ($payload['default_payment_method'] ?? null) === 'pm_stored_price_recovery'
                    && data_get($payload, 'items.0.price') === 'price_stored_signup_basic'
                    && (int) ($payload['trial_end'] ?? 0) === $trialEndsAt;
            }))
            ->andReturn((object) [
                'id' => 'sub_stored_price_recovery',
                'status' => 'trialing',
                'current_period_end' => $trialEndsAt,
            ]);

        $paymentMethod = Mockery::mock('alias:Stripe\\PaymentMethod');
        $paymentMethod->shouldReceive('retrieve')
            ->once()
            ->with('pm_stored_price_recovery')
            ->andReturn((object) [
                'id' => 'pm_stored_price_recovery',
                'customer' => 'cus_signup_stored_price',
            ]);

        $customer = Mockery::mock('alias:Stripe\\Customer');
        $customer->shouldReceive('update')->once();

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service->shouldReceive('enable')->once();
        $this->app->instance(PackageAddonBillingService::class, $service);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::RFID_ACCESS))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success', 'Add-on enabled successfully.');

        $gym->refresh();

        $this->assertSame('sub_stored_price_recovery', $gym->stripe_subscription_id);
        $this->assertSame('price_stored_signup_basic', data_get($gym->settings, 'onboarding.subscription_price_id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function add_on_changes_recover_missing_signup_payment_method_from_payment_intent(): void
    {
        $this->configureAddonPrices();

        $package = $this->package([
            'code' => 'starter',
            'name' => 'Starter',
            'stripe_price_id' => 'price_starter_recovery',
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_signup_payment_intent_recovery',
            'stripe_subscription_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'initial_payment' => [
                        'status' => 'paid',
                        'paid_at' => now()->subDays(2)->toIso8601String(),
                        'payment_intent_id' => 'pi_signup_payment_intent_recovery',
                    ],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
            'stripe_payment_method_id' => null,
        ]);

        $paymentIntent = Mockery::mock('alias:Stripe\\PaymentIntent');
        $paymentIntent->shouldReceive('retrieve')
            ->once()
            ->with('pi_signup_payment_intent_recovery', [
                'expand' => ['payment_method'],
            ])
            ->andReturn((object) [
                'id' => 'pi_signup_payment_intent_recovery',
                'customer' => 'cus_signup_payment_intent_recovery',
                'payment_method' => (object) ['id' => 'pm_signup_payment_intent_recovery'],
            ]);

        $paymentMethod = Mockery::mock('alias:Stripe\\PaymentMethod');
        $paymentMethod->shouldReceive('retrieve')
            ->once()
            ->with('pm_signup_payment_intent_recovery')
            ->andReturn((object) [
                'id' => 'pm_signup_payment_intent_recovery',
                'customer' => 'cus_signup_payment_intent_recovery',
            ]);

        $customer = Mockery::mock('alias:Stripe\\Customer');
        $customer->shouldReceive('update')
            ->once()
            ->with('cus_signup_payment_intent_recovery', [
                'invoice_settings' => [
                    'default_payment_method' => 'pm_signup_payment_intent_recovery',
                ],
            ])
            ->andReturn((object) ['id' => 'cus_signup_payment_intent_recovery']);

        $trialEndsAt = now()->addDays(12)->timestamp;
        $subscription = Mockery::mock('alias:Stripe\\Subscription');
        $subscription->shouldReceive('create')
            ->once()
            ->with(Mockery::on(function (array $payload) use ($package, $trialEndsAt): bool {
                return ($payload['customer'] ?? null) === 'cus_signup_payment_intent_recovery'
                    && ($payload['default_payment_method'] ?? null) === 'pm_signup_payment_intent_recovery'
                    && data_get($payload, 'items.0.price') === $package->stripe_price_id
                    && (int) ($payload['trial_end'] ?? 0) === $trialEndsAt
                    && data_get($payload, 'metadata.flow') === 'gym_owner_registration_recovery';
            }))
            ->andReturn((object) [
                'id' => 'sub_signup_payment_intent_recovery',
                'status' => 'trialing',
                'current_period_end' => $trialEndsAt,
            ]);

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service->shouldReceive('enable')
            ->once()
            ->with(
                Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)
                    && (string) $calledGym->stripe_subscription_id === 'sub_signup_payment_intent_recovery'),
                PackageAddonConfigService::POS,
                1,
            );
        $this->app->instance(PackageAddonBillingService::class, $service);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::POS))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success', 'Add-on enabled successfully.');

        $gym->refresh();
        $owner->refresh();

        $this->assertSame('pm_signup_payment_intent_recovery', data_get($gym->settings, 'onboarding.initial_payment.payment_method_id'));
        $this->assertSame('pm_signup_payment_intent_recovery', $owner->stripe_payment_method_id);
    }

    #[Test]
    public function successful_mutations_call_service_with_normalized_quantities(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'starter',
            'name' => 'Starter',
            'features' => ['kiosk_signin_register_enabled' => true],
            'limits' => ['kiosk_signin_register_licenses' => 1],
        ]));

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service
            ->shouldReceive('enable')
            ->once()
            ->with(Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)), PackageAddonConfigService::POS, 1);
        $service
            ->shouldReceive('updateQuantity')
            ->once()
            ->with(Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)), PackageAddonConfigService::EXTRA_KIOSK, 3);
        $service
            ->shouldReceive('disable')
            ->once()
            ->with(Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)), PackageAddonConfigService::BRANDED_APP);
        $this->app->instance(PackageAddonBillingService::class, $service);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::POS), [
                'quantity' => 7,
            ])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success', 'Add-on enabled successfully.');

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->patch(route('settings.billing.addons.update', PackageAddonConfigService::EXTRA_KIOSK), [
                'quantity' => 3,
            ])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success', 'Add-on updated successfully.');

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->delete(route('settings.billing.addons.disable', PackageAddonConfigService::BRANDED_APP))
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success', 'Add-on disabled successfully.');
    }

    private function configureAddonPrices(): void
    {
        foreach ([
            PackageAddonConfigService::EXTRA_KIOSK => 'price_extra_kiosk',
            PackageAddonConfigService::POS => 'price_pos',
            PackageAddonConfigService::QR_ACCESS => 'price_qr_access',
            PackageAddonConfigService::FINGERPRINT_ACCESS => 'price_fingerprint_access',
            PackageAddonConfigService::RFID_ACCESS => 'price_rfid_access',
            PackageAddonConfigService::BRANDED_APP => 'price_branded_app',
        ] as $key => $priceId) {
            // The catalogue is the source of truth; the setting stays mirrored
            // for nodes still reading the legacy keys.
            PackageAddon::query()->where('key', $key)->update(['stripe_price_id' => $priceId]);
            Setting::set("services.package_addons.{$key}.stripe_price_id", $priceId);
        }

        app(PackageAddonConfigService::class)->flush();

        $this->mockStripeBillingConfig();
    }

    private function mockStripeBillingConfig(): void
    {
        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_billing_addons',
            'secret' => 'sk_test_billing_addons',
            'webhook_secret' => 'whsec_billing_addons',
        ]);

        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);
    }

    private function mockAddonBillingServiceNeverCalled(): void
    {
        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service->shouldNotReceive('enable');
        $service->shouldNotReceive('updateQuantity');
        $service->shouldNotReceive('disable');

        $this->app->instance(PackageAddonBillingService::class, $service);
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function gymOwnerForPackage(GymPackage $package): array
    {
        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'billing_currency' => 'USD',
            'stripe_customer_id' => 'cus_billing_addons',
            'stripe_subscription_id' => 'sub_billing_addons',
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);

        return [$gym, $owner];
    }

    private function package(array $overrides = []): GymPackage
    {
        return GymPackage::query()->create(array_merge([
            'code' => 'basic',
            'name' => 'Basic',
            'description' => 'Package for billing add-on tests',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            // The platform price list is USD, and an add-on can only be added
            // to a subscription billed in the currency it is priced in.
            'currency' => 'USD',
            'price' => 49,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_package',
            'features' => [],
            'limits' => [],
        ], $overrides));
    }

    private function billingUsageCard(string $html, string $label): string
    {
        $labelPosition = strpos($html, '>'.$label.'</p>');
        $this->assertNotFalse($labelPosition, "Billing usage card label [{$label}] was not rendered.");

        $cardStart = strrpos(substr($html, 0, $labelPosition), '<div class="rounded-xl border');
        $usagePosition = strpos($html, 'used', $labelPosition);

        $this->assertNotFalse($cardStart, "Billing usage card start for [{$label}] was not found.");
        $this->assertNotFalse($usagePosition, "Billing usage card usage text for [{$label}] was not found.");

        return substr($html, $cardStart, $usagePosition + strlen('used') - $cardStart);
    }
}
