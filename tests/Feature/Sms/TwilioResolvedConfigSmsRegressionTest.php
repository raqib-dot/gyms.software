<?php

namespace Tests\Feature\Sms;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\SmsNumberChargeConfig;
use App\Models\User;
use App\Services\SmsBillingService;
use App\Services\TwilioConfigService;
use App\Services\TwilioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class TwilioResolvedConfigSmsRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_number_purchase_uses_resolved_twilio_webhook_base_url_for_callbacks(): void
    {
        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerContext($package);

        SmsNumberChargeConfig::query()->create([
            'country_iso' => 'GB',
            'number_type' => 'local',
            'monthly_charge_pence' => 999,
            'stripe_price_id' => 'price_sms_number',
            'is_visible' => true,
        ]);

        $billing = Mockery::mock(SmsBillingService::class);
        $billing->shouldReceive('addNumberSubscriptionItem')
            ->once()
            ->andReturn('si_sms_number');
        $this->app->instance(SmsBillingService::class, $billing);

        $config = Mockery::mock(TwilioConfigService::class);
        $config->shouldReceive('resolveConfig')
            ->once()
            ->andReturn([
                'account_sid' => 'ACcluster',
                'auth_token' => 'cluster-token',
                'webhook_base_url' => 'https://cluster-admin.example.test',
            ]);
        $this->app->instance(TwilioConfigService::class, $config);

        $capturedCallbackConfig = null;
        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('purchaseNumber')
            ->once()
            ->withArgs(function (string $phoneNumber, array $callbackConfig) use (&$capturedCallbackConfig): bool {
                $capturedCallbackConfig = $callbackConfig;

                return $phoneNumber === '+441234567890';
            })
            ->andReturn((object) [
                'sid' => 'PN123',
                'phoneNumber' => '+441234567890',
                'messagingServiceSid' => 'MG123',
            ]);
        $this->app->instance(TwilioService::class, $twilio);

        // A purchase is only taken for a number the owner's search returned.
        $response = $this->actingAs($owner)->withSession([
            'sms_number_search_offers' => ['GB:local' => ['+441234567890']],
        ])->post(route('addons.sms.numbers.purchase'), [
            'country_iso' => 'GB',
            'number_type' => 'local',
            'phone_number' => '+441234567890',
        ]);

        $response->assertRedirect(route('addons.sms.index'));
        $response->assertSessionHas('success');
        $this->assertIsArray($capturedCallbackConfig);
        $this->assertSame('https://cluster-admin.example.test/webhooks/twilio/inbound', $capturedCallbackConfig['sms_url'] ?? null);
        $this->assertSame('https://cluster-admin.example.test/webhooks/twilio/status', $capturedCallbackConfig['status_callback'] ?? null);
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
            'code' => 'sms-cluster',
            'name' => 'SMS Cluster',
            'description' => 'SMS cluster package',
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
