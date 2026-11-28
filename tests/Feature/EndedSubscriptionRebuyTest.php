<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\User;
use App\Services\PackageAddonConfigService;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * When a gym's subscription ended, its settings kept naming the old package,
 * and the effective package is read from there first. Billing then showed the
 * ended plan as "Current Plan" with no button, and checkout answered "You are
 * already on this plan", so the gym could not buy back the plan it had.
 */
// Alias mocks replace real Stripe classes for the rest of the process, which
// breaks later tests that use the real ones, so each test runs on its own.
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class EndedSubscriptionRebuyTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function subscription_deleted_webhook_clears_the_package_named_in_the_gym_settings(): void
    {
        config()->set('services.stripe.webhook_secret', 'whsec_test_rebuy');

        $package = $this->makePackage();
        $gym = $this->gymOnPackage($package);
        $pos = GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::POS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 1000,
            'currency' => 'GBP',
            'stripe_price_id' => 'price_pos',
            'stripe_subscription_item_id' => 'si_pos_rebuy',
            'activated_at' => now(),
        ]);

        $this->sendWebhook('customer.subscription.deleted', [
            'id' => 'sub_rebuy_123',
            'current_period_end' => now()->timestamp,
            'metadata' => (object) ['gym_id' => $gym->id],
        ]);

        $gym = $gym->fresh();
        $this->assertSame('cancelled', (string) $gym->subscription_status);
        $this->assertNull($gym->stripe_subscription_id);
        $this->assertNull(data_get($gym->settings, 'package_assignment.gym_package_id'));
        $this->assertNull(data_get($gym->settings, 'package_assignment.effective_package_id'));
        $this->assertNull($gym->effectiveGymPackage());
        // Settings that have nothing to do with the plan are kept.
        $this->assertSame('yearly', data_get($gym->settings, 'billing.billing_period'));

        // The add-on billed on the ended subscription goes with it.
        $pos->refresh();
        $this->assertSame('inactive', $pos->status);
        $this->assertNull($pos->stripe_subscription_item_id);
    }

    #[Test]
    public function subscription_updated_webhook_for_an_ended_subscription_clears_the_package_named_in_the_gym_settings(): void
    {
        config()->set('services.stripe.webhook_secret', 'whsec_test_rebuy');

        $package = $this->makePackage();
        $gym = $this->gymOnPackage($package);

        $this->sendWebhook('customer.subscription.updated', [
            'id' => 'sub_rebuy_123',
            'status' => 'canceled',
            'cancel_at_period_end' => false,
            'current_period_end' => now()->timestamp,
            'metadata' => (object) ['gym_id' => $gym->id, 'package_id' => $package->id],
        ], now()->addSecond()->timestamp);

        $gym = $gym->fresh();
        $this->assertSame('cancelled', (string) $gym->subscription_status);
        $this->assertNull($gym->gym_package_id);
        $this->assertNull($gym->stripe_subscription_id);
        $this->assertNull(data_get($gym->settings, 'package_assignment.gym_package_id'));
        $this->assertNull(data_get($gym->settings, 'package_assignment.effective_package_id'));
        $this->assertNull($gym->effectiveGymPackage());
    }

    #[Test]
    public function gym_whose_plan_ended_can_buy_the_same_plan_again(): void
    {
        $this->enableStripeBilling();

        $package = $this->makePackage();
        // A gym whose plan ended before the settings were cleared with it.
        $gym = $this->gymWithEndedPlan($package, ['stripe_customer_id' => 'cus_rebuy_123']);
        $owner = $this->ownerOf($gym);

        $checkout = Mockery::mock('alias:Stripe\Checkout\Session');
        $checkout->shouldReceive('create')
            ->once()
            ->with(Mockery::on(fn (array $payload): bool => data_get($payload, 'line_items.0.price') === 'price_rebuy'
                && (int) data_get($payload, 'metadata.package_id') === (int) $package->id))
            ->andReturn((object) [
                'id' => 'cs_rebuy',
                'url' => 'https://checkout.stripe.test/cs_rebuy',
            ]);

        $this->actingAs($owner)
            ->post(route('settings.billing.checkout'), ['package_id' => $package->id])
            ->assertRedirect('https://checkout.stripe.test/cs_rebuy')
            ->assertSessionMissing('info');
    }

    #[Test]
    public function gym_with_a_plan_and_no_stripe_subscription_is_still_told_it_is_on_that_plan(): void
    {
        $this->enableStripeBilling();

        $package = $this->makePackage();
        // Billing skipped by an admin: on the plan, with nothing in Stripe.
        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_rebuy_skip',
            'stripe_subscription_id' => null,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);
        $owner = $this->ownerOf($gym);

        $this->actingAs($owner)
            ->post(route('settings.billing.checkout'), ['package_id' => $package->id])
            ->assertRedirect()
            ->assertSessionHas('info', 'You are already on this plan.');
    }

    #[Test]
    public function billing_page_offers_the_ended_plan_for_sale_instead_of_calling_it_the_current_plan(): void
    {
        $this->enableStripeBilling();

        $package = $this->makePackage();
        // No Stripe customer, so the page asks Stripe for nothing.
        $gym = $this->gymWithEndedPlan($package, ['stripe_customer_id' => null]);
        $owner = $this->ownerOf($gym);

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('No active paid plan')
            ->assertDontSee('data-current-plan-button', false)
            ->assertSee('name="package_id" value="'.$package->id.'"', false);
    }

    #[Test]
    public function billing_page_still_marks_the_plan_of_a_gym_that_is_on_one(): void
    {
        $this->enableStripeBilling();

        $package = $this->makePackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => null,
            'stripe_subscription_id' => null,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);
        $owner = $this->ownerOf($gym);

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('data-current-plan-button', false)
            ->assertDontSee('name="package_id" value="'.$package->id.'"', false);
    }

    private function makePackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'rebuy-plan',
            'name' => 'Rebuy Plan',
            'description' => 'Package for the buy-again tests',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 29.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_rebuy',
            'features' => [],
            'limits' => [],
        ]);
    }

    private function gymOnPackage(GymPackage $package): Gym
    {
        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'stripe_customer_id' => 'cus_rebuy_123',
            'stripe_subscription_id' => 'sub_rebuy_123',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'gym_network_package_id' => null,
                    'effective_package_id' => $package->id,
                ],
                'billing' => ['billing_period' => 'yearly'],
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function gymWithEndedPlan(GymPackage $package, array $attributes = []): Gym
    {
        return Gym::factory()->create(array_merge([
            'gym_package_id' => null,
            'stripe_subscription_id' => null,
            'subscription_status' => 'cancelled',
            'subscription_ends_at' => now()->subDay(),
            'trial_ends_at' => null,
            'billing_currency' => 'GBP',
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'gym_network_package_id' => null,
                    'effective_package_id' => $package->id,
                ],
            ],
        ], $attributes));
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

    private function enableStripeBilling(): void
    {
        config()->set('services.stripe.billing_enabled', true);
        config()->set('services.stripe.secret', 'sk_test_rebuy');

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_rebuy',
            'secret' => 'sk_test_rebuy',
            'webhook_secret' => 'whsec_test_rebuy',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);
    }

    /**
     * @param  array<string, mixed>  $subscription
     */
    private function sendWebhook(string $type, array $subscription, ?int $created = null): void
    {
        $event = [
            'id' => 'evt_rebuy_'.str_replace('.', '_', $type),
            'type' => $type,
            'data' => (object) ['object' => (object) $subscription],
        ];
        if ($created !== null) {
            $event['created'] = $created;
        }

        $webhook = Mockery::mock('alias:Stripe\\Webhook');
        $webhook->shouldReceive('constructEvent')->once()->andReturn((object) $event);

        $this->withHeaders(['Stripe-Signature' => 't=1,v1=testsig'])
            ->post(route('webhooks.stripe'))
            ->assertOk()
            ->assertSee('OK');
    }
}
