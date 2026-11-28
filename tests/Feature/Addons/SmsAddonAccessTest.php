<?php

namespace Tests\Feature\Addons;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymSmsAddon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SmsAddonAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_gbp_owner_can_access_sms_addon_when_billing_currency_falls_back_to_package_currency(): void
    {
        $package = $this->createPackage(currency: 'GBP');
        [$gym, $owner] = $this->createOwnerGymContext($package, [
            'billing_currency' => null,
        ]);

        $response = $this->actingAs($owner)->get('/addons/sms');

        $response->assertOk();
        $response->assertSee('Buy a number');
        $response->assertSee('SMS Credits');
    }

    public function test_explicit_non_gbp_billing_currency_blocks_owner_from_sms_addon_even_when_package_currency_is_gbp(): void
    {
        $package = $this->createPackage(currency: 'GBP');
        [$gym, $owner] = $this->createOwnerGymContext($package, [
            'billing_currency' => 'EUR',
        ]);

        $response = $this->actingAs($owner)->get('/addons/sms');

        $response->assertRedirect(route('settings.billing'));
        $response->assertSessionHas('error');
    }

    public function test_non_owner_staff_cannot_access_sms_addon(): void
    {
        $package = $this->createPackage(currency: 'GBP');
        [$gym] = $this->createOwnerGymContext($package, [
            'billing_currency' => 'GBP',
        ]);

        $manager = User::factory()->gymManager()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($manager)
            ->get('/addons/sms')
            ->assertForbidden();
    }

    public function test_reach_sms_redirects_to_addons_sms(): void
    {
        $package = $this->createPackage(currency: 'GBP', features: [
            'reach' => true,
            'reach_enabled' => true,
        ]);
        [, $owner] = $this->createOwnerGymContext($package, [
            'billing_currency' => 'GBP',
        ]);

        $this->actingAs($owner)
            ->get('/reach/sms')
            ->assertRedirect('/addons/sms');
    }

    public function test_reach_enabled_supported_alpha_region_hides_buy_a_number_and_shows_alpha_onboarding(): void
    {
        $package = $this->createPackage(currency: 'GBP', features: [
            'reach' => true,
            'reach_enabled' => true,
        ]);
        [, $owner] = $this->createOwnerGymContext($package, [
            'billing_currency' => 'GBP',
            'country' => 'GB',
        ]);

        $response = $this->actingAs($owner)->get('/addons/sms');

        $response->assertOk();
        $response->assertSee('Set up alpha sender');
        $response->assertDontSee('Buy a number');
    }

    public function test_unsupported_region_keeps_buy_a_number_card(): void
    {
        $package = $this->createPackage(currency: 'GBP', features: [
            'reach' => true,
            'reach_enabled' => true,
        ]);
        [, $owner] = $this->createOwnerGymContext($package, [
            'billing_currency' => 'GBP',
            'country' => 'US',
        ]);

        $response = $this->actingAs($owner)->get('/addons/sms');

        $response->assertOk();
        $response->assertSee('Buy a number');
        $response->assertDontSee('Set up alpha sender');
    }

    public function test_supported_region_without_reach_keeps_buy_a_number_card(): void
    {
        $package = $this->createPackage(currency: 'GBP');
        [, $owner] = $this->createOwnerGymContext($package, [
            'billing_currency' => 'GBP',
            'country' => 'GB',
        ]);

        $response = $this->actingAs($owner)->get('/addons/sms');

        $response->assertOk();
        $response->assertSee('Buy a number');
        $response->assertDontSee('Set up alpha sender');
    }

    public function test_gym_that_topped_up_before_getting_a_number_can_still_buy_one(): void
    {
        $package = $this->createPackage(currency: 'GBP');
        [$gym, $owner] = $this->createOwnerGymContext($package, [
            'billing_currency' => 'GBP',
            'country' => 'US',
        ]);
        $this->createTopUpOnlyAddon($gym);

        $response = $this->actingAs($owner)->get('/addons/sms');

        $response->assertOk();
        $response->assertSee('Buy a number');
        $response->assertDontSee('Provisioning in progress');
        $response->assertDontSee('Alpha Sender ID');
        $response->assertSee('GBP 10.00');
    }

    public function test_gym_that_topped_up_before_getting_a_sender_can_still_enable_the_alpha_sender(): void
    {
        $package = $this->createPackage(currency: 'GBP', features: [
            'reach' => true,
            'reach_enabled' => true,
        ]);
        [$gym, $owner] = $this->createOwnerGymContext($package, [
            'billing_currency' => 'GBP',
            'country' => 'GB',
        ]);
        $this->createTopUpOnlyAddon($gym);

        $response = $this->actingAs($owner)->get('/addons/sms');

        $response->assertOk();
        $response->assertSee('Set up alpha sender');
        $response->assertDontSee('Provisioning in progress');
        $response->assertDontSee('Buy a number');
    }

    public function test_number_waiting_on_twilio_still_shows_provisioning_and_no_second_purchase(): void
    {
        $package = $this->createPackage(currency: 'GBP', features: [
            'reach' => true,
            'reach_enabled' => true,
        ]);
        [$gym, $owner] = $this->createOwnerGymContext($package, [
            'billing_currency' => 'GBP',
            'country' => 'GB',
        ]);
        GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'inactive',
            'provisioning_status' => 'stripe_paid_twilio_pending',
            'twilio_phone_number' => '+447700900123',
            'number_country_iso' => 'GB',
            'number_type' => 'local',
            'stripe_subscription_item_id' => 'si_sms_number_123',
            'monthly_charge_amount_pence' => 2500,
            'credit_balance_pence' => 0,
        ]);

        $response = $this->actingAs($owner)->get('/addons/sms');

        $response->assertOk();
        $response->assertSee('Provisioning in progress');
        $response->assertDontSee('Buy a number');
        $response->assertDontSee('Set up alpha sender');
    }

    /**
     * The row a paid top-up leaves behind when the gym has no sender yet.
     */
    private function createTopUpOnlyAddon(Gym $gym): GymSmsAddon
    {
        return GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'inactive',
            'provisioning_status' => 'none',
            'credit_balance_pence' => 1000,
        ]);
    }

    /**
     * @param array<string, mixed> $gymOverrides
     * @return array{0: Gym, 1: User}
     */
    private function createOwnerGymContext(GymPackage $package, array $gymOverrides = []): array
    {
        $gym = Gym::factory()->subscribed()->create(array_merge([
            'gym_package_id' => $package->id,
        ], $gymOverrides));

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        return [$gym, $owner];
    }

    /**
     * @param array<string, mixed> $features
     */
    private function createPackage(string $currency = 'GBP', array $features = []): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'sms-' . strtolower($currency),
            'name' => 'SMS ' . $currency,
            'description' => 'Package for SMS addon testing',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => $currency,
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => $features,
            'limits' => [],
        ]);
    }
}
