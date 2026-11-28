<?php

namespace App\Services;

use App\Mail\ReachAutomationMail;
use App\Mail\ReachCampaignMail;
use App\Models\EmailLog;
use App\Models\EmailLogContent;
use App\Models\EmailSuppression;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use ZBateson\MailMimeParser\IMessage;

class EmailRecipientComplianceService
{
    /**
     * Set on every Reach email (campaigns and automations). Automation emails
     * have no List-Unsubscribe header, and a relayed message loses its
     * mailable class, so this header is how the relay still knows the email
     * is one an unsubscribe must stop.
     */
    public const BULK_HEADER = 'X-Gym-Bulk';

    /**
     * Most Message-IDs read from one bounce. A real report quotes the message
     * it returns and names itself, so a handful at most.
     */
    private const MAX_BOUNCE_MESSAGE_IDS = 50;

    /**
     * How many of the latest emails to one address are checked against a
     * bounce for it. Mail History keeps 30 days.
     */
    private const MAX_LOGS_CHECKED_PER_RECIPIENT = 50;

    /**
     * Whether the message is campaign-style (bulk) mail that an unsubscribe
     * stops: it has a List-Unsubscribe header or the Reach bulk header.
     */
    public static function isBulkMessage(mixed $message): bool
    {
        if (! $message instanceof Email) {
            return false;
        }

        $headers = $message->getHeaders();

        return $headers->has('List-Unsubscribe') || $headers->has(self::BULK_HEADER);
    }

    /**
     * @param  array<string,mixed>  $context
     * @return array<int,array{email:string,reason:string}>
     */
    public function filterEmailRecipients(Email $message, array $context = []): array
    {
        $blocked = [];

        // Only campaign (bulk) mail is stopped by an unsubscribe; see
        // blockedReason().
        if (self::isBulkMessage($message)) {
            $context['bulk'] = true;
        }

        [$to, $blockedTo] = $this->filterAddressList($message->getTo(), $context);
        [$cc, $blockedCc] = $this->filterAddressList($message->getCc(), $context);
        [$bcc, $blockedBcc] = $this->filterAddressList($message->getBcc(), $context);

        $message->to(...$to);
        $message->cc(...$cc);
        $message->bcc(...$bcc);

        return array_values(array_merge($blocked, $blockedTo, $blockedCc, $blockedBcc));
    }

    /**
     * @param  array<int,string|Address>  $recipients
     * @param  array<string,mixed>  $context
     * @return array{allowed:array<int,string>,blocked:array<int,array{email:string,reason:string}>}
     */
    public function filterEnvelopeRecipients(array $recipients, array $context = []): array
    {
        $allowed = [];
        $blocked = [];

        foreach ($recipients as $recipient) {
            $email = $recipient instanceof Address
                ? $recipient->getAddress()
                : (string) $recipient;

            $email = $this->normalizeEmail($email);
            if ($email === '') {
                continue;
            }

            $reason = $this->blockedReason($email, $context);
            if ($reason !== null) {
                $blocked[] = ['email' => $email, 'reason' => $reason];
                continue;
            }

            $allowed[] = $email;
        }

        return [
            'allowed' => array_values(array_unique($allowed)),
            'blocked' => $this->uniqueBlocked($blocked),
        ];
    }

    /**
     * @param  array<string,mixed>  $context
     */
    public function blockedReason(string $email, array $context = []): ?string
    {
        $email = $this->normalizeEmail($email);
        if ($email === '') {
            return 'invalid';
        }

        if ($this->isSuppressed($email)) {
            // An unsubscribe link sits in campaign emails, so it opts the
            // person out of campaign mail only. Blocking everything would stop
            // their password resets, sign-in codes and receipts too, with no
            // way back. Bounces, complaints and manual blocks still stop all
            // mail.
            if (! $this->isBulkMail($context) && $this->isUnsubscribeOnly($email)) {
                return $this->verificationBlockedReason($email, $context);
            }

            return 'suppressed';
        }

        return $this->verificationBlockedReason($email, $context);
    }

    /**
     * @param  array<string,mixed>  $context
     */
    private function verificationBlockedReason(string $email, array $context): ?string
    {
        if (! $this->bypassesVerificationGate($context) && ! $this->isKnownUserEmailVerified($email)) {
            return 'unverified';
        }

        return null;
    }

    public function isSuppressed(string $email): bool
    {
        $email = $this->normalizeEmail($email);
        if ($email === '') {
            return false;
        }

        if ($this->hasTable('email_suppressions')
            && EmailSuppression::query()->where('email', $email)->exists()) {
            return true;
        }

        if (! $this->hasTable('email_logs')) {
            return false;
        }

        return EmailLog::query()
            ->where('recipient_email', $email)
            ->where('status', EmailLog::STATUS_BOUNCED)
            ->exists();
    }

    /**
     * @param  array<string,mixed>  $metadata
     */
    public function suppress(
        string $email,
        string $reason,
        ?string $source = null,
        ?string $providerMessageId = null,
        array $metadata = [],
    ): ?EmailSuppression {
        $email = $this->normalizeEmail($email);
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        if (! $this->hasTable('email_suppressions')) {
            return null;
        }

        // An unsubscribe blocks less than a bounce, complaint or manual block
        // (it only stops campaign mail), so it must not overwrite one of those
        // and quietly re-open the address to account email.
        if ($reason === EmailSuppression::REASON_UNSUBSCRIBE) {
            $existing = EmailSuppression::query()->where('email', $email)->first();
            if ($existing && $existing->reason !== EmailSuppression::REASON_UNSUBSCRIBE) {
                return $existing;
            }
        }

        $suppression = EmailSuppression::query()->updateOrCreate(
            ['email' => $email],
            [
                'reason' => $reason,
                'source' => $source,
                'provider_message_id' => $providerMessageId,
                'metadata' => $metadata !== [] ? $metadata : null,
                'suppressed_at' => now(),
            ],
        );

        if ($reason === EmailSuppression::REASON_BOUNCE) {
            $this->markLogsAsBounced($email, $providerMessageId);
        }

        return $suppression;
    }

    /**
     * @param  array<string,mixed>  $parsed
     * @param  array<string,mixed>  $classification
     * @return array<int,string>
     */
    public function suppressRecipientsFromInboundEvent(
        array $parsed,
        array $classification,
        ?string $providerMessageId = null,
    ): array {
        $eventType = strtolower(trim((string) ($classification['event_type'] ?? '')));
        $reason = match ($eventType) {
            'bounce', 'delivery_status' => EmailSuppression::REASON_BOUNCE,
            'complaint', 'feedback_report' => EmailSuppression::REASON_COMPLAINT,
            default => null,
        };

        if ($reason === null) {
            return [];
        }

        $recipients = $this->extractSuppressionRecipients($parsed);

        // A delivery report says per recipient what happened. "delayed" (and
        // "delivered", "relayed", "expanded") means the mail is still on its
        // way or arrived; suppressing those turned a greylisting delay into a
        // permanent block. When the report has Action lines, only "failed"
        // recipients are suppressed; without them, keep the old reading.
        if ($reason === EmailSuppression::REASON_BOUNCE) {
            $actions = $this->deliveryStatusActions($parsed);
            if ($actions !== []) {
                $recipients = array_keys(array_filter(
                    $actions,
                    static fn (string $action): bool => $action === 'failed',
                ));
            }
        }

        // Anyone can send an email that looks like a bounce or a complaint,
        // and a block stops every email to the address, password resets and
        // sign-in codes included. So an address is only blocked when the
        // report quotes the Message-ID of an email we really sent to it. A
        // stranger cannot know that ID; a real bounce carries it.
        $recipients = $this->recipientsOfMailWeSent($recipients, $this->referencedMessageIds($parsed));

        foreach ($recipients as $recipient) {
            $this->suppress(
                email: $recipient,
                reason: $reason,
                source: 'mail_inbound',
                providerMessageId: $providerMessageId,
                metadata: [
                    'event_type' => $eventType,
                    'subject' => $parsed['subject'] ?? null,
                    'return_path' => $parsed['return_path'] ?? null,
                ],
            );
        }

        return $recipients;
    }

    /**
     * @param  array<string,mixed>  $parsed
     * @return array<int,string>
     */
    public function extractSuppressionRecipients(array $parsed): array
    {
        $snippets = [];
        foreach (['text_body', 'html_body'] as $key) {
            if (is_string($parsed[$key] ?? null)) {
                $snippets[] = (string) $parsed[$key];
            }
        }

        if (($parsed['message'] ?? null) instanceof IMessage) {
            $snippets[] = (string) $parsed['message']->getHeaderValue('X-Failed-Recipients', '');
        }

        foreach ($this->reportAndAttachmentParts($parsed) as $attachment) {
            if (! is_array($attachment)) {
                continue;
            }

            $mimeType = strtolower(trim((string) ($attachment['mime_type'] ?? '')));
            if (! in_array($mimeType, ['message/delivery-status', 'message/feedback-report', 'text/plain', 'application/json'], true)) {
                continue;
            }

            $decoded = base64_decode((string) ($attachment['content_base64'] ?? ''), true);
            if (is_string($decoded) && $decoded !== '') {
                $snippets[] = $decoded;
            }
        }

        $emails = [];
        foreach ($snippets as $snippet) {
            $emails = array_merge($emails, $this->extractEmailsFromBounceSnippet($snippet));
        }

        return array_values(array_unique(array_filter($emails)));
    }

    /**
     * The recipients we sent one of the quoted messages to.
     *
     * @param  array<int,string>  $recipients
     * @param  array<int,string>  $messageIds
     * @return array<int,string>
     */
    private function recipientsOfMailWeSent(array $recipients, array $messageIds): array
    {
        if ($recipients === [] || $messageIds === [] || ! $this->hasTable('email_logs')) {
            return [];
        }

        return array_values(array_filter(
            $recipients,
            fn (string $recipient): bool => $this->sentOneOfTo($this->normalizeEmail($recipient), $messageIds),
        ));
    }

    /**
     * @param  array<int,string>  $messageIds  lower case, no angle brackets
     */
    private function sentOneOfTo(string $email, array $messageIds): bool
    {
        if ($email === '') {
            return false;
        }

        $candidates = [];
        foreach ($messageIds as $messageId) {
            $candidates[] = $messageId;
            $candidates[] = '<'.$messageId.'>';
        }

        if (EmailLog::query()
            ->where('recipient_email', $email)
            ->whereIn('message_id', $candidates)
            ->exists()) {
            return true;
        }

        // Mail handed to our own mail server over SMTP is logged with the
        // server's queue id, not the Message-ID header. The copy Mail History
        // keeps has the header, so read it from there.
        if (! $this->hasTable('email_log_contents')) {
            return false;
        }

        $contentIds = EmailLog::query()
            ->where('recipient_email', $email)
            ->whereNotNull('email_log_content_id')
            ->orderByDesc('id')
            ->limit(self::MAX_LOGS_CHECKED_PER_RECIPIENT)
            ->pluck('email_log_content_id')
            ->unique();

        foreach ($contentIds as $contentId) {
            $rawMime = EmailLogContent::query()->find($contentId)?->rawMime();
            if (! is_string($rawMime) || $rawMime === '') {
                continue;
            }

            $headerBlock = preg_split('/\r?\n\r?\n/', $rawMime, 2)[0] ?? '';
            if (array_intersect($this->messageIdsIn($headerBlock), $messageIds) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every Message-ID a bounce or complaint quotes: its In-Reply-To and the
     * Message-ID lines in its text, its report parts and the returned
     * message. Lower case, without angle brackets.
     *
     * @param  array<string,mixed>  $parsed
     * @return array<int,string>
     */
    private function referencedMessageIds(array $parsed): array
    {
        $ids = $this->bareMessageIds((string) ($parsed['in_reply_to_header'] ?? ''));

        $texts = [(string) ($parsed['text_body'] ?? '')];
        $html = (string) ($parsed['html_body'] ?? '');
        if ($html !== '') {
            $texts[] = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        foreach ($this->reportAndAttachmentParts($parsed) as $part) {
            if (! is_array($part)) {
                continue;
            }

            $decoded = base64_decode((string) ($part['content_base64'] ?? ''), true);
            if (is_string($decoded) && $decoded !== '') {
                $texts[] = $decoded;
            }
        }

        $message = $parsed['message'] ?? null;
        if ($message instanceof IMessage) {
            $ids = array_merge($ids, $this->bareMessageIds((string) $message->getHeaderValue('In-Reply-To', '')));

            // The returned message or its headers sit in a message/rfc822 or
            // text/rfc822-headers part, which the parsed fields above do not
            // carry. Read those parts decoded, and the report as it arrived.
            try {
                foreach ($message->getAllParts() as $part) {
                    $partType = strtolower(trim((string) $part->getContentType('')));
                    if (in_array($partType, ['message/rfc822', 'text/rfc822-headers', 'message/global', 'message/global-headers'], true)) {
                        $texts[] = (string) $part->getContent();
                    }
                }

                $texts[] = (string) $message->getStream();
            } catch (\Throwable) {
                // Unreadable: the fields above are all there is to go on.
            }
        }

        foreach ($texts as $text) {
            if ($text !== '') {
                $ids = array_merge($ids, $this->messageIdsIn($text));
            }
        }

        return array_slice(array_values(array_unique($ids)), 0, self::MAX_BOUNCE_MESSAGE_IDS);
    }

    /**
     * The ids on the Message-ID lines of a block of headers or text, lower
     * case and without angle brackets.
     *
     * @return array<int,string>
     */
    private function messageIdsIn(string $text): array
    {
        if (! preg_match_all('/^[ \t>]*Message-ID:[ \t]*(?:\r?\n[ \t]+)?<?([^<>\s]+@[^<>\s]+)/im', $text, $matches)) {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn (string $id): string => strtolower(trim($id)),
            $matches[1],
        )));
    }

    /**
     * The ids in a header value such as In-Reply-To, with or without angle
     * brackets.
     *
     * @return array<int,string>
     */
    private function bareMessageIds(string $value): array
    {
        $value = trim($value);
        if ($value === '') {
            return [];
        }

        if (preg_match_all('/<([^<>\s]+@[^<>\s]+)>/', $value, $matches)) {
            return array_map(static fn (string $id): string => strtolower($id), $matches[1]);
        }

        return preg_match('/^[^<>\s]+@[^<>\s]+$/', $value) === 1 ? [strtolower($value)] : [];
    }

    /**
     * The report parts the parser read out (delivery-status and
     * feedback-report) plus any attachments. A part that is in both is only
     * repeated, which does not change the result.
     *
     * @param  array<string,mixed>  $parsed
     * @return array<int,mixed>
     */
    private function reportAndAttachmentParts(array $parsed): array
    {
        return array_merge(
            array_values((array) ($parsed['report_parts'] ?? [])),
            array_values((array) ($parsed['attachments'] ?? [])),
        );
    }

    /**
     * Per-recipient Action values from the message/delivery-status parts of a
     * DSN (RFC 3464), keyed by recipient address.
     *
     * @param  array<string,mixed>  $parsed
     * @return array<string,string>
     */
    private function deliveryStatusActions(array $parsed): array
    {
        $actions = [];

        foreach ($this->reportAndAttachmentParts($parsed) as $attachment) {
            if (! is_array($attachment)) {
                continue;
            }

            $mimeType = strtolower(trim((string) ($attachment['mime_type'] ?? '')));
            if ($mimeType !== 'message/delivery-status') {
                continue;
            }

            $decoded = base64_decode((string) ($attachment['content_base64'] ?? ''), true);
            if (! is_string($decoded) || $decoded === '') {
                continue;
            }

            // Fields for each recipient sit in their own blank-line-separated block.
            foreach (preg_split('/\r?\n[ \t]*\r?\n/', $decoded) ?: [] as $block) {
                if (! preg_match('/^Action:\s*([a-z]+)/im', $block, $actionMatch)) {
                    continue;
                }

                if (! preg_match('/^(?:Final|Original)-Recipient:\s*rfc822;\s*<?([^<>\s;,\r\n]+@[^<>\s;,\r\n]+)>?/im', $block, $recipientMatch)) {
                    continue;
                }

                $email = $this->normalizeEmail($recipientMatch[1]);
                if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }

                $action = strtolower($actionMatch[1]);
                // One "failed" for an address wins over any other line for it.
                if (($actions[$email] ?? null) !== 'failed') {
                    $actions[$email] = $action;
                }
            }
        }

        return $actions;
    }

    /**
     * @param  Address[]  $addresses
     * @param  array<string,mixed>  $context
     * @return array{array<int,Address>,array<int,array{email:string,reason:string}>}
     */
    private function filterAddressList(array $addresses, array $context): array
    {
        $allowed = [];
        $blocked = [];

        foreach ($addresses as $address) {
            if (! $address instanceof Address) {
                continue;
            }

            $email = $this->normalizeEmail($address->getAddress());
            $reason = $this->blockedReason($email, $context);
            if ($reason !== null) {
                $blocked[] = ['email' => $email, 'reason' => $reason];
                continue;
            }

            $allowed[] = $address;
        }

        return [$allowed, $this->uniqueBlocked($blocked)];
    }

    /**
     * @param  array<int,array{email:string,reason:string}>  $blocked
     * @return array<int,array{email:string,reason:string}>
     */
    private function uniqueBlocked(array $blocked): array
    {
        $unique = [];
        foreach ($blocked as $item) {
            $email = $this->normalizeEmail($item['email'] ?? '');
            if ($email === '') {
                continue;
            }

            $unique[$email] = [
                'email' => $email,
                'reason' => (string) ($item['reason'] ?? 'blocked'),
            ];
        }

        return array_values($unique);
    }

    private function isKnownUserEmailVerified(string $email): bool
    {
        if (! $this->hasTable('users')) {
            return true;
        }

        $users = User::withTrashed()
            ->where('email', $email)
            ->get(['id', 'email_verified_at', 'registration_email_otp_verified_at']);

        if ($users->isEmpty()) {
            return true;
        }

        return $users->contains(
            fn (User $user): bool => $user->email_verified_at !== null
                || $user->registration_email_otp_verified_at !== null
        );
    }

    /**
     * True when the address is blocked only because the person clicked an
     * unsubscribe link: no bounce, complaint or manual block on record.
     */
    private function isUnsubscribeOnly(string $email): bool
    {
        if (! $this->hasTable('email_suppressions')) {
            return false;
        }

        $suppression = EmailSuppression::query()->where('email', $email)->first(['reason']);
        if (! $suppression || $suppression->reason !== EmailSuppression::REASON_UNSUBSCRIBE) {
            return false;
        }

        if (! $this->hasTable('email_logs')) {
            return true;
        }

        return ! EmailLog::query()
            ->where('recipient_email', $email)
            ->where('status', EmailLog::STATUS_BOUNCED)
            ->exists();
    }

    /**
     * Campaign-style mail an unsubscribe applies to: anything carrying a
     * List-Unsubscribe header, plus the Reach mailables (automation emails
     * have no unsubscribe link but are gym marketing all the same).
     *
     * @param  array<string,mixed>  $context
     */
    private function isBulkMail(array $context): bool
    {
        if (filter_var($context['bulk'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return true;
        }

        $emailType = strtolower(trim((string) ($context['email_type'] ?? '')));
        if (in_array($emailType, ['marketing', 'bulk', 'campaign'], true)) {
            return true;
        }

        $sourceClass = ltrim(trim((string) ($context['source_class'] ?? '')), '\\');

        return in_array($sourceClass, [ReachCampaignMail::class, ReachAutomationMail::class], true);
    }

    /**
     * @param  array<string,mixed>  $context
     */
    private function bypassesVerificationGate(array $context): bool
    {
        $emailType = strtolower(trim((string) ($context['email_type'] ?? '')));
        if ($emailType === EmailLog::TYPE_OTP) {
            return true;
        }

        $sourceClass = strtolower(trim((string) ($context['source_class'] ?? '')));
        if ($sourceClass !== '' && (
            str_contains($sourceClass, 'otp')
            || str_contains($sourceClass, 'verification')
        )) {
            return true;
        }

        $subject = strtolower(trim((string) ($context['subject'] ?? '')));

        return str_contains($subject, 'verification code')
            || str_contains($subject, 'verify your email')
            || str_contains($subject, 'one-time')
            || str_contains($subject, 'one time')
            || str_contains($subject, 'otp');
    }

    private function markLogsAsBounced(string $email, ?string $providerMessageId): void
    {
        EmailLog::query()
            ->where('recipient_email', $email)
            ->where('status', '!=', EmailLog::STATUS_BOUNCED)
            ->update([
                'status' => EmailLog::STATUS_BOUNCED,
                'status_code' => 'bounce',
                'error_message' => trim((string) $providerMessageId) !== ''
                    ? 'Suppressed after inbound bounce '.$providerMessageId
                    : 'Suppressed after inbound bounce.',
            ]);
    }

    /**
     * @return array<int,string>
     */
    private function extractEmailsFromBounceSnippet(string $snippet): array
    {
        $emails = [];

        $patterns = [
            '/(?:Final|Original)-Recipient:\s*rfc822;\s*<?([^<>\s;,\r\n]+@[^<>\s;,\r\n]+)>?/i',
            '/Original-Rcpt-To:\s*<?([^<>\s;,\r\n]+@[^<>\s;,\r\n]+)>?/i',
            '/"emailAddress"\s*:\s*"([^"]+@[^"]+)"/i',
            '/X-Failed-Recipients:\s*([^\r\n]+)/i',
        ];

        foreach ($patterns as $pattern) {
            if (! preg_match_all($pattern, $snippet, $matches)) {
                continue;
            }

            foreach ($matches[1] ?? [] as $match) {
                foreach (preg_split('/[,\s]+/', (string) $match) ?: [] as $candidate) {
                    $email = $this->normalizeEmail(trim($candidate, " \t\n\r\0\x0B<>.;"));
                    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $emails[] = $email;
                    }
                }
            }
        }

        if ($emails === [] && preg_match('/delivery|bounce|complaint|failed|failure/i', $snippet)) {
            preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $snippet, $matches);
            foreach ($matches[0] ?? [] as $match) {
                $email = $this->normalizeEmail($match);
                if (filter_var($email, FILTER_VALIDATE_EMAIL)
                    && ! str_contains($email, 'mailer-daemon@')) {
                    $emails[] = $email;
                }
            }
        }

        return array_values(array_unique($emails));
    }

    private function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    private function hasTable(string $table): bool
    {
        try {
            return Schema::hasTable($table);
        } catch (\Throwable) {
            return false;
        }
    }
}
