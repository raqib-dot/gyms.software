<?php

namespace Tests\Unit;

use App\Services\ReachInboundMessageClassifier;
use App\Services\ReachIncomingEmailParser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReachInboundMessageClassifierTest extends TestCase
{
    #[Test]
    public function auto_submitted_messages_are_classified_as_events(): void
    {
        $parser = new ReachIncomingEmailParser();
        $classifier = new ReachInboundMessageClassifier();

        $parsed = $parser->parse(implode("\r\n", [
            'From: autoresponder@example.com',
            'To: reply@example.com',
            'Subject: Automatic reply',
            'Auto-Submitted: auto-replied',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'I am away from the office.',
        ]));

        $result = $classifier->classify($parsed['message']);

        $this->assertSame('event', $result['kind']);
        $this->assertSame('auto_replied', $result['event_type']);
    }

    #[Test]
    public function multipart_delivery_status_reports_are_classified_as_events(): void
    {
        $parser = new ReachIncomingEmailParser();
        $classifier = new ReachInboundMessageClassifier();

        $raw = implode("\r\n", [
            'From: MAILER-DAEMON@example.com',
            'To: reply@example.com',
            'Subject: Delivery Status Notification',
            'Return-Path: <>',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="abc123"',
            '',
            '--abc123',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'This is a delivery status notification.',
            '--abc123',
            'Content-Type: message/delivery-status',
            '',
            'Final-Recipient: rfc822; user@example.com',
            '--abc123--',
        ]);

        $parsed = $parser->parse($raw);
        $result = $classifier->classify($parsed['message']);

        $this->assertSame('event', $result['kind']);
        $this->assertSame('bounce', $result['event_type']);
    }

    #[Test]
    public function spam_failed_messages_are_classified_as_junk_messages(): void
    {
        $parser = new ReachIncomingEmailParser();
        $classifier = new ReachInboundMessageClassifier();

        $parsed = $parser->parse(implode("\r\n", [
            'From: sender@example.com',
            'To: support@example.com',
            'Subject: Suspicious message',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'This message should be visible in junk.',
        ]));

        $result = $classifier->classify($parsed['message'], ['spam' => 'FAIL']);

        $this->assertSame('message', $result['kind']);
        $this->assertSame('spam_fail', $result['event_type']);
        $this->assertSame('junk', $result['folder']);
        $this->assertSame('Spam', $result['category']);
    }
}
