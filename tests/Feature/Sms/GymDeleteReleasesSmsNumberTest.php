<?php

namespace Tests\Feature\Sms;

use App\Models\Gym;
use App\Models\GymSmsAddon;
use App\Models\User;
use App\Services\GymDataPurgeService;
use App\Services\TwilioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;
use Twilio\Exceptions\RestException;

/**
 * A gym's bought SMS number is rented from Twilio by the month, and the gym's
 * gym_sms_addons row is the only place its SID is kept. Deleting the gym has
 * to hand the number back before that row goes.
 */
class GymDeleteReleasesSmsNumberTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');
    }

    public function test_deleting_a_gym_releases_its_sms_number_in_twilio(): void
    {
        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('releaseNumber')->once()->with('PN123');
        $this->app->instance(TwilioService::class, $twilio);

        $gym = Gym::factory()->create();
        $this->createNumberAddon($gym);

        $this->actingAs(User::factory()->softwareAdmin()->create(['gym_id' => null]))
            ->delete(route('admin.gyms.destroy', $gym))
            ->assertRedirect(route('admin.gyms.index'));

        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
        $this->assertDatabaseMissing('gym_sms_addons', ['gym_id' => $gym->id]);
    }

    public function test_the_gym_is_kept_when_twilio_does_not_release_the_number(): void
    {
        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('releaseNumber')->once()->with('PN123')
            ->andThrow(new RuntimeException('Twilio is not answering.'));
        $this->app->instance(TwilioService::class, $twilio);

        $gym = Gym::factory()->create();
        $this->createNumberAddon($gym);

        $response = $this->actingAs(User::factory()->softwareAdmin()->create(['gym_id' => null]))
            ->delete(route('admin.gyms.destroy', $gym));

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('error', "Gym delete failed: Twilio did not release the gym's SMS number +442080000000 (PN123): Twilio is not answering. "
            .'Try again, or release the number in the Twilio console first.');

        // The row with the SID stays, so deleting again can retry.
        $this->assertDatabaseHas('gyms', ['id' => $gym->id]);
        $this->assertDatabaseHas('gym_sms_addons', ['gym_id' => $gym->id, 'twilio_phone_number_sid' => 'PN123']);
    }

    public function test_a_number_twilio_no_longer_has_does_not_block_the_delete(): void
    {
        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('releaseNumber')->once()->with('PN123')
            ->andThrow(new RestException('The requested resource was not found', 20404, 404));
        $this->app->instance(TwilioService::class, $twilio);

        $gym = Gym::factory()->create();
        $this->createNumberAddon($gym);

        $this->actingAs(User::factory()->softwareAdmin()->create(['gym_id' => null]))
            ->delete(route('admin.gyms.destroy', $gym))
            ->assertRedirect(route('admin.gyms.index'));

        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
    }

    public function test_the_number_is_kept_when_the_old_copy_of_a_moved_gym_is_purged(): void
    {
        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldNotReceive('releaseNumber');
        $this->app->instance(TwilioService::class, $twilio);

        $gym = Gym::factory()->create();
        $this->createNumberAddon($gym);

        $purge = app(GymDataPurgeService::class)->purgeSingleDbGym($gym, afterMigration: true);

        $this->assertTrue($purge['success']);
        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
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
            'monthly_charge_amount_pence' => 2500,
            'credit_balance_pence' => 5000,
        ]);
    }
}
