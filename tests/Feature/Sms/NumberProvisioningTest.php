<?php

namespace Tests\Feature\Sms;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymSmsAddon;
use App\Models\SmsNumberChargeConfig;
use App\Models\User;
use App\Services\TwilioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class NumberProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_purchase_number_adds_subscription_item_and_activates_sms_addon(): void
    {
        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerContext($package);

        SmsNumberChargeConfig::query()->create([
            'country_iso' => 'GB',
            'number_type' => 'local',
            'monthly_charge_pence' => 2500,
            'stripe_price_id' => 'price_sms_number_gb_local',
            'is_visible' => true,
        ]);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('purchaseNumber')
            ->once()
            ->andReturn((object) [
                'sid' => 'PN123',
                'phoneNumber' => '+442080000000',
                'messagingServiceSid' => 'MG123',
            ]);
        $this->app->instance(TwilioService::class, $twilio);

        $billingService = Mockery::mock(\App\Services\SmsBillingService::class);
        $billingService->shouldReceive('addNumberSubscriptionItem')
            ->once()
            ->andReturn('si_sms_number_123');
        $this->app->instance(\App\Services\SmsBillingService::class, $billingService);

        $response = $this->actingAs($owner)
            ->withSession($this->offeredNumbers('GB:local', '+442080000000'))
            ->post(route('addons.sms.numbers.purchase'), [
                'country_iso' => 'GB',
                'number_type' => 'local',
                'phone_number' => '+442080000000',
            ]);

        $response->assertRedirect(route('addons.sms.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('gym_sms_addons', [
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000000',
            'twilio_phone_number_sid' => 'PN123',
            'twilio_messaging_service_sid' => 'MG123',
            'stripe_subscription_item_id' => 'si_sms_number_123',
            'monthly_charge_amount_pence' => 2500,
        ]);
    }

    public function test_twilio_purchase_failure_takes_the_monthly_charge_back_off_and_lets_the_owner_choose_again(): void
    {
        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerContext($package);
        $this->createGbLocalCharge();

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('purchaseNumber')
            ->once()
            ->andThrow(new \RuntimeException('Twilio purchase failed'));
        $this->app->instance(TwilioService::class, $twilio);

        $billingService = Mockery::mock(\App\Services\SmsBillingService::class);
        $billingService->shouldReceive('addNumberSubscriptionItem')
            ->once()
            ->andReturn('si_sms_number_123');
        // Without this the gym pays every month for a number it never got.
        $billingService->shouldReceive('removeNumberSubscriptionItem')
            ->once()
            ->withArgs(static fn (GymSmsAddon $addon): bool => $addon->stripe_subscription_item_id === 'si_sms_number_123');
        $this->app->instance(\App\Services\SmsBillingService::class, $billingService);

        $response = $this->actingAs($owner)
            ->withSession($this->offeredNumbers('GB:local', '+442080000000'))
            ->post(route('addons.sms.numbers.purchase'), [
                'country_iso' => 'GB',
                'number_type' => 'local',
                'phone_number' => '+442080000000',
            ]);

        $response->assertRedirect(route('addons.sms.index'));
        $response->assertSessionHas('error');

        $this->assertDatabaseHas('gym_sms_addons', [
            'gym_id' => $gym->id,
            'status' => 'inactive',
            'provisioning_status' => 'none',
            'twilio_phone_number' => null,
            'stripe_subscription_item_id' => null,
            'monthly_charge_amount_pence' => null,
        ]);

        // The owner gets the number search back, not the pending panel.
        $this->actingAs($owner)
            ->get(route('addons.sms.index'))
            ->assertOk()
            ->assertSee('Buy a number')
            ->assertDontSee('Provisioning in progress');
    }

    public function test_twilio_purchase_failure_stays_pending_for_an_admin_when_stripe_will_not_remove_the_charge(): void
    {
        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerContext($package);
        $this->createGbLocalCharge();

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('purchaseNumber')
            ->once()
            ->andThrow(new \RuntimeException('Twilio purchase failed'));
        $this->app->instance(TwilioService::class, $twilio);

        $billingService = Mockery::mock(\App\Services\SmsBillingService::class);
        $billingService->shouldReceive('addNumberSubscriptionItem')
            ->once()
            ->andReturn('si_sms_number_123');
        $billingService->shouldReceive('removeNumberSubscriptionItem')
            ->once()
            ->andThrow(new \RuntimeException('Stripe is down'));
        $this->app->instance(\App\Services\SmsBillingService::class, $billingService);

        $response = $this->actingAs($owner)
            ->withSession($this->offeredNumbers('GB:local', '+442080000000'))
            ->post(route('addons.sms.numbers.purchase'), [
                'country_iso' => 'GB',
                'number_type' => 'local',
                'phone_number' => '+442080000000',
            ]);

        $response->assertRedirect(route('addons.sms.index'));
        $response->assertSessionHas('error');

        $this->assertDatabaseHas('gym_sms_addons', [
            'gym_id' => $gym->id,
            'status' => 'inactive',
            'provisioning_status' => 'stripe_paid_twilio_pending',
            'stripe_subscription_item_id' => 'si_sms_number_123',
            'number_country_iso' => 'GB',
            'number_type' => 'local',
            'monthly_charge_amount_pence' => 2500,
        ]);
    }

    public function test_a_second_order_is_refused_while_an_unfinished_one_still_has_its_charge(): void
    {
        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerContext($package);
        $this->createGbLocalCharge();
        $this->createNumberOrder($gym, 'stripe_paid_twilio_pending');

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldNotReceive('purchaseNumber');
        $this->app->instance(TwilioService::class, $twilio);

        // A second subscription item would replace the stored id of the
        // first, which then bills with nothing pointing at it.
        $billingService = Mockery::mock(\App\Services\SmsBillingService::class);
        $billingService->shouldNotReceive('addNumberSubscriptionItem');
        $this->app->instance(\App\Services\SmsBillingService::class, $billingService);

        $response = $this->actingAs($owner)
            ->withSession($this->offeredNumbers('GB:local', '+442080000001'))
            ->post(route('addons.sms.numbers.purchase'), [
                'country_iso' => 'GB',
                'number_type' => 'local',
                'phone_number' => '+442080000001',
            ]);

        $response->assertRedirect(route('addons.sms.index'));
        $response->assertSessionHas('error');

        $this->assertDatabaseHas('gym_sms_addons', [
            'gym_id' => $gym->id,
            'provisioning_status' => 'stripe_paid_twilio_pending',
            'twilio_phone_number' => '+442080000000',
            'stripe_subscription_item_id' => 'si_sms_number_123',
        ]);
    }

    public function test_admin_can_cancel_a_failed_order_which_removes_the_charge_and_lets_the_gym_choose_again(): void
    {
        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerContext($package);
        $this->createNumberOrder($gym, 'failed');
        GymSmsAddon::query()->where('gym_id', $gym->id)->update(['credit_balance_pence' => 700]);

        $billingService = Mockery::mock(\App\Services\SmsBillingService::class);
        $billingService->shouldReceive('removeNumberSubscriptionItem')
            ->once()
            ->withArgs(static fn (GymSmsAddon $addon): bool => $addon->stripe_subscription_item_id === 'si_sms_number_123');
        $this->app->instance(\App\Services\SmsBillingService::class, $billingService);

        $admin = $this->createAdmin();

        $this->actingAs($admin)
            ->get(route('admin.sms-packages.provisioning'))
            ->assertOk()
            ->assertSee(route('admin.sms-packages.cancel', $gym));

        $response = $this->actingAs($admin)->post(route('admin.sms-packages.cancel', $gym));

        $response->assertRedirect(route('admin.sms-packages.provisioning'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('gym_sms_addons', [
            'gym_id' => $gym->id,
            'status' => 'inactive',
            'provisioning_status' => 'none',
            'twilio_phone_number' => null,
            'stripe_subscription_item_id' => null,
            'monthly_charge_amount_pence' => null,
            'credit_balance_pence' => 700,
        ]);

        $this->actingAs($owner)
            ->get(route('addons.sms.index'))
            ->assertOk()
            ->assertSee('Buy a number');
    }

    public function test_admin_cancel_leaves_the_order_alone_when_stripe_will_not_remove_the_charge(): void
    {
        $package = $this->createPackage();
        [$gym] = $this->createOwnerContext($package);
        $this->createNumberOrder($gym, 'failed');

        $billingService = Mockery::mock(\App\Services\SmsBillingService::class);
        $billingService->shouldReceive('removeNumberSubscriptionItem')
            ->once()
            ->andThrow(new \RuntimeException('Stripe is down'));
        $this->app->instance(\App\Services\SmsBillingService::class, $billingService);

        $response = $this->actingAs($this->createAdmin())->post(route('admin.sms-packages.cancel', $gym));

        $response->assertRedirect(route('admin.sms-packages.provisioning'));
        $response->assertSessionHas('error');

        $this->assertDatabaseHas('gym_sms_addons', [
            'gym_id' => $gym->id,
            'provisioning_status' => 'failed',
            'stripe_subscription_item_id' => 'si_sms_number_123',
        ]);
    }

    public function test_admin_cancel_does_not_touch_a_working_number(): void
    {
        $package = $this->createPackage();
        [$gym] = $this->createOwnerContext($package);
        $this->createNumberOrder($gym, 'complete', 'active');

        $billingService = Mockery::mock(\App\Services\SmsBillingService::class);
        $billingService->shouldNotReceive('removeNumberSubscriptionItem');
        $this->app->instance(\App\Services\SmsBillingService::class, $billingService);

        $response = $this->actingAs($this->createAdmin())->post(route('admin.sms-packages.cancel', $gym));

        $response->assertRedirect(route('admin.sms-packages.provisioning'));
        $response->assertSessionHas('error');

        $this->assertDatabaseHas('gym_sms_addons', [
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'stripe_subscription_item_id' => 'si_sms_number_123',
        ]);
    }

    public function test_purchase_refuses_a_number_the_search_did_not_offer_for_that_country_and_type(): void
    {
        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerContext($package);

        SmsNumberChargeConfig::query()->create([
            'country_iso' => 'GB',
            'number_type' => 'local',
            'monthly_charge_pence' => 200,
            'stripe_price_id' => 'price_sms_number_gb_local',
            'is_visible' => true,
        ]);
        SmsNumberChargeConfig::query()->create([
            'country_iso' => 'US',
            'number_type' => 'toll_free',
            'monthly_charge_pence' => 1500,
            'stripe_price_id' => 'price_sms_number_us_toll_free',
            'is_visible' => true,
        ]);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('searchNumbers')
            ->andReturnUsing(static fn (array $filters): array => [[
                'phone_number' => $filters['country'] === 'US' ? '+18005550123' : '+442080000000',
            ]]);
        $twilio->shouldNotReceive('purchaseNumber');
        $this->app->instance(TwilioService::class, $twilio);

        $billingService = Mockery::mock(\App\Services\SmsBillingService::class);
        $billingService->shouldNotReceive('addNumberSubscriptionItem');
        $this->app->instance(\App\Services\SmsBillingService::class, $billingService);

        // The owner has searched both options, so the US toll-free number is
        // one they were offered, but at the US toll-free price.
        $this->actingAs($owner)
            ->postJson(route('addons.sms.numbers.search'), ['country_iso' => 'GB', 'number_type' => 'local'])
            ->assertOk();
        $this->actingAs($owner)
            ->postJson(route('addons.sms.numbers.search'), ['country_iso' => 'US', 'number_type' => 'toll_free'])
            ->assertOk();

        $response = $this->actingAs($owner)
            ->post(route('addons.sms.numbers.purchase'), [
                'country_iso' => 'GB',
                'number_type' => 'local',
                'phone_number' => '+18005550123',
            ]);

        $response->assertRedirect(route('addons.sms.index'));
        $response->assertSessionHas('error');

        $this->assertDatabaseMissing('gym_sms_addons', [
            'gym_id' => $gym->id,
        ]);
    }

    public function test_purchase_goes_through_for_a_number_the_search_offered(): void
    {
        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerContext($package);

        SmsNumberChargeConfig::query()->create([
            'country_iso' => 'GB',
            'number_type' => 'local',
            'monthly_charge_pence' => 2500,
            'stripe_price_id' => 'price_sms_number_gb_local',
            'is_visible' => true,
        ]);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('searchNumbers')
            ->once()
            ->andReturn([['phone_number' => '+442080000000']]);
        $twilio->shouldReceive('purchaseNumber')
            ->once()
            ->andReturn((object) [
                'sid' => 'PN123',
                'phoneNumber' => '+442080000000',
                'messagingServiceSid' => 'MG123',
            ]);
        $this->app->instance(TwilioService::class, $twilio);

        $billingService = Mockery::mock(\App\Services\SmsBillingService::class);
        $billingService->shouldReceive('addNumberSubscriptionItem')
            ->once()
            ->with(Mockery::type(Gym::class), 'price_sms_number_gb_local')
            ->andReturn('si_sms_number_123');
        $this->app->instance(\App\Services\SmsBillingService::class, $billingService);

        $this->actingAs($owner)
            ->postJson(route('addons.sms.numbers.search'), ['country_iso' => 'gb', 'number_type' => 'local'])
            ->assertOk();

        $response = $this->actingAs($owner)
            ->post(route('addons.sms.numbers.purchase'), [
                'country_iso' => 'GB',
                'number_type' => 'local',
                'phone_number' => '+442080000000',
            ]);

        $response->assertRedirect(route('addons.sms.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('gym_sms_addons', [
            'gym_id' => $gym->id,
            'status' => 'active',
            'twilio_phone_number' => '+442080000000',
            'number_country_iso' => 'GB',
            'number_type' => 'local',
        ]);
    }

    /**
     * The session a number search leaves behind: the numbers it returned,
     * under the country and type that were searched.
     *
     * @return array<string, array<string, array<int, string>>>
     */
    private function offeredNumbers(string $countryAndType, string $phoneNumber): array
    {
        return ['sms_number_search_offers' => [$countryAndType => [$phoneNumber]]];
    }

    private function createGbLocalCharge(): void
    {
        SmsNumberChargeConfig::query()->create([
            'country_iso' => 'GB',
            'number_type' => 'local',
            'monthly_charge_pence' => 2500,
            'stripe_price_id' => 'price_sms_number_gb_local',
            'is_visible' => true,
        ]);
    }

    /**
     * A number order whose monthly charge is on the gym's subscription.
     */
    private function createNumberOrder(Gym $gym, string $provisioningStatus, string $status = 'inactive'): GymSmsAddon
    {
        return GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => $status,
            'provisioning_status' => $provisioningStatus,
            'twilio_phone_number' => '+442080000000',
            'number_country_iso' => 'GB',
            'number_type' => 'local',
            'stripe_subscription_item_id' => 'si_sms_number_123',
            'monthly_charge_amount_pence' => 2500,
        ]);
    }

    private function createAdmin(): User
    {
        return User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function createOwnerContext(GymPackage $package): array
    {
        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'billing_currency' => 'GBP',
            'stripe_customer_id' => 'cus_sms_123',
            'stripe_subscription_id' => 'sub_sms_123',
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        return [$gym, $owner];
    }

    private function createPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'sms-number',
            'name' => 'SMS Number',
            'description' => 'SMS number package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);
    }
}
