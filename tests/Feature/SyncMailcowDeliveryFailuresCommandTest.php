<?php

namespace Tests\Feature;

use App\Models\EmailLog;
use App\Services\EmailRecipientComplianceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SyncMailcowDeliveryFailuresCommandTest extends TestCase
{
    use RefreshDatabase;

    private const GMAIL_REJECTION = 'host gmail-smtp-in.l.google.com[172.217.218.27] said: 550-5.7.25 [95.179.130.78] The IP address sending this message does not have a 550-5.7.25 PTR record setup, or the corresponding forward DNS entry does not 550-5.7.25 match the sending IP. (in reply to end of DATA command)';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('services.mailcow.provisioning.base_url', 'https://ms01.gyms.software');
        config()->set('services.mailcow.provisioning.api_key', 'mailcow-api-key');
    }

    private function sentLog(string $recipient, string $queueId): EmailLog
    {
        return EmailLog::query()->create([
            'recipient_email' => $recipient,
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'subject' => 'You’re invited',
            'status' => EmailLog::STATUS_SENT,
            'status_code' => '200',
            'mailer' => 'mailcow',
            'message_id' => $queueId,
            'sent_at' => now()->subMinutes(2),
        ]);
    }

    /**
     * @param  array<int,string>  $messages  oldest first
     */
    private function fakePostfixLog(array $messages, bool $sameSecond = false): void
    {
        $time = now()->subMinutes(2)->getTimestamp();
        $rows = [];
        foreach ($messages as $offset => $message) {
            $rows[] = ['time' => (string) ($sameSecond ? $time : $time + $offset), 'program' => 'postfix/smtp', 'message' => $message, 'priority' => 'info'];
        }

        // Mailcow returns the newest line first.
        Http::fake([
            'ms01.gyms.software/api/v1/get/logs/postfix/*' => Http::response(array_reverse($rows)),
        ]);
    }

    #[Test]
    public function it_marks_a_rejected_email_as_failed_and_leaves_delivered_ones_sent(): void
    {
        $rejected = $this->sentLog('rejected@example.com', '64B5137D827');
        $delivered = $this->sentLog('delivered@example.com', '984B037D7DB');

        $this->fakePostfixLog([
            '64B5137D827: from=<noreply@gyms.software>, size=55375, nrcpt=1 (queue active)',
            '64B5137D827: to=<rejected@example.com>, relay=gmail-smtp-in.l.google.com[172.217.218.27]:25, delay=1.4, delays=0.05/0/1.1/0.27, dsn=5.7.25, status=bounced ('.self::GMAIL_REJECTION.')',
            '64B5137D827: removed',
            '984B037D7DB: to=<delivered@example.com>, relay=gmail-smtp-in.l.google.com[172.217.218.27]:25, delay=0.87, delays=0.32/0.06/0.16/0.33, dsn=2.0.0, status=sent (250 2.0.0 OK  1791032031 - gsmtp)',
        ]);

        $this->artisan('mail:sync-mailcow-delivery')
            ->expectsOutputToContain('Marked 1 sent email(s) as failed.')
            ->assertSuccessful();

        $rejected->refresh();
        $this->assertSame(EmailLog::STATUS_FAILED, $rejected->status);
        $this->assertSame('5.7.25', $rejected->status_code);
        $this->assertSame(self::GMAIL_REJECTION, $rejected->error_message);

        $this->assertSame(EmailLog::STATUS_SENT, $delivered->refresh()->status);

        // A rejection aimed at our server must not block later mail to the address.
        $this->assertFalse(app(EmailRecipientComplianceService::class)->isSuppressed('rejected@example.com'));
    }

    #[Test]
    public function it_fails_an_email_postfix_gave_up_on_but_not_one_still_being_retried(): void
    {
        $expired = $this->sentLog('expired@example.com', 'AAAA11111111');
        $retrying = $this->sentLog('retrying@example.com', 'BBBB22222222');

        $this->fakePostfixLog([
            'AAAA11111111: to=<expired@example.com>, relay=none, delay=432000, delays=431999/0.01/1/0, dsn=4.4.1, status=deferred (connect to mx.example.com[203.0.113.9]:25: Connection timed out)',
            'BBBB22222222: to=<retrying@example.com>, relay=none, delay=600, delays=599/0.01/1/0, dsn=4.4.1, status=deferred (connect to mx.example.com[203.0.113.9]:25: Connection timed out)',
            'AAAA11111111: from=<noreply@gyms.software>, status=expired, returned to sender',
        ]);

        $this->artisan('mail:sync-mailcow-delivery')->assertSuccessful();

        $expired->refresh();
        $this->assertSame(EmailLog::STATUS_FAILED, $expired->status);
        $this->assertSame('4.4.1', $expired->status_code);
        $this->assertStringContainsString('Connection timed out', (string) $expired->error_message);

        $this->assertSame(EmailLog::STATUS_SENT, $retrying->refresh()->status);
    }

    #[Test]
    public function it_fails_an_expired_email_whose_last_retry_was_logged_in_the_same_second(): void
    {
        $expired = $this->sentLog('expired@example.com', 'DDDD44444444');

        // Postfix logs the last retry and the give-up line together, and
        // Mailcow's timestamps only go down to the second.
        $this->fakePostfixLog([
            'DDDD44444444: to=<expired@example.com>, relay=none, delay=432000, delays=431999/0.01/1/0, dsn=4.4.1, status=deferred (connect to mx.example.com[203.0.113.9]:25: Connection timed out)',
            'DDDD44444444: from=<noreply@gyms.software>, status=expired, returned to sender',
            'DDDD44444444: sender non-delivery notification: EEEE55555555',
        ], sameSecond: true);

        $this->artisan('mail:sync-mailcow-delivery')->assertSuccessful();

        $expired->refresh();
        $this->assertSame(EmailLog::STATUS_FAILED, $expired->status);
        $this->assertSame('4.4.1', $expired->status_code);
        $this->assertStringContainsString('Connection timed out', (string) $expired->error_message);
    }

    #[Test]
    public function it_only_fails_the_recipient_the_log_line_names(): void
    {
        $rejected = $this->sentLog('rejected@example.com', 'CCCC33333333');
        $other = $this->sentLog('other@example.com', 'CCCC33333333');

        $this->fakePostfixLog([
            'CCCC33333333: to=<rejected@example.com>, relay=mx.example.com[203.0.113.9]:25, delay=1, delays=0/0/1/0, dsn=5.1.1, status=bounced (host mx.example.com[203.0.113.9] said: 550 5.1.1 User unknown (in reply to RCPT TO command))',
        ]);

        $this->artisan('mail:sync-mailcow-delivery')->assertSuccessful();

        $this->assertSame(EmailLog::STATUS_FAILED, $rejected->refresh()->status);
        $this->assertSame(EmailLog::STATUS_SENT, $other->refresh()->status);
    }

    #[Test]
    public function it_checks_older_mail_only_on_the_slower_sweep(): void
    {
        $this->travelTo(now()->setTime(10, 7));
        $old = $this->sentLog('rejected@example.com', '64B5137D827');
        $old->forceFill(['created_at' => now()->subHours(3)])->save();

        $this->fakePostfixLog([
            '64B5137D827: to=<rejected@example.com>, relay=mx.example.com[203.0.113.9]:25, delay=1, delays=0/0/1/0, dsn=5.1.1, status=bounced (host mx.example.com[203.0.113.9] said: 550 5.1.1 User unknown (in reply to RCPT TO command))',
        ]);

        $this->artisan('mail:sync-mailcow-delivery')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame(EmailLog::STATUS_SENT, $old->refresh()->status);

        $this->travelTo(now()->setTime(10, 15));
        $this->artisan('mail:sync-mailcow-delivery')->assertSuccessful();
        $this->assertSame(EmailLog::STATUS_FAILED, $old->refresh()->status);
    }

    #[Test]
    public function it_does_not_call_mailcow_from_a_client_node(): void
    {
        config()->set('cluster.node_role', 'client');
        $this->sentLog('rejected@example.com', '64B5137D827');
        Http::fake();

        $this->artisan('mail:sync-mailcow-delivery')->assertSuccessful();

        Http::assertNothingSent();
    }
}
