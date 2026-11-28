<?php

namespace Tests\Unit;

use App\Services\ReachIncomingEmailParser;
use App\Support\ReachInboundAttachments;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * mail-mime-parser 3 hands attachment bodies back as PSR-7 streams. The
 * parser used to expect a string or PHP resource, so every attachment was
 * silently skipped.
 */
class ReachIncomingEmailParserAttachmentsTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../Fixtures/mail/';

    #[Test]
    public function a_pdf_and_an_image_parse_into_attachments_with_their_exact_bytes(): void
    {
        $parsed = (new ReachIncomingEmailParser())->parse((string) file_get_contents(self::FIXTURES.'pdf-and-image.eml'));

        $this->assertCount(2, $parsed['attachments']);
        $this->assertSame([], $parsed['dropped_attachments']);
        [$pdf, $image] = $parsed['attachments'];

        $this->assertSame('Membership form.pdf', $pdf['filename']);
        $this->assertSame('application/pdf', $pdf['mime_type']);
        $this->assertSame('attachment', $pdf['disposition']);
        $this->assertFalse($pdf['is_inline']);
        $this->assertNull($pdf['content_id']);
        $this->assertSame(file_get_contents(self::FIXTURES.'membership-form.pdf'), base64_decode($pdf['content_base64'], true));
        $this->assertSame(filesize(self::FIXTURES.'membership-form.pdf'), $pdf['size']);

        $this->assertSame('photo.png', $image['filename']);
        $this->assertSame('image/png', $image['mime_type']);
        $this->assertSame('inline', $image['disposition']);
        $this->assertTrue($image['is_inline']);
        $this->assertSame('photo@example.net', $image['content_id']);
        $this->assertSame(file_get_contents(self::FIXTURES.'photo.png'), base64_decode($image['content_base64'], true));
        $this->assertSame(filesize(self::FIXTURES.'photo.png'), $image['size']);

        $this->assertStringContainsString('the signed form and a photo', $parsed['text_body']);
    }

    #[Test]
    public function executables_markup_and_disguised_html_are_dropped(): void
    {
        $parsed = (new ReachIncomingEmailParser())->parse($this->mimeWith([
            ['setup.exe', 'application/octet-stream', "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xFF\xFF".str_repeat("\x00", 64)],
            ['page.html', 'text/html', '<html><body><script>alert(1)</script></body></html>'],
            ['logo.svg', 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>'],
            ['notes.txt', 'text/plain', "<!DOCTYPE html>\n<html><head><script>alert(1)</script></head></html>"],
            ['archive.zip', 'application/zip', "PK\x03\x04".str_repeat("\x00", 26)],
        ]));

        $this->assertSame([], $parsed['attachments']);
        $this->assertSame(
            ['setup.exe', 'page.html', 'logo.svg', 'notes.txt', 'archive.zip'],
            array_column($parsed['dropped_attachments'], 'filename'),
        );
        $this->assertSame(
            array_fill(0, 5, ReachInboundAttachments::REASON_TYPE_NOT_ALLOWED),
            array_column($parsed['dropped_attachments'], 'reason'),
        );
    }

    #[Test]
    public function the_contents_decide_the_stored_type_not_the_senders_label(): void
    {
        $png = (string) file_get_contents(self::FIXTURES.'photo.png');

        $parsed = (new ReachIncomingEmailParser())->parse($this->mimeWith([
            ['scan.pdf', 'application/pdf', $png],
            ['camera', 'application/octet-stream', $png],
        ]));

        $this->assertSame(['scan.png', 'camera.png'], array_column($parsed['attachments'], 'filename'));
        $this->assertSame(['image/png', 'image/png'], array_column($parsed['attachments'], 'mime_type'));
    }

    #[Test]
    public function a_file_over_the_size_limit_is_dropped_with_its_full_size(): void
    {
        $oversize = $this->pdfBytes(ReachInboundAttachments::MAX_FILE_BYTES + 1);

        $parsed = (new ReachIncomingEmailParser())->parse($this->mimeWith([
            ['huge.pdf', 'application/pdf', $oversize],
            ['small.pdf', 'application/pdf', $this->pdfBytes(2048)],
        ]));

        $this->assertSame(['small.pdf'], array_column($parsed['attachments'], 'filename'));
        $this->assertSame([[
            'filename' => 'huge.pdf',
            'mime_type' => 'application/pdf',
            'size' => ReachInboundAttachments::MAX_FILE_BYTES + 1,
            'reason' => ReachInboundAttachments::REASON_TOO_LARGE,
        ]], $parsed['dropped_attachments']);
    }

    #[Test]
    public function files_past_the_per_message_total_are_dropped(): void
    {
        $eightMegabytes = $this->pdfBytes(8 * 1024 * 1024);

        $parsed = (new ReachIncomingEmailParser())->parse($this->mimeWith([
            ['first.pdf', 'application/pdf', $eightMegabytes],
            ['second.pdf', 'application/pdf', $eightMegabytes],
            ['third.pdf', 'application/pdf', $this->pdfBytes(1024)],
        ]));

        // 8 + 8 MB passes the 15 MB total; the small third file still fits.
        $this->assertSame(['first.pdf', 'third.pdf'], array_column($parsed['attachments'], 'filename'));
        $this->assertSame(['second.pdf'], array_column($parsed['dropped_attachments'], 'filename'));
        $this->assertSame(ReachInboundAttachments::REASON_MESSAGE_TOO_LARGE, $parsed['dropped_attachments'][0]['reason']);
    }

    #[Test]
    public function files_past_the_per_message_count_are_dropped(): void
    {
        $files = [];
        for ($i = 1; $i <= ReachInboundAttachments::MAX_FILES + 2; $i++) {
            $files[] = ["note-{$i}.txt", 'text/plain', "Note number {$i}\n"];
        }

        $parsed = (new ReachIncomingEmailParser())->parse($this->mimeWith($files));

        $this->assertCount(ReachInboundAttachments::MAX_FILES, $parsed['attachments']);
        $this->assertSame(
            ['note-21.txt', 'note-22.txt'],
            array_column($parsed['dropped_attachments'], 'filename'),
        );
        $this->assertSame(
            [ReachInboundAttachments::REASON_TOO_MANY_FILES, ReachInboundAttachments::REASON_TOO_MANY_FILES],
            array_column($parsed['dropped_attachments'], 'reason'),
        );
    }

    #[Test]
    public function the_parts_of_a_delivery_report_are_report_parts_not_attachments(): void
    {
        $boundary = 'report-boundary';
        $parsed = (new ReachIncomingEmailParser())->parse(implode("\r\n", [
            'From: Mail Delivery Subsystem <mailer-daemon@mail.gyms.software>',
            'To: Bounce Inbox <bounce@gyms.software>',
            'Subject: Delivery Status Notification (Failure)',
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
            '',
            '--'.$boundary,
            'Content-Type: text/rfc822-headers',
            '',
            'To: failed.member@example.com',
            'Subject: Membership renewal',
            '',
            '--'.$boundary.'--',
            '',
        ]));

        // Nothing is kept or reported as dropped, so a bounce logs no warnings.
        $this->assertSame([], $parsed['attachments']);
        $this->assertSame([], $parsed['dropped_attachments']);
        $this->assertSame(['message/delivery-status'], array_column($parsed['report_parts'], 'mime_type'));
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $files  [filename, declared type, bytes]
     */
    private function mimeWith(array $files): string
    {
        $boundary = 'test-boundary';
        $lines = [
            'From: Sender <sender@example.net>',
            'To: Gym <hello@gym.example>',
            'Subject: Files',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="'.$boundary.'"',
            '',
            '--'.$boundary,
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'See attached.',
            '',
        ];

        foreach ($files as [$filename, $type, $bytes]) {
            array_push(
                $lines,
                '--'.$boundary,
                'Content-Type: '.$type.'; name="'.$filename.'"',
                'Content-Disposition: attachment; filename="'.$filename.'"',
                'Content-Transfer-Encoding: base64',
                '',
                rtrim(chunk_split(base64_encode($bytes), 76, "\r\n")),
            );
        }

        $lines[] = '--'.$boundary.'--';
        $lines[] = '';

        return implode("\r\n", $lines);
    }

    private function pdfBytes(int $length): string
    {
        $head = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";

        return $head.str_repeat('0', $length - strlen($head));
    }
}
