<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\PackageAddon;
use App\Services\BillingInvoicePdfService;
use App\Services\PackageAddonConfigService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The launch invoice states what Stripe will charge after the trial: the
 * price for the period and currency the signup paid in, and the add-ons the
 * paid checkout chose.
 */
class SignupInvoicePricingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_yearly_euro_signup_shows_the_annual_euro_price_and_only_the_add_ons_it_paid_for(): void
    {
        Carbon::setTestNow('2026-05-10 10:00:00');
        $package = $this->package();
        $gym = $this->gym($package, [
            'package_price' => '550.00',
            'package_currency' => 'EUR',
            'billing_period' => 'yearly',
            'package_billing_period' => 'yearly',
            'selected_addons' => [],
        ]);

        // Bought after signup: not part of the launch invoice.
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::QR_ACCESS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 1600,
            'currency' => 'EUR',
        ]);

        $invoice = app(BillingInvoicePdfService::class)->signupInitialPaymentInvoice($gym->fresh());

        $this->assertNotNull($invoice);
        $this->assertSame('EUR 550.00', data_get($invoice, 'package.monthly_amount_label'));
        $this->assertSame('yearly', data_get($invoice, 'package.billing_period'));
        $this->assertSame('Yearly', data_get($invoice, 'totals.recurring_period_label'));
        $this->assertSame('EUR 550.00', data_get($invoice, 'totals.recurring_monthly_label'));
        $this->assertSame([], data_get($invoice, 'addons'));
    }

    public function test_an_older_signup_without_a_stored_price_is_priced_for_its_period_and_currency(): void
    {
        Carbon::setTestNow('2026-05-10 10:00:00');
        $package = $this->package();
        $gym = $this->gym($package, [
            'billing_period' => 'yearly',
        ]);

        $invoice = app(BillingInvoicePdfService::class)->signupInitialPaymentInvoice($gym->fresh());

        $this->assertSame('EUR 550.00', data_get($invoice, 'package.monthly_amount_label'));
        $this->assertSame('Yearly', data_get($invoice, 'totals.recurring_period_label'));
    }

    public function test_an_add_on_is_priced_as_the_gym_is_billed_for_it_not_from_todays_catalogue(): void
    {
        // The catalogue has no euro price for the POS add-on (it falls back to
        // dollars). The gym's own add-on holds what Stripe bills it in euros.
        Carbon::setTestNow('2026-05-10 10:00:00');
        $package = $this->package();
        $gym = $this->gym($package, [
            'package_price' => '55.00',
            'package_currency' => 'EUR',
            'billing_period' => 'monthly',
            'package_billing_period' => 'monthly',
            'selected_addons' => [['key' => PackageAddonConfigService::POS, 'quantity' => 1]],
        ]);
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 8900,
            'currency' => 'EUR',
        ]);

        $invoice = app(BillingInvoicePdfService::class)->signupInitialPaymentInvoice($gym->fresh());

        $this->assertSame('EUR 144.00', data_get($invoice, 'totals.recurring_monthly_label'));
        $this->assertSame('EUR 89.00', data_get($invoice, 'addons.0.monthly_total_label'));
    }

    public function test_a_monthly_only_add_on_is_not_added_into_a_yearly_total(): void
    {
        // Only possible once the catalogue has changed: the wizard does not
        // sell an add-on without an annual price on a yearly signup.
        Carbon::setTestNow('2026-05-10 10:00:00');
        PackageAddon::query()->where('key', PackageAddonConfigService::POS)->update([
            'prices' => json_encode(['EUR' => ['unit_amount_minor' => 8900, 'stripe_price_id' => '']]),
        ]);
        $package = $this->package();
        $gym = $this->gym($package, [
            'package_price' => '550.00',
            'package_currency' => 'EUR',
            'billing_period' => 'yearly',
            'package_billing_period' => 'yearly',
            'selected_addons' => [['key' => PackageAddonConfigService::POS, 'quantity' => 1]],
        ]);

        $invoice = app(BillingInvoicePdfService::class)->signupInitialPaymentInvoice($gym->fresh());

        $this->assertSame('Yearly', data_get($invoice, 'totals.recurring_period_label'));
        $this->assertSame(550.0, data_get($invoice, 'totals.recurring_monthly'));
        $this->assertSame('EUR 550.00 + EUR 89.00 a month', data_get($invoice, 'totals.recurring_monthly_label'));
    }

    public function test_the_invoice_for_the_paid_trial_never_calls_it_free(): void
    {
        // The invoice only exists once the trial payment has been taken.
        Carbon::setTestNow('2026-05-10 10:00:00');
        $gym = $this->gym($this->package(), ['billing_period' => 'monthly']);
        $invoice = app(BillingInvoicePdfService::class)->signupInitialPaymentInvoice($gym->fresh());

        $html = view('billing.invoice-pdf', ['invoice' => $invoice])->render();

        $this->assertStringContainsString('EUR 9.99', $html);
        $this->assertStringContainsString('14 days', $html);
        $this->assertStringNotContainsStringIgnoringCase('free trial', $html);

        // The plain PDF written when Dompdf is missing or fails.
        $fallback = new class(app(PackageAddonConfigService::class)) extends BillingInvoicePdfService
        {
            protected function canUseDompdf(): bool
            {
                return false;
            }
        };
        $pdf = $fallback->render($invoice);

        $this->assertStringContainsString('Trial: 14 days, ending', $pdf);
        $this->assertStringNotContainsStringIgnoringCase('free trial', $pdf);
    }

    private function package(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'growth-yearly',
            'name' => 'Growth',
            'description' => 'Powerful tools to scale your gym.',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_growth_gbp',
            'annual_price' => 490,
            'annual_stripe_price_id' => 'price_growth_gbp_year',
            'prices' => [
                'EUR' => [
                    'price' => 55,
                    'stripe_price_id' => 'price_growth_eur',
                    'annual_price' => 550,
                    'annual_stripe_price_id' => 'price_growth_eur_year',
                ],
            ],
            'features' => [],
            'limits' => [],
        ]);
    }

    /**
     * @param  array<string, mixed>  $initialPayment
     */
    private function gym(GymPackage $package, array $initialPayment): Gym
    {
        return Gym::factory()->create([
            'name' => 'Euro Gym',
            'gym_package_id' => $package->id,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'subscription_ends_at' => null,
            'timezone' => 'Europe/Dublin',
            'settings' => [
                'onboarding' => [
                    'pending_trial_days' => 14,
                    'initial_payment' => array_merge([
                        'status' => 'paid',
                        'amount' => '9.99',
                        'currency' => 'EUR',
                        'package_id' => $package->id,
                        'paid_at' => '2026-05-01T09:30:00+00:00',
                    ], $initialPayment),
                ],
            ],
        ]);
    }
}
