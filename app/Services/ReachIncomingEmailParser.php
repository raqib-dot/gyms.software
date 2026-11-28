<?php

namespace App\Services;

use App\Support\ReachInboundAttachments;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Psr\Http\Message\StreamInterface;
use ZBateson\MailMimeParser\Header\AddressHeader;
use ZBateson\MailMimeParser\IMessage;
use ZBateson\MailMimeParser\MailMimeParser;
use ZBateson\MailMimeParser\Message\IMessagePart;

class ReachIncomingEmailParser
{
    public function __construct(
        private readonly MailMimeParser $parser = new MailMimeParser(),
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function parse(string $rawMime): array
    {
        /** @var IMessage $message */
        $message = $this->parser->parse($rawMime, false);

        $to = $this->parseAddressHeader($message, 'To');
        $cc = $this->parseAddressHeader($message, 'Cc');
        $bcc = $this->parseAddressHeader($message, 'Bcc');
        $replyTo = $this->parseAddressHeader($message, 'Reply-To');

        // Only files the policy keeps go on: 'attachments' travels in the
        // admin-to-client sync request and is stored for staff to download.
        $policy = new ReachInboundAttachments();
        $attachments = [];
        foreach ($message->getAllAttachmentParts() as $part) {
            if (! $part instanceof IMessagePart || $this->isReportPart($part)) {
                continue;
            }

            [$content, $size] = $this->readBinaryPart($part, ReachInboundAttachments::MAX_FILE_BYTES);
            if ($size === 0) {
                continue;
            }

            $kept = $policy->accept([
                'filename' => $part->getFilename(),
                'mime_type' => $part->getContentType('application/octet-stream'),
                'content_id' => $part->getContentId(),
                'disposition' => $part->getContentDisposition('attachment'),
                'content' => $content,
                'size' => $size,
            ]);
            if ($kept === null) {
                continue;
            }

            $attachments[] = [
                'filename' => $kept['filename'],
                'mime_type' => $kept['mime_type'],
                'content_id' => $kept['content_id'],
                'disposition' => $kept['disposition'],
                'is_inline' => $kept['is_inline'],
                'content_base64' => base64_encode($kept['content']),
                'size' => $kept['size'],
            ];
        }

        // Delivery and complaint reports, read straight from their parts.
        // They are kept apart from 'attachments' (see isReportPart()): the
        // bounce handling needs a report's per-recipient Action, or a
        // "delayed" notice suppresses the address as if it had bounced.
        $reportParts = [];
        foreach ($message->getAllParts() as $part) {
            $mimeType = strtolower(trim((string) $part->getContentType('')));
            if (! in_array($mimeType, ['message/delivery-status', 'message/feedback-report'], true)) {
                continue;
            }

            $content = $part->getContent();
            if (! is_string($content) || $content === '') {
                continue;
            }

            $reportParts[] = [
                'mime_type' => $mimeType,
                'content_base64' => base64_encode($content),
            ];
        }

        return [
            'message' => $message,
            'subject' => trim((string) $message->getHeaderValue('Subject', '')),
            'from_email' => $this->firstAddressValue($this->parseAddressHeader($message, 'From')),
            'from_name' => $this->firstAddressName($this->parseAddressHeader($message, 'From')),
            'to' => $to,
            'cc' => $cc,
            'bcc' => $bcc,
            'reply_to' => $replyTo,
            'ordered_recipients' => array_values(array_merge($to, $cc)),
            'text_body' => $message->getTextContent() ?? '',
            'html_body' => $message->getHtmlContent() ?? '',
            'message_id_header' => trim((string) $message->getHeaderValue('Message-ID', '')),
            'in_reply_to_header' => trim((string) $message->getHeaderValue('In-Reply-To', '')),
            'references_header' => trim((string) $message->getHeaderValue('References', '')),
            'return_path' => trim((string) $message->getHeaderValue('Return-Path', '')),
            'auto_submitted' => trim((string) $message->getHeaderValue('Auto-Submitted', '')),
            'attachments' => $attachments,
            'dropped_attachments' => $policy->dropped(),
            'report_parts' => $reportParts,
        ];
    }

    /**
     * @return array<int,array{email:string,name:?string}>
     */
    private function parseAddressHeader(IMessage $message, string $name): array
    {
        $header = $message->getHeaderAs($name, AddressHeader::class);
        if (! $header instanceof AddressHeader) {
            return [];
        }

        $addresses = [];
        foreach ($header->getAddresses() as $address) {
            $email = strtolower(trim((string) $address->getEmail()));
            if ($email === '') {
                continue;
            }

            $addresses[] = [
                'email' => $email,
                'name' => ($name = trim((string) $address->getName())) !== '' ? $name : null,
            ];
        }

        return $addresses;
    }

    /**
     * @param  array<int,array{email:string,name:?string}>  $addresses
     */
    private function firstAddressValue(array $addresses): ?string
    {
        return $addresses[0]['email'] ?? null;
    }

    /**
     * @param  array<int,array{email:string,name:?string}>  $addresses
     */
    private function firstAddressName(array $addresses): ?string
    {
        return $addresses[0]['name'] ?? null;
    }

    /**
     * The machine-readable parts of a delivery or complaint report (the
     * delivery-status or feedback-report block and the returned headers or
     * message). They go to 'report_parts' for the bounce handling, not to
     * staff as files.
     */
    private function isReportPart(IMessagePart $part): bool
    {
        $parent = $part->getParent();

        return $parent !== null
            && strtolower(trim((string) $parent->getContentType(''))) === 'multipart/report';
    }

    /**
     * The decoded bytes of a part and their full length. Past $maxBytes the
     * bytes are counted but not kept, so an oversized file never sits in
     * memory whole and can still be logged with its real size; the content
     * is then null.
     *
     * mail-mime-parser 3 returns a PSR-7 stream; a string or PHP resource is
     * still read in case a later version hands one back.
     *
     * @return array{0: ?string, 1: int}
     */
    private function readBinaryPart(IMessagePart $part, int $maxBytes): array
    {
        $stream = $part->getBinaryContentStream();

        if ($stream instanceof StreamInterface) {
            if ($stream->isSeekable()) {
                $stream->rewind();
            }

            $content = '';
            $size = 0;
            while (! $stream->eof()) {
                $chunk = $stream->read(65536);
                if ($chunk === '') {
                    break;
                }

                $size += strlen($chunk);
                if ($size <= $maxBytes) {
                    $content .= $chunk;
                }
            }

            return [$size <= $maxBytes ? $content : null, $size];
        }

        if ($stream === null) {
            $stream = $part->getContent();
        }

        if (is_resource($stream)) {
            $position = ftell($stream);
            if ($position !== false) {
                rewind($stream);
            }

            $read = stream_get_contents($stream);

            if ($position !== false) {
                fseek($stream, $position);
            }

            $stream = $read;
        }

        if (! is_string($stream)) {
            return [null, 0];
        }

        $size = strlen($stream);

        return [$size <= $maxBytes ? $stream : null, $size];
    }
}
