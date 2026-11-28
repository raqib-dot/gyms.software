<?php

namespace Tests\Feature\Sms;

use App\Exceptions\Sms\SmsOperationException;
use App\Jobs\SendStaffSmsAlertJob;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymSmsAddon;
use App\Models\SmsDestinationRate;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\GymStaffNotificationSettings;
use App\Services\GymStaffNotifier;
use App\Services\SmsAddonService;
use App\Services\TenantContext;
use App\Services\SmsNotificationSettingsService;
use App\Services\TwilioConfigService;
use App\Services\TwilioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Mockery;
use Tests\TestCase;

/**
 * Staff SMS alerts (Settings → Notifications) and how texts are counted for
 * charging. The gym here ticked SMS itself for the Direct Debit alert; no
 * alert texts until the gym ticks it.
 */
class StaffSmsAlertsTest extends TestCase
{
    use RefreshDatabase;

    private const ALERT = 'Payment failed: £30.00 from Alex Morgan.';

    /** SMS is off for this alert unless the gym ticks it. */
    private const ALERT_KEY = 'gocardless_payment_failed';

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'staff-sms-alerts',
            'name' => 'Staff SMS Alerts',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'country' => 'GB',
            'timezone' => 'Europe/London',
        ]);

        SmsDestinationRate::query()->create([
            'iso_code' => 'GB',
            'country_name' => 'United Kingdom',
            'rate_pence_per_segment' => 5,
            'source_price_gbp' => '0.050000',
            'is_active' => true,
        ]);

        GymStaffNotificationSettings::apply($this->gym, [
            self::ALERT_KEY => ['channels' => ['sms' => true]],
        ]);

        NotificationFacade::fake();
    }

    public function test_a_gym_that_never_ticked_sms_gets_no_text(): void
    {
        // A gym that never saved Settings → Notifications sees SMS unticked
        // for Payment Failed and Membership Expiring, and its SMS credit is
        // not spent on them.
        $gym = Gym::factory()->subscribed()->create(['country' => 'GB', 'timezone' => 'Europe/London']);
        $addon = GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000001',
            'credit_balance_pence' => 100,
        ]);
        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'phone' => '+447700900123',
            'approved_at' => now(),
            'is_active' => true,
        ]);
        $this->assertFalse(GymStaffNotificationSettings::entry($gym, 'payment_failed')['channels']['sms']);
        $this->assertFalse(GymStaffNotificationSettings::entry($gym, 'membership_expiring')['channels']['sms']);

        $this->twilioNeverSends();

        app(GymStaffNotifier::class)->send($gym, 'payment_failed', new StaffSmsAlertTestNotification);
        app(GymStaffNotifier::class)->send($gym, 'membership_expiring', new StaffSmsAlertTestNotification);

        $this->assertSame(0, SmsMessage::query()->count());
        $this->assertSame(100, (int) $addon->fresh()->credit_balance_pence);
        // The email still goes.
        NotificationFacade::assertCount(2);
    }

    public function test_ticking_sms_for_payment_failed_and_membership_expiring_sends_the_text(): void
    {
        // The settings page shows these two unticked until the gym ticks them.
        $shown = GymStaffNotificationSettings::effectiveFor($this->gym);
        $this->assertFalse($shown['payment_failed']['channels']['sms']);
        $this->assertFalse($shown['membership_expiring']['channels']['sms']);

        GymStaffNotificationSettings::apply($this->gym, [
            'payment_failed' => ['channels' => ['sms' => true]],
            'membership_expiring' => ['channels' => ['sms' => true]],
        ]);

        $addon = $this->addon(100);
        $this->owner();

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')
            ->twice()
            ->andReturn((object) ['sid' => 'SMSTAFF4', 'status' => 'queued']);
        $this->app->instance(TwilioService::class, $twilio);

        app(GymStaffNotifier::class)->send($this->gym, 'payment_failed', new StaffSmsAlertTestNotification);
        app(GymStaffNotifier::class)->send($this->gym, 'membership_expiring', new StaffSmsAlertTestNotification);

        $this->assertSame(2, SmsMessage::query()->count());
        $this->assertSame(90, (int) $addon->fresh()->credit_balance_pence);
    }

    public function test_a_payment_failed_alert_reaches_the_owner_by_text(): void
    {
        $addon = $this->addon(100);

        // Staff numbers are never verified and staff are never asked to agree
        // to texts; no staff screen records either.
        $owner = $this->owner();
        // A manager who replied STOP is not texted again.
        User::factory()->gymManager()->create([
            'gym_id' => $this->gym->id,
            'phone' => '+447700900456',
            'sms_opted_out_at' => now(),
        ]);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')
            ->once()
            ->with('+447700900123', self::ALERT, Mockery::any())
            ->andReturn((object) ['sid' => 'SMSTAFF1', 'status' => 'queued']);
        $this->app->instance(TwilioService::class, $twilio);

        $this->sendAlert();

        $message = SmsMessage::query()->sole();
        $this->assertSame($owner->id, (int) $message->member_user_id);
        $this->assertSame('+447700900123', $message->to_number);
        $this->assertSame(95, (int) $addon->fresh()->credit_balance_pence);
    }

    public function test_the_sms_page_does_not_list_a_staff_alert_as_a_conversation(): void
    {
        $addon = $this->addon(100);
        $owner = $this->owner();
        $member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'first_name' => 'Jamie',
            'last_name' => 'Rivers',
            'phone' => '+447700900789',
        ]);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')->once()->andReturn((object) ['sid' => 'SMSTAFF2', 'status' => 'queued']);
        $this->app->instance(TwilioService::class, $twilio);

        $this->sendAlert();

        SmsMessage::query()->create([
            'gym_sms_addon_id' => $addon->id,
            'member_user_id' => $member->id,
            'direction' => 'inbound',
            'body' => 'See you at the 6pm class',
            'from_number' => '+447700900789',
            'to_number' => '+442080000000',
            'twilio_status' => 'received',
        ]);

        $response = $this->actingAs($owner)->get(route('addons.sms.index'));

        $response->assertOk();
        $response->assertSee('See you at the 6pm class');
        // The owner's alert is not a conversation: its link was a 404.
        $response->assertDontSee(self::ALERT);
        $response->assertDontSee(route('addons.sms.thread', $owner));
    }

    public function test_a_staff_alert_is_only_sent_once_the_payment_is_saved(): void
    {
        $addon = $this->addon(100);
        $this->owner();

        $sent = 0;
        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')->andReturnUsing(function () use (&$sent): object {
            $sent++;

            return (object) ['sid' => 'SMSTAFF'.$sent, 'status' => 'queued'];
        });
        $this->app->instance(TwilioService::class, $twilio);

        // The payment's own save fails after the alert was raised: nothing is
        // texted, so Twilio is not paid for a text the gym is never charged for.
        try {
            DB::transaction(function (): void {
                $this->sendAlert();

                throw new \RuntimeException('The payment could not be saved.');
            });
        } catch (\RuntimeException) {
            // Expected.
        }

        $this->assertSame(0, $sent);
        $this->assertSame(100, (int) $addon->fresh()->credit_balance_pence);
        $this->assertSame(0, SmsMessage::query()->count());

        // Saved: the text goes once the payment is committed, not while the
        // payment still holds its locks.
        DB::transaction(function () use (&$sent): void {
            $this->sendAlert();

            $this->assertSame(0, $sent);
        });

        $this->assertSame(1, $sent);
        $this->assertSame(95, (int) $addon->fresh()->credit_balance_pence);
    }

    public function test_staff_alerts_stop_when_the_admin_switches_off_all_sms(): void
    {
        $addon = $this->addon(100);
        $this->owner();
        app(SmsNotificationSettingsService::class)->setOutboundDisabled(true);

        // The real sendMessage, so its Danger Zone check runs. It must stop
        // before it reaches the Twilio account.
        $twilio = Mockery::mock(TwilioService::class, [app(TwilioConfigService::class)])
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $twilio->shouldNotReceive('client');
        $this->app->instance(TwilioService::class, $twilio);

        $this->sendAlert();

        $this->assertSame(0, SmsMessage::query()->count());
        $this->assertSame(100, (int) $addon->fresh()->credit_balance_pence);
    }

    public function test_staff_alerts_follow_the_member_messages_switch(): void
    {
        $addon = $this->addon(100);
        $this->owner();
        app(SmsNotificationSettingsService::class)->setEnabled('member_messages', false);

        $this->twilioNeverSends();

        $this->sendAlert();

        $this->assertSame(0, SmsMessage::query()->count());
        $this->assertSame(100, (int) $addon->fresh()->credit_balance_pence);
        $this->assertSame(0, DB::table('sms_credit_ledger')->count());
    }

    public function test_staff_alerts_are_not_sent_without_enough_credit(): void
    {
        // A text costs 5p.
        $addon = $this->addon(4);
        $this->owner();

        $this->twilioNeverSends();

        $this->sendAlert();

        $this->assertSame(0, SmsMessage::query()->count());
        $this->assertSame(4, (int) $addon->fresh()->credit_balance_pence);
        $this->assertSame(0, DB::table('sms_credit_ledger')->count());
    }

    public function test_staff_alerts_never_text_a_member(): void
    {
        $addon = $this->addon(100);
        $member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'phone' => '+447700900789',
        ]);

        $this->twilioNeverSends();

        $this->expectException(SmsOperationException::class);

        app(SmsAddonService::class)->sendToStaff($addon, $member, 'Payment failed');
    }

    public function test_a_staff_member_who_replies_stop_is_not_texted_again(): void
    {
        $addon = $this->addon(100);
        $owner = $this->owner();

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('validateWebhookSignature')->andReturn(true);
        $twilio->shouldNotReceive('sendMessage');
        $this->app->instance(TwilioService::class, $twilio);

        $this->post(route('webhooks.twilio.inbound'), [
            'To' => (string) $addon->twilio_phone_number,
            'From' => '+447700900123',
            'Body' => 'Stop',
            'MessageSid' => 'SMIN1',
        ])->assertOk();

        $this->assertNotNull($owner->fresh()->sms_opted_out_at);

        $this->sendAlert();

        $this->assertSame(0, SmsMessage::query()->count());
        $this->assertSame(100, (int) $addon->fresh()->credit_balance_pence);

        // START turns the alerts back on.
        $this->post(route('webhooks.twilio.inbound'), [
            'To' => (string) $addon->twilio_phone_number,
            'From' => '+447700900123',
            'Body' => 'START',
            'MessageSid' => 'SMIN2',
        ])->assertOk();

        $this->assertNull($owner->fresh()->sms_opted_out_at);
    }

    public function test_a_reply_goes_to_the_gym_that_owns_the_number_not_one_that_failed_to_buy_it(): void
    {
        // Another gym picked the same number from an older search, Twilio
        // refused, and its row (made first, so the lower id) still holds it.
        $otherGym = Gym::factory()->subscribed()->create(['country' => 'GB', 'timezone' => 'Europe/London']);
        foreach (['stripe_paid_twilio_pending', 'failed'] as $index => $provisioningStatus) {
            GymSmsAddon::query()->create([
                'gym_id' => $index === 0 ? $otherGym->id : Gym::factory()->create()->id,
                'status' => 'inactive',
                'provisioning_status' => $provisioningStatus,
                'twilio_phone_number' => '+442080000000',
            ]);
        }
        $otherOwner = User::factory()->gymOwner()->create([
            'gym_id' => $otherGym->id,
            'phone' => '+447700900123',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $addon = $this->addon(100);
        $owner = $this->owner();

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('validateWebhookSignature')->andReturn(true);
        $this->app->instance(TwilioService::class, $twilio);

        $this->post(route('webhooks.twilio.inbound'), [
            'To' => (string) $addon->twilio_phone_number,
            'From' => '+447700900123',
            'Body' => 'STOP',
            'MessageSid' => 'SMIN3',
        ])->assertOk();

        $this->assertNotNull($owner->fresh()->sms_opted_out_at);
        $this->assertNull($otherOwner->fresh()->sms_opted_out_at);
    }

    public function test_unicode_texts_are_counted_in_the_units_twilio_bills(): void
    {
        $service = app(SmsAddonService::class);

        // 68 characters, but each emoji takes two of the 70 places: 72.
        $this->assertSame(2, $service->calculateSegments(str_repeat('a', 64).'😀😀😀😀'));
        $this->assertSame(1, $service->calculateSegments(str_repeat('😀', 35)));
        $this->assertSame(2, $service->calculateSegments(str_repeat('😀', 36)));

        // An emoji is never split between two parts, so the first part ends a
        // place short: three parts, not the two that 134 / 67 gives.
        $this->assertSame(3, $service->calculateSegments(str_repeat('í', 66).'😀'.str_repeat('í', 66)));

        // Standard texts are unchanged.
        $this->assertSame(1, $service->calculateSegments(str_repeat('a', 160)));
        $this->assertSame(2, $service->calculateSegments(str_repeat('a', 161)));
        $this->assertSame(2, $service->calculateSegments(str_repeat('a', 159).'€'));

        // A euro sign takes two places and is never split between parts. At
        // place 153 it moves whole into the second part.
        $this->assertSame(2, $service->calculateSegments(str_repeat('a', 152).'€'.str_repeat('a', 10)));
        // 306 places would fit in two parts of 153, but the first part ends a
        // place short, so the text needs three.
        $this->assertSame(3, $service->calculateSegments(str_repeat('a', 152).'€'.str_repeat('a', 152)));
    }

    public function test_staff_alerts_never_text_staff_of_another_gym(): void
    {
        $addon = $this->addon(100);
        $otherGym = Gym::factory()->create(['country' => 'GB']);
        $otherOwner = User::factory()->gymOwner()->create([
            'gym_id' => $otherGym->id,
            'phone' => '+447700900321',
        ]);

        $this->twilioNeverSends();

        try {
            app(SmsAddonService::class)->sendToStaff($addon, $otherOwner, 'Payment failed');
            $this->fail('Another gym\'s owner should not be texted.');
        } catch (SmsOperationException $e) {
            $this->assertSame('not_staff', $e->reason);
        }

        $this->assertSame(100, (int) $addon->fresh()->credit_balance_pence);
    }

    public function test_the_alert_job_puts_back_the_gym_context_it_found(): void
    {
        $addon = $this->addon(100);
        $owner = $this->owner();
        $otherGym = Gym::factory()->create();

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')->once()->andReturn((object) ['sid' => 'SMSTAFF3', 'status' => 'queued']);
        $this->app->instance(TwilioService::class, $twilio);

        // A worker that last ran a job for another gym.
        TenantContext::setCurrentGym((int) $otherGym->id);

        (new SendStaffSmsAlertJob((int) $this->gym->id, (int) $owner->id, self::ALERT, self::ALERT_KEY))
            ->handle(app(SmsAddonService::class));

        $contextAfter = (int) app('current_gym');
        TenantContext::clearCurrentGym();

        $this->assertSame((int) $otherGym->id, $contextAfter);
        $this->assertSame(95, (int) $addon->fresh()->credit_balance_pence);
    }

    private function sendAlert(): void
    {
        app(GymStaffNotifier::class)->send($this->gym, self::ALERT_KEY, new StaffSmsAlertTestNotification);
    }

    private function owner(): User
    {
        return User::factory()->gymOwner()->create([
            'gym_id' => $this->gym->id,
            'phone' => '07700 900123',
            'phone_verified_at' => null,
            'sms_consent_given_at' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    private function twilioNeverSends(): void
    {
        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldNotReceive('sendMessage');
        $this->app->instance(TwilioService::class, $twilio);
    }

    private function addon(int $balance): GymSmsAddon
    {
        return GymSmsAddon::query()->create([
            'gym_id' => $this->gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000000',
            'credit_balance_pence' => $balance,
        ]);
    }
}

class StaffSmsAlertTestNotification extends Notification
{
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function smsText(): string
    {
        return 'Payment failed: £30.00 from Alex Morgan.';
    }
}
