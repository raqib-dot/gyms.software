<?php

namespace Tests\Feature\Addons;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\PackageAddon;
use App\Models\Setting;
use App\Models\User;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Shop → Add-ons (/addons): the plan's add-ons, what is already on it and
 * what the owner can add, each wired to the Stripe price for the gym's
 * billing currency.
 */
class PackageAddonShopTest extends TestCase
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
    public function shop_addons_page_lists_billed_and_available_addons_with_their_stripe_prices(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package());

        // Already paying for QR access: one unit at the price it was bought at.
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::QR_ACCESS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 2200,
            'currency' => 'USD',
            'stripe_price_id' => 'price_qr_access',
            'stripe_subscription_item_id' => 'si_qr_access',
            'activated_at' => now()->subDay(),
        ]);

        $this->assertSame(url('/addons'), route('addons.index'));

        $response = $this->actingAs($owner)
            ->get(route('addons.index'))
            ->assertOk()
            ->assertSee('On your plan')
            ->assertSee('Available to add')
            // The QR add-on is billed, so it sits on the plan with a Remove.
            ->assertSee('QR Access')
            ->assertSee('data-package-addon="qr_access" data-availability="active" data-stripe-price="price_qr_access"', false)
            ->assertSee('You pay $22/month.')
            ->assertSee('Billed add-ons: $22/month')
            ->assertSee(route('settings.billing.addons.disable', PackageAddonConfigService::QR_ACCESS), false)
            ->assertSee('Remove')
            // POS is not on a Basic plan yet, so it is offered with an Add.
            ->assertSee('POS Terminal')
            ->assertSee('$99/month')
            ->assertSee('data-package-addon="pos" data-availability="available" data-stripe-price="price_pos"', false)
            ->assertSee(route('settings.billing.addons.enable', PackageAddonConfigService::POS), false);

        $html = $response->getContent();

        // The POS card's form posts to its enable route, and the button is live.
        $posCard = $this->card($html, PackageAddonConfigService::POS);
        $this->assertStringContainsString('action="'.route('settings.billing.addons.enable', PackageAddonConfigService::POS).'"', $posCard);
        $this->assertStringContainsString('>Add</button>', $posCard);
        $this->assertStringNotContainsString('disabled>Add</button>', $posCard);

        // The QR card's form updates the quantity it already pays for.
        $qrCard = $this->card($html, PackageAddonConfigService::QR_ACCESS);
        $this->assertStringContainsString('action="'.route('settings.billing.addons.update', PackageAddonConfigService::QR_ACCESS).'"', $qrCard);
    }

    #[Test]
    public function shop_addons_page_shows_what_the_plan_already_includes_without_a_price(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'growth',
            'name' => 'Growth',
            'features' => ['kiosk_pos_enabled' => true],
        ]));

        $this->actingAs($owner)
            ->get(route('addons.index'))
            ->assertOk()
            ->assertSee('POS Terminal')
            ->assertSee('data-package-addon="pos" data-availability="included"', false)
            ->assertSee('Included in your plan')
            ->assertDontSee(route('settings.billing.addons.enable', PackageAddonConfigService::POS), false);
    }

    #[Test]
    public function shop_addons_page_says_when_an_included_addon_is_still_being_billed(): void
    {
        $this->configureAddonPrices();

        // The plan now covers POS, but the gym is still paying for the add-on
        // it bought before switching. It must be told, and be able to remove it.
        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'growth',
            'name' => 'Growth',
            'features' => ['kiosk_pos_enabled' => true],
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

        $html = $this->actingAs($owner)
            ->get(route('addons.index'))
            ->assertOk()
            ->assertSee('data-package-addon="pos" data-availability="included"', false)
            ->assertSee('You still pay $99/month for this. Remove it to stop.')
            ->getContent();

        // Enable, update and disable share one path and differ by method, so
        // look at the buttons: Remove only, no Add and no Update.
        $card = $this->card($html, PackageAddonConfigService::POS);
        $this->assertStringContainsString('value="DELETE"', $card);
        $this->assertStringContainsString('>Remove</button>', $card);
        $this->assertStringNotContainsString('>Add</button>', $card);
        $this->assertStringNotContainsString('>Update</button>', $card);
    }

    #[Test]
    public function pos_card_points_at_extra_kiosks_for_more_pos_terminals(): void
    {
        $this->configureAddonPrices();

        // POS is included, and the plan has no kiosk feature: extra kiosks are
        // still on offer because each one adds a POS terminal.
        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'growth',
            'name' => 'Growth',
            'features' => ['kiosk_pos_enabled' => true],
        ]));

        $html = $this->actingAs($owner)
            ->get(route('addons.index'))
            ->assertOk()
            ->assertSee('data-package-addon="extra_kiosk" data-availability="available"', false)
            ->assertSee('id="addon-extra_kiosk"', false)
            ->assertSee('Need more than one POS terminal? Each extra kiosk adds one.')
            ->getContent();

        $posCard = $this->card($html, PackageAddonConfigService::POS);
        $this->assertStringContainsString('href="#addon-extra_kiosk"', $posCard);
    }

    #[Test]
    public function shop_addons_page_shows_included_and_extra_terminal_counts(): void
    {
        $this->configureAddonPrices();

        // Two kiosks and one POS terminal come with the plan; two extra kiosks
        // are bought on top. Nothing is paired yet.
        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'growth',
            'name' => 'Growth',
            'features' => ['kiosk' => true, 'kiosk_pos_enabled' => true],
            'limits' => ['kiosk_licenses' => 2, 'kiosk_pos_licenses' => 1],
        ]));

        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 2,
            'unit_amount_pence' => 2600,
            'currency' => 'USD',
            'stripe_price_id' => 'price_extra_kiosk',
            'stripe_subscription_item_id' => 'si_extra_kiosk',
            'activated_at' => now()->subDay(),
        ]);

        $this->actingAs($owner)
            ->get(route('addons.index'))
            ->assertOk()
            ->assertSee('Your terminals')
            ->assertSee('Included with Growth: <span class="font-bold text-slate-950 dark:text-white" data-kiosks-included>2</span>', false)
            ->assertSee('data-kiosks-extra>2</span>', false)
            ->assertSee('data-kiosks-in-use>0 of 4</span>', false)
            ->assertSee('data-pos-included>1</span>', false)
            ->assertSee('data-pos-in-use>0 of 3</span>', false)
            ->assertSee('Need more? <a href="#addon-extra_kiosk"', false);
    }

    #[Test]
    public function shop_addons_page_lists_addons_the_plan_cannot_buy_without_an_add_button(): void
    {
        $this->configureAddonPrices();

        // A free plan cannot buy the paid-package add-ons (the branded app).
        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'free',
            'name' => 'Free',
            'price' => 0,
        ]));

        $label = (string) app(PackageAddonConfigService::class)->definition(PackageAddonConfigService::BRANDED_APP)['label'];

        $html = $this->actingAs($owner)
            ->get(route('addons.index'))
            ->assertOk()
            ->assertSee('Not available on your plan')
            ->assertSee($label)
            ->assertSee('data-package-addon="branded_app" data-availability="unavailable"', false)
            ->getContent();

        $card = $this->card($html, PackageAddonConfigService::BRANDED_APP);
        $this->assertStringNotContainsString(route('settings.billing.addons.enable', PackageAddonConfigService::BRANDED_APP), $card);
        $this->assertStringContainsString('Change plan', $card);
    }

    #[Test]
    public function adding_an_addon_from_the_shop_returns_to_the_shop(): void
    {
        $this->configureAddonPrices();

        [$gym, $owner] = $this->gymOwnerForPackage($this->package());

        $service = Mockery::mock(PackageAddonBillingService::class);
        $service->shouldReceive('gymBillingPeriod')->andReturn('monthly');
        $service->shouldReceive('enable')
            ->once()
            ->with(Mockery::on(fn (Gym $calledGym): bool => $calledGym->is($gym)), PackageAddonConfigService::POS, 1)
            ->andReturnUsing(fn (Gym $calledGym, string $key, int $quantity): GymPackageAddon => GymPackageAddon::query()->create([
                'gym_id' => $calledGym->id,
                'key' => $key,
                'status' => 'active',
                'quantity' => $quantity,
                'unit_amount_pence' => 9900,
                'currency' => 'USD',
                'stripe_price_id' => 'price_pos',
                'stripe_subscription_item_id' => 'si_pos',
                'activated_at' => now(),
            ]));
        $this->app->instance(PackageAddonBillingService::class, $service);

        $this->actingAs($owner)
            ->from(route('addons.index'))
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::POS))
            ->assertRedirect(route('addons.index'))
            ->assertSessionHas('success');

        $this->actingAs($owner)
            ->get(route('addons.index'))
            ->assertOk()
            ->assertSee('data-package-addon="pos" data-availability="active"', false)
            ->assertSee('Billed add-ons: $99/month');
    }

    #[Test]
    public function staff_cannot_open_the_shop_addons_page(): void
    {
        [$gym] = $this->gymOwnerForPackage($this->package());

        $trainer = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_trainer',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $this->actingAs($trainer)
            ->get(route('addons.index'))
            ->assertForbidden();
    }

    /**
     * The HTML of one add-on card, from its opening tag to the next card or
     * the end of the section.
     */
    private function card(string $html, string $key): string
    {
        $start = strpos($html, 'data-package-addon="'.$key.'"');
        $this->assertNotFalse($start, "Add-on card [{$key}] was not rendered.");

        $end = strpos($html, '</article>', $start);
        $this->assertNotFalse($end);

        return substr($html, $start, $end - $start);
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
            PackageAddon::query()->where('key', $key)->update(['stripe_price_id' => $priceId]);
            Setting::set("services.package_addons.{$key}.stripe_price_id", $priceId);
        }

        app(PackageAddonConfigService::class)->flush();

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_shop_addons',
            'secret' => 'sk_test_shop_addons',
            'webhook_secret' => 'whsec_shop_addons',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function gymOwnerForPackage(GymPackage $package): array
    {
        // A gym that paid in USD: checkout writes billing_currency, and the
        // Shop quotes that currency whatever the gym's country.
        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'billing_currency' => 'USD',
            'stripe_customer_id' => 'cus_shop_addons',
            'stripe_subscription_id' => 'sub_shop_addons',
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
            'description' => 'Package for shop add-on tests',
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
}
