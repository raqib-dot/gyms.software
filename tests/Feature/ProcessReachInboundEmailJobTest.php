<?php

namespace Tests\Feature;

use App\Jobs\ProcessReachInboundEmailJob;
use App\Models\EmailLog;
use App\Models\EmailLogContent;
use App\Models\Gym;
use App\Models\ReachConversation;
use App\Models\ReachConversationIngressEvent;
use App\Models\ReachConversationMessage;
use App\Models\Setting;
use App\Services\InboundRawMimeStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProcessReachInboundEmailJobTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function unmatched_clean_inbound_email_is_persisted_as_platform_conversation_on_admin_node(): void
    {
        config()->set('cluster.node_role', 'admin');
        Setting::set('mail.mailcow.inbound.platform_domain', 'reply.gyms.software');

        $rawMime = implode("\r\n", [
            'From: Sender Example <sender@example.com>',
            'To: Unknown Inbox <unknown@unmatched.example.com>',
            'Subject: Help with the platform',
            'Message-ID: <unmatched-1@example.com>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Please route this into the root account.',
        ]);

        $storage = $this->fakeInboundStorage($rawMime);
        app()->instance(InboundRawMimeStorageService::class, $storage);

        $event = ReachConversationIngressEvent::query()->create([
            'provider_message_id' => 'mailcow-unmatched-admin',
            'scope' => 'unknown',
            'status' => 'queued',
            'route_status' => 'inactive_route',
            'recipient_email' => 'unknown@unmatched.example.com',
            'bucket' => 'local-mailcow',
            'object_key' => 'mailcow/2026/04/16/unmatched.eml',
            'spam_verdict' => 'PASS',
            'virus_verdict' => 'PASS',
            'mail_metadata' => [
                'source' => 'sender@example.com',
                'destination' => ['unknown@unmatched.example.com'],
            ],
            'receipt_metadata' => [],
            'queued_at' => now(),
        ]);

        app()->call([new ProcessReachInboundEmailJob($event->id), 'handle']);

        $event->refresh();

        $this->assertSame('processed', $event->status);
        $this->assertSame('fallback_platform', $event->route_status);
        $this->assertSame('platform', $event->scope);
        $this->assertSame('reply.gyms.software', $event->inbound_domain);
        $this->assertNotNull($event->processed_at);
        $this->assertNotNull($event->raw_deleted_at);
        $this->assertSame([['local-mailcow', 'mailcow/2026/04/16/unmatched.eml']], $storage->deleted);

        $conversation = ReachConversation::query()->first();
        $this->assertNotNull($conversation);
        $this->assertSame('platform', $conversation->scope);
        $this->assertNull($conversation->gym_id);
        $this->assertSame('unknown@unmatched.example.com', $conversation->recipient_email);
        $this->assertSame('sender@example.com', $conversation->external_email);
        $this->assertSame('Help with the platform', $conversation->subject);

        $message = ReachConversationMessage::query()->first();
        $this->assertNotNull($message);
        $this->assertSame('inbound', $message->direction);
        $this->assertSame('message', $message->kind);
        $this->assertSame('mailcow-unmatched-admin', $message->provider_message_id);
        $this->assertSame('Please route this into the root account.', trim((string) $message->text_body));
    }

    #[Test]
    public function unmatched_clean_inbound_email_is_ignored_on_client_node(): void
    {
        config()->set('cluster.node_role', 'client');
        Setting::set('mail.mailcow.inbound.platform_domain', 'reply.gyms.software');

        $rawMime = implode("\r\n", [
            'From: Sender Example <sender@example.com>',
            'To: Unknown Inbox <unknown@unmatched.example.com>',
            'Subject: Help with the platform',
            'Message-ID: <unmatched-client@example.com>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'This should not create a root platform conversation on a client node.',
        ]);

        $storage = $this->fakeInboundStorage($rawMime);
        app()->instance(InboundRawMimeStorageService::class, $storage);

        $event = ReachConversationIngressEvent::query()->create([
            'provider_message_id' => 'mailcow-unmatched-client',
            'scope' => 'unknown',
            'status' => 'queued',
            'route_status' => 'inactive_route',
            'recipient_email' => 'unknown@unmatched.example.com',
            'bucket' => 'local-mailcow',
            'object_key' => 'mailcow/2026/04/16/client-unmatched.eml',
            'spam_verdict' => 'PASS',
            'virus_verdict' => 'PASS',
            'mail_metadata' => [
                'source' => 'sender@example.com',
                'destination' => ['unknown@unmatched.example.com'],
            ],
            'receipt_metadata' => [],
            'queued_at' => now(),
        ]);

        app()->call([new ProcessReachInboundEmailJob($event->id), 'handle']);

        $event->refresh();

        $this->assertSame('ignored', $event->status);
        $this->assertSame('inactive_route', $event->route_status);
        $this->assertSame(0, ReachConversation::query()->count());
        $this->assertSame([['local-mailcow', 'mailcow/2026/04/16/client-unmatched.eml']], $storage->deleted);
    }

    #[Test]
    public function spam_failed_inbound_email_is_stored_in_junk_for_platform_admin(): void
    {
        config()->set('cluster.node_role', 'admin');
        Setting::set('mail.mailcow.inbound.platform_domain', 'reply.gyms.software');

        $rawMime = implode("\r\n", [
            'From: Sender Example <sender@example.com>',
            'To: Junk Inbox <junk@unmatched.example.com>',
            'Subject: Suspicious platform message',
            'Message-ID: <spam-1@example.com>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Please keep this visible in the junk folder.',
        ]);

        $storage = $this->fakeInboundStorage($rawMime);
        app()->instance(InboundRawMimeStorageService::class, $storage);

        $event = ReachConversationIngressEvent::query()->create([
            'provider_message_id' => 'mailcow-spam-admin',
            'scope' => 'unknown',
            'status' => 'queued',
            'route_status' => 'inactive_route',
            'recipient_email' => 'junk@unmatched.example.com',
            'bucket' => 'local-mailcow',
            'object_key' => 'mailcow/2026/04/16/spam.eml',
            'spam_verdict' => 'FAIL',
            'virus_verdict' => 'PASS',
            'mail_metadata' => [
                'source' => 'sender@example.com',
                'destination' => ['junk@unmatched.example.com'],
            ],
            'receipt_metadata' => [],
            'queued_at' => now(),
        ]);

        app()->call([new ProcessReachInboundEmailJob($event->id), 'handle']);

        $event->refresh();
        $this->assertSame('processed', $event->status);
        $this->assertSame('spam_fail', $event->event_type);
        $this->assertSame([['local-mailcow', 'mailcow/2026/04/16/spam.eml']], $storage->deleted);

        $conversation = ReachConversation::query()->first();
        $this->assertNotNull($conversation);
        $this->assertSame('platform', $conversation->scope);
        $this->assertSame('junk', $conversation->folder);
        $this->assertSame('Spam', $conversation->category);
        $this->assertSame('Suspicious platform message', $conversation->subject);

        $message = ReachConversationMessage::query()->first();
        $this->assertNotNull($message);
        $this->assertSame('message', $message->kind);
        $this->assertSame('spam_fail', $message->event_type);
        $this->assertStringContainsString('visible in the junk folder', (string) $message->text_body);
    }

    #[Test]
    public function inbound_delivery_status_bounce_suppresses_the_failed_recipient(): void
    {
        config()->set('cluster.node_role', 'admin');
        Setting::set('mail.mailcow.inbound.platform_domain', 'reply.gyms.software');

        EmailLog::query()->create([
            'recipient_email' => 'failed.member@example.com',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'source_type' => EmailLog::SOURCE_MAILABLE,
            'subject' => 'Membership renewal',
            'message_id' => 'renewal-1@gyms.software',
            'status' => EmailLog::STATUS_SENT,
            'sent_at' => now()->subMinutes(5),
        ]);

        $boundary = 'bounce-boundary';
        $rawMime = implode("\r\n", [
            'From: Mail Delivery Subsystem <mailer-daemon@mail.gyms.software>',
            'To: Bounce Inbox <bounce@gyms.software>',
            'Subject: Delivery Status Notification (Failure)',
            'Message-ID: <bounce-1@example.com>',
            'Return-Path: <>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="'.$boundary.'"',
            '',
            '--'.$boundary,
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Delivery failed for failed.member@example.com.',
            '',
            '--'.$boundary,
            'Content-Type: message/delivery-status',
            '',
            'Final-Recipient: rfc822; failed.member@example.com',
            'Action: failed',
            'Status: 5.1.1',
            'Diagnostic-Code: smtp; 550 5.1.1 user unknown',
            '',
            '--'.$boundary,
            'Content-Type: text/rfc822-headers',
            '',
            'From: Gym <hello@gyms.software>',
            'To: failed.member@example.com',
            'Subject: Membership renewal',
            'Message-ID: <renewal-1@gyms.software>',
            '',
            '--'.$boundary.'--',
            '',
        ]);

        $storage = $this->fakeInboundStorage($rawMime);
        app()->instance(InboundRawMimeStorageService::class, $storage);

        $event = ReachConversationIngressEvent::query()->create([
            'provider_message_id' => 'mailcow-bounce-admin',
            'scope' => 'platform',
            'status' => 'queued',
            'route_status' => 'fallback_platform',
            'recipient_email' => 'bounce@gyms.software',
            'bucket' => 'local-mailcow',
            'object_key' => 'mailcow/2026/05/04/bounce.eml',
            'spam_verdict' => 'PASS',
            'virus_verdict' => 'PASS',
            'mail_metadata' => [
                'source' => 'mailer-daemon@mail.gyms.software',
                'destination' => ['bounce@gyms.software'],
            ],
            'receipt_metadata' => [],
            'queued_at' => now(),
        ]);

        app()->call([new ProcessReachInboundEmailJob($event->id), 'handle']);

        $this->assertDatabaseHas('email_suppressions', [
            'email' => 'failed.member@example.com',
            'reason' => 'bounce',
        ]);

        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'failed.member@example.com',
            'status' => EmailLog::STATUS_BOUNCED,
        ]);

        $event->refresh();
        $this->assertSame('processed', $event->status);
        $this->assertSame('bounce', $event->event_type);
        $this->assertSame([['local-mailcow', 'mailcow/2026/05/04/bounce.eml']], $storage->deleted);

        $conversation = ReachConversation::query()->first();
        $this->assertNotNull($conversation);
        $this->assertSame('platform', $conversation->scope);
        $this->assertNull($conversation->gym_id);
        $this->assertSame('bounce@gyms.software', $conversation->recipient_email);
        $this->assertSame('mailer-daemon@mail.gyms.software', $conversation->external_email);
        $this->assertSame('Delivery Status Notification (Failure)', $conversation->subject);

        $message = ReachConversationMessage::query()->first();
        $this->assertNotNull($message);
        $this->assertSame('inbound', $message->direction);
        $this->assertSame('event', $message->kind);
        $this->assertSame('bounce', $message->event_type);
        $this->assertSame('mailcow-bounce-admin', $message->provider_message_id);
        $this->assertStringContainsString('Delivery failed for failed.member@example.com.', (string) $message->text_body);
        $this->assertContains('failed.member@example.com', data_get($message->metadata, 'suppressed_recipients', []));
    }

    /**
     * End to end through the real MIME parser: the message/delivery-status
     * part of a "delayed" report must reach the Action check, so a
     * greylisting delay does not block the address for good.
     */
    #[Test]
    public function inbound_delivery_delay_notice_does_not_suppress_the_recipient(): void
    {
        config()->set('cluster.node_role', 'admin');
        Setting::set('mail.mailcow.inbound.platform_domain', 'reply.gyms.software');

        EmailLog::query()->create([
            'recipient_email' => 'slow.member@example.com',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'source_type' => EmailLog::SOURCE_MAILABLE,
            'subject' => 'Membership renewal',
            'status' => EmailLog::STATUS_SENT,
            'sent_at' => now()->subHours(4),
        ]);

        $boundary = 'delay-boundary';
        $rawMime = implode("\r\n", [
            'From: Mail Delivery Subsystem <mailer-daemon@mail.gyms.software>',
            'To: Bounce Inbox <bounce@gyms.software>',
            'Subject: Delivery Status Notification (Delay)',
            'Message-ID: <delay-1@example.com>',
            'Return-Path: <>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="'.$boundary.'"',
            '',
            '--'.$boundary,
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Delivery to slow.member@example.com has been delayed. The server will keep trying.',
            '',
            '--'.$boundary,
            'Content-Type: message/delivery-status',
            '',
            'Reporting-MTA: dns; mail.gyms.software',
            'Arrival-Date: Sat, 26 Sep 2026 10:00:00 +0100',
            '',
            'Final-Recipient: rfc822; slow.member@example.com',
            'Action: delayed',
            'Status: 4.4.7',
            'Diagnostic-Code: smtp; 451 4.7.1 Greylisted, try again later',
            'Will-Retry-Until: Mon, 28 Sep 2026 10:00:00 +0100',
            '',
            '--'.$boundary.'--',
            '',
        ]);

        app()->instance(InboundRawMimeStorageService::class, $this->fakeInboundStorage($rawMime));

        $event = ReachConversationIngressEvent::query()->create([
            'provider_message_id' => 'mailcow-delay-admin',
            'scope' => 'platform',
            'status' => 'queued',
            'route_status' => 'fallback_platform',
            'recipient_email' => 'bounce@gyms.software',
            'bucket' => 'local-mailcow',
            'object_key' => 'mailcow/2026/09/26/delay.eml',
            'spam_verdict' => 'PASS',
            'virus_verdict' => 'PASS',
            'mail_metadata' => [
                'source' => 'mailer-daemon@mail.gyms.software',
                'destination' => ['bounce@gyms.software'],
            ],
            'receipt_metadata' => [],
            'queued_at' => now(),
        ]);

        app()->call([new ProcessReachInboundEmailJob($event->id), 'handle']);

        $this->assertSame('processed', $event->fresh()->status);
        $this->assertDatabaseCount('email_suppressions', 0);
        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'slow.member@example.com',
            'status' => EmailLog::STATUS_SENT,
        ]);
    }

    #[Test]
    public function inbound_bounce_for_logged_gym_email_routes_to_that_gym_and_suppresses_recipient(): void
    {
        config()->set('cluster.node_role', 'admin');
        Setting::set('mail.mailcow.inbound.platform_domain', 'reply.gyms.software');

        $gym = Gym::factory()->create([
            'name' => 'FLEX Fitness',
        ]);

        // Sent through our own mail server over SMTP: the log holds the
        // server's queue id, and the Message-ID is in the stored copy.
        $sentCopy = EmailLogContent::storeRaw(implode("\r\n", [
            'From: FLEX Fitness <hello@flex.example.com>',
            'To: failed.member@example.net',
            'Subject: Your membership update',
            'Message-ID: <update-flex-1@flex.example.com>',
            '',
            'Your membership has been updated.',
        ]));

        EmailLog::query()->create([
            'gym_id' => $gym->id,
            'sender_email' => 'hello@flex.example.com',
            'recipient_email' => 'failed.member@example.net',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'source_type' => EmailLog::SOURCE_RELAY,
            'subject' => 'Your membership update',
            'message_id' => '4ABCD12345',
            'email_log_content_id' => $sentCopy?->id,
            'status' => EmailLog::STATUS_SENT,
            'sent_at' => now()->subMinutes(5),
        ]);

        $boundary = 'gym-bounce-boundary';
        $rawMime = implode("\r\n", [
            'From: Mail Delivery Subsystem <mailer-daemon@mail.gyms.software>',
            'To: Bounce Inbox <bounce@gyms.software>',
            'Subject: Delivery Status Notification (Failure)',
            'Message-ID: <bounce-flex-1@example.com>',
            'Return-Path: <>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="'.$boundary.'"',
            '',
            '--'.$boundary,
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Delivery failed for failed.member@example.net.',
            '',
            '--'.$boundary,
            'Content-Type: message/delivery-status',
            '',
            'X-Postfix-Queue-ID: 4ABCD12345',
            'Final-Recipient: rfc822; failed.member@example.net',
            'Action: failed',
            'Status: 5.1.1',
            'Diagnostic-Code: smtp; 550 5.1.1 user unknown',
            '',
            '--'.$boundary,
            'Content-Type: message/rfc822',
            '',
            'From: FLEX Fitness <hello@flex.example.com>',
            'To: failed.member@example.net',
            'Subject: Your membership update',
            'Message-ID: <update-flex-1@flex.example.com>',
            '',
            'Your membership has been updated.',
            '',
            '--'.$boundary.'--',
            '',
        ]);

        $storage = $this->fakeInboundStorage($rawMime);
        app()->instance(InboundRawMimeStorageService::class, $storage);

        $event = ReachConversationIngressEvent::query()->create([
            'provider_message_id' => 'mailcow-bounce-gym-admin',
            'scope' => 'platform',
            'status' => 'queued',
            'route_status' => 'fallback_platform',
            'recipient_email' => 'bounce@gyms.software',
            'bucket' => 'local-mailcow',
            'object_key' => 'mailcow/2026/05/04/bounce-flex.eml',
            'spam_verdict' => 'PASS',
            'virus_verdict' => 'PASS',
            'mail_metadata' => [
                'source' => 'mailer-daemon@mail.gyms.software',
                'destination' => ['bounce@gyms.software'],
            ],
            'receipt_metadata' => [],
            'queued_at' => now(),
        ]);

        app()->call([new ProcessReachInboundEmailJob($event->id), 'handle']);

        $event->refresh();
        $this->assertSame('processed', $event->status);
        $this->assertSame('active', $event->route_status);
        $this->assertSame('gym', $event->scope);
        $this->assertSame($gym->id, $event->gym_id);
        $this->assertNull($event->inbound_domain);
        $this->assertSame('bounce', $event->event_type);

        $this->assertDatabaseHas('email_suppressions', [
            'email' => 'failed.member@example.net',
            'reason' => 'bounce',
        ]);

        $conversation = ReachConversation::query()->first();
        $this->assertNotNull($conversation);
        $this->assertSame('gym', $conversation->scope);
        $this->assertSame($gym->id, $conversation->gym_id);
        $this->assertSame('bounce@gyms.software', $conversation->recipient_email);

        $message = ReachConversationMessage::query()->first();
        $this->assertNotNull($message);
        $this->assertSame('event', $message->kind);
        $this->assertSame('bounce', $message->event_type);
        $this->assertContains('failed.member@example.net', data_get($message->metadata, 'suppressed_recipients', []));
    }

    #[Test]
    public function an_email_with_a_subject_sender_name_and_message_id_over_255_characters_is_stored_cut_to_fit(): void
    {
        config()->set('cluster.node_role', 'admin');
        Setting::set('mail.mailcow.inbound.platform_domain', 'reply.gyms.software');

        $subject = 'Fwd: '.str_repeat('membership renewal notice ', 12);
        $name = str_repeat('Accounts Payable Team ', 14);
        $messageId = '<'.str_repeat('a1b2c3d4e5', 30).'@example.com>';
        $this->assertGreaterThan(255, mb_strlen($subject));
        $this->assertGreaterThan(255, mb_strlen(trim($name)));

        $rawMime = implode("\r\n", [
            'From: "'.trim($name).'" <sender@example.com>',
            'To: Unknown Inbox <unknown@unmatched.example.com>',
            'Subject: '.trim($subject),
            'Message-ID: '.$messageId,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Please see the notice below.',
        ]);

        $storage = $this->fakeInboundStorage($rawMime);
        app()->instance(InboundRawMimeStorageService::class, $storage);

        $event = ReachConversationIngressEvent::query()->create([
            'provider_message_id' => 'mailcow-long-headers-admin',
            'scope' => 'unknown',
            'status' => 'queued',
            'route_status' => 'inactive_route',
            'recipient_email' => 'unknown@unmatched.example.com',
            'bucket' => 'local-mailcow',
            'object_key' => 'mailcow/2026/10/03/long-headers.eml',
            'spam_verdict' => 'PASS',
            'virus_verdict' => 'PASS',
            'mail_metadata' => [
                'source' => 'sender@example.com',
                'destination' => ['unknown@unmatched.example.com'],
            ],
            'receipt_metadata' => [],
            'queued_at' => now(),
        ]);

        app()->call([new ProcessReachInboundEmailJob($event->id), 'handle']);

        $this->assertSame('processed', $event->refresh()->status);

        $conversation = ReachConversation::query()->first();
        $this->assertNotNull($conversation);
        $this->assertSame(rtrim(mb_substr(trim($subject), 0, 255)), $conversation->subject);
        $this->assertSame(rtrim(mb_substr(trim($name), 0, 255)), $conversation->external_name);

        $message = ReachConversationMessage::query()->first();
        $this->assertNotNull($message);
        $this->assertSame($conversation->subject, $message->subject);
        $this->assertSame($conversation->external_name, $message->from_name);
        // The parser hands the Message-ID over without its angle brackets.
        $this->assertSame(mb_substr(trim($messageId, '<>'), 0, 255), $message->message_id_header);
        $this->assertSame('Please see the notice below.', trim((string) $message->text_body));
    }

    private function fakeInboundStorage(string $rawMime): InboundRawMimeStorageService
    {
        return new class($rawMime) extends InboundRawMimeStorageService
        {
            public array $deleted = [];

            public function __construct(private readonly string $rawMime)
            {
            }

            public function fetchRawMime(ReachConversationIngressEvent $event): string
            {
                return $this->rawMime;
            }

            public function deleteRawMime(ReachConversationIngressEvent $event): void
            {
                $this->deleted[] = [(string) $event->bucket, (string) $event->object_key];
            }
        };
    }
}
