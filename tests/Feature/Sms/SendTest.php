<?php

namespace Tests\Feature\Sms;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymSmsAddon;
use App\Models\SmsDestinationRate;
use App\Models\User;
use App\Services\TwilioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class SendTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_send_deducts_balance_records_message_and_ledger(): void
    {
        $package = $this->createPackage();
        [$gym, $owner, $member] = $this->createOwnerAndMember($package);

        SmsDestinationRate::query()->create([
            'iso_code' => 'GB',
            'country_name' => 'United Kingdom',
            'rate_pence_per_segment' => 5,
            'source_price_gbp' => '0.050000',
            'is_active' => true,
        ]);

        $addon = GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000000',
            'twilio_messaging_service_sid' => 'MG123',
            'credit_balance_pence' => 100,
        ]);

        $body = str_repeat('a', 161);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')
            ->once()
            ->with('+447700900123', $body, [
                'messagingServiceSid' => 'MG123',
            ])
            ->andReturn((object) [
                'sid' => 'SM123',
                'status' => 'queued',
            ]);
        $this->app->instance(TwilioService::class, $twilio);

        $response = $this->actingAs($owner)->postJson(route('addons.sms.send', $member), [
            'body' => $body,
        ]);

        $response->assertOk();
        $response->assertJsonPath('message.twilio_message_sid', 'SM123');
        $response->assertJsonPath('message.amount_deducted_pence', 10);

        $addon->refresh();
        $this->assertSame(90, (int) $addon->credit_balance_pence);

        $this->assertDatabaseHas('sms_messages', [
            'gym_sms_addon_id' => $addon->id,
            'member_user_id' => $member->id,
            'twilio_message_sid' => 'SM123',
            'segments' => 2,
            'amount_deducted_pence' => 10,
        ]);

        $this->assertDatabaseHas('sms_credit_ledger', [
            'gym_sms_addon_id' => $addon->id,
            'type' => 'deduction',
            'amount_pence' => -10,
            'balance_after_pence' => 90,
            'reference' => 'SM123',
        ]);
    }

    public function test_send_is_blocked_when_balance_is_insufficient(): void
    {
        $package = $this->createPackage();
        [$gym, $owner, $member] = $this->createOwnerAndMember($package);

        SmsDestinationRate::query()->create([
            'iso_code' => 'GB',
            'country_name' => 'United Kingdom',
            'rate_pence_per_segment' => 5,
            'source_price_gbp' => '0.050000',
            'is_active' => true,
        ]);

        GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000000',
            'credit_balance_pence' => 4,
        ]);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldNotReceive('sendMessage');
        $this->app->instance(TwilioService::class, $twilio);

        $this->actingAs($owner)
            ->postJson(route('addons.sms.send', $member), [
                'body' => 'Hello member',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Insufficient SMS credit balance.');
    }

    public function test_send_is_blocked_for_member_without_sms_consent(): void
    {
        $package = $this->createPackage();
        [$gym, $owner, $member] = $this->createOwnerAndMember($package, [
            'sms_consent_given_at' => null,
        ]);

        SmsDestinationRate::query()->create([
            'iso_code' => 'GB',
            'country_name' => 'United Kingdom',
            'rate_pence_per_segment' => 5,
            'source_price_gbp' => '0.050000',
            'is_active' => true,
        ]);

        GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000000',
            'credit_balance_pence' => 100,
        ]);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldNotReceive('sendMessage');
        $this->app->instance(TwilioService::class, $twilio);

        $this->actingAs($owner)
            ->postJson(route('addons.sms.send', $member), [
                'body' => 'Hello member',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Member has not consented to SMS.');
    }

    public function test_successful_send_works_with_messaging_service_only_addon(): void
    {
        $package = $this->createPackage();
        [$gym, $owner, $member] = $this->createOwnerAndMember($package);

        SmsDestinationRate::query()->create([
            'iso_code' => 'GB',
            'country_name' => 'United Kingdom',
            'rate_pence_per_segment' => 5,
            'source_price_gbp' => '0.050000',
            'is_active' => true,
        ]);

        $addon = GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => null,
            'twilio_messaging_service_sid' => 'MGALPHA123',
            'credit_balance_pence' => 100,
        ]);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')
            ->once()
            ->with('+447700900123', 'Hello from alpha sender', [
                'messagingServiceSid' => 'MGALPHA123',
            ])
            ->andReturn((object) [
                'sid' => 'SMALPHA123',
                'status' => 'queued',
            ]);
        $this->app->instance(TwilioService::class, $twilio);

        $response = $this->actingAs($owner)->postJson(route('addons.sms.send', $member), [
            'body' => 'Hello from alpha sender',
        ]);

        $response->assertOk();
        $response->assertJsonPath('message.twilio_message_sid', 'SMALPHA123');

        $addon->refresh();
        $this->assertSame(95, (int) $addon->credit_balance_pence);

        $this->assertDatabaseHas('sms_messages', [
            'gym_sms_addon_id' => $addon->id,
            'member_user_id' => $member->id,
            'twilio_message_sid' => 'SMALPHA123',
            'from_number' => '',
        ]);
    }

    /**
     * @param array<string, mixed> $memberOverrides
     * @return array{0: Gym, 1: User, 2: User}
     */
    private function createOwnerAndMember(GymPackage $package, array $memberOverrides = []): array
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

        $member = User::factory()->member()->create(array_merge([
            'gym_id' => $gym->id,
            'phone' => '+447700900123',
            'phone_verified_at' => now(),
            'sms_consent_given_at' => now(),
            'sms_opted_out_at' => null,
        ], $memberOverrides));

        return [$gym, $owner, $member];
    }

    private function createPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'sms-send',
            'name' => 'SMS Send',
            'description' => 'SMS send package',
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
