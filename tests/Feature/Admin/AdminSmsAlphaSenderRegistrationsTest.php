<?php

namespace Tests\Feature\Admin;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymSmsAddon;
use App\Models\User;
use App\Services\TwilioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class AdminSmsAlphaSenderRegistrationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_software_admin_can_view_alpha_sender_registrations(): void
    {
        [$registrationId, $admin] = $this->createRequestedRegistration();

        $response = $this->actingAs($admin)->get(route('admin.sms-packages.alpha-sender.registrations'));

        $response->assertOk();
        $response->assertSee('Alpha Sender Registrations');
        $response->assertSee('FITGYM');
        $response->assertSee('IN');
    }

    public function test_software_admin_can_view_alpha_sender_country_matrix(): void
    {
        [, $admin] = $this->createRequestedRegistration();

        $response = $this->actingAs($admin)->get(route('admin.sms-packages.alpha-sender.countries'));

        $response->assertOk();
        $response->assertSee('Alpha Sender Countries');
        $response->assertSee('India');
        $response->assertSee('United Kingdom');
    }

    public function test_software_admin_can_approve_alpha_sender_registration(): void
    {
        [$registrationId, $admin] = $this->createRequestedRegistration();

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('upsertDestinationAlphaSender')
            ->once()
            ->with('MG123', 'FITGYM', 'IN')
            ->andReturn('AIREG123');
        $this->app->instance(TwilioService::class, $twilio);

        $response = $this->actingAs($admin)->patch(route('admin.sms-packages.alpha-sender.registrations.update', $registrationId), [
            'status' => 'approved',
            'admin_notes' => 'Looks good.',
        ]);

        $response->assertRedirect(route('admin.sms-packages.alpha-sender.registrations'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('gym_sms_alpha_sender_registrations', [
            'id' => $registrationId,
            'status' => 'approved',
            'twilio_destination_alpha_sender_sid' => 'AIREG123',
            'admin_notes' => 'Looks good.',
        ]);
    }

    /**
     * @return array{0: int, 1: User}
     */
    private function createRequestedRegistration(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'sms-admin-alpha',
            'name' => 'SMS Admin Alpha',
            'description' => 'SMS admin alpha package',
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
        ]);

        $addonId = GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000000',
            'twilio_messaging_service_sid' => 'MG123',
            'alpha_sender_id' => 'FITGYM',
            'alpha_sender_status' => 'pending_review',
            'credit_balance_pence' => 100,
        ])->id;

        $registrationId = DB::table('gym_sms_alpha_sender_registrations')->insertGetId([
            'gym_sms_addon_id' => $addonId,
            'country_iso' => 'IN',
            'sender_id' => 'FITGYM',
            'status' => 'requested',
            'created_at' => now(),
            'updated_at' => now(),
            'submitted_at' => now(),
        ]);

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        return [$registrationId, $admin];
    }
}
