<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\SignupPackageAddonSelection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A paid add-on is an item on the gym's platform subscription. When that
 * subscription ended and the gym subscribed again, the add-on rows stayed
 * active with the dead item id: the features were on, nothing billed them,
 * and every change or cancel failed against Stripe.
 */
class PackageAddonsReleasedWhenSubscriptionEndsTest extends TestCase
{
    use RefreshDatabase;

    public function test_addons_are_released_when_the_subscription_they_were_billed_on_ends(): void
    {
        $gym = $this->subscribedGym();
        $pos = $this->activeAddon($gym, PackageAddonConfigService::POS, 1, 'si_pos_old');
        $kiosks = $this->activeAddon($gym, PackageAddonConfigService::EXTRA_KIOSK, 3, 'si_kiosk_old');
        $this->assertTrue($gym->hasActivePackageAddon(PackageAddonConfigService::POS));

        // What the customer.subscription.deleted webhook writes.
        $gym->update([
            'stripe_subscription_id' => null,
            'gym_package_id' => null,
            'subscription_status' => 'cancelled',
        ]);

        foreach ([$pos, $kiosks] as $addon) {
            $addon->refresh();
            $this->assertSame('inactive', $addon->status);
            $this->assertSame(0, (int) $addon->quantity);
            $this->assertNull($addon->stripe_subscription_item_id);
            $this->assertNotNull($addon->cancelled_at);
        }

        // The gym instance that was saved answers from the released rows too.
        $this->assertFalse($gym->hasActivePackageAddon(PackageAddonConfigService::POS));
        $this->assertSame(0, $gym->packageAddonQuantity(PackageAddonConfigService::EXTRA_KIOSK));
    }

    public function test_released_addons_stay_off_after_the_gym_subscribes_again(): void
    {
        $gym = $this->subscribedGym();
        $this->activeAddon($gym, PackageAddonConfigService::POS, 1, 'si_pos_old');
        $this->activeAddon($gym, PackageAddonConfigService::EXTRA_KIOSK, 3, 'si_kiosk_old');
        $packageId = (int) $gym->gym_package_id;

        $gym->update([
            'stripe_subscription_id' => null,
            'gym_package_id' => null,
            'subscription_status' => 'cancelled',
        ]);
        // The owner buys the plan again: a new subscription with one item.
        $gym->update([
            'stripe_subscription_id' => 'sub_addons_new',
            'gym_package_id' => $packageId,
            'subscription_status' => 'active',
        ]);

        $gym = $gym->fresh();
        $this->assertTrue($gym->hasCurrentPlan());
        $this->assertFalse($gym->hasActivePackageAddon(PackageAddonConfigService::POS));
        $this->assertSame(0, $gym->packageAddonQuantity(PackageAddonConfigService::EXTRA_KIOSK));

        // Not switched back on by the signup picks either: the owner turns
        // an add-on on from the billing page, which puts it on the new bill.
        $this->assertSame([], app(SignupPackageAddonSelection::class)->stillWanted($gym, [
            ['key' => PackageAddonConfigService::POS, 'quantity' => 1],
            ['key' => PackageAddonConfigService::EXTRA_KIOSK, 'quantity' => 3],
        ]));
    }

    public function test_addons_are_released_when_the_gym_moves_to_a_new_subscription(): void
    {
        $gym = $this->subscribedGym();
        $pos = $this->activeAddon($gym, PackageAddonConfigService::POS, 1, 'si_pos_old');

        $gym->update(['stripe_subscription_id' => 'sub_addons_replacement']);

        $pos->refresh();
        $this->assertSame('inactive', $pos->status);
        $this->assertNull($pos->stripe_subscription_item_id);
    }

    public function test_addons_stay_on_when_the_gym_changes_but_keeps_its_subscription(): void
    {
        $gym = $this->subscribedGym();
        $pos = $this->activeAddon($gym, PackageAddonConfigService::POS, 1, 'si_pos_old');

        $gym->update([
            'name' => 'Renamed Gym',
            'subscription_status' => 'cancelling',
        ]);

        $pos->refresh();
        $this->assertSame('active', $pos->status);
        $this->assertSame(1, (int) $pos->quantity);
        $this->assertSame('si_pos_old', $pos->stripe_subscription_item_id);
        $this->assertNull($pos->cancelled_at);
    }

    public function test_an_addon_that_was_never_on_the_subscription_is_left_alone(): void
    {
        $gym = $this->subscribedGym();
        // Switched on at signup and not yet put on a bill: no item to go stale.
        $pos = $this->activeAddon($gym, PackageAddonConfigService::POS, 1, null);

        $gym->update(['stripe_subscription_id' => null, 'subscription_status' => 'cancelled']);

        $pos->refresh();
        $this->assertSame('active', $pos->status);
        $this->assertSame(1, (int) $pos->quantity);
    }

    public function test_signup_addons_recorded_after_a_new_subscription_is_saved_keep_their_items(): void
    {
        $gym = $this->subscribedGym();
        $this->activeAddon($gym, PackageAddonConfigService::EXTRA_KIOSK, 1, 'si_kiosk_old');

        // The order signup provisioning uses: save the subscription on the
        // gym, then record the items the new subscription carries.
        $gym->update(['stripe_subscription_id' => 'sub_addons_signup']);
        app(PackageAddonBillingService::class)->activateLocalSignupSelections(
            $gym->fresh(),
            [['key' => PackageAddonConfigService::EXTRA_KIOSK, 'quantity' => 2]],
            [PackageAddonConfigService::EXTRA_KIOSK => 'si_kiosk_new'],
        );

        $addon = GymPackageAddon::query()
            ->where('gym_id', $gym->id)
            ->where('key', PackageAddonConfigService::EXTRA_KIOSK)
            ->firstOrFail();
        $this->assertSame('active', $addon->status);
        $this->assertSame(2, (int) $addon->quantity);
        $this->assertSame('si_kiosk_new', $addon->stripe_subscription_item_id);
        $this->assertNull($addon->cancelled_at);
    }

    public function test_addons_left_behind_by_a_subscription_that_had_already_ended_are_released(): void
    {
        // The state a gym was left in when its subscription ended before
        // add-ons were released with it: no subscription, rows still active.
        $gym = $this->subscribedGym();
        $packageId = (int) $gym->gym_package_id;
        $gym->forceFill([
            'stripe_subscription_id' => null,
            'gym_package_id' => null,
            'subscription_status' => 'cancelled',
        ])->saveQuietly();
        $pos = $this->activeAddon($gym, PackageAddonConfigService::POS, 1, 'si_pos_dead');
        $kiosks = $this->activeAddon($gym, PackageAddonConfigService::EXTRA_KIOSK, 3, 'si_kiosk_dead');

        $this->releaseAddonsLeftOnEndedSubscriptions();

        // The owner buys the plan again: a new subscription with one item.
        $gym = $gym->fresh();
        $gym->update([
            'stripe_subscription_id' => 'sub_addons_new',
            'gym_package_id' => $packageId,
            'subscription_status' => 'active',
        ]);

        foreach ([$pos, $kiosks] as $addon) {
            $addon->refresh();
            $this->assertSame('inactive', $addon->status);
            $this->assertSame(0, (int) $addon->quantity);
            $this->assertNull($addon->stripe_subscription_item_id);
            $this->assertNotNull($addon->cancelled_at);
        }

        $gym = $gym->fresh();
        $this->assertTrue($gym->hasCurrentPlan());
        $this->assertFalse($gym->hasActivePackageAddon(PackageAddonConfigService::POS));
        $this->assertSame(0, $gym->packageAddonQuantity(PackageAddonConfigService::EXTRA_KIOSK));
    }

    public function test_the_one_off_release_leaves_subscribed_gyms_and_unbilled_addons_alone(): void
    {
        $subscribed = $this->subscribedGym();
        $billed = $this->activeAddon($subscribed, PackageAddonConfigService::POS, 1, 'si_pos_live');

        $unsubscribed = Gym::factory()->create([
            'stripe_subscription_id' => null,
            'subscription_status' => 'cancelled',
        ]);
        // Never on a subscription: no item to go stale.
        $unbilled = $this->activeAddon($unsubscribed, PackageAddonConfigService::POS, 1, null);

        $this->releaseAddonsLeftOnEndedSubscriptions();
        $this->releaseAddonsLeftOnEndedSubscriptions();

        $billed->refresh();
        $this->assertSame('active', $billed->status);
        $this->assertSame(1, (int) $billed->quantity);
        $this->assertSame('si_pos_live', $billed->stripe_subscription_item_id);
        $this->assertNull($billed->cancelled_at);

        $unbilled->refresh();
        $this->assertSame('active', $unbilled->status);
        $this->assertSame(1, (int) $unbilled->quantity);
        $this->assertNull($unbilled->cancelled_at);
    }

    private function releaseAddonsLeftOnEndedSubscriptions(): void
    {
        $migration = require base_path('database/migrations/2026_10_04_090000_release_package_addons_left_on_subscriptions_that_ended.php');
        $migration->up();
    }

    private function subscribedGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'addons-ended',
            'name' => 'Addons Ended',
            'description' => 'Package for add-on release tests',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => ['kiosk' => true],
            'limits' => [],
        ]);

        return Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'billing_currency' => 'GBP',
            'stripe_customer_id' => 'cus_addons_123',
            'stripe_subscription_id' => 'sub_addons_old',
        ]);
    }

    private function activeAddon(Gym $gym, string $key, int $quantity, ?string $itemId): GymPackageAddon
    {
        return GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => $key,
            'status' => 'active',
            'quantity' => $quantity,
            'unit_amount_pence' => 1000,
            'currency' => 'GBP',
            'stripe_price_id' => "price_{$key}",
            'stripe_subscription_item_id' => $itemId,
            'activated_at' => now(),
        ]);
    }
}
