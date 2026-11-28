<?php

namespace Tests\Feature\Sms;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymSmsAddon;
use App\Models\User;
use App\Services\TwilioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class AlphaSenderSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_save_alpha_sender_id_for_sms_addon(): void
    {
        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwner($package);

        GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000000',
            'twilio_messaging_service_sid' => 'MG123',
            'credit_balance_pence' => 100,
        ]);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('replaceAlphaSender')
            ->once()
            ->with('MG123', 'FITGYM')
            ->andReturn('AI123');
        $this->app->instance(TwilioService::class, $twilio);

        $response = $this->actingAs($owner)->put(route('addons.sms.alpha-sender.update'), [
            'alpha_sender_id' => 'FITGYM',
        ]);

        $response->assertRedirect(route('addons.sms.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('gym_sms_addons', [
            'gym_id' => $gym->id,
            'alpha_sender_id' => 'FITGYM',
            'alpha_sender_status' => 'ready',
            'twilio_alpha_sender_sid' => 'AI123',
        ]);
    }

    public function test_owner_can_request_country_registration_for_alpha_sender(): void
    {
        $package = $this->createPackage();
        [$gym, $owner] = $this->createOwner($package);

        GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000000',
            'twilio_messaging_service_sid' => 'MG123',
            'alpha_sender_id' => 'FITGYM',
            'alpha_sender_status' => 'ready',
            'credit_balance_pence' => 100,
        ]);

        $twilio = Mockery::mock(TwilioService::class);
        $this->app->instance(TwilioService::class, $twilio);

        $response = $this->actingAs($owner)->post(route('addons.sms.alpha-sender.registrations.store'), [
            'country_iso' => 'IN',
        ]);

        $response->assertRedirect(route('addons.sms.index'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('gym_sms_alpha_sender_registrations', [
            'country_iso' => 'IN',
            'sender_id' => 'FITGYM',
            'status' => 'requested',
        ]);

        $this->assertDatabaseHas('gym_sms_addons', [
            'gym_id' => $gym->id,
            'alpha_sender_status' => 'pending_review',
        ]);
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function createOwner(GymPackage $package): array
    {
        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'billing_currency' => 'GBP',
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
            'code' => 'sms-alpha-sender',
            'name' => 'SMS Alpha Sender',
            'description' => 'SMS alpha sender package',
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
