<?php

namespace Tests\Unit;

use App\Support\ReachInboundAttachments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ReachInboundAttachmentsTest extends TestCase
{
    /**
     * @return array<string, array{0: ?string, 1: string, 2: string}>
     */
    public static function filenames(): array
    {
        return [
            'plain name' => ['Membership form.pdf', 'pdf', 'Membership form.pdf'],
            'unix path' => ['../../etc/passwd.txt', 'txt', 'passwd.txt'],
            'windows path' => ['C:\\Users\\member\\report.pdf', 'pdf', 'report.pdf'],
            'newline before a path' => ["a\n/../../report.pdf", 'pdf', 'report.pdf'],
            'direction override' => ["report\u{202E}fdp.png", 'png', 'reportfdp.png'],
            'characters windows refuses' => ['form"<>|?*:.pdf', 'pdf', 'form.pdf'],
            'trailing dot' => ['notes.txt.', 'txt', 'notes.txt'],
            'invalid utf-8' => ["\xFF\xFEscan.pdf", 'pdf', 'scan.pdf'],
            'extension replaced' => ['scan.pdf', 'png', 'scan.png'],
            'no name' => [null, 'pdf', 'attachment.pdf'],
            'only spaces and dots' => [' . . ', 'jpg', 'attachment.jpg'],
            'long name' => [str_repeat('a', 300).'.pdf', 'pdf', str_repeat('a', 150).'.pdf'],
        ];
    }

    #[Test]
    #[DataProvider('filenames')]
    public function filenames_are_made_safe_to_show_and_download(?string $given, string $extension, string $expected): void
    {
        $this->assertSame($expected, ReachInboundAttachments::safeFilename($given, $extension));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: ?string}>
     */
    public static function files(): array
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj\n<< >>\nendobj\n";
        $zip = "PK\x03\x04".str_repeat("\x00", 26);

        return [
            'pdf' => ['form.pdf', $pdf, 'pdf'],
            'png' => ['photo.png', $png, 'png'],
            'upper-case extension' => ['PHOTO.PNG', $png, 'png'],
            'csv detected as text' => ['members.csv', "name,email\nJamie,jamie@example.net\n", 'csv'],
            'word file detected as its zip container' => ['contract.docx', $zip, 'docx'],
            'picture named as a pdf' => ['scan.pdf', $png, 'png'],
            'no extension' => ['photo', $png, 'png'],
            'executable name' => ['setup.exe', $pdf, null],
            'script name' => ['run.js', "console.log('x');\n", null],
            'html name' => ['page.htm', '<html></html>', null],
            'svg name' => ['logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>', null],
            'html inside a text name' => ['notes.txt', "<!DOCTYPE html>\n<html><script>alert(1)</script></html>", null],
            'zip named as zip' => ['files.zip', $zip, null],
            'zip named as pdf' => ['invoice.pdf', $zip, null],
            'double extension ending in exe' => ['invoice.pdf.exe', $pdf, null],
            'exe hidden by a trailing dot' => ['invoice.exe.', $pdf, null],
        ];
    }

    #[Test]
    #[DataProvider('files')]
    public function only_allowed_types_get_an_extension(string $filename, string $content, ?string $expected): void
    {
        $this->assertSame($expected, ReachInboundAttachments::storedExtension($filename, $content));
    }

    #[Test]
    public function a_kept_file_is_stored_under_the_allowed_type_not_the_declared_one(): void
    {
        $kept = (new ReachInboundAttachments())->accept([
            'filename' => 'members.csv',
            'mime_type' => 'text/html',
            'content_id' => '<members@example.net>',
            'disposition' => 'INLINE',
            'content' => "name,email\nJamie,jamie@example.net\n",
            'size' => 35,
        ]);

        $this->assertNotNull($kept);
        $this->assertSame('text/csv', $kept['mime_type']);
        $this->assertSame('csv', $kept['extension']);
        $this->assertSame('members@example.net', $kept['content_id']);
        $this->assertSame('inline', $kept['disposition']);
        $this->assertTrue($kept['is_inline']);
    }
}
