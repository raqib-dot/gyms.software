<?php

namespace Tests\Feature\Sms;

use App\Exceptions\Sms\SmsOperationException;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymSmsAddon;
use App\Models\SmsCreditLedger;
use App\Models\SmsDestinationRate;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\MemberPhoneVerificationService;
use App\Services\SmsAddonService;
use App\Services\SmsSendingPolicyService;
use App\Services\TwilioService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class SmsChargingTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'sms-charging',
            'name' => 'SMS Charging',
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
            'billing_currency' => 'GBP',
        ]);

        $this->member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'phone' => '+447700900123',
            'phone_verified_at' => now(),
            'sms_consent_given_at' => now(),
            'sms_opted_out_at' => null,
        ]);

        SmsDestinationRate::query()->create([
            'iso_code' => 'GB',
            'country_name' => 'United Kingdom',
            'rate_pence_per_segment' => 5,
            'source_price_gbp' => '0.050000',
            'is_active' => true,
        ]);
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

    private function service(): SmsAddonService
    {
        return app(SmsAddonService::class);
    }

    #[Test]
    public function pound_signs_and_other_gsm_characters_count_as_standard_sms(): void
    {
        $service = $this->service();

        // 150 characters with a pound sign: one standard SMS, not three Unicode ones.
        $withPound = 'Your renewal is £30. '.str_repeat('x', 129);
        $this->assertSame(150, mb_strlen($withPound));
        $this->assertSame(1, $service->calculateSegments($withPound));

        $this->assertSame(1, $service->calculateSegments(str_pad('Café, Müller, señor, test_ok? §¿¡ ÄÖÑÜßÆØÅ', 150, 'x')));
        $this->assertSame(1, $service->calculateSegments(str_pad('ΔΦΓΛΩΠΨΣΘΞ èéùìòÇøåæäöñüà ¥¤', 150, 'x')));

        // The euro sign is in the extension table, so it takes two places.
        $this->assertSame(1, $service->calculateSegments(str_repeat('a', 158).'€'));
        $this->assertSame(2, $service->calculateSegments(str_repeat('a', 159).'€'));

        // Real Unicode (emoji, í) still counts at 70 per SMS.
        $this->assertSame(2, $service->calculateSegments(str_repeat('a', 70).'😀'));
        $this->assertSame(3, $service->calculateSegments('Hola, ¿qué tal? í '.str_repeat('x', 132)));
    }

    #[Test]
    public function a_pound_sign_is_charged_as_one_segment_and_allowed_when_unicode_is_off(): void
    {
        $policy = Mockery::mock(SmsSendingPolicyService::class)->makePartial();
        $policy->shouldReceive('unicodeEnabled')->andReturn(false);
        $this->app->instance(SmsSendingPolicyService::class, $policy);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')->once()->andReturn((object) ['sid' => 'SM1', 'status' => 'queued']);
        $this->app->instance(TwilioService::class, $twilio);

        $addon = $this->addon(100);
        $body = 'Your renewal is £30. '.str_repeat('x', 129);

        $message = $this->service()->sendToMember($addon, $this->member, $body);

        $this->assertSame(1, (int) $message->segments);
        $this->assertSame(5, (int) $message->amount_deducted_pence);
        $this->assertSame(95, (int) $addon->fresh()->credit_balance_pence);
    }

    /**
     * This checks the ordering: the credit is taken before Twilio is called,
     * so a send that starts while another is waiting on Twilio sees the lower
     * balance. The nested call runs after the first reservation committed, so
     * it does not prove that lockForUpdate serialises two truly concurrent
     * reservations; a single PHP process cannot hold two row locks at once.
     * The *_takes_the_credit_under_the_row_lock tests below check the lock is
     * taken.
     */
    #[Test]
    public function a_send_that_starts_after_another_reserved_the_credit_is_refused(): void
    {
        $addon = $this->addon(5);
        $nestedError = null;
        $twilioCalls = 0;

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')
            ->andReturnUsing(function () use (&$nestedError, &$twilioCalls) {
                $twilioCalls++;
                if ($twilioCalls > 1) {
                    return (object) ['sid' => 'SM'.$twilioCalls, 'status' => 'queued'];
                }

                // A second request for the same gym arrives while the first
                // is still waiting on Twilio.
                try {
                    $this->service()->sendToMember(
                        GymSmsAddon::query()->findOrFail(GymSmsAddon::query()->value('id')),
                        $this->member,
                        'Second message'
                    );
                } catch (SmsOperationException $e) {
                    $nestedError = $e->getMessage();
                }

                return (object) ['sid' => 'SM1', 'status' => 'queued'];
            });
        $this->app->instance(TwilioService::class, $twilio);

        $this->service()->sendToMember($addon, $this->member, 'First message');

        $this->assertSame(1, $twilioCalls);
        $this->assertSame('Insufficient SMS credit balance.', $nestedError);
        $this->assertSame(0, (int) $addon->fresh()->credit_balance_pence);
        $this->assertDatabaseCount('sms_messages', 1);
        $this->assertSame(
            (int) $addon->fresh()->credit_balance_pence,
            5 + (int) \App\Models\SmsCreditLedger::query()->sum('amount_pence')
        );
    }

    private function sentMessage(GymSmsAddon $addon): void
    {
        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')->once()->andReturn((object) ['sid' => 'SMFAIL1', 'status' => 'queued']);
        $twilio->shouldReceive('validateWebhookSignature')->andReturn(true);
        $this->app->instance(TwilioService::class, $twilio);

        // 161 characters: two segments at 5p.
        $this->service()->sendToMember($addon, $this->member, str_repeat('a', 161));
        $this->assertSame(90, (int) $addon->fresh()->credit_balance_pence);
    }

    #[Test]
    public function a_message_twilio_reports_as_failed_is_credited_back_once(): void
    {
        $addon = $this->addon(100);
        $this->sentMessage($addon);

        $this->post(route('webhooks.twilio.status'), ['MessageSid' => 'SMFAIL1', 'MessageStatus' => 'failed'])
            ->assertNoContent();
        // Twilio retries callbacks; a repeat must not credit twice.
        $this->post(route('webhooks.twilio.status'), ['MessageSid' => 'SMFAIL1', 'MessageStatus' => 'failed'])
            ->assertNoContent();

        $this->assertSame(100, (int) $addon->fresh()->credit_balance_pence);
        $this->assertDatabaseHas('sms_messages', ['twilio_message_sid' => 'SMFAIL1', 'twilio_status' => 'failed']);
        $this->assertDatabaseHas('sms_credit_ledger', [
            'gym_sms_addon_id' => $addon->id,
            'type' => 'refund',
            'amount_pence' => 10,
            'balance_after_pence' => 100,
            'reference' => 'refund:SMFAIL1',
        ]);
        $this->assertSame(1, \App\Models\SmsCreditLedger::query()->where('type', 'refund')->count());
    }

    #[Test]
    public function delivered_and_undelivered_messages_stay_charged(): void
    {
        $addon = $this->addon(100);
        $this->sentMessage($addon);

        // Twilio bills "undelivered" (it reached the carrier), so no credit back.
        $this->post(route('webhooks.twilio.status'), ['MessageSid' => 'SMFAIL1', 'MessageStatus' => 'undelivered'])
            ->assertNoContent();
        $this->post(route('webhooks.twilio.status'), ['MessageSid' => 'SMFAIL1', 'MessageStatus' => 'delivered'])
            ->assertNoContent();

        $this->assertSame(90, (int) $addon->fresh()->credit_balance_pence);
        $this->assertSame(0, \App\Models\SmsCreditLedger::query()->where('type', 'refund')->count());
    }

    #[Test]
    public function a_send_twilio_rejects_leaves_the_balance_untouched(): void
    {
        $addon = $this->addon(100);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')->once()->andThrow(new RuntimeException('Twilio is down'));
        $this->app->instance(TwilioService::class, $twilio);

        try {
            $this->service()->sendToMember($addon, $this->member, 'Hello');
            $this->fail('The Twilio error should reach the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('Twilio is down', $e->getMessage());
        }

        $this->assertSame(100, (int) $addon->fresh()->credit_balance_pence);
        $this->assertDatabaseCount('sms_messages', 0);
        $this->assertDatabaseCount('sms_credit_ledger', 0);
    }

    /**
     * Run $callback and return the SQL of every query it ran that locked an
     * SMS add-on row.
     *
     * @return array<int, string>
     */
    private function addonRowLocks(callable $callback): array
    {
        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'gym_sms_addons') && str_contains($sql, 'for update')) {
                $locks[] = $query->sql;
            }
        });

        $callback();

        return $locks;
    }

    #[Test]
    public function a_verification_code_is_refused_when_the_live_balance_cannot_cover_it(): void
    {
        $addon = $this->addon(100);
        // Another send spent the credit after this copy of the row was loaded.
        GymSmsAddon::query()->whereKey($addon->id)->update(['credit_balance_pence' => 2]);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldNotReceive('sendMessage');
        $this->app->instance(TwilioService::class, $twilio);

        try {
            app(MemberPhoneVerificationService::class)->send($this->member, $addon, '203.0.113.5');
            $this->fail('A code the gym cannot pay for must not be sent.');
        } catch (SmsOperationException $e) {
            $this->assertSame('insufficient_balance', $e->reason);
        }

        $this->assertSame(2, (int) $addon->fresh()->credit_balance_pence);
        $this->assertDatabaseCount('sms_messages', 0);
        $this->assertDatabaseCount('sms_credit_ledger', 0);
    }

    #[Test]
    public function a_verification_code_takes_the_credit_under_the_row_lock(): void
    {
        $addon = $this->addon(100);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')->once()->andReturn((object) ['sid' => 'SMOTP1', 'status' => 'queued']);
        $this->app->instance(TwilioService::class, $twilio);

        $locks = $this->addonRowLocks(
            fn () => app(MemberPhoneVerificationService::class)->send($this->member, $addon, '203.0.113.6')
        );

        $this->assertNotEmpty($locks, 'The verification send must lock the add-on row before writing the balance.');
        $this->assertSame(95, (int) $addon->fresh()->credit_balance_pence);
        $this->assertDatabaseHas('sms_messages', [
            'twilio_message_sid' => 'SMOTP1',
            'amount_deducted_pence' => 5,
        ]);
        $this->assertDatabaseHas('sms_credit_ledger', [
            'gym_sms_addon_id' => $addon->id,
            'type' => 'deduction',
            'amount_pence' => -5,
            'balance_after_pence' => 95,
            'reference' => 'SMOTP1',
        ]);
    }

    #[Test]
    public function a_verification_code_twilio_rejects_costs_nothing(): void
    {
        $addon = $this->addon(100);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')->once()->andThrow(new RuntimeException('Twilio is down'));
        $this->app->instance(TwilioService::class, $twilio);

        try {
            app(MemberPhoneVerificationService::class)->send($this->member, $addon, '203.0.113.7');
            $this->fail('The Twilio error should reach the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('Twilio is down', $e->getMessage());
        }

        $this->assertSame(100, (int) $addon->fresh()->credit_balance_pence);
        $this->assertDatabaseCount('sms_messages', 0);
        $this->assertDatabaseCount('sms_credit_ledger', 0);
    }

    #[Test]
    public function a_verification_code_that_was_sent_but_not_recorded_can_still_be_used(): void
    {
        $addon = $this->addon(100);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')->once()->andReturn((object) ['sid' => 'SMOTPLOST', 'status' => 'queued']);
        $this->app->instance(TwilioService::class, $twilio);

        SmsMessage::creating(function (): void {
            throw new RuntimeException('Lost the database connection');
        });

        Log::spy();

        // The member has the text and the gym paid for it, so the code must
        // work. Before, the code was never saved and could not be verified.
        app(MemberPhoneVerificationService::class)->send($this->member, $addon, '203.0.113.8');

        $this->assertSame(95, (int) $addon->fresh()->credit_balance_pence);
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context): bool => $context['twilio_sid'] === 'SMOTPLOST')
            ->once();

        $this->member->forceFill(['phone_verified_at' => null])->save();
        app(MemberPhoneVerificationService::class)->verify($this->member, '123456');
        $this->assertNotNull($this->member->fresh()->phone_verified_at);

        // The resend wait still applies, so staff cannot send (and pay for)
        // another text straight away.
        try {
            app(MemberPhoneVerificationService::class)->send($this->member, $addon, '203.0.113.8');
            $this->fail('A second code straight after the first should wait.');
        } catch (SmsOperationException $e) {
            $this->assertSame('cooldown', $e->reason);
        }
    }

    #[Test]
    public function a_top_up_takes_the_credit_under_the_row_lock_and_adds_to_the_live_balance(): void
    {
        $addon = $this->addon(100);
        // A send took credit after this copy of the row was loaded.
        GymSmsAddon::query()->whereKey($addon->id)->update(['credit_balance_pence' => 40]);

        $locks = $this->addonRowLocks(
            fn () => $this->service()->applyTopUp($addon, 500, 'cs_test_topup_1')
        );

        $this->assertNotEmpty($locks, 'A top-up must lock the add-on row before writing the balance.');
        $this->assertSame(540, (int) $addon->fresh()->credit_balance_pence);
        $this->assertSame(540, (int) $addon->credit_balance_pence);
        $this->assertDatabaseHas('sms_credit_ledger', [
            'type' => 'topup',
            'amount_pence' => 500,
            'balance_after_pence' => 540,
            'reference' => 'cs_test_topup_1',
        ]);

        // The same payment delivered again adds nothing.
        $this->service()->applyTopUp($addon->fresh(), 500, 'cs_test_topup_1');
        $this->assertSame(540, (int) $addon->fresh()->credit_balance_pence);
        $this->assertSame(1, SmsCreditLedger::query()->where('type', 'topup')->count());
    }

    #[Test]
    public function a_send_twilio_accepted_but_that_could_not_be_recorded_leaves_a_ledger_row_and_an_error_log(): void
    {
        $addon = $this->addon(100);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')->once()->andReturn((object) ['sid' => 'SMLOST1', 'status' => 'queued']);
        $this->app->instance(TwilioService::class, $twilio);

        SmsMessage::creating(function (): void {
            throw new RuntimeException('Lost the database connection');
        });

        Log::spy();

        try {
            $this->service()->sendToMember($addon, $this->member, 'Hello');
            $this->fail('The database error should reach the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('Lost the database connection', $e->getMessage());
        }

        // Twilio sent it, so the charge stands, and the ledger shows it.
        $this->assertSame(95, (int) $addon->fresh()->credit_balance_pence);
        $ledger = SmsCreditLedger::query()->where('type', 'deduction')->sole();
        $this->assertSame(-5, (int) $ledger->amount_pence);
        $this->assertSame(95, (int) $ledger->balance_after_pence);
        $this->assertSame(
            (int) $addon->fresh()->credit_balance_pence,
            100 + (int) SmsCreditLedger::query()->sum('amount_pence')
        );

        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context): bool => $context['twilio_sid'] === 'SMLOST1'
                && $context['ledger_id'] === $ledger->id
                && $context['gym_sms_addon_id'] === $addon->id
                && $context['amount_deducted_pence'] === 5)
            ->once();
    }
}
