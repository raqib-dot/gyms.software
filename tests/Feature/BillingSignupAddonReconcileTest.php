<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\PackageAddon;
use App\Models\Setting;
use App\Models\User;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\SignupPackageAddonSelection;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * The billing page tops up add-ons a gym picked and paid for at signup when
 * their rows are missing. It must not undo a later decision: an add-on the
 * owner turned off, one a plan change removed, or one the plan now includes
 * stays off, or the page charges the gym again on every visit.
 */
class BillingSignupAddonReconcileTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro'])->delete();

        // The billing page reads the subscription, card and invoices from
        // Stripe. Answer every read with a Stripe outage so nothing dials out
        // and the page keeps the gym's stored link.
        $this->stripe = FakeStripeHttpClient::install()
            ->stubError('GET', '/v1/*', ['type' => 'api_error', 'message' => 'Stripe is down in this test.'], 500);
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function an_addon_the_owner_turned_off_is_not_switched_back_on_or_charged(): void
    {
        $this->configureAddonPrices();
        [$gym, $owner] = $this->gymOwnerForPackage($this->package(['code' => 'reconcile-basic', 'features' => ['kiosk' => true]]));
        $this->paidSignupWith($gym, [
            ['key' => PackageAddonConfigService::EXTRA_KIOSK, 'quantity' => 2],
        ]);

        // What PackageAddonBillingService::disable() leaves behind.
        $this->turnedOffRow($gym, PackageAddonConfigService::EXTRA_KIOSK);

        $billing = $this->billingServiceThatMustNotCharge();

        $this->actingAs($owner)->get(route('settings.billing'))->assertOk();

        $billing->shouldNotHaveReceived('enable');
        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'inactive',
            'quantity' => 0,
        ]);
    }

    #[Test]
    public function an_addon_turned_off_without_a_subscription_does_not_come_back_for_free(): void
    {
        $this->configureAddonPrices();
        [$gym, $owner] = $this->gymOwnerForPackage($this->package(['code' => 'reconcile-basic', 'features' => ['kiosk' => true]]));
        // A Stripe link reset clears the subscription and turns every add-on off.
        $gym->forceFill(['stripe_subscription_id' => null])->save();
        $this->paidSignupWith($gym, [
            ['key' => PackageAddonConfigService::EXTRA_KIOSK, 'quantity' => 2],
        ]);
        $this->turnedOffRow($gym, PackageAddonConfigService::EXTRA_KIOSK);

        $this->actingAs($owner)->get(route('settings.billing'))->assertOk();

        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'inactive',
            'quantity' => 0,
        ]);
    }

    #[Test]
    public function an_addon_the_plan_now_includes_is_not_added_or_charged(): void
    {
        $this->configureAddonPrices();
        // The gym moved to a plan that includes QR sign-in.
        [$gym, $owner] = $this->gymOwnerForPackage($this->package([
            'code' => 'reconcile-qr-included',
            'features' => ['kiosk' => true, 'kiosk_qr_code' => true],
        ]));
        $this->paidSignupWith($gym, [
            ['key' => PackageAddonConfigService::QR_ACCESS, 'quantity' => 1],
        ]);

        $billing = $this->billingServiceThatMustNotCharge();

        $this->actingAs($owner)->get(route('settings.billing'))->assertOk();

        $billing->shouldNotHaveReceived('enable');
        $this->assertDatabaseMissing('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::QR_ACCESS,
            'status' => 'active',
        ]);
    }

    #[Test]
    public function a_quantity_the_owner_lowered_is_not_put_back_to_the_signup_quantity(): void
    {
        $this->configureAddonPrices();
        [$gym, $owner] = $this->gymOwnerForPackage($this->package(['code' => 'reconcile-basic', 'features' => ['kiosk' => true]]));
        $this->paidSignupWith($gym, [
            ['key' => PackageAddonConfigService::EXTRA_KIOSK, 'quantity' => 3],
        ]);
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 3,
            'unit_amount_pence' => 2900,
            'currency' => 'USD',
            'stripe_price_id' => 'price_extra_kiosk',
            'stripe_subscription_item_id' => 'si_signup_kiosks',
            'activated_at' => now()->subMonth(),
        ]);
        $this->stripe->stub('POST', '/v1/subscription_items/si_signup_kiosks', [
            'id' => 'si_signup_kiosks',
            'object' => 'subscription_item',
            'quantity' => 2,
        ]);

        // The owner lowers 3 kiosks to 2, then lands back on the billing page.
        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->patch(route('settings.billing.addons.update', PackageAddonConfigService::EXTRA_KIOSK), ['quantity' => 2])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('success');
        $this->assertSame(2, (int) $this->stripe->lastRequestFor('POST', '/v1/subscription_items/si_signup_kiosks')['params']['quantity']);

        $this->actingAs($owner)->get(route('settings.billing'))->assertOk();

        // Stripe bills 2, so the gym must have 2, not the 3 it picked at signup.
        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 2,
            'stripe_subscription_item_id' => 'si_signup_kiosks',
        ]);
        // The page load did not write to Stripe: only the owner's change did.
        $writes = array_filter($this->stripe->requests, fn (array $request): bool => $request['method'] !== 'GET');
        $this->assertCount(1, $writes);
    }

    #[Test]
    public function a_missing_signup_addon_row_is_still_repaired_and_billed(): void
    {
        $this->configureAddonPrices();
        [$gym, $owner] = $this->gymOwnerForPackage($this->package(['code' => 'reconcile-basic', 'features' => ['kiosk' => true]]));
        $this->paidSignupWith($gym, [
            ['key' => PackageAddonConfigService::EXTRA_KIOSK, 'quantity' => 2],
        ]);

        $billing = Mockery::mock(PackageAddonBillingService::class, [
            app(StripeBillingConfigService::class),
            app(PackageAddonConfigService::class),
        ])->makePartial();
        $billing->shouldReceive('enable')
            ->once()
            ->with(Mockery::on(fn (Gym $called): bool => $called->is($gym)), PackageAddonConfigService::EXTRA_KIOSK, 2)
            ->andReturnUsing(function (Gym $called, string $key): GymPackageAddon {
                $row = GymPackageAddon::query()->where('gym_id', $called->id)->where('key', $key)->firstOrFail();
                $row->forceFill(['stripe_subscription_item_id' => 'si_repaired'])->save();

                return $row->fresh();
            });
        $this->app->instance(PackageAddonBillingService::class, $billing);

        $this->actingAs($owner)->get(route('settings.billing'))->assertOk();

        $this->assertDatabaseHas('gym_package_addons', [
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::EXTRA_KIOSK,
            'status' => 'active',
            'quantity' => 2,
            'stripe_subscription_item_id' => 'si_repaired',
        ]);
    }

    #[Test]
    public function every_signup_replay_skips_picks_a_later_decision_overrode(): void
    {
        // Onboarding and the signup subscription repair replay the same
        // selection, so the rules live in one shared class.
        [$gym] = $this->gymOwnerForPackage($this->package([
            'code' => 'reconcile-qr-included',
            'features' => ['kiosk' => true, 'kiosk_qr_code' => true],
        ]));
        $this->turnedOffRow($gym, PackageAddonConfigService::POS);
        $row = fn (string $key, array $attributes) => GymPackageAddon::query()->create(array_merge([
            'gym_id' => $gym->id,
            'key' => $key,
            'unit_amount_pence' => 2900,
            'currency' => 'USD',
        ], $attributes));
        $row(PackageAddonConfigService::EXTRA_KIOSK, ['status' => 'active', 'quantity' => 2, 'stripe_subscription_item_id' => null]);
        $row(PackageAddonConfigService::BRANDED_APP, ['status' => 'active', 'quantity' => 1, 'stripe_subscription_item_id' => 'si_branded']);
        // Left inactive by a failed signup activation: never turned off.
        $row(PackageAddonConfigService::RFID_ACCESS, ['status' => 'inactive', 'quantity' => 0, 'cancelled_at' => null]);

        $wanted = app(SignupPackageAddonSelection::class)->stillWanted($gym, [
            ['key' => PackageAddonConfigService::QR_ACCESS, 'quantity' => 1],
            ['key' => PackageAddonConfigService::POS, 'quantity' => 1],
            ['key' => PackageAddonConfigService::EXTRA_KIOSK, 'quantity' => 5],
            ['key' => PackageAddonConfigService::BRANDED_APP, 'quantity' => 1],
            ['key' => PackageAddonConfigService::RFID_ACCESS, 'quantity' => 1],
            ['key' => PackageAddonConfigService::FINGERPRINT_ACCESS, 'quantity' => 1],
        ]);

        $this->assertSame([
            // Capped at the 2 the gym has now, not the 5 it picked.
            ['key' => PackageAddonConfigService::EXTRA_KIOSK, 'quantity' => 2],
            ['key' => PackageAddonConfigService::RFID_ACCESS, 'quantity' => 1],
            ['key' => PackageAddonConfigService::FINGERPRINT_ACCESS, 'quantity' => 1],
        ], $wanted);
    }

    /**
     * The real service for local rows, with enable() (the Stripe charge) spied.
     */
    private function billingServiceThatMustNotCharge(): Mockery\MockInterface
    {
        $billing = Mockery::mock(PackageAddonBillingService::class, [
            app(StripeBillingConfigService::class),
            app(PackageAddonConfigService::class),
        ])->makePartial();
        $billing->shouldReceive('enable')->andReturnUsing(function (): GymPackageAddon {
            $this->fail('The billing page tried to add a paid add-on to the Stripe subscription.');
        });
        $this->app->instance(PackageAddonBillingService::class, $billing);

        return $billing;
    }

    /**
     * @param  array<int, array{key: string, quantity: int}>  $selectedAddons
     */
    private function paidSignupWith(Gym $gym, array $selectedAddons): void
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'onboarding.selected_addons', $selectedAddons);
        data_set($settings, 'onboarding.initial_payment.status', 'paid');
        data_set($settings, 'onboarding.initial_payment.selected_addons', $selectedAddons);
        data_set($settings, 'onboarding.initial_payment.amount', '9.99');
        data_set($settings, 'onboarding.initial_payment.paid_at', now()->subMonth()->toIso8601String());
        data_set($settings, 'onboarding.package_addons.status', 'active');
        data_set($settings, 'onboarding.package_addons.activated_at', now()->subMonth()->toIso8601String());
        $gym->forceFill(['settings' => $settings])->save();
    }

    private function turnedOffRow(Gym $gym, string $key): void
    {
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => $key,
            'status' => 'inactive',
            'quantity' => 0,
            'unit_amount_pence' => 2900,
            'currency' => 'USD',
            'stripe_price_id' => 'price_'.$key,
            'stripe_subscription_item_id' => null,
            'activated_at' => now()->subMonth(),
            'cancelled_at' => now()->subMinute(),
        ]);
    }

    private function configureAddonPrices(): void
    {
        foreach ([
            PackageAddonConfigService::EXTRA_KIOSK => 'price_extra_kiosk',
            PackageAddonConfigService::QR_ACCESS => 'price_qr_access',
        ] as $key => $priceId) {
            PackageAddon::query()->where('key', $key)->update(['stripe_price_id' => $priceId]);
            Setting::set("services.package_addons.{$key}.stripe_price_id", $priceId);
        }

        app(PackageAddonConfigService::class)->flush();

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_reconcile',
            'secret' => 'sk_test_reconcile',
            'webhook_secret' => 'whsec_reconcile',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function gymOwnerForPackage(GymPackage $package): array
    {
        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'billing_currency' => 'USD',
            'stripe_customer_id' => 'cus_reconcile',
            'stripe_subscription_id' => 'sub_reconcile',
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);

        return [$gym, $owner];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function package(array $overrides = []): GymPackage
    {
        return GymPackage::query()->create(array_merge([
            'code' => 'reconcile-basic',
            'name' => 'Reconcile Test',
            'description' => 'Package for signup add-on reconcile tests',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'USD',
            'price' => 49,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_package',
            'features' => [],
            'limits' => [],
        ], $overrides));
    }
}
