<?php

namespace Tests\Feature\Sms;

use App\Models\Gym;
use App\Models\GymSmsAddon;
use App\Models\User;
use App\Services\TwilioConfigService;
use App\Services\TwilioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Twilio\Security\RequestValidator;
use Mockery;
use Tests\TestCase;

class WebhookSignatureResolvedConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_webhook_signature_validation_uses_resolved_twilio_auth_token(): void
    {
        $config = Mockery::mock(TwilioConfigService::class);
        $config->shouldReceive('resolveConfig')
            ->once()
            ->andReturn([
                'account_sid' => 'ACcluster',
                'auth_token' => 'resolved-auth-token',
                'webhook_base_url' => 'https://cluster-admin.example.test',
            ]);
        $this->app->instance(TwilioConfigService::class, $config);

        $url = 'https://cluster-admin.example.test/webhooks/twilio/inbound';
        $params = [
            'From' => '+441234567890',
            'To' => '+449999999999',
            'Body' => 'STOP',
        ];

        URL::forceRootUrl('https://cluster-admin.example.test');

        $signature = (new RequestValidator('resolved-auth-token'))->computeSignature($url, $params);

        $request = Request::create('/webhooks/twilio/inbound', 'POST', $params, [], [], [
            'HTTP_HOST' => 'cluster-admin.example.test',
            'HTTP_X_TWILIO_SIGNATURE' => $signature,
            'HTTPS' => 'on',
        ]);

        $service = $this->app->make(TwilioService::class);

        $this->assertTrue($service->validateWebhookSignature($request));
    }

    public function test_a_stop_reply_with_a_trailing_space_passes_the_signature_check_and_opts_the_member_out(): void
    {
        $config = Mockery::mock(TwilioConfigService::class);
        $config->shouldReceive('resolveConfig')->andReturn([
            'account_sid' => 'ACcluster',
            'auth_token' => 'resolved-auth-token',
            'webhook_base_url' => 'https://cluster-admin.example.test',
        ]);
        $this->app->instance(TwilioConfigService::class, $config);

        $gym = Gym::factory()->create(['country' => 'GB']);
        GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+449999999999',
            'credit_balance_pence' => 0,
        ]);
        // Stored as typed, with spaces.
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'phone' => '+44 7700 900123',
            'phone_verified_at' => now(),
            'sms_consent_given_at' => now(),
            'sms_opted_out_at' => null,
        ]);

        // A keyboard suggestion leaves a space after the word. Twilio signs
        // the text exactly as sent, and TrimStrings changes the POST fields.
        $params = [
            'MessageSid' => 'SMinbound1',
            'From' => '+447700900123',
            'To' => '+449999999999',
            'Body' => 'Stop ',
            'FromCity' => '',
        ];
        $url = 'https://cluster-admin.example.test/webhooks/twilio/inbound';
        $signature = (new RequestValidator('resolved-auth-token'))->computeSignature($url, $params);

        $this->call('POST', $url, $params, [], [], [
            'HTTP_X_TWILIO_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], http_build_query($params))->assertOk();

        $this->assertNotNull($member->fresh()->sms_opted_out_at);
        $this->assertDatabaseHas('sms_messages', [
            'twilio_message_sid' => 'SMinbound1',
            'direction' => 'inbound',
            'member_user_id' => $member->id,
        ]);

        // A forged request still fails.
        $this->call('POST', $url, $params, [], [], [
            'HTTP_X_TWILIO_SIGNATURE' => 'not-a-signature',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], http_build_query($params))->assertForbidden();
    }

    public function test_a_request_signed_with_an_empty_key_is_refused_while_the_twilio_auth_token_is_blank(): void
    {
        $config = Mockery::mock(TwilioConfigService::class);
        $config->shouldReceive('resolveConfig')->andReturn([
            'account_sid' => 'ACcluster',
            'auth_token' => '',
            'webhook_base_url' => 'https://cluster-admin.example.test',
        ]);
        $this->app->instance(TwilioConfigService::class, $config);

        $gym = Gym::factory()->create(['country' => 'GB']);
        GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+449999999999',
            'credit_balance_pence' => 0,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'phone' => '+447700900123',
            'phone_verified_at' => now(),
            'sms_consent_given_at' => now(),
            'sms_opted_out_at' => null,
        ]);

        // Anyone can work out a signature when the key is an empty string.
        $params = [
            'MessageSid' => 'SMforged1',
            'From' => '+447700900123',
            'To' => '+449999999999',
            'Body' => 'STOP',
        ];
        $url = 'https://cluster-admin.example.test/webhooks/twilio/inbound';
        $signature = (new RequestValidator(''))->computeSignature($url, $params);

        $this->call('POST', $url, $params, [], [], [
            'HTTP_X_TWILIO_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], http_build_query($params))->assertForbidden();

        $this->assertNull($member->fresh()->sms_opted_out_at);
        $this->assertDatabaseMissing('sms_messages', ['twilio_message_sid' => 'SMforged1']);
    }
}
