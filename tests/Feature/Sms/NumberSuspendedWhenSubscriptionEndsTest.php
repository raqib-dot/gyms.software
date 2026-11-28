<?php

namespace Tests\Feature\Sms;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymSmsAddon;
use App\Models\SmsNumberChargeConfig;
use App\Models\User;
use App\Services\SmsBillingService;
use App\Services\TwilioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * The monthly charge for a gym's SMS number is an item on its platform
 * subscription. When that subscription ended and the gym subscribed again,
 * the number stayed on and nothing billed it.
 */
class NumberSuspendedWhenSubscriptionEndsTest extends TestCase
{
    use RefreshDatabase;

    public function test_number_is_switched_off_when_the_subscription_it_was_billed_on_ends(): void
    {
        [$gym] = $this->createOwnerContext();
        $addon = $this->createNumberAddon($gym);

        // What the customer.subscription.deleted webhook and the Stripe link
        // reset both write.
        $gym->update([
            'stripe_subscription_id' => null,
            'subscription_status' => 'cancelled',
        ]);

        $addon->refresh();
        $this->assertSame('suspended', $addon->status);
        $this->assertNull($addon->stripe_subscription_item_id);
        $this->assertFalse($addon->canSend());
        // The number is kept so the owner can turn it back on.
        $this->assertSame('+442080000000', $addon->twilio_phone_number);
        $this->assertSame('PN123', $addon->twilio_phone_number_sid);
        $this->assertSame(5000, (int) $addon->credit_balance_pence);
    }

    public function test_number_is_switched_off_when_the_gym_moves_to_a_new_subscription(): void
    {
        [$gym] = $this->createOwnerContext();
        $addon = $this->createNumberAddon($gym);

        $gym->update(['stripe_subscription_id' => 'sub_sms_replacement']);

        $addon->refresh();
        $this->assertSame('suspended', $addon->status);
        $this->assertNull($addon->stripe_subscription_item_id);
    }

    public function test_number_stays_on_when_the_gym_changes_but_keeps_its_subscription(): void
    {
        [$gym] = $this->createOwnerContext();
        $addon = $this->createNumberAddon($gym);

        $gym->update([
            'name' => 'Renamed Gym',
            'subscription_status' => 'cancelling',
        ]);

        $addon->refresh();
        $this->assertSame('active', $addon->status);
        $this->assertSame('si_sms_number_old', $addon->stripe_subscription_item_id);
    }

    public function test_sender_name_texting_with_no_monthly_charge_stays_on_when_the_subscription_ends(): void
    {
        [$gym] = $this->createOwnerContext();
        $addon = GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_messaging_service_sid' => 'MG123',
            'credit_balance_pence' => 5000,
        ]);

        $gym->update(['stripe_subscription_id' => null]);

        $this->assertSame('active', $addon->refresh()->status);
    }

    public function test_owner_turns_the_number_back_on_and_the_charge_joins_the_new_subscription(): void
    {
        [$gym, $owner] = $this->createOwnerContext();
        $addon = $this->createNumberAddon($gym);
        $this->createChargeConfig(2700);

        $gym->update(['stripe_subscription_id' => null]);
        $gym->update(['stripe_subscription_id' => 'sub_sms_replacement']);
        $this->assertSame('suspended', $addon->refresh()->status);

        $billingService = Mockery::mock(SmsBillingService::class);
        $billingService->shouldReceive('addNumberSubscriptionItem')
            ->once()
            ->with(Mockery::on(fn (Gym $billed): bool => $billed->stripe_subscription_id === 'sub_sms_replacement'), 'price_sms_number_gb_local')
            ->andReturn('si_sms_number_new');
        $this->app->instance(SmsBillingService::class, $billingService);

        // The gym already rents this number, so nothing is bought from Twilio.
        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldNotReceive('purchaseNumber');
        $this->app->instance(TwilioService::class, $twilio);

        $response = $this->actingAs($owner)->post(route('addons.sms.numbers.resume'));

        $response->assertRedirect(route('addons.sms.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('gym_sms_addons', [
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000000',
            'twilio_phone_number_sid' => 'PN123',
            'stripe_subscription_item_id' => 'si_sms_number_new',
            'monthly_charge_amount_pence' => 2700,
        ]);
    }

    public function test_number_cannot_be_turned_back_on_while_the_gym_has_no_plan(): void
    {
        [$gym, $owner] = $this->createOwnerContext();
        $addon = $this->createNumberAddon($gym);
        $this->createChargeConfig(2500);

        $gym->update(['stripe_subscription_id' => null]);

        $billingService = Mockery::mock(SmsBillingService::class);
        $billingService->shouldNotReceive('addNumberSubscriptionItem');
        $this->app->instance(SmsBillingService::class, $billingService);

        $response = $this->actingAs($owner)->post(route('addons.sms.numbers.resume'));

        $response->assertRedirect(route('addons.sms.index'));
        $response->assertSessionHas('error');
        $this->assertSame('suspended', $addon->refresh()->status);
    }

    public function test_a_number_that_is_on_is_not_charged_a_second_time(): void
    {
        [$gym, $owner] = $this->createOwnerContext();
        $addon = $this->createNumberAddon($gym);
        $this->createChargeConfig(2500);

        $billingService = Mockery::mock(SmsBillingService::class);
        $billingService->shouldNotReceive('addNumberSubscriptionItem');
        $this->app->instance(SmsBillingService::class, $billingService);

        $response = $this->actingAs($owner)->post(route('addons.sms.numbers.resume'));

        $response->assertRedirect(route('addons.sms.index'));
        $response->assertSessionHas('error');
        $this->assertSame('si_sms_number_old', $addon->refresh()->stripe_subscription_item_id);
    }

    public function test_a_second_number_cannot_be_bought_while_the_first_is_switched_off(): void
    {
        [$gym, $owner] = $this->createOwnerContext();
        $addon = $this->createNumberAddon($gym);
        $this->createChargeConfig(2500);

        $gym->update(['stripe_subscription_id' => 'sub_sms_replacement']);

        $billingService = Mockery::mock(SmsBillingService::class);
        $billingService->shouldNotReceive('addNumberSubscriptionItem');
        $this->app->instance(SmsBillingService::class, $billingService);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldNotReceive('purchaseNumber');
        $this->app->instance(TwilioService::class, $twilio);

        $response = $this->actingAs($owner)
            ->withSession(['sms_number_search_offers' => ['GB:local' => ['+442080000999']]])
            ->post(route('addons.sms.numbers.purchase'), [
                'country_iso' => 'GB',
                'number_type' => 'local',
                'phone_number' => '+442080000999',
            ]);

        $response->assertRedirect(route('addons.sms.index'));
        $response->assertSessionHas('error');
        $this->assertSame('+442080000000', $addon->refresh()->twilio_phone_number);
    }

    public function test_sms_page_offers_to_turn_a_switched_off_number_back_on(): void
    {
        [$gym, $owner] = $this->createOwnerContext();
        $this->createNumberAddon($gym);
        $this->createChargeConfig(2700);

        $gym->update(['stripe_subscription_id' => 'sub_sms_replacement']);

        $this->actingAs($owner)
            ->get(route('addons.sms.index'))
            ->assertOk()
            ->assertSee('+442080000000')
            ->assertSee('GBP 27.00')
            ->assertSee(route('addons.sms.numbers.resume'))
            ->assertDontSee('Provisioning in progress');
    }

    private function createNumberAddon(Gym $gym): GymSmsAddon
    {
        return GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000000',
            'twilio_phone_number_sid' => 'PN123',
            'twilio_messaging_service_sid' => 'MG123',
            'number_country_iso' => 'GB',
            'number_type' => 'local',
            'stripe_subscription_item_id' => 'si_sms_number_old',
            'monthly_charge_amount_pence' => 2500,
            'credit_balance_pence' => 5000,
        ]);
    }

    private function createChargeConfig(int $monthlyChargePence): SmsNumberChargeConfig
    {
        return SmsNumberChargeConfig::query()->create([
            'country_iso' => 'GB',
            'number_type' => 'local',
            'monthly_charge_pence' => $monthlyChargePence,
            'stripe_price_id' => 'price_sms_number_gb_local',
            'is_visible' => true,
        ]);
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function createOwnerContext(): array
    {
        $package = GymPackage::query()->create([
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
}
