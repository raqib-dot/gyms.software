<?php

namespace Tests\Feature\Admin;

use App\Exceptions\Sms\SmsOperationException;
use App\Http\Controllers\Admin\AdminSmsSettingsController;
use App\Models\Gym;
use App\Models\GymSmsAddon;
use App\Models\ReachSmsTemplate;
use App\Models\Setting;
use App\Models\SmsCreditLedger;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\SmsAddonService;
use App\Services\SmsNotificationSettingsService;
use App\Services\SmsSendingPolicyService;
use App\Services\TwilioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminSmsSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    private function makeAddon(): GymSmsAddon
    {
        $gym = Gym::factory()->create();

        return GymSmsAddon::create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+447700900000',
            'credit_balance_pence' => 500,
        ]);
    }

    #[Test]
    public function sms_payload_is_included_on_the_sms_tab(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.index', ['tab' => 'sms']));

        $response->assertOk();
        $response->assertSee('"activeTab":"sms"', false);
        $response->assertSee('smsTab', false);
        $response->assertSee('account_sid', false);
        $response->assertSee('deliveryRate', false);
        $response->assertSee('opt_out_keywords', false);
    }

    #[Test]
    public function sms_payload_never_contains_the_auth_token(): void
    {
        Setting::set('services.twilio.auth_token', 'super-secret-twilio-token', 'encrypted');
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.index', ['tab' => 'sms']));

        $response->assertOk();
        $response->assertDontSee('super-secret-twilio-token', false);
        $response->assertSee('auth_token_set', false);
    }

    #[Test]
    public function non_admins_cannot_save_sms_settings(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->putJson(route('admin.settings.sms.update'), ['section' => 'gateway'])
            ->assertForbidden();
    }

    #[Test]
    public function gateway_section_saves_sid_and_keeps_masked_token(): void
    {
        Setting::set('services.twilio.auth_token', 'existing-token', 'encrypted');
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.sms.update'), [
            'section' => 'gateway',
            'account_sid' => 'AC00000000000000000000000000000000',
            'auth_token' => '********',
            'webhook_base_url' => 'https://admin.example.test/',
        ]);

        $response->assertOk();
        $this->assertSame('AC00000000000000000000000000000000', (string) Setting::get('services.twilio.account_sid'));
        $this->assertSame('https://admin.example.test', (string) Setting::get('services.twilio.webhook_base_url'));
        // The masked placeholder must keep the stored token, not overwrite it.
        $this->assertSame('existing-token', (string) Setting::get('services.twilio.auth_token'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.sms_settings_updated']);
    }

    #[Test]
    public function messaging_section_saves_sender_and_unicode_switch(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.sms.update'), [
            'section' => 'messaging',
            'platform_sender' => 'GYMSOFT',
            'platform_messaging_service_sid' => '',
            'unicode_enabled' => false,
        ]);

        $response->assertOk();
        $this->assertSame('GYMSOFT', (string) Setting::get('services.twilio.platform_sender'));
        $this->assertFalse(app(SmsSendingPolicyService::class)->unicodeEnabled());
    }

    #[Test]
    public function messaging_section_rejects_an_invalid_sender(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.sms.update'), [
            'section' => 'messaging',
            'platform_sender' => 'not a valid sender id!',
            'unicode_enabled' => true,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['platform_sender']);
    }

    #[Test]
    public function compliance_section_saves_keywords_and_quiet_hours(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.sms.update'), [
            'section' => 'compliance',
            'opt_out_keywords' => 'stop, unsub',
            'opt_in_keyword' => 'start',
            'quiet_hours_enabled' => true,
            'quiet_hours_from' => '21:30',
            'quiet_hours_to' => '07:30',
        ]);

        $response->assertOk();
        $policy = app(SmsSendingPolicyService::class);
        $this->assertSame(['STOP', 'UNSUB'], $policy->optOutKeywords());
        $this->assertSame('START', $policy->optInKeyword());
        $this->assertTrue($policy->quietHoursEnabled());
        $this->assertSame('21:30', $policy->quietHoursFrom());
    }

    #[Test]
    public function opt_in_keyword_cannot_also_be_an_opt_out_keyword(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.sms.update'), [
            'section' => 'compliance',
            'opt_out_keywords' => 'STOP',
            'opt_in_keyword' => 'STOP',
            'quiet_hours_enabled' => false,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['opt_in_keyword']);
    }

    #[Test]
    public function notifications_section_saves_category_switches(): void
    {
        $this->actingAs($this->softwareAdmin());

        $payload = ['section' => 'notifications'];
        foreach (array_keys(SmsNotificationSettingsService::CATEGORIES) as $category) {
            $payload[$category] = true;
        }
        $payload['member_messages'] = false;

        $response = $this->putJson(route('admin.settings.sms.update'), $payload);

        $response->assertOk();
        $service = app(SmsNotificationSettingsService::class);
        $this->assertFalse($service->enabled('member_messages'));
        $this->assertTrue($service->enabled('platform_broadcasts'));
    }

    #[Test]
    public function disabled_member_messages_category_blocks_member_sends(): void
    {
        app(SmsNotificationSettingsService::class)->setEnabled('member_messages', false);

        $this->expectException(SmsOperationException::class);
        $this->expectExceptionMessage('switched off in System Settings');

        app(SmsAddonService::class)->sendToMember(new GymSmsAddon(), new User(), 'Hello');
    }

    #[Test]
    public function unicode_bodies_are_rejected_when_unicode_is_disabled(): void
    {
        Setting::set(SmsSendingPolicyService::UNICODE_ENABLED_KEY, false, 'boolean');

        try {
            app(SmsAddonService::class)->sendToMember(new GymSmsAddon(), new User(), 'Olá 😀');
            $this->fail('Expected an SmsOperationException.');
        } catch (SmsOperationException $exception) {
            $this->assertSame('unicode_disabled', $exception->reason);
        }
    }

    #[Test]
    public function disabling_the_sms_service_blocks_every_send(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.sms.outbound'), [
            'disabled' => true,
            'confirm_text' => 'DISABLE',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', ['event' => 'system.sms_service_disabled']);

        try {
            app(TwilioService::class)->sendMessage('+447700900123', 'Hello');
            $this->fail('Expected an SmsOperationException.');
        } catch (SmsOperationException $exception) {
            $this->assertSame('sms_service_disabled', $exception->reason);
        }
    }

    #[Test]
    public function disabling_the_sms_service_requires_typed_confirmation(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.sms.outbound'), [
            'disabled' => true,
            'confirm_text' => 'nope',
        ])->assertStatus(422);
    }

    #[Test]
    public function quiet_hours_block_reach_broadcasts(): void
    {
        Setting::set(SmsSendingPolicyService::QUIET_HOURS_ENABLED_KEY, true, 'boolean');
        Setting::set(SmsSendingPolicyService::QUIET_HOURS_FROM_KEY, '00:00');
        Setting::set(SmsSendingPolicyService::QUIET_HOURS_TO_KEY, '23:59');
        $this->actingAs($this->softwareAdmin());

        $response = $this->post(route('admin.reach.sms.send'), [
            'recipient_ids' => [1],
            'body' => 'Hello',
        ]);

        $response->assertSessionHasErrors('body');
        $this->assertStringContainsString(
            'Quiet hours',
            (string) session('errors')->first('body')
        );
    }

    #[Test]
    public function disabled_platform_broadcasts_block_reach_sends(): void
    {
        app(SmsNotificationSettingsService::class)->setEnabled('platform_broadcasts', false);
        $this->actingAs($this->softwareAdmin());

        $response = $this->post(route('admin.reach.sms.send'), [
            'recipient_ids' => [1],
            'body' => 'Hello',
        ]);

        $response->assertSessionHasErrors('body');
        $this->assertStringContainsString(
            'Platform Broadcasts',
            (string) session('errors')->first('body')
        );
    }

    #[Test]
    public function configured_keywords_drive_opt_out_and_opt_in(): void
    {
        Setting::set(SmsSendingPolicyService::OPT_OUT_KEYWORDS_KEY, 'STOP,UNSUB');
        Setting::set(SmsSendingPolicyService::OPT_IN_KEYWORD_KEY, 'START');

        $addon = $this->makeAddon();
        $member = User::factory()->create([
            'gym_id' => $addon->gym_id,
            'phone' => '+447700900123',
        ]);

        $service = app(SmsAddonService::class);

        $service->handleInbound($addon, $member, '+447700900123', 'unsub', 'SM-test-1');
        $this->assertNotNull($member->fresh()->sms_opted_out_at);

        $service->handleInbound($addon, $member->fresh(), '+447700900123', 'Start', 'SM-test-2');
        $this->assertNull($member->fresh()->sms_opted_out_at);
    }

    #[Test]
    public function clearing_sms_logs_deletes_all_rows(): void
    {
        $addon = $this->makeAddon();
        $member = User::factory()->create(['gym_id' => $addon->gym_id, 'phone' => '+447700900123']);
        SmsMessage::create([
            'gym_sms_addon_id' => $addon->id,
            'member_user_id' => $member->id,
            'direction' => 'outbound',
            'body' => 'Hello',
            'from_number' => '+447700900000',
            'to_number' => '+447700900123',
        ]);
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.sms.logs.clear'), [
            'confirm_text' => 'CLEAR',
        ]);

        $response->assertOk();
        $this->assertSame(0, SmsMessage::query()->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.sms_logs_cleared']);
    }

    #[Test]
    public function deleting_templates_requires_confirmation_and_removes_them(): void
    {
        ReachSmsTemplate::create(['name' => 'Class Reminder', 'body' => 'Your class starts soon.']);
        ReachSmsTemplate::create(['name' => 'Renewal', 'body' => 'Time to renew.']);
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.sms.templates.delete'), ['confirm_text' => 'nope'])
            ->assertStatus(422);
        $this->assertSame(2, ReachSmsTemplate::query()->count());

        $this->postJson(route('admin.settings.sms.templates.delete'), ['confirm_text' => 'DELETE'])
            ->assertOk();
        $this->assertSame(0, ReachSmsTemplate::query()->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.sms_templates_deleted']);
    }

    #[Test]
    public function resetting_sms_settings_removes_stored_overrides(): void
    {
        Setting::set('services.twilio.account_sid', 'AC-custom');
        Setting::set(SmsSendingPolicyService::OPT_OUT_KEYWORDS_KEY, 'STOP,QUIT');
        Setting::set(SmsNotificationSettingsService::SETTING_PREFIX.'member_messages', false, 'boolean');
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.sms.reset'), [
            'confirm_text' => 'RESET',
        ]);

        $response->assertOk();
        $this->assertDatabaseMissing('settings', ['key' => 'services.twilio.account_sid']);
        $this->assertDatabaseMissing('settings', ['key' => SmsSendingPolicyService::OPT_OUT_KEYWORDS_KEY]);
        $this->assertDatabaseMissing('settings', ['key' => SmsNotificationSettingsService::SETTING_PREFIX.'member_messages']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.sms_settings_reset']);
    }

    #[Test]
    public function template_detail_returns_real_template_metadata(): void
    {
        $template = ReachSmsTemplate::create([
            'name' => 'Class Reminder',
            'body' => 'Hi, your class starts in one hour.',
        ]);
        $this->actingAs($this->softwareAdmin());

        $response = $this->getJson(route('admin.settings.sms.template', ['uuid' => $template->uuid]));

        $response->assertOk();
        $response->assertJsonPath('template.name', 'Class Reminder');
        $response->assertJsonPath('template.segments', 1);
        $this->assertNotEmpty($response->json('template.body'));
    }

    #[Test]
    public function template_detail_rejects_unknown_uuids(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->getJson(route('admin.settings.sms.template', ['uuid' => 'does-not-exist']))
            ->assertNotFound();
    }

    #[Test]
    public function test_connection_verifies_credentials_against_twilio(): void
    {
        Setting::set('services.twilio.account_sid', 'AC00000000000000000000000000000000');
        Setting::set('services.twilio.auth_token', 'token-under-test', 'encrypted');
        Http::fake([
            'api.twilio.com/*' => Http::response([
                'sid' => 'AC00000000000000000000000000000000',
                'friendly_name' => 'Gyms Software',
                'status' => 'active',
            ]),
        ]);
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.sms.test-connection'));

        $response->assertOk();
        $this->assertTrue((bool) $response->json('ok'));
        $this->assertStringContainsString('Gyms Software', (string) $response->json('message'));

        $stored = Setting::get(\App\Http\Controllers\Admin\AdminSmsSettingsController::LAST_TEST_SETTING);
        $stored = is_string($stored) ? json_decode($stored, true) : $stored;
        $this->assertTrue((bool) ($stored['ok'] ?? false));
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.sms_connection_tested']);
    }

    #[Test]
    public function test_connection_reports_missing_credentials_honestly(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.sms.test-connection'));

        $response->assertStatus(422);
        $this->assertFalse((bool) $response->json('ok'));
        $this->assertStringContainsString('Account SID and Auth Token', (string) $response->json('message'));
    }

    #[Test]
    public function usage_leaves_out_credit_given_back_for_failed_messages(): void
    {
        $addon = $this->makeAddon();
        $member = User::factory()->create(['gym_id' => $addon->gym_id, 'phone' => '+447700900123']);

        $message = fn (string $sid, string $status, int $pence): SmsMessage => SmsMessage::create([
            'gym_sms_addon_id' => $addon->id,
            'member_user_id' => $member->id,
            'direction' => 'outbound',
            'body' => 'Hello',
            'from_number' => '+447700900000',
            'to_number' => '+447700900123',
            'twilio_message_sid' => $sid,
            'twilio_status' => $status,
            'segments' => 1,
            'amount_deducted_pence' => $pence,
        ]);

        $message('SMDELIVERED', 'delivered', 10);
        $message('SMREFUNDED', 'failed', 5);
        // Failed before refunds existed, so the gym still paid for it.
        $message('SMOLDFAIL', 'failed', 7);

        SmsCreditLedger::create([
            'gym_sms_addon_id' => $addon->id,
            'type' => 'refund',
            'amount_pence' => 5,
            'balance_after_pence' => 505,
            'description' => 'Refund: SMS to +447700900123 failed',
            'reference' => 'refund:SMREFUNDED',
        ]);

        $usage = app(AdminSmsSettingsController::class)->payload(request())['usage'];

        $this->assertSame(17, $usage['usedPence']);
        $this->assertSame(3, $usage['messages']);
    }

    #[Test]
    public function usage_leaves_out_a_refund_even_when_a_late_callback_changed_the_status(): void
    {
        $addon = $this->makeAddon();
        $member = User::factory()->create(['gym_id' => $addon->gym_id, 'phone' => '+447700900123']);

        // Twilio sent "failed" (refunded), then an out-of-order "sent"
        // callback overwrote the status. The credit still went back.
        SmsMessage::create([
            'gym_sms_addon_id' => $addon->id,
            'member_user_id' => $member->id,
            'direction' => 'outbound',
            'body' => 'Hello',
            'from_number' => '+447700900000',
            'to_number' => '+447700900123',
            'twilio_message_sid' => 'SMLATESENT',
            'twilio_status' => 'sent',
            'segments' => 1,
            'amount_deducted_pence' => 6,
        ]);
        SmsMessage::create([
            'gym_sms_addon_id' => $addon->id,
            'member_user_id' => $member->id,
            'direction' => 'outbound',
            'body' => 'Hello',
            'from_number' => '+447700900000',
            'to_number' => '+447700900123',
            'twilio_message_sid' => 'SMKEPT',
            'twilio_status' => 'delivered',
            'segments' => 1,
            'amount_deducted_pence' => 4,
        ]);

        SmsCreditLedger::create([
            'gym_sms_addon_id' => $addon->id,
            'type' => 'refund',
            'amount_pence' => 6,
            'balance_after_pence' => 506,
            'description' => 'Refund: SMS to +447700900123 failed',
            'reference' => 'refund:SMLATESENT',
        ]);

        $usage = app(AdminSmsSettingsController::class)->payload(request())['usage'];

        $this->assertSame(4, $usage['usedPence']);
        $this->assertSame(2, $usage['messages']);
    }

    #[Test]
    public function overview_endpoint_honours_the_window_choices(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->getJson(route('admin.settings.sms.overview', ['days' => 7]))
            ->assertOk()
            ->assertJsonPath('overview.windowDays', 7);

        $this->getJson(route('admin.settings.sms.overview', ['days' => 999]))
            ->assertOk()
            ->assertJsonPath('overview.windowDays', 30);
    }
}
