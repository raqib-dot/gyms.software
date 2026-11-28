<?php

namespace Tests\Feature\Sms;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\SmsTopupProduct;
use App\Models\User;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

// Alias mocks replace real Stripe classes for the rest of the process, which
// breaks later tests that use the real ones, so each test runs on its own.
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class TopUpTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_redirects_to_stripe_session_url(): void
    {
        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerContext($package);

        $product = SmsTopupProduct::query()->create([
            'name' => 'GBP 10 SMS Credits',
            'credit_amount_pence' => 1000,
            'price_pence' => 1000,
            'stripe_price_id' => 'price_sms_topup_1000',
            'is_active' => true,
            'display_order' => 1,
        ]);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_sms',
            'secret' => 'sk_test_sms',
            'webhook_secret' => 'whsec_sms',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $checkoutSession = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkoutSession->shouldReceive('create')
            ->once()
            ->andReturn((object) [
                'url' => 'https://checkout.stripe.test/session_sms_topup',
            ]);

        $this->actingAs($owner)
            ->post(route('addons.sms.topup.checkout'), [
                'sms_topup_product_id' => $product->id,
            ])
            ->assertRedirect('https://checkout.stripe.test/session_sms_topup');
    }

    public function test_success_callback_applies_top_up_to_sms_balance(): void
    {
        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerContext($package);

        $product = SmsTopupProduct::query()->create([
            'name' => 'GBP 10 SMS Credits',
            'credit_amount_pence' => 1000,
            'price_pence' => 1000,
            'stripe_price_id' => 'price_sms_topup_1000',
            'is_active' => true,
            'display_order' => 1,
        ]);

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->once()->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_sms',
            'secret' => 'sk_test_sms',
            'webhook_secret' => 'whsec_sms',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        $checkoutSession = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkoutSession->shouldReceive('retrieve')
            ->once()
            ->with('cs_test_sms_topup')
            ->andReturn((object) [
                'id' => 'cs_test_sms_topup',
                'payment_status' => 'paid',
                'metadata' => (object) [
                    'gym_id' => (string) $gym->id,
                    'sms_topup_product_id' => (string) $product->id,
                ],
            ]);

        $response = $this->actingAs($owner)
            ->get(route('addons.sms.topup.success', ['session_id' => 'cs_test_sms_topup']));

        $response->assertRedirect(route('addons.sms.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('gym_sms_addons', [
            'gym_id' => $gym->id,
            'credit_balance_pence' => 1000,
        ]);

        $this->assertDatabaseHas('sms_credit_ledger', [
            'type' => 'topup',
            'amount_pence' => 1000,
            'balance_after_pence' => 1000,
            'reference' => 'cs_test_sms_topup',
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
            'code' => 'sms-topup',
            'name' => 'SMS Topup',
            'description' => 'SMS topup package',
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
