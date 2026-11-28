<?php

namespace Tests\Feature;

use App\Models\EmailLog;
use App\Services\EmailRecipientComplianceService;
use App\Services\ReachIncomingEmailParser;
use App\Services\ReachInboundMessageClassifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Anyone could send the platform mailbox an email from "MAILER-DAEMON"
 * naming any address, and that address was then blocked for every email,
 * password resets and sign-in codes included. A bounce now only blocks an
 * address when it quotes the Message-ID of an email we sent to it.
 */
class ForgedBounceDoesNotBlockEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The victim was sent a password reset a few minutes ago, which a
        // stranger can set off from the sign-in page.
        EmailLog::query()->create([
            'recipient_email' => 'owner@somegym.example',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'subject' => 'Reset your password',
            'message_id' => 'a1b2c3d4e5f6@gyms.software',
            'status' => EmailLog::STATUS_SENT,
            'sent_at' => now()->subMinutes(3),
        ]);
    }

    #[Test]
    public function a_plain_email_from_mailer_daemon_naming_an_address_blocks_nothing(): void
    {
        $suppressed = $this->handle(implode("\r\n", [
            'From: MAILER-DAEMON@attacker.example',
            'To: anything@reply.gyms.software',
            'Subject: Undeliverable',
            'Message-ID: <fake-1@attacker.example>',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'delivery failed: owner@somegym.example',
        ]));

        $this->assertSame([], $suppressed);
        $this->assertDatabaseCount('email_suppressions', 0);
        $this->assertNull(app(EmailRecipientComplianceService::class)->blockedReason('owner@somegym.example'));
        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'owner@somegym.example',
            'status' => EmailLog::STATUS_SENT,
        ]);
    }

    #[Test]
    public function a_forged_delivery_report_quoting_a_made_up_message_blocks_nothing(): void
    {
        $suppressed = $this->handle($this->report('owner@somegym.example', 'made-up-9@gyms.software'));

        $this->assertSame([], $suppressed);
        $this->assertDatabaseCount('email_suppressions', 0);
    }

    #[Test]
    public function a_report_quoting_an_email_sent_to_someone_else_does_not_block_the_named_address(): void
    {
        // The stranger's own copy of an email: they can read its Message-ID.
        EmailLog::query()->create([
            'recipient_email' => 'stranger@attacker.example',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'subject' => 'Your class booking',
            'message_id' => 'booking-7@gyms.software',
            'status' => EmailLog::STATUS_SENT,
            'sent_at' => now()->subMinutes(10),
        ]);

        $suppressed = $this->handle($this->report('owner@somegym.example', 'booking-7@gyms.software'));

        $this->assertSame([], $suppressed);
        $this->assertDatabaseCount('email_suppressions', 0);
    }

    #[Test]
    public function a_real_bounce_of_an_email_we_sent_still_blocks_the_address(): void
    {
        $suppressed = $this->handle($this->report('owner@somegym.example', 'A1B2C3D4E5F6@gyms.software'));

        $this->assertSame(['owner@somegym.example'], $suppressed);
        $this->assertDatabaseHas('email_suppressions', [
            'email' => 'owner@somegym.example',
            'reason' => 'bounce',
        ]);
        $this->assertSame('suppressed', app(EmailRecipientComplianceService::class)->blockedReason('owner@somegym.example'));
    }

    /**
     * @return array<int,string>
     */
    private function handle(string $rawMime): array
    {
        $parsed = app(ReachIncomingEmailParser::class)->parse($rawMime);
        $classification = app(ReachInboundMessageClassifier::class)->classify($parsed['message']);

        return app(EmailRecipientComplianceService::class)
            ->suppressRecipientsFromInboundEvent($parsed, $classification, 'inbound-test');
    }

    private function report(string $failedRecipient, string $quotedMessageId): string
    {
        $boundary = 'report-boundary';

        return implode("\r\n", [
            'From: Mail Delivery System <MAILER-DAEMON@mail.example>',
            'To: bounce@reply.gyms.software',
            'Subject: Undelivered Mail Returned to Sender',
            'Message-ID: <report-1@mail.example>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="'.$boundary.'"',
            '',
            '--'.$boundary,
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Your message could not be delivered.',
            '',
            '--'.$boundary,
            'Content-Type: message/delivery-status',
            '',
            'Reporting-MTA: dns; mail.example',
            '',
            'Final-Recipient: rfc822; '.$failedRecipient,
            'Action: failed',
            'Status: 5.1.1',
            '',
            '--'.$boundary,
            'Content-Type: text/rfc822-headers',
            '',
            'From: Gym <hello@gyms.software>',
            'To: '.$failedRecipient,
            'Subject: Reset your password',
            'Message-ID: <'.$quotedMessageId.'>',
            '',
            '--'.$boundary.'--',
            '',
        ]);
    }
}
