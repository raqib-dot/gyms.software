<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\PackageAddon;
use App\Models\User;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * "Available to gyms" off stops new sales. The admin screen promises that gyms
 * already paying keep their access, and the owner must still see (and be able
 * to cancel) what Stripe keeps billing them for.
 */
class PackageAddonSwitchedOffKeepsPayingGymsTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_gym_paying_for_a_switched_off_addon_keeps_the_feature(): void
    {
        $gym = $this->gymForPackage($this->paidPackage(['website_enabled' => false]));
        $this->activateAddon($gym, PackageAddonConfigService::CUSTOM_WEBSITE);
        $this->assertTrue($gym->fresh()->hasFeature('website'));

        $this->switchOff(PackageAddonConfigService::CUSTOM_WEBSITE);

        $this->assertTrue($gym->fresh()->hasFeature('website'));
    }

    #[Test]
    public function a_gym_not_paying_for_a_switched_off_addon_does_not_get_the_feature(): void
    {
        $gym = $this->gymForPackage($this->paidPackage(['website_enabled' => false]));

        $this->switchOff(PackageAddonConfigService::CUSTOM_WEBSITE);

        $this->assertFalse($gym->fresh()->hasFeature('website'));
        $this->assertFalse(app(PackageAddonConfigService::class)->packageCanBuy(
            GymPackage::query()->findOrFail($gym->gym_package_id),
            PackageAddonConfigService::CUSTOM_WEBSITE
        ));
    }

    #[Test]
    public function the_billing_page_still_lists_a_switched_off_addon_the_gym_pays_for(): void
    {
        $this->withoutVite();

        $package = $this->paidPackage(['website_enabled' => false]);
        $paying = $this->gymForPackage($package);
        $notPaying = $this->gymForPackage($package);
        $this->activateAddon($paying, PackageAddonConfigService::CUSTOM_WEBSITE);

        $this->switchOff(PackageAddonConfigService::CUSTOM_WEBSITE);

        $disableUrl = route('settings.billing.addons.disable', PackageAddonConfigService::CUSTOM_WEBSITE);
        $enableUrl = route('settings.billing.addons.enable', PackageAddonConfigService::CUSTOM_WEBSITE);

        $this->actingAs($this->ownerOf($paying))
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('Your own domain + Pick a design')
            ->assertSee($disableUrl, false);

        // A gym that never bought it is not offered it any more.
        $this->actingAs($this->ownerOf($notPaying))
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertDontSee($enableUrl, false);
    }

    #[Test]
    public function a_switched_off_addon_offers_turning_it_off_but_not_updating_it(): void
    {
        $this->withoutVite();
        $this->enablePlatformBilling();

        // No Stripe price either: the admin blanked it when retiring the add-on.
        $gym = $this->gymForPackage($this->paidPackage(['website_enabled' => false]));
        $this->activateAddon($gym, PackageAddonConfigService::CUSTOM_WEBSITE);
        $this->switchOff(PackageAddonConfigService::CUSTOM_WEBSITE);

        $html = $this->actingAs($this->ownerOf($gym))
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('This add-on is no longer sold on your plan. You can keep it or turn it off.')
            ->getContent();

        // Update and disable share one URL. Only the disable form is left.
        $url = route('settings.billing.addons.disable', PackageAddonConfigService::CUSTOM_WEBSITE);
        $this->assertSame(1, substr_count($html, 'action="'.e($url).'"'));
        $this->assertDisableButtonEnabled($html, $url);
    }

    #[Test]
    public function a_switched_off_quantity_addon_can_only_be_lowered(): void
    {
        $this->withoutVite();
        $this->enablePlatformBilling();
        PackageAddon::query()->where('key', PackageAddonConfigService::EXTRA_KIOSK)->update(['stripe_price_id' => 'price_extra_kiosk']);

        $gym = $this->gymForPackage($this->paidPackage(['kiosk' => true], 'USD'));
        $gym->forceFill(['stripe_customer_id' => 'cus_switched_off', 'stripe_subscription_id' => 'sub_switched_off'])->save();
        $this->activateAddon($gym, PackageAddonConfigService::EXTRA_KIOSK, 3, 'USD');
        $this->switchOff(PackageAddonConfigService::EXTRA_KIOSK);
        $owner = $this->ownerOf($gym);

        $html = $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('This add-on is no longer sold on your plan. You can lower the number or turn it off.')
            ->getContent();

        // The stepper stops at what the gym has now.
        $this->assertStringContainsString('max="3"', $html);
        $this->assertDisableButtonEnabled($html, route('settings.billing.addons.disable', PackageAddonConfigService::EXTRA_KIOSK));

        $this->stripe->stub('POST', '/v1/subscription_items/si_extra_kiosk', [
            'id' => 'si_extra_kiosk',
            'object' => 'subscription_item',
            'quantity' => 2,
        ]);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->patch(route('settings.billing.addons.update', PackageAddonConfigService::EXTRA_KIOSK), ['quantity' => 4])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'This add-on is no longer sold on your plan. You can lower the number or turn it off.');
        $this->stripe->assertNotCalled('POST', '/v1/subscription_items/si_extra_kiosk');
        $this->assertSame(3, (int) GymPackageAddon::query()->where('gym_id', $gym->id)->value('quantity'));

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->patch(route('settings.billing.addons.update', PackageAddonConfigService::EXTRA_KIOSK), ['quantity' => 2])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success', 'Add-on updated successfully.');

        // Only the quantity changes. Sending the current catalogue price would
        // move the gym off the price it bought the add-on at.
        $params = $this->stripe->assertCalled('POST', '/v1/subscription_items/si_extra_kiosk')['params'];
        $this->assertSame(2, (int) $params['quantity']);
        $this->assertArrayNotHasKey('price', $params);
        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 2,
            'stripe_price_id' => 'price_extra_kiosk',
            'stripe_subscription_item_id' => 'si_extra_kiosk',
        ]);
    }

    #[Test]
    public function a_gym_without_the_addon_still_cannot_buy_it_once_switched_off(): void
    {
        $this->enablePlatformBilling();
        PackageAddon::query()->where('key', PackageAddonConfigService::EXTRA_KIOSK)->update(['stripe_price_id' => 'price_extra_kiosk']);

        $gym = $this->gymForPackage($this->paidPackage(['kiosk' => true], 'USD'));
        $this->switchOff(PackageAddonConfigService::EXTRA_KIOSK);

        $billing = Mockery::mock(PackageAddonBillingService::class);
        $billing->shouldNotReceive('updateQuantity');
        $billing->shouldNotReceive('lowerQuantity');
        $billing->shouldNotReceive('enable');
        $this->app->instance(PackageAddonBillingService::class, $billing);

        $this->actingAs($this->ownerOf($gym))
            ->from(route('settings.billing'))
            ->patch(route('settings.billing.addons.update', PackageAddonConfigService::EXTRA_KIOSK), ['quantity' => 1])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'This add-on is not available for your current package.');
    }

    private function assertDisableButtonEnabled(string $html, string $formAction): void
    {
        // The DELETE form, not the PATCH form that shares its URL.
        $matched = preg_match(
            '#<form action="'.preg_quote(e($formAction), '#').'"[^>]*>\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="_method" value="DELETE">\s*(<button[^>]*>)#s',
            $html,
            $match
        );

        $this->assertSame(1, $matched, "No disable form posts to {$formAction}.");
        // The attribute, not the disabled: Tailwind variant in the class list.
        $this->assertDoesNotMatchRegularExpression('/\sdisabled(?=[\s>=])/', $match[1], "The disable button for {$formAction} is disabled.");
    }

    private function enablePlatformBilling(): void
    {
        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_switched_off',
            'secret' => 'sk_test_switched_off',
            'webhook_secret' => 'whsec_switched_off',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        // The page may read Stripe; answer with an outage so nothing dials out.
        $this->stripe = FakeStripeHttpClient::install()
            ->stubError('GET', '/v1/*', ['type' => 'api_error', 'message' => 'Stripe is down in this test.'], 500);
    }

    private function switchOff(string $key): void
    {
        PackageAddon::query()->where('key', $key)->update(['is_active' => false]);

        // What AdminPackageAddonController does after saving.
        Cache::flush();
        app(PackageAddonConfigService::class)->flush();
    }

    private function ownerOf(Gym $gym): User
    {
        return User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $features
     */
    private function paidPackage(array $features = [], string $currency = 'GBP'): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'switched-off-'.uniqid(),
            'name' => 'Switched Off Test',
            'description' => 'Switched off add-on test package',
            'is_active' => true,
            'is_public' => true,
            'currency' => $currency,
            'price' => 49.99,
            'billing_period' => 'monthly',
            'features' => array_merge(['classes_enabled' => true], $features),
            'limits' => [],
        ]);
    }

    private function gymForPackage(GymPackage $package): Gym
    {
        return Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
        ]);
    }

    private function activateAddon(Gym $gym, string $key, int $quantity = 1, string $currency = 'GBP'): void
    {
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => $key,
            'status' => 'active',
            'quantity' => $quantity,
            'unit_amount_pence' => 6600,
            'currency' => $currency,
            'stripe_price_id' => "price_{$key}",
            'stripe_subscription_item_id' => "si_{$key}",
        ]);
    }
}
