<?php

namespace Tests\Feature;

use App\Models\EmailLog;
use App\Services\EmailRecipientComplianceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A "delivery delayed" notice means the mail is still being retried. Only a
 * DSN whose Action is "failed" should put the address on the block list.
 */
class InboundDelayNoticeSuppressionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<int, string>  $statusLines
     * @return array<string, mixed>
     */
    private function parsedDsn(string $textBody, array $statusLines): array
    {
        return [
            'subject' => 'Delivery Status Notification',
            'text_body' => $textBody,
            'attachments' => [[
                'mime_type' => 'message/delivery-status',
                'content_base64' => base64_encode(implode("\r\n", $statusLines)),
            ]],
        ];
    }

    #[Test]
    public function a_delay_notice_does_not_suppress_the_recipient(): void
    {
        EmailLog::query()->create([
            'recipient_email' => 'slow.member@example.com',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'subject' => 'Membership renewal',
            'status' => EmailLog::STATUS_SENT,
            'sent_at' => now()->subHour(),
        ]);

        $parsed = $this->parsedDsn(
            'Delivery to slow.member@example.com has been delayed. We will keep trying.',
            [
                'Reporting-MTA: dns; mail.gyms.software',
                '',
                'Final-Recipient: rfc822; slow.member@example.com',
                'Action: delayed',
                'Status: 4.4.7',
                'Will-Retry-Until: Sat, 3 Oct 2026 10:00:00 +0000',
            ]
        );

        $suppressed = app(EmailRecipientComplianceService::class)
            ->suppressRecipientsFromInboundEvent($parsed, ['event_type' => 'delivery_status']);

        $this->assertSame([], $suppressed);
        $this->assertDatabaseMissing('email_suppressions', ['email' => 'slow.member@example.com']);
        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'slow.member@example.com',
            'status' => EmailLog::STATUS_SENT,
        ]);
    }

    #[Test]
    public function a_delay_notice_classified_as_a_bounce_does_not_suppress_either(): void
    {
        $parsed = $this->parsedDsn('Delivery delayed for slow.member@example.com.', [
            'Final-Recipient: rfc822; slow.member@example.com',
            'Action: delayed',
            'Status: 4.2.2',
        ]);

        $suppressed = app(EmailRecipientComplianceService::class)
            ->suppressRecipientsFromInboundEvent($parsed, ['event_type' => 'bounce']);

        $this->assertSame([], $suppressed);
        $this->assertDatabaseMissing('email_suppressions', ['email' => 'slow.member@example.com']);
    }

    #[Test]
    public function only_the_failed_recipient_of_a_mixed_report_is_suppressed(): void
    {
        // A bounce only blocks an address we sent the returned email to.
        foreach (['gone@example.com', 'slow@example.com'] as $recipient) {
            EmailLog::query()->create([
                'recipient_email' => $recipient,
                'email_type' => EmailLog::TYPE_TRANSACTIONAL,
                'subject' => 'Class update',
                'message_id' => 'class-update-1@gyms.software',
                'status' => EmailLog::STATUS_SENT,
                'sent_at' => now()->subHour(),
            ]);
        }

        $parsed = $this->parsedDsn('Some recipients failed.', [
            'Reporting-MTA: dns; mail.gyms.software',
            '',
            'Final-Recipient: rfc822; gone@example.com',
            'Action: failed',
            'Status: 5.1.1',
            '',
            'Final-Recipient: rfc822; slow@example.com',
            'Action: delayed',
            'Status: 4.4.7',
        ]);
        $parsed['attachments'][] = [
            'mime_type' => 'text/rfc822-headers',
            'content_base64' => base64_encode("Message-ID: <class-update-1@gyms.software>\r\nSubject: Class update\r\n"),
        ];

        $suppressed = app(EmailRecipientComplianceService::class)
            ->suppressRecipientsFromInboundEvent($parsed, ['event_type' => 'delivery_status']);

        $this->assertSame(['gone@example.com'], $suppressed);
        $this->assertDatabaseHas('email_suppressions', ['email' => 'gone@example.com', 'reason' => 'bounce']);
        $this->assertDatabaseMissing('email_suppressions', ['email' => 'slow@example.com']);
    }
}
