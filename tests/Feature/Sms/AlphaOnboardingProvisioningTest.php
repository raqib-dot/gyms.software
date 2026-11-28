<?php

namespace Tests\Feature\Sms;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use App\Services\TwilioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class AlphaOnboardingProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_supported_reach_gym_can_provision_alpha_first_sms_addon_without_buying_a_number(): void
    {
        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwnerContext($package, [
            'country' => 'GB',
        ]);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('createMessagingService')
            ->once()
            ->andReturn((object) [
                'messagingServiceSid' => 'MGALPHA123',
            ]);
        $this->app->instance(TwilioService::class, $twilio);

        $response = $this->actingAs($owner)
            ->post(route('addons.sms.alpha-onboarding.store'));

        $response->assertRedirect(route('addons.sms.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('gym_sms_addons', [
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_messaging_service_sid' => 'MGALPHA123',
            'twilio_phone_number' => null,
            'twilio_phone_number_sid' => null,
            'stripe_subscription_item_id' => null,
        ]);
    }

    /**
     * @param array<string, mixed> $gymOverrides
     * @return array{0: Gym, 1: User}
     */
    private function createOwnerContext(GymPackage $package, array $gymOverrides = []): array
    {
        $gym = Gym::factory()->subscribed()->create(array_merge([
            'gym_package_id' => $package->id,
            'billing_currency' => 'GBP',
            'stripe_customer_id' => 'cus_sms_123',
            'stripe_subscription_id' => 'sub_sms_123',
        ], $gymOverrides));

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
            'code' => 'sms-alpha-first',
            'name' => 'SMS Alpha First',
            'description' => 'SMS alpha-first package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [
                'reach' => true,
                'reach_enabled' => true,
            ],
            'limits' => [],
        ]);
    }
}
