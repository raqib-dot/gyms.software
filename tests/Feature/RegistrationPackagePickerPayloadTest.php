<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\PackageAddon;
use App\Models\User;
use App\Services\PackageAddonConfigService;
use App\Services\RegistrationPackagePickerPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The data behind step 4 of the owner signup ("Choose your launch package").
 * It runs against the catalogue the 2026_09_16 reprice migrations seed:
 * basic / scale / pro packages and the add-on rows, all without Stripe ids.
 */
class RegistrationPackagePickerPayloadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cluster.node_role' => 'admin']);
    }

    /**
     * @return Collection<int, GymPackage>
     */
    private function packages(string $currency = 'USD'): Collection
    {
        return GymPackage::query()
            ->whereIn('code', ['basic', 'scale', 'pro'])
            ->get()
            ->sortBy(fn (GymPackage $package): float => $package->priceAmountFor($currency))
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function build(string $currency = 'USD', ?int $requestedPackageId = null, bool $locked = false, bool $billingEnabled = true): array
    {
        // Catalogue rows are cached per service instance; start clean so a
        // row changed by the test is what gets read.
        $this->app->forgetInstance(PackageAddonConfigService::class);
        $this->app->forgetInstance(RegistrationPackagePickerPayload::class);

        return $this->app->make(RegistrationPackagePickerPayload::class)
            ->build($this->packages($currency), $currency, $locked, $requestedPackageId, $billingEnabled);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function package(array $payload, string $code): array
    {
        return collect($payload['packages'])->firstWhere('code', $code);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function addon(array $payload, string $key): array
    {
        return collect($payload['addons'])->firstWhere('key', $key);
    }

    /**
     * @param  array<string, mixed>  $package
     * @return array<string, mixed>
     */
    private function feature(array $package, string $key): array
    {
        return collect($package['features'])->firstWhere('key', $key);
    }

    private function giveEveryUsdPriceAStripeId(): void
    {
        foreach (GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro'])->get() as $package) {
            $prices = is_array($package->prices) ? $package->prices : [];
            $base = strtoupper((string) $package->currency);

            if ($base === 'USD') {
                $package->stripe_price_id = 'price_'.$package->code.'_usd';
                $package->annual_stripe_price_id = 'price_'.$package->code.'_usd_annual';
            } else {
                $prices['USD'] = array_merge($prices['USD'] ?? [], [
                    'stripe_price_id' => 'price_'.$package->code.'_usd',
                    'annual_stripe_price_id' => 'price_'.$package->code.'_usd_annual',
                ]);
                $package->prices = $prices;
            }

            $package->save();
        }
    }

    #[Test]
    public function addon_tiles_come_from_the_catalogue_in_the_signup_order(): void
    {
        PackageAddon::query()->where('key', PackageAddonConfigService::CUSTOM_WEBSITE)->update([
            'label' => 'Website on your own domain',
            'description' => 'Your gym website on a domain you own.',
        ]);

        $payload = $this->build();

        $this->assertSame([
            PackageAddonConfigService::EXTRA_KIOSK,
            PackageAddonConfigService::CUSTOM_WEBSITE,
            PackageAddonConfigService::QR_ACCESS,
            PackageAddonConfigService::FINGERPRINT_ACCESS,
            PackageAddonConfigService::RFID_ACCESS,
            PackageAddonConfigService::BRANDED_APP,
            PackageAddonConfigService::TELEPHONE_APP,
        ], array_column($payload['addons'], 'key'));

        // POS ships with extra kiosks and Classes is not sold at signup.
        $this->assertNotContains(PackageAddonConfigService::POS, array_column($payload['addons'], 'key'));
        $this->assertNotContains(PackageAddonConfigService::CLASSES, array_column($payload['addons'], 'key'));

        $website = $this->addon($payload, PackageAddonConfigService::CUSTOM_WEBSITE);
        $this->assertSame('Website on your own domain', $website['label']);
        $this->assertSame('Your gym website on a domain you own.', $website['description']);
        $this->assertFalse($website['variableQuantity']);
        $this->assertSame(1, $website['maxQuantity']);
        $this->assertNull($website['unitLabel']);

        $kioskRow = PackageAddon::query()->where('key', PackageAddonConfigService::EXTRA_KIOSK)->firstOrFail();
        $kiosk = $this->addon($payload, PackageAddonConfigService::EXTRA_KIOSK);
        $this->assertSame($kioskRow->label, $kiosk['label']);
        $this->assertTrue($kiosk['variableQuantity']);
        $this->assertSame(99, $kiosk['maxQuantity']);
        $this->assertSame('per kiosk', $kiosk['unitLabel']);
        $this->assertSame((int) $kioskRow->unit_amount_pence, $kiosk['monthly']['unitMinor']);
        $this->assertSame('$26/month', $kiosk['monthly']['label']);
        $this->assertSame('$260/year', $kiosk['yearly']['label']);

        // Every plan says, for every tile, whether it can buy it or has it.
        foreach ($payload['packages'] as $package) {
            $this->assertSame(array_column($payload['addons'], 'key'), array_keys($package['addons']));
            foreach ($package['addons'] as $state) {
                $this->assertIsBool($state['canBuy']);
                $this->assertIsBool($state['included']);
                $this->assertFalse($state['canBuy'] && $state['included']);
            }
        }

        // An add-on an admin switched off is not offered.
        PackageAddon::query()->where('key', PackageAddonConfigService::TELEPHONE_APP)->update(['is_active' => false]);
        $this->assertNotContains(
            PackageAddonConfigService::TELEPHONE_APP,
            array_column($this->build()['addons'], 'key')
        );
    }

    #[Test]
    public function nothing_is_buyable_until_the_catalogue_has_stripe_prices(): void
    {
        $payload = $this->build();

        foreach ($payload['packages'] as $package) {
            $this->assertSame('', $package['monthly']['stripePriceId']);
            $this->assertFalse($package['monthly']['buyable']);
            $this->assertNotNull($package['yearly']);
            $this->assertFalse($package['yearly']['buyable']);
        }
        foreach ($payload['addons'] as $addon) {
            $this->assertFalse($addon['monthly']['buyable']);
        }
        // No plan can be bought yearly, so there is no switch and no saving.
        $this->assertFalse($payload['billing']['anyAnnual']);
        $this->assertNull($payload['billing']['savingsPercent']);

        $this->giveEveryUsdPriceAStripeId();
        PackageAddon::query()->where('key', PackageAddonConfigService::CUSTOM_WEBSITE)->update([
            'currency' => 'USD',
            'stripe_price_id' => 'price_website_usd',
            'annual_stripe_price_id' => 'price_website_usd_annual',
        ]);

        $payload = $this->build();

        foreach ($payload['packages'] as $package) {
            $this->assertSame('price_'.$package['code'].'_usd', $package['monthly']['stripePriceId']);
            $this->assertTrue($package['monthly']['buyable']);
            $this->assertTrue($package['yearly']['buyable']);
        }

        $website = $this->addon($payload, PackageAddonConfigService::CUSTOM_WEBSITE);
        $this->assertTrue($website['monthly']['buyable']);
        $this->assertSame('price_website_usd', $website['monthly']['stripePriceId']);
        $this->assertTrue($website['yearly']['buyable']);

        // The others still have no Stripe price.
        $this->assertFalse($this->addon($payload, PackageAddonConfigService::EXTRA_KIOSK)['monthly']['buyable']);
    }

    #[Test]
    public function the_saving_is_worked_out_from_the_yearly_prices_that_can_be_bought(): void
    {
        $this->giveEveryUsdPriceAStripeId();

        $payload = $this->build();

        // Yearly is ten months' worth: 1 - 10/12 = 16.67%, rounded down.
        $this->assertTrue($payload['billing']['anyAnnual']);
        $this->assertSame(16, $payload['billing']['savingsPercent']);

        $scale = $this->package($payload, 'scale');
        $this->assertSame(33700, $scale['monthly']['priceMinor']);
        $this->assertSame('$337.00', $scale['monthly']['priceLabel']);
        $this->assertSame(337000, $scale['yearly']['priceMinor']);
        $this->assertSame('$3,370.00', $scale['yearly']['priceLabel']);

        // Take the yearly prices away again.
        foreach (GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro'])->get() as $package) {
            $prices = is_array($package->prices) ? $package->prices : [];
            foreach ($prices as $code => $entry) {
                unset($entry['annual_price'], $entry['annual_stripe_price_id']);
                $prices[$code] = $entry;
            }
            $package->prices = $prices;
            $package->annual_price = null;
            $package->annual_stripe_price_id = null;
            $package->save();
        }

        $payload = $this->build();

        $this->assertFalse($payload['billing']['anyAnnual']);
        $this->assertNull($payload['billing']['savingsPercent']);
        foreach ($payload['packages'] as $package) {
            $this->assertNull($package['yearly']);
            $this->assertTrue($package['monthly']['buyable']);
        }
    }

    #[Test]
    public function the_middle_plan_is_recommended_unless_one_was_asked_for(): void
    {
        $payload = $this->build();

        $this->assertSame(['basic', 'scale', 'pro'], array_column($payload['packages'], 'code'));

        $scale = $this->package($payload, 'scale');
        $this->assertSame($scale['id'], $payload['recommendedPackageId']);
        $this->assertTrue($scale['recommended']);
        $this->assertFalse($this->package($payload, 'basic')['recommended']);
        $this->assertFalse($this->package($payload, 'pro')['recommended']);

        $proId = $this->package($payload, 'pro')['id'];
        $payload = $this->build(requestedPackageId: $proId);

        $this->assertSame($proId, $payload['recommendedPackageId']);
        $this->assertTrue($this->package($payload, 'pro')['recommended']);
        $this->assertFalse($this->package($payload, 'scale')['recommended']);

        // A package that is not on the page changes nothing.
        $payload = $this->build(requestedPackageId: 999999);
        $this->assertSame($scale['id'], $payload['recommendedPackageId']);

        // With two plans there is no middle one: the first is recommended.
        GymPackage::query()->where('code', 'pro')->delete();
        $payload = $this->build();
        $this->assertSame($this->package($payload, 'basic')['id'], $payload['recommendedPackageId']);

        GymPackage::query()->whereIn('code', ['basic', 'scale'])->delete();
        $payload = $this->build();
        $this->assertNull($payload['recommendedPackageId']);
        $this->assertSame([], $payload['packages']);
    }

    #[Test]
    public function every_money_label_is_printed_in_the_currency_the_price_resolved_to(): void
    {
        // Scale is priced in GBP with a Stripe price; Basic has no GBP price
        // at all, so a GBP visitor is shown its base price.
        foreach (GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro'])->get() as $package) {
            $prices = is_array($package->prices) ? $package->prices : [];
            $base = strtoupper((string) $package->currency);
            $this->assertNotSame('GBP', $base, 'This test expects the seeded catalogue to have a non-GBP base.');

            if ($package->code === 'basic') {
                unset($prices['GBP']);
            } else {
                $prices['GBP'] = array_merge($prices['GBP'] ?? [], ['stripe_price_id' => 'price_'.$package->code.'_gbp']);
            }

            $package->prices = $prices;
            $package->save();
        }

        // One add-on with a GBP price, one without.
        PackageAddon::query()->where('key', PackageAddonConfigService::EXTRA_KIOSK)->update([
            'currency' => 'USD',
            'unit_amount_pence' => 2600,
            'annual_unit_amount_pence' => 26000,
            'prices' => [
                'GBP' => [
                    'unit_amount_minor' => 1900,
                    'stripe_price_id' => 'price_kiosk_gbp',
                    'annual_unit_amount_minor' => 19000,
                    'annual_stripe_price_id' => '',
                ],
            ],
        ]);
        PackageAddon::query()->where('key', PackageAddonConfigService::CUSTOM_WEBSITE)->update([
            'currency' => 'USD',
            'unit_amount_pence' => 6600,
            'stripe_price_id' => 'price_website_usd',
            'prices' => [],
        ]);

        Carbon::setTestNow('2026-10-02 09:00:00');
        $payload = $this->build('GBP', locked: true, billingEnabled: false);
        Carbon::setTestNow();

        $this->assertSame('GBP', $payload['currency']['code']);
        $this->assertSame('£', $payload['currency']['symbol']);
        $this->assertTrue($payload['currency']['locked']);
        $this->assertTrue(array_is_list($payload['currency']['options']));
        $this->assertContains(['code' => 'USD', 'symbol' => '$', 'name' => 'US Dollar'], $payload['currency']['options']);

        $this->assertSame(14, $payload['trial']['days']);
        $this->assertSame(\App\Support\Billing\OnboardingCommitmentFee::label('GBP'), $payload['trial']['feeLabel']);
        $this->assertSame(\App\Support\Billing\OnboardingCommitmentFee::minor('GBP'), $payload['trial']['feeMinor']);
        $this->assertStringStartsWith('£', $payload['trial']['feeLabel']);
        $this->assertSame('16 Oct 2026', $payload['trial']['firstChargeDate']);
        $this->assertFalse($payload['billing']['platformEnabled']);

        $scale = $this->package($payload, 'scale');
        $this->assertSame('GBP', $scale['monthly']['currency']);
        $this->assertSame('£250.00', $scale['monthly']['priceLabel']);
        $this->assertTrue($scale['monthly']['buyable']);

        // Basic fell back to its base price: the label says so with its own
        // symbol, and it cannot be bought on a GBP account.
        $basic = $this->package($payload, 'basic');
        $this->assertNotSame('GBP', $basic['monthly']['currency']);
        $this->assertStringStartsNotWith('£', $basic['monthly']['priceLabel']);
        $this->assertFalse($basic['monthly']['buyable']);

        $kiosk = $this->addon($payload, PackageAddonConfigService::EXTRA_KIOSK);
        $this->assertSame('GBP', $kiosk['monthly']['currency']);
        $this->assertSame('£19/month', $kiosk['monthly']['label']);
        $this->assertTrue($kiosk['monthly']['buyable']);
        $this->assertSame('£190/year', $kiosk['yearly']['label']);
        $this->assertFalse($kiosk['yearly']['buyable']);

        $website = $this->addon($payload, PackageAddonConfigService::CUSTOM_WEBSITE);
        $this->assertSame('USD', $website['monthly']['currency']);
        $this->assertSame('$66/month', $website['monthly']['label']);
        $this->assertFalse($website['monthly']['buyable']);

        // The plan cards quote the kiosk add-on in the same resolved currency.
        // Basic gets POS by adding kiosks; Scale comes with it.
        $this->assertSame('Add-on – £19/month/kiosk', $this->feature($basic, 'pos')['value']);
        $this->assertNull($this->feature($basic, 'pos')['included']);
        $this->assertSame('Included', $this->feature($scale, 'pos')['value']);
        $this->assertTrue($this->feature($scale, 'pos')['included']);
    }

    #[Test]
    public function plan_cards_list_the_same_seven_rows_from_the_package_itself(): void
    {
        $payload = $this->build();

        foreach ($payload['packages'] as $package) {
            $this->assertSame(
                ['members', 'classes', 'reports', 'staff', 'kiosks', 'automations', 'pos'],
                array_column($package['features'], 'key')
            );
            $this->assertSame('monthly', $package['basePeriod']);
        }

        $basic = $this->package($payload, 'basic');
        $this->assertSame('briefcase', $basic['icon']);
        $this->assertSame('100', $this->feature($basic, 'members')['value']);
        $this->assertSame('Not included', $this->feature($basic, 'classes')['value']);
        $this->assertFalse($this->feature($basic, 'classes')['included']);
        $this->assertSame('Included', $this->feature($basic, 'reports')['value']);
        $this->assertSame('1', $this->feature($basic, 'kiosks')['value']);
        $this->assertSame('kiosks-included', $this->feature($basic, 'kiosks')['dataFeature']);
        $this->assertNull($this->feature($basic, 'automations')['dataFeature']);

        $scale = $this->package($payload, 'scale');
        $this->assertSame('chart', $scale['icon']);
        $this->assertSame('1,500', $this->feature($scale, 'members')['value']);
        $this->assertSame('Included', $this->feature($scale, 'classes')['value']);
        $this->assertSame('8', $this->feature($scale, 'kiosks')['value']);

        $this->assertSame('crown', $this->package($payload, 'pro')['icon']);

        // "marketing-reach" marks the Automations row only on a plan with Reach.
        $scaleRow = GymPackage::query()->where('code', 'scale')->firstOrFail();
        $scaleRow->features = array_merge((array) $scaleRow->features, ['reach_enabled' => true]);
        $scaleRow->save();

        $automations = $this->feature($this->package($this->build(), 'scale'), 'automations');
        $this->assertSame('Included', $automations['value']);
        $this->assertSame('marketing-reach', $automations['dataFeature']);
    }

    #[Test]
    public function the_packages_page_is_given_the_payload_and_checkout_takes_the_custom_website(): void
    {
        $this->giveEveryUsdPriceAStripeId();

        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'stripe_customer_id' => null,
            'stripe_subscription_id' => null,
            'billing_currency' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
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

        $pro = GymPackage::query()->where('code', 'pro')->firstOrFail();

        $response = $this->actingAs($owner)->get(route('register.packages.show', ['package' => 'pro']));
        $response->assertOk();

        $picker = $response->viewData('picker');
        $this->assertIsArray($picker);
        $this->assertSame('USD', $picker['currency']['code']);
        $this->assertSame((int) $pro->id, $picker['recommendedPackageId']);
        $this->assertSame(['basic', 'scale', 'pro'], array_column($picker['packages'], 'code'));
        $this->assertContains(PackageAddonConfigService::CUSTOM_WEBSITE, array_column($picker['addons'], 'key'));

        $websiteLabel = (string) PackageAddon::query()
            ->where('key', PackageAddonConfigService::CUSTOM_WEBSITE)
            ->value('label');

        // Without a Stripe price the add-on is refused by name, which means
        // it got past validation and the package check.
        $this->actingAs($owner)
            ->from(route('register.packages.show'))
            ->post(route('register.packages.checkout'), [
                'package_id' => $pro->id,
                'billing_period' => 'monthly',
                'addons' => [PackageAddonConfigService::CUSTOM_WEBSITE],
                // A quantity field left at 0 for an add-on that is not ticked.
                'addon_quantities' => [PackageAddonConfigService::EXTRA_KIOSK => 0],
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('error', 'The add-on "'.$websiteLabel.'" cannot be bought yet. Please contact support.');

        PackageAddon::query()->where('key', PackageAddonConfigService::CUSTOM_WEBSITE)->update([
            'currency' => 'USD',
            'stripe_price_id' => 'price_website_usd',
        ]);
        $this->app->forgetInstance(PackageAddonConfigService::class);

        // With one, the add-on is accepted and the request reaches the
        // billing set-up check (no Stripe keys in tests).
        $this->actingAs($owner)
            ->from(route('register.packages.show'))
            ->post(route('register.packages.checkout'), [
                'package_id' => $pro->id,
                'billing_period' => 'monthly',
                'addons' => [PackageAddonConfigService::CUSTOM_WEBSITE],
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('error', 'Billing is not configured yet. Please contact support.');
    }
}
