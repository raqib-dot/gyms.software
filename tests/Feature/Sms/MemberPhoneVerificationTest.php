<?php

namespace Tests\Feature\Sms;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymSmsAddon;
use App\Models\SmsDestinationRate;
use App\Models\User;
use App\Services\TwilioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Mockery;
use Tests\TestCase;

class MemberPhoneVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_sending_phone_verification_otp_deducts_sms_credit_and_verifying_code_marks_member_as_verified(): void
    {
        Cache::flush();
        RateLimiter::clear('sms-verification-test');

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
            'twilio_messaging_service_sid' => 'MGOTP123',
            'credit_balance_pence' => 100,
        ]);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')
            ->once()
            ->with('+447700900123', Mockery::type('string'), [
                'messagingServiceSid' => 'MGOTP123',
            ])
            ->andReturn((object) [
                'sid' => 'SMOTP123',
                'status' => 'queued',
            ]);
        $this->app->instance(TwilioService::class, $twilio);

        $sendResponse = $this->actingAs($owner)
            ->post(route('members.sms-verification.send', $member));

        $sendResponse->assertRedirect(route('members.show', $member));
        $sendResponse->assertSessionHas('success');

        $addon->refresh();
        $this->assertSame(95, (int) $addon->credit_balance_pence);

        $member->refresh();
        $this->assertNull($member->phone_verified_at);

        $verifyResponse = $this->actingAs($owner)
            ->post(route('members.sms-verification.verify', $member), [
                'otp_code' => '123456',
            ]);

        $verifyResponse->assertRedirect(route('members.show', $member));
        $verifyResponse->assertSessionHas('success');

        $member->refresh();
        $this->assertNotNull($member->phone_verified_at);
    }

    public function test_sending_phone_verification_otp_works_with_messaging_service_only_addon(): void
    {
        Cache::flush();
        RateLimiter::clear('sms-verification-test');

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
            'twilio_messaging_service_sid' => 'MGOTPALPHA123',
            'credit_balance_pence' => 100,
        ]);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')
            ->once()
            ->with('+447700900123', Mockery::type('string'), [
                'messagingServiceSid' => 'MGOTPALPHA123',
            ])
            ->andReturn((object) [
                'sid' => 'SMOTPALPHA123',
                'status' => 'queued',
            ]);
        $this->app->instance(TwilioService::class, $twilio);

        $sendResponse = $this->actingAs($owner)
            ->post(route('members.sms-verification.send', $member));

        $sendResponse->assertRedirect(route('members.show', $member));
        $sendResponse->assertSessionHas('success');

        $addon->refresh();
        $this->assertSame(95, (int) $addon->credit_balance_pence);

        $this->assertDatabaseHas('sms_messages', [
            'gym_sms_addon_id' => $addon->id,
            'member_user_id' => $member->id,
            'twilio_message_sid' => 'SMOTPALPHA123',
            'from_number' => '',
        ]);
    }

    public function test_a_code_sent_to_one_number_does_not_verify_a_number_changed_afterwards(): void
    {
        Cache::flush();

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
            'twilio_messaging_service_sid' => 'MGOTP123',
            'credit_balance_pence' => 100,
        ]);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')
            ->once()
            ->with('+447700900123', Mockery::type('string'), ['messagingServiceSid' => 'MGOTP123'])
            ->andReturn((object) ['sid' => 'SMOTPCHG', 'status' => 'queued']);
        $this->app->instance(TwilioService::class, $twilio);

        $this->actingAs($owner)
            ->post(route('members.sms-verification.send', $member))
            ->assertSessionHas('success');

        // The member swaps the number before the code is typed in.
        $member->update(['phone' => '+447700900999']);

        $this->actingAs($owner)
            ->post(route('members.sms-verification.verify', $member), ['otp_code' => '123456'])
            ->assertSessionHas('error', 'The phone number has changed since the code was sent. Request a new code.');

        $this->assertNull($member->fresh()->phone_verified_at);
    }

    /**
     * @return array{0: Gym, 1: User, 2: User}
     */
    private function createOwnerAndMember(GymPackage $package): array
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

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'phone' => '+447700900123',
            'phone_verified_at' => null,
            'sms_consent_given_at' => now(),
            'sms_opted_out_at' => null,
        ]);

        return [$gym, $owner, $member];
    }

    private function createPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'sms-verification',
            'name' => 'SMS Verification',
            'description' => 'SMS verification package',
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
