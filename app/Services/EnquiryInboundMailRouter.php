<?php

namespace App\Services;

use App\Models\Enquiry;
use App\Models\EnquiryMessage;
use App\Models\User;
use App\Notifications\EnquiryReceivedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Turns inbound email into enquiries instead of Reach conversations.
 *
 * Two cases:
 *
 * 1. A reply to one of our enquiry emails. Both carry the reference in the
 *    subject - "We have your enquiry (ENQ-00042)" and "Re: ... (ENQ-00042)" -
 *    and mail clients keep the subject when replying, so that token is the
 *    handle. The message is threaded onto the enquiry it belongs to.
 *
 * 2. Cold mail to an address we advertise for contact (the "Email us" card on
 *    /contact). There is no reference to match, so the recipient is what
 *    identifies it, and it opens a new enquiry.
 *
 * Neither case needs its own mailbox. The platform catch-all alias
 * (@domain -> the reply mailbox, see MailcowInboundSettingsService) already
 * delivers anything at the domain into the one mailbox the puller reads; this
 * matches on headers, not on which mailbox the mail arrived in.
 *
 * Anything else returns null and takes the normal Reach route.
 */
class EnquiryInboundMailRouter
{
    /**
     * Where a reply body should be cut. Mail clients quote the message they are
     * answering, and keeping that would repeat our own copy under every reply.
     */
    private const QUOTE_MARKERS = [
        '-----Original Message-----',
        '________________________________',
        'From: ',
    ];

    /**
     * @param  array<string, mixed>  $parsed  Output of ReachIncomingEmailParser::parse()
     */
    public function handle(array $parsed): ?EnquiryMessage
    {
        // Bounces, vacation responders and read receipts must not land in a
        // thread as if a person had written.
        $autoSubmitted = strtolower(trim((string) ($parsed['auto_submitted'] ?? '')));
        if ($autoSubmitted !== '' && $autoSubmitted !== 'no') {
            return null;
        }

        $sender = strtolower(trim((string) ($parsed['from_email'] ?? '')));
        if ($sender === '' || $this->isOwnAddress($sender)) {
            // Our own mail coming back to us would otherwise open an enquiry
            // about an enquiry.
            return null;
        }

        $body = $this->readableBody($parsed);
        if ($body === '') {
            return null;
        }

        $enquiry = $this->matchEnquiry((string) ($parsed['subject'] ?? ''));

        if ($enquiry !== null) {
            if ($sender !== strtolower((string) $enquiry->email)) {
                // The subject quoted a reference but the mail did not come from
                // the person who opened it. Anyone can put a reference in a
                // subject, so this takes the normal inbound route instead.
                Log::info('Inbound mail quoted an enquiry reference from a different sender.', [
                    'enquiry_id' => $enquiry->id,
                    'sender' => $sender,
                ]);

                return null;
            }

            return $this->appendReply($enquiry, $body);
        }

        if (! $this->addressedToUs($parsed)) {
            return null;
        }

        return $this->openEnquiry($parsed, $sender, $body);
    }

    private function appendReply(Enquiry $enquiry, string $body): EnquiryMessage
    {
        $message = DB::transaction(function () use ($enquiry, $body): EnquiryMessage {
            $message = $enquiry->messages()->create([
                'user_id' => null,
                'body' => $body,
                'is_staff_reply' => false,
                'is_internal_note' => false,
            ]);

            $enquiry->forceFill([
                // Back in the queue: they have written and are waiting on us.
                'status' => Enquiry::STATUS_OPEN,
                'awaiting_reply_at' => now(),
                'last_reply_at' => now(),
                'closed_at' => null,
                'closed_by' => null,
            ])->save();

            return $message;
        });

        $this->notifySoftwareAdmins($enquiry, $body, isReply: true);

        return $message;
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function openEnquiry(array $parsed, string $sender, string $body): EnquiryMessage
    {
        $subject = trim((string) ($parsed['subject'] ?? ''));
        $name = trim((string) ($parsed['from_name'] ?? ''));

        if ($name === '') {
            // "priya.shah@..." reads better as "Priya Shah" in the queue.
            $name = Str::of(Str::before($sender, '@'))
                ->replaceMatches('/[._-]+/', ' ')
                ->squish()
                ->title()
                ->toString();
        }

        $arrivedAt = $this->firstMatchingRecipient($parsed);

        $message = DB::transaction(function () use ($sender, $body, $subject, $name, $arrivedAt): EnquiryMessage {
            $enquiry = Enquiry::query()->create([
                'full_name' => $name !== '' ? Str::limit($name, 120, '') : $sender,
                'email' => $sender,
                'topic' => Enquiry::TOPIC_GENERAL,
                'subject' => $subject !== '' ? Str::limit($subject, 190, '') : Enquiry::topicLabel(Enquiry::TOPIC_GENERAL),
                'status' => Enquiry::STATUS_NEW,
                'priority' => Enquiry::PRIORITY_NORMAL,
                'transactional_consent' => true,
                'marketing_consent' => false,
                'awaiting_reply_at' => now(),
                'source_url' => 'Email to ' . $arrivedAt,
            ]);

            return $enquiry->messages()->create([
                'user_id' => null,
                'body' => $body,
                'is_staff_reply' => false,
                'is_internal_note' => false,
            ]);
        });

        // Deliberately no acknowledgement here. They emailed a person, so they
        // already know it sent, and auto-replying to inbound mail is how mail
        // loops start.
        $this->notifySoftwareAdmins($message->enquiry, $body, isReply: false);

        return $message;
    }

    private function matchEnquiry(string $subject): ?Enquiry
    {
        if (! preg_match('/\bENQ-(\d{1,10})\b/i', $subject, $matches)) {
            return null;
        }

        $enquiry = Enquiry::query()->find((int) $matches[1]);

        // Guard against a subject that merely contains a number: the reference
        // has to round-trip exactly.
        if ($enquiry === null || strcasecmp($enquiry->reference(), 'ENQ-' . $matches[1]) !== 0) {
            return null;
        }

        return $enquiry;
    }

    /**
     * The addresses we advertise for contact. There is no mailbox per address -
     * the domain catch-all delivers them all to the one polled mailbox.
     *
     * @return array<int, string>
     */
    public function inboxAddresses(): array
    {
        $configured = (string) config('services.enquiries.inbox_addresses', '');

        if (trim($configured) === '') {
            $configured = (string) config('services.enquiries.reply_to', '');
        }

        return collect(explode(',', $configured))
            ->map(fn (string $address): string => strtolower(trim($address)))
            ->filter(fn (string $address): bool => $address !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function addressedToUs(array $parsed): bool
    {
        return $this->firstMatchingRecipient($parsed) !== '';
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function firstMatchingRecipient(array $parsed): string
    {
        $inboxes = $this->inboxAddresses();

        if ($inboxes === []) {
            return '';
        }

        foreach ((array) ($parsed['ordered_recipients'] ?? []) as $recipient) {
            $email = strtolower(trim((string) ($recipient['email'] ?? '')));

            if ($email !== '' && in_array($email, $inboxes, true)) {
                return $email;
            }
        }

        return '';
    }

    private function isOwnAddress(string $email): bool
    {
        return in_array($email, $this->inboxAddresses(), true);
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function readableBody(array $parsed): string
    {
        $text = trim((string) ($parsed['text_body'] ?? ''));

        if ($text === '') {
            $html = (string) ($parsed['html_body'] ?? '');
            $withBreaks = str_ireplace(['<br>', '<br/>', '<br />', '</p>'], "\n", $html);
            $text = trim(html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        if ($text === '') {
            return '';
        }

        return Str::limit($this->stripQuotedHistory($text), 5000, '');
    }

    private function stripQuotedHistory(string $text): string
    {
        $lines = preg_split('/\R/', $text) ?: [];
        $kept = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);

            // "On 9 Sep 2026, at 10:24, Gyms Software wrote:"
            if (preg_match('/^On .{4,120}\bwrote:$/i', $trimmed)) {
                break;
            }

            if ($this->isQuoteMarker($trimmed)) {
                break;
            }

            if (str_starts_with($trimmed, '>')) {
                break;
            }

            $kept[] = rtrim($line);
        }

        return trim(preg_replace('/\n{3,}/', "\n\n", implode("\n", $kept)) ?? '');
    }

    private function isQuoteMarker(string $line): bool
    {
        foreach (self::QUOTE_MARKERS as $marker) {
            if (str_starts_with($line, $marker)) {
                return true;
            }
        }

        return false;
    }

    private function notifySoftwareAdmins(Enquiry $enquiry, string $body, bool $isReply): void
    {
        try {
            $admins = User::query()
                ->withoutGlobalScope('gym')
                ->where('role', 'software_admin')
                ->get();

            if ($admins->isEmpty()) {
                return;
            }

            Notification::send($admins, new EnquiryReceivedNotification($enquiry, $body, isReply: $isReply));
        } catch (\Throwable $exception) {
            Log::warning('Could not notify software admins about inbound enquiry mail.', [
                'enquiry_id' => $enquiry->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
