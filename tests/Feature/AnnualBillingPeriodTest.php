<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\PackageAddon;
use App\Models\User;
use App\Services\PackageAddonConfigService;
use App\Services\StripeBillingConfigService;
use App\Support\Billing\OnboardingCommitmentFee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The plan picker's Monthly/Yearly switch must follow the prices configured in
 * Admin > Packages and check out against the billing period's own Stripe price.
 */
class AnnualBillingPeriodTest extends TestCase
{
    use RefreshDatabase;

    private function makePackage(array $attributes = []): GymPackage
    {
        return GymPackage::query()->create(array_merge([
            'code' => 'growth',
            'name' => 'Growth',
            'description' => 'Growth package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 199.00,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_growth_gbp',
            'features' => [],
            'limits' => [],
        ], $attributes));
    }

    private function enableStripeBilling(): void
    {
        config()->set('services.stripe.billing_enabled', true);
        config()->set('services.stripe.secret', 'sk_test_123');

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_123',
            'secret' => 'sk_test_123',
            'webhook_secret' => 'whsec_test_123',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);
    }

    #[Test]
    public function yearly_checkout_is_refused_when_the_package_has_no_annual_price(): void
    {
        $this->enableStripeBilling();

        $starter = $this->makePackage(['code' => 'starter', 'name' => 'Starter', 'price' => 99.00, 'stripe_price_id' => 'price_starter']);
        $target = $this->makePackage();

        $gym = Gym::factory()->create([
            'gym_package_id' => $starter->id,
            'billing_currency' => 'GBP',
            'subscription_status' => 'active',
        ]);
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $this
            ->actingAs($owner)
            ->post(route('settings.billing.checkout'), [
                'package_id' => $target->id,
                'billing_period' => 'yearly',
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'This package does not have an annual price yet. Please choose monthly billing.');
    }

    #[Test]
    public function admin_can_store_annual_prices_per_currency_on_a_package(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $package = $this->makePackage();

        $this
            ->actingAs($admin)
            ->put(route('admin.packages.update', $package), [
                'code' => 'growth',
                'name' => 'Growth',
                'currency' => 'GBP',
                'price' => '199.00',
                'billing_period' => 'monthly',
                'stripe_price_id' => 'price_growth_gbp',
                'annual_price' => '1990.00',
                'annual_stripe_price_id' => 'price_growth_gbp_annual',
                'prices' => [
                    'USD' => [
                        'price' => '249.00',
                        'stripe_price_id' => 'price_growth_usd',
                        'annual_price' => '2490.00',
                        'annual_stripe_price_id' => 'price_growth_usd_annual',
                    ],
                ],
            ])
            ->assertRedirect(route('admin.packages.edit', $package));

        $package->refresh();
        $this->assertSame(1990.0, (float) $package->annual_price);
        $this->assertSame('price_growth_gbp_annual', (string) $package->annual_stripe_price_id);

        $usd = $package->additionalPrices()['USD'];
        $this->assertSame(2490.0, (float) $usd['annual_price']);
        $this->assertSame('price_growth_usd_annual', (string) $usd['annual_stripe_price_id']);
    }

    private function preOnboardingOwner(): User
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'stripe_customer_id' => null,
            'stripe_subscription_id' => null,
            'billing_currency' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
        ]);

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

    #[Test]
    public function signup_packages_page_shows_the_annual_toggle_and_prices(): void
    {
        config()->set('services.stripe.billing_enabled', true);

        // The default (unlocked) signup currency is USD, so the annual price
        // must come from the package's USD entry.
        $this->makePackage([
            'prices' => [
                'USD' => [
                    'price' => 249.00,
                    'stripe_price_id' => 'price_growth_usd',
                    'annual_price' => 2490.00,
                    'annual_stripe_price_id' => 'price_growth_usd_annual',
                ],
            ],
        ]);

        $response = $this->actingAs($this->preOnboardingOwner())->get(route('register.packages.show'));

        // $2,490 a year against 12 x $249 = $2,988 is a 16.6% saving; the
        // badge rounds down.
        $response->assertOk()
            ->assertSee('data-billing-toggle="monthly"', false)
            ->assertSee('data-billing-toggle="yearly"', false)
            ->assertSee('data-yearly="$2,490.00"', false)
            ->assertSee('data-savings-badge', false)
            ->assertSee('Save up to 16%')
            ->assertSee('data-has-annual="1"', false)
            ->assertSee('name="billing_period" value="monthly" data-billing-period-input', false);
    }

    #[Test]
    public function signup_packages_page_has_no_yearly_switch_without_an_annual_price(): void
    {
        config()->set('services.stripe.billing_enabled', true);

        $this->makePackage([
            'prices' => [
                'USD' => ['price' => 249.00, 'stripe_price_id' => 'price_growth_usd'],
            ],
        ]);

        $response = $this->actingAs($this->preOnboardingOwner())->get(route('register.packages.show'));

        $response->assertOk()
            ->assertSee('$249.00')
            ->assertSee('data-yearly="Monthly only"', false)
            ->assertDontSee('data-billing-toggle="yearly"', false)
            ->assertDontSee('data-savings-badge', false)
            ->assertDontSee('Save up to')
            ->assertDontSee('data-has-annual="1"', false)
            ->assertSee('name="billing_period" value="monthly" data-billing-period-input', false);
    }

    #[Test]
    public function signup_yearly_checkout_is_refused_without_an_annual_price(): void
    {
        $package = $this->makePackage([
            'prices' => [
                'USD' => ['price' => 249.00, 'stripe_price_id' => 'price_growth_usd'],
            ],
        ]);

        $this
            ->actingAs($this->preOnboardingOwner())
            ->post(route('register.packages.checkout'), [
                'package_id' => $package->id,
                'billing_period' => 'yearly',
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'This package does not have an annual price yet. Please choose monthly billing.');
    }

    /**
     * Yearly signups can carry add-ons now: the add-on line items are priced
     * with the annual variant, and the checkout session goes through.
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function signup_yearly_checkout_allows_addons_with_annual_prices(): void
    {
        $this->enableStripeBilling();

        $package = $this->makePackage([
            'features' => ['kiosk' => true],
            'prices' => [
                'USD' => [
                    'price' => 249.00,
                    'stripe_price_id' => 'price_growth_usd',
                    'annual_price' => 2490.00,
                    'annual_stripe_price_id' => 'price_growth_usd_annual',
                ],
            ],
        ]);

        PackageAddon::query()->where('key', PackageAddonConfigService::EXTRA_KIOSK)->update([
            'stripe_price_id' => 'price_extra_kiosk_monthly',
            'annual_stripe_price_id' => 'price_extra_kiosk_annual',
        ]);

        $owner = $this->preOnboardingOwner();
        Gym::query()->where('id', $owner->gym_id)->update(['stripe_customer_id' => 'cus_signup_yearly']);

        $checkout = Mockery::mock('alias:Stripe\Checkout\Session');
        // Checkout first looks for an earlier paid signup checkout; none here.
        $checkout->shouldReceive('all')->once()->andReturn((object) ['data' => []]);
        $checkout->shouldReceive('create')
            ->once()
            ->with(Mockery::on(fn (array $payload): bool => ($payload['metadata']['billing_period'] ?? null) === 'yearly'
                && ($payload['metadata']['selected_addons'] ?? null) === 'extra_kiosk:2'
                && (int) data_get($payload, 'line_items.0.price_data.unit_amount') === OnboardingCommitmentFee::minor('USD')))
            ->andReturn((object) [
                'id' => 'cs_yearly_addons',
                'url' => 'https://checkout.stripe.test/cs_yearly_addons',
            ]);

        $this
            ->actingAs($owner)
            ->post(route('register.packages.checkout'), [
                'package_id' => $package->id,
                'billing_period' => 'yearly',
                'addons' => ['extra_kiosk'],
                'addon_quantities' => ['extra_kiosk' => 2],
            ])
            ->assertRedirect('https://checkout.stripe.test/cs_yearly_addons');

        $gym = Gym::query()->findOrFail($owner->gym_id);
        $this->assertSame('yearly', data_get($gym->settings, 'onboarding.initial_payment.billing_period'));
        $this->assertSame(
            [['key' => 'extra_kiosk', 'quantity' => 2]],
            data_get($gym->settings, 'onboarding.initial_payment.selected_addons')
        );
    }

    #[Test]
    public function signup_yearly_checkout_refuses_addons_without_an_annual_price(): void
    {
        $package = $this->makePackage([
            'features' => ['kiosk' => true],
            'prices' => [
                'USD' => [
                    'price' => 249.00,
                    'stripe_price_id' => 'price_growth_usd',
                    'annual_price' => 2490.00,
                    'annual_stripe_price_id' => 'price_growth_usd_annual',
                ],
            ],
        ]);

        // No annual add-on price configured anywhere.
        PackageAddon::query()->where('key', PackageAddonConfigService::EXTRA_KIOSK)->update([
            'annual_unit_amount_pence' => null,
            'annual_stripe_price_id' => null,
            'prices' => null,
        ]);

        // The message names the add-on by its catalogue label.
        $label = (string) PackageAddon::query()->where('key', PackageAddonConfigService::EXTRA_KIOSK)->value('label');
        $this->assertNotSame('', $label);

        $this
            ->actingAs($this->preOnboardingOwner())
            ->post(route('register.packages.checkout'), [
                'package_id' => $package->id,
                'billing_period' => 'yearly',
                'addons' => ['extra_kiosk'],
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'The add-on "'.$label.'" has no yearly price yet. Switch to monthly billing to add it.');
    }

    /**
     * A package that is billed yearly to begin with is a yearly signup even
     * when the form posts "monthly", so a monthly add-on price is never put
     * on the same subscription as a yearly plan price.
     */
    #[Test]
    public function signup_on_a_yearly_based_package_takes_yearly_addon_prices_whatever_is_posted(): void
    {
        $package = $this->makePackage([
            'billing_period' => 'yearly',
            'features' => ['kiosk' => true],
            'prices' => [
                'USD' => ['price' => 5000.00, 'stripe_price_id' => 'price_growth_usd_per_year'],
            ],
        ]);

        // A monthly add-on price only.
        PackageAddon::query()->where('key', PackageAddonConfigService::EXTRA_KIOSK)->update([
            'stripe_price_id' => 'price_extra_kiosk_monthly',
            'annual_unit_amount_pence' => null,
            'annual_stripe_price_id' => null,
            'prices' => null,
        ]);

        $label = (string) PackageAddon::query()->where('key', PackageAddonConfigService::EXTRA_KIOSK)->value('label');

        $this
            ->actingAs($this->preOnboardingOwner())
            ->post(route('register.packages.checkout'), [
                'package_id' => $package->id,
                'billing_period' => 'monthly',
                'addons' => ['extra_kiosk'],
                'addon_quantities' => ['extra_kiosk' => 2],
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'The add-on "'.$label.'" has no yearly price yet. It cannot be added to a package that is billed yearly.');
    }

    #[Test]
    public function billing_page_carries_the_annual_prices_for_the_plan_switch(): void
    {
        $this->enableStripeBilling();

        $package = $this->makePackage([
            'annual_price' => 1990.00,
            'annual_stripe_price_id' => 'price_growth_gbp_annual',
        ]);

        $gym = Gym::factory()->create([
            'billing_currency' => 'GBP',
            'subscription_status' => 'active',
        ]);
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($owner)->get(route('settings.billing'));

        $response->assertOk()
            ->assertSee('data-billing-toggle="yearly"', false)
            ->assertSee('data-yearly="£1,990.00"', false)
            ->assertSee('name="billing_period" value="monthly" data-billing-period-input', false);
    }

    #[Test]
    public function billing_page_opens_on_yearly_for_a_gym_that_is_billed_yearly(): void
    {
        $this->enableStripeBilling();

        // Monthly-based packages with an annual price: the package alone
        // cannot say which period this gym pays on.
        $starter = $this->makePackage([
            'code' => 'starter',
            'name' => 'Starter',
            'price' => 149.00,
            'stripe_price_id' => 'price_starter_gbp',
            'annual_price' => 1490.00,
            'annual_stripe_price_id' => 'price_starter_gbp_annual',
        ]);
        $this->makePackage([
            'annual_price' => 1990.00,
            'annual_stripe_price_id' => 'price_growth_gbp_annual',
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $starter->id,
            'billing_currency' => 'GBP',
            'subscription_status' => 'active',
            'settings' => ['billing' => ['billing_period' => 'yearly']],
        ]);
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($owner)->get(route('settings.billing'));

        $response->assertOk()
            ->assertSee('data-billing-period-initial="yearly"', false)
            ->assertSee('name="billing_period" value="yearly" data-billing-period-input', false)
            ->assertDontSee('name="billing_period" value="monthly" data-billing-period-input', false)
            ->assertDontSee('Switch to annual billing');
    }

    #[Test]
    public function billing_page_shows_a_yearly_gym_its_yearly_price_and_next_invoice(): void
    {
        $this->enableStripeBilling();

        $package = $this->makePackage([
            'code' => 'starter',
            'name' => 'Starter',
            'price' => 149.00,
            'annual_price' => 1490.00,
            'annual_stripe_price_id' => 'price_starter_gbp_annual',
        ]);

        $gym = Gym::factory()->create([
            'billing_currency' => 'GBP',
            'subscription_status' => 'active',
            'gym_package_id' => $package->id,
            'settings' => ['billing' => ['billing_period' => 'yearly']],
        ]);
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        // Two extra kiosks at the yearly price a yearly gym is charged.
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 2,
            'unit_amount_pence' => 26000,
            'currency' => 'GBP',
            'activated_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($owner)->get(route('settings.billing'));

        $response->assertOk()
            ->assertSee('£1,490.00 / year', false)
            ->assertDontSee('£149.00 / month', false)
            // 1,490 for the plan plus 2 x 260 for the kiosks.
            ->assertSee('£2,010.00', false)
            ->assertDontSee('£669.00', false)
            ->assertDontSee('Switch to annual billing');
    }
}
