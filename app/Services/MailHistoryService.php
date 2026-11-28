<?php

namespace App\Services;

use App\Models\EmailLog;
use App\Models\EmailLogContent;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class MailHistoryService
{
    private const RETENTION_DAYS = 30;

    private const PRUNE_CACHE_KEY = 'mail_history:last_pruned_on';

    private const PRUNE_LOCK_CACHE_KEY = 'mail_history:prune_lock';

    private const PRUNE_BATCH_SIZE = 1000;

    private const PRUNE_MAX_BATCHES_PER_RUN = 10;

    private const PENDING_MATCH_WINDOW_MINUTES = 20;

    /**
     * Keep only recent mail history (last 30 days).
     *
     * @return int Number of rows deleted.
     */
    public function pruneOldLogsIfDue(bool $force = false): int
    {
        if (! $this->shouldLogOnThisNode()) {
            return 0;
        }

        $today = now()->toDateString();

        if (! $force) {
            $lastPrunedOn = (string) Cache::get(self::PRUNE_CACHE_KEY, '');
            if ($lastPrunedOn === $today) {
                return 0;
            }
        }

        if (! Cache::add(self::PRUNE_LOCK_CACHE_KEY, true, now()->addMinutes(10))) {
            return 0;
        }

        try {
            $cutoff = now()->subDays(self::RETENTION_DAYS);
            $deleted = 0;

            for ($batch = 0; $batch < self::PRUNE_MAX_BATCHES_PER_RUN; $batch++) {
                $ids = EmailLog::query()
                    ->where('created_at', '<', $cutoff)
                    ->orderBy('id')
                    ->limit(self::PRUNE_BATCH_SIZE)
                    ->pluck('id');

                if ($ids->isEmpty()) {
                    break;
                }

                $deleted += EmailLog::query()
                    ->whereIn('id', $ids->all())
                    ->delete();

                if ($ids->count() < self::PRUNE_BATCH_SIZE) {
                    break;
                }
            }

            // A stored message is created with the send that first used it, so once
            // it is past the cutoff every row pointing at it is past it too.
            for ($batch = 0; $batch < self::PRUNE_MAX_BATCHES_PER_RUN; $batch++) {
                $ids = EmailLogContent::query()
                    ->where('created_at', '<', $cutoff)
                    ->orderBy('id')
                    ->limit(self::PRUNE_BATCH_SIZE)
                    ->pluck('id');

                if ($ids->isEmpty()) {
                    break;
                }

                EmailLogContent::query()->whereIn('id', $ids->all())->delete();

                if ($ids->count() < self::PRUNE_BATCH_SIZE) {
                    break;
                }
            }

            Cache::put(self::PRUNE_CACHE_KEY, $today, now()->addDay());

            return $deleted;
        } finally {
            Cache::forget(self::PRUNE_LOCK_CACHE_KEY);
        }
    }

    /**
     * Log a standard Laravel mail send event.
     */
    public function logMessageSent(MessageSent $event): void
    {
        if (! $this->shouldLogOnThisNode()) {
            return;
        }

        $message = $event->message;
        if (! $message instanceof Email) {
            return;
        }

        $data = is_array($event->data) ? $event->data : [];
        $sourceClass = $this->resolveSourceClass($data);
        $sourceType = $this->resolveSourceType($data);
        $subject = trim((string) ($message->getSubject() ?? ''));
        $emailType = $this->resolveEmailType($sourceClass, $sourceType, $subject);

        $sender = $this->firstAddressFromList($message->getFrom());
        $recipients = $this->extractRecipientsFromEmail($message);
        if ($recipients === []) {
            $recipients = $this->extractRecipientsFromEnvelope($event);
        }
        if ($recipients === []) {
            return;
        }

        $gymId = $this->resolveGymId($data);
        $userId = $this->resolveUserId($data);
        $messageId = $this->resolveMessageIdFromEvent($event);
        $mailer = (string) config('mail.default', 'default');
        $contentId = $this->storeContent(fn (): string => $event->sent->getSymfonySentMessage()->toString());

        $metadataBase = [
            'source' => [
                'type' => $sourceType,
                'class' => $sourceClass,
            ],
            'node' => [
                'node_role' => (string) config('cluster.node_role', ''),
                'node_id' => (string) config('cluster.node_id', ''),
                'app_url' => (string) config('app.url', ''),
            ],
            'notification' => [
                'class' => is_string($data['__laravel_notification'] ?? null) ? $data['__laravel_notification'] : null,
                'id' => is_string($data['__laravel_notification_id'] ?? null) ? $data['__laravel_notification_id'] : null,
                'queued' => isset($data['__laravel_notification_queued']) ? (bool) $data['__laravel_notification_queued'] : null,
            ],
            'recipients' => [
                'to' => $this->normalizeAddressList($message->getTo()),
                'cc' => $this->normalizeAddressList($message->getCc()),
                'bcc' => $this->normalizeAddressList($message->getBcc()),
                'reply_to' => $this->normalizeAddressList($message->getReplyTo()),
            ],
            'preview' => $this->extractBodyPreview($message),
        ];

        foreach ($recipients as $recipient) {
            $this->storeRecipientLog(
                attributes: [
                    'gym_id' => $gymId,
                    'user_id' => $userId,
                    'sender_email' => $sender['email'] ?? null,
                    'sender_name' => $sender['name'] ?? null,
                    'recipient_email' => $recipient['email'],
                    'recipient_name' => $recipient['name'] ?? null,
                    'recipient_type' => $recipient['type'] ?? 'to',
                    'email_type' => $emailType,
                    'source_type' => $sourceType,
                    'source_class' => $sourceClass,
                    'mailer' => $mailer,
                    'message_id' => $messageId,
                    'email_log_content_id' => $contentId,
                    'subject' => $subject,
                    'status' => EmailLog::STATUS_SENT,
                    'status_code' => '200',
                    'sent_at' => now(),
                    'metadata' => $metadataBase,
                ],
                allowPendingMatch: true,
            );
        }
    }

    /**
     * Log a cluster-relayed outbound email (client node -> admin node).
     *
     * @param  array<string,mixed>  $payload
     */
    public function logRelayMessage(array $payload, ?string $resolvedMessageId = null, ?string $rawMime = null): void
    {
        if (! $this->shouldLogOnThisNode()) {
            return;
        }

        $context = is_array($payload['context'] ?? null) ? $payload['context'] : [];
        $message = is_array($payload['message'] ?? null) ? $payload['message'] : [];
        $envelope = is_array($payload['envelope'] ?? null) ? $payload['envelope'] : [];

        $subject = trim((string) ($message['subject'] ?? ''));
        $sourceClass = $this->stringOrNull($context['source_class'] ?? null);
        $sourceType = $this->stringOrNull($context['source_type'] ?? null) ?? EmailLog::SOURCE_RELAY;
        $emailType = $this->resolveEmailType(
            sourceClass: $sourceClass,
            sourceType: $sourceType,
            subject: $subject,
            explicitType: $this->stringOrNull($context['email_type'] ?? null),
        );

        $sender = $this->normalizePayloadAddress($message['from'][0] ?? null);
        if (! $sender && isset($envelope['sender'])) {
            $sender = [
                'email' => $this->normalizeEmail((string) $envelope['sender']),
                'name' => null,
            ];
        }

        $recipients = [];
        $recipients = array_merge($recipients, $this->normalizePayloadAddressList($message['to'] ?? [], 'to'));
        $recipients = array_merge($recipients, $this->normalizePayloadAddressList($message['cc'] ?? [], 'cc'));
        $recipients = array_merge($recipients, $this->normalizePayloadAddressList($message['bcc'] ?? [], 'bcc'));

        if ($recipients === []) {
            $recipients = $this->normalizePayloadAddressList($envelope['recipients'] ?? [], 'envelope');
        }

        if ($recipients === []) {
            return;
        }

        // Relay context IDs reference rows on the ORIGINATING node's database.
        // Tenant users (and in theory gyms) may not exist locally, and a
        // same-numbered local row could be a different record entirely — only
        // link IDs that verifiably resolve here; the raw context is preserved
        // in metadata either way.
        $gymId = $this->resolveLocalGymId(is_numeric($context['gym_id'] ?? null) ? (int) $context['gym_id'] : null);
        $userId = $this->resolveLocalUserId(is_numeric($context['user_id'] ?? null) ? (int) $context['user_id'] : null, $gymId);
        $mailer = $this->stringOrNull($context['mailer'] ?? null) ?? 'cluster_relay';
        $messageId = $resolvedMessageId ?: $this->stringOrNull($payload['message_id'] ?? null);

        $metadataBase = [
            'source' => [
                'type' => $sourceType,
                'class' => $sourceClass,
            ],
            'relay' => [
                'source_node_id' => $this->stringOrNull($context['source_node_id'] ?? null),
                'source_app_url' => $this->stringOrNull($context['source_app_url'] ?? null),
            ],
            'context' => $context,
            'message' => [
                'subject' => $subject,
            ],
        ];

        $contentId = $rawMime !== null ? $this->storeContent(fn (): string => $rawMime) : null;

        foreach ($recipients as $recipient) {
            $this->storeRecipientLog(
                attributes: [
                    'gym_id' => $gymId,
                    'user_id' => $userId,
                    'sender_email' => $sender['email'] ?? null,
                    'sender_name' => $sender['name'] ?? null,
                    'recipient_email' => $recipient['email'],
                    'recipient_name' => $recipient['name'] ?? null,
                    'recipient_type' => $recipient['type'] ?? 'envelope',
                    'email_type' => $emailType,
                    'source_type' => $sourceType,
                    'source_class' => $sourceClass,
                    'mailer' => $mailer,
                    'message_id' => $messageId,
                    'email_log_content_id' => $contentId,
                    'subject' => $subject,
                    'status' => EmailLog::STATUS_SENT,
                    'status_code' => '200',
                    'sent_at' => now(),
                    'metadata' => $metadataBase,
                ],
                allowPendingMatch: false,
            );
        }
    }

    /**
     * Log a Mail History resend of an earlier log row. It reuses the stored
     * message, so the new row can be resent again too.
     */
    public function logResend(EmailLog $original, ?string $error, ?string $messageId, string $mailer, string $senderEmail): EmailLog
    {
        $failed = $error !== null;

        $metadata = is_array($original->metadata) ? $original->metadata : [];
        $metadata['resend'] = [
            'resent_from_id' => (int) $original->id,
            'resent_by_user_id' => auth()->id(),
            'resent_at' => now()->toIso8601String(),
        ];

        return EmailLog::query()->create([
            'gym_id' => $original->gym_id,
            'user_id' => $original->user_id,
            'sender_email' => $senderEmail,
            'sender_name' => $original->sender_name,
            'recipient_email' => $original->recipient_email,
            'recipient_name' => $original->recipient_name,
            'recipient_type' => 'resend',
            'email_type' => $original->email_type,
            'source_type' => $original->source_type,
            'source_class' => $original->source_class,
            'mailer' => $this->limitString($mailer, 80),
            'message_id' => $this->limitString((string) $messageId, 255),
            'email_log_content_id' => $original->email_log_content_id,
            'resent_from_id' => $original->id,
            'subject' => (string) $original->subject,
            'status' => $failed ? EmailLog::STATUS_FAILED : EmailLog::STATUS_SENT,
            'status_code' => $failed ? '500' : '200',
            'error_message' => $failed ? Str::limit($error, 2000) : null,
            'metadata' => $metadata,
            'sent_at' => $failed ? null : now(),
        ]);
    }

    /**
     * Keep the full message so it can be resent later. Never lets a storage
     * problem break the send it is recording.
     *
     * @param  callable(): string  $rawMime
     */
    private function storeContent(callable $rawMime): ?int
    {
        try {
            return EmailLogContent::storeRaw($rawMime())?->id;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string,mixed>  $attributes
     */
    private function storeRecipientLog(array $attributes, bool $allowPendingMatch): void
    {
        $recipientEmail = $this->normalizeEmail((string) ($attributes['recipient_email'] ?? ''));
        if ($recipientEmail === '') {
            return;
        }

        $attributes['recipient_email'] = $recipientEmail;
        $subject = trim((string) ($attributes['subject'] ?? ''));
        $attributes['subject'] = $subject;
        $attributes['email_type'] = $this->limitString((string) ($attributes['email_type'] ?? EmailLog::TYPE_TRANSACTIONAL), 100);
        $attributes['source_type'] = $this->limitString((string) ($attributes['source_type'] ?? EmailLog::SOURCE_RAW), 40);
        $attributes['source_class'] = $this->limitString((string) ($attributes['source_class'] ?? ''), 255);
        $attributes['mailer'] = $this->limitString((string) ($attributes['mailer'] ?? ''), 80);
        $attributes['message_id'] = $this->limitString((string) ($attributes['message_id'] ?? ''), 255);
        $attributes['recipient_type'] = $this->limitString((string) ($attributes['recipient_type'] ?? 'to'), 20);
        $attributes['sender_email'] = $this->normalizeEmail((string) ($attributes['sender_email'] ?? ''));

        if (($attributes['source_class'] ?? '') === '') {
            $attributes['source_class'] = null;
        }
        if (($attributes['mailer'] ?? '') === '') {
            $attributes['mailer'] = null;
        }
        if (($attributes['message_id'] ?? '') === '') {
            $attributes['message_id'] = null;
        }
        if (($attributes['sender_email'] ?? '') === '') {
            $attributes['sender_email'] = null;
        }

        $existingPending = null;
        if ($allowPendingMatch) {
            $existingPending = EmailLog::query()
                ->where('status', EmailLog::STATUS_PENDING)
                ->where('recipient_email', $recipientEmail)
                ->where('subject', $subject)
                ->where('created_at', '>=', now()->subMinutes(self::PENDING_MATCH_WINDOW_MINUTES))
                ->orderByDesc('id')
                ->first();
        }

        if ($existingPending) {
            $mergedMetadata = $this->mergeMetadata($existingPending->metadata, $attributes['metadata'] ?? null);

            $existingPending->update([
                'gym_id' => $attributes['gym_id'] ?? $existingPending->gym_id,
                'user_id' => $attributes['user_id'] ?? $existingPending->user_id,
                'sender_email' => $attributes['sender_email'],
                'sender_name' => $attributes['sender_name'] ?? null,
                'recipient_name' => $attributes['recipient_name'] ?? $existingPending->recipient_name,
                'recipient_type' => $attributes['recipient_type'],
                'email_type' => $existingPending->email_type ?: $attributes['email_type'],
                'source_type' => $attributes['source_type'],
                'source_class' => $attributes['source_class'],
                'mailer' => $attributes['mailer'],
                'message_id' => $attributes['message_id'],
                'email_log_content_id' => $attributes['email_log_content_id'] ?? $existingPending->email_log_content_id,
                'status' => EmailLog::STATUS_SENT,
                'status_code' => $attributes['status_code'] ?? '200',
                'sent_at' => $attributes['sent_at'] ?? now(),
                'metadata' => $mergedMetadata,
            ]);

            return;
        }

        EmailLog::query()->create([
            'gym_id' => $attributes['gym_id'] ?? null,
            'user_id' => $attributes['user_id'] ?? null,
            'sender_email' => $attributes['sender_email'],
            'sender_name' => $attributes['sender_name'] ?? null,
            'recipient_email' => $recipientEmail,
            'recipient_name' => $attributes['recipient_name'] ?? null,
            'recipient_type' => $attributes['recipient_type'],
            'email_type' => $attributes['email_type'],
            'source_type' => $attributes['source_type'],
            'source_class' => $attributes['source_class'],
            'mailer' => $attributes['mailer'],
            'message_id' => $attributes['message_id'],
            'email_log_content_id' => $attributes['email_log_content_id'] ?? null,
            'resent_from_id' => $attributes['resent_from_id'] ?? null,
            'subject' => $subject,
            'status' => $attributes['status'] ?? EmailLog::STATUS_SENT,
            'status_code' => $attributes['status_code'] ?? '200',
            'error_message' => $attributes['error_message'] ?? null,
            'metadata' => $attributes['metadata'] ?? null,
            'sent_at' => $attributes['sent_at'] ?? now(),
        ]);
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function resolveSourceClass(array $data): ?string
    {
        $mailable = $this->stringOrNull($data['__laravel_mailable'] ?? null);
        if ($mailable) {
            return $mailable;
        }

        return $this->stringOrNull($data['__laravel_notification'] ?? null);
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function resolveSourceType(array $data): string
    {
        if ($this->stringOrNull($data['__laravel_mailable'] ?? null)) {
            return EmailLog::SOURCE_MAILABLE;
        }

        if ($this->stringOrNull($data['__laravel_notification'] ?? null)) {
            return EmailLog::SOURCE_NOTIFICATION;
        }

        return EmailLog::SOURCE_RAW;
    }

    private function resolveEmailType(?string $sourceClass, string $sourceType, string $subject, ?string $explicitType = null): string
    {
        $explicit = $this->stringOrNull($explicitType);
        if ($explicit) {
            return $this->limitString($explicit, 100) ?? EmailLog::TYPE_TRANSACTIONAL;
        }

        if ($sourceClass === \App\Mail\StaffInvitation::class) {
            return EmailLog::TYPE_STAFF_INVITE;
        }

        if ($sourceClass === \App\Mail\KioskRegistrationOtpMail::class
            || $sourceClass === \App\Mail\KioskRegistrationEmailVerificationMail::class) {
            return EmailLog::TYPE_OTP;
        }

        if (in_array($sourceClass, [\App\Mail\ReachCampaignMail::class, \App\Mail\ReachAutomationMail::class], true)) {
            return EmailLog::TYPE_MARKETING;
        }

        if ($sourceType === EmailLog::SOURCE_NOTIFICATION) {
            return EmailLog::TYPE_NOTIFICATION;
        }

        if ($this->subjectLooksLikeOtp($subject)) {
            return EmailLog::TYPE_OTP;
        }

        return EmailLog::TYPE_TRANSACTIONAL;
    }

    private function resolveLocalGymId(?int $gymId): ?int
    {
        if ($gymId === null) {
            return null;
        }

        return Gym::query()->whereKey($gymId)->exists() ? $gymId : null;
    }

    private function resolveLocalUserId(?int $userId, ?int $gymId): ?int
    {
        if ($userId === null) {
            return null;
        }

        $exists = User::query()
            ->whereKey($userId)
            ->when($gymId !== null, fn ($query) => $query->where('gym_id', $gymId))
            ->exists();

        return $exists ? $userId : null;
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function resolveGymId(array $data): ?int
    {
        if (is_numeric($data['gym_id'] ?? null)) {
            return (int) $data['gym_id'];
        }

        $gym = $data['gym'] ?? null;
        if ($gym instanceof Gym && is_numeric($gym->id)) {
            return (int) $gym->id;
        }

        foreach ($data as $value) {
            if ($value instanceof Gym && is_numeric($value->id)) {
                return (int) $value->id;
            }

            if ($value instanceof User && is_numeric($value->gym_id)) {
                return (int) $value->gym_id;
            }
        }

        $authUser = auth()->user();
        if ($authUser instanceof User && is_numeric($authUser->gym_id)) {
            return (int) $authUser->gym_id;
        }

        return null;
    }

    /**
     * @param  array<string,mixed>  $data
     */
    private function resolveUserId(array $data): ?int
    {
        if (is_numeric($data['user_id'] ?? null)) {
            return (int) $data['user_id'];
        }

        foreach (['user', 'member', 'owner'] as $key) {
            $value = $data[$key] ?? null;
            if ($value instanceof User && is_numeric($value->id)) {
                return (int) $value->id;
            }
        }

        foreach ($data as $value) {
            if ($value instanceof User && is_numeric($value->id)) {
                return (int) $value->id;
            }
        }

        $authUser = auth()->user();
        if ($authUser instanceof User && is_numeric($authUser->id)) {
            return (int) $authUser->id;
        }

        return null;
    }

    private function resolveMessageIdFromEvent(MessageSent $event): ?string
    {
        try {
            $messageId = $event->sent->getSymfonySentMessage()->getMessageId();

            return $this->stringOrNull($messageId);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<int,array{email:string,name:?string,type:string}>
     */
    private function extractRecipientsFromEmail(Email $email): array
    {
        $recipients = [];
        $recipients = array_merge($recipients, $this->normalizeAddressListWithType($email->getTo(), 'to'));
        $recipients = array_merge($recipients, $this->normalizeAddressListWithType($email->getCc(), 'cc'));
        $recipients = array_merge($recipients, $this->normalizeAddressListWithType($email->getBcc(), 'bcc'));

        return $recipients;
    }

    /**
     * @return array<int,array{email:string,name:?string,type:string}>
     */
    private function extractRecipientsFromEnvelope(MessageSent $event): array
    {
        try {
            $envelope = $event->sent->getSymfonySentMessage()->getEnvelope();
            $recipients = [];

            foreach ($envelope->getRecipients() as $address) {
                if (! $address instanceof Address) {
                    continue;
                }

                $email = $this->normalizeEmail($address->getAddress());
                if ($email === '') {
                    continue;
                }

                $recipients[] = [
                    'email' => $email,
                    'name' => $this->stringOrNull($address->getName()),
                    'type' => 'envelope',
                ];
            }

            return $recipients;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param  Address[]  $addresses
     * @return array<int,array{email:string,name:?string,type:string}>
     */
    private function normalizeAddressListWithType(array $addresses, string $type): array
    {
        $normalized = [];

        foreach ($addresses as $address) {
            if (! $address instanceof Address) {
                continue;
            }

            $email = $this->normalizeEmail($address->getAddress());
            if ($email === '') {
                continue;
            }

            $normalized[] = [
                'email' => $email,
                'name' => $this->stringOrNull($address->getName()),
                'type' => $type,
            ];
        }

        return $normalized;
    }

    /**
     * @param  Address[]  $addresses
     * @return array<int,array{email:string,name:?string}>
     */
    private function normalizeAddressList(array $addresses): array
    {
        $normalized = [];

        foreach ($addresses as $address) {
            if (! $address instanceof Address) {
                continue;
            }

            $email = $this->normalizeEmail($address->getAddress());
            if ($email === '') {
                continue;
            }

            $normalized[] = [
                'email' => $email,
                'name' => $this->stringOrNull($address->getName()),
            ];
        }

        return $normalized;
    }

    /**
     * @param  Address[]  $addresses
     * @return array{email:string,name:?string}|null
     */
    private function firstAddressFromList(array $addresses): ?array
    {
        foreach ($addresses as $address) {
            if (! $address instanceof Address) {
                continue;
            }

            $email = $this->normalizeEmail($address->getAddress());
            if ($email === '') {
                continue;
            }

            return [
                'email' => $email,
                'name' => $this->stringOrNull($address->getName()),
            ];
        }

        return null;
    }

    /**
     * @return array{email:string,name:?string}|null
     */
    private function normalizePayloadAddress(mixed $raw): ?array
    {
        if (is_string($raw)) {
            $email = $this->normalizeEmail($raw);

            return $email === '' ? null : ['email' => $email, 'name' => null];
        }

        if (! is_array($raw)) {
            return null;
        }

        $email = $this->normalizeEmail((string) ($raw['email'] ?? $raw['address'] ?? ''));
        if ($email === '') {
            return null;
        }

        return [
            'email' => $email,
            'name' => $this->stringOrNull($raw['name'] ?? null),
        ];
    }

    /**
     * @return array<int,array{email:string,name:?string,type:string}>
     */
    private function normalizePayloadAddressList(mixed $rawList, string $type): array
    {
        if (! is_array($rawList)) {
            return [];
        }

        $normalized = [];
        foreach ($rawList as $raw) {
            $address = $this->normalizePayloadAddress($raw);
            if (! $address) {
                continue;
            }

            $normalized[] = [
                'email' => $address['email'],
                'name' => $address['name'],
                'type' => $type,
            ];
        }

        return $normalized;
    }

    private function extractBodyPreview(Email $message): ?string
    {
        $textBody = $message->getTextBody();
        if (is_string($textBody) && trim($textBody) !== '') {
            return Str::limit(preg_replace('/\s+/', ' ', trim($textBody)), 500);
        }

        $htmlBody = $message->getHtmlBody();
        if (is_string($htmlBody) && trim($htmlBody) !== '') {
            $plain = strip_tags($htmlBody);
            if (is_string($plain) && trim($plain) !== '') {
                return Str::limit(preg_replace('/\s+/', ' ', trim($plain)), 500);
            }
        }

        return null;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function mergeMetadata(mixed $existing, mixed $incoming): ?array
    {
        $existingArray = is_array($existing) ? $existing : [];
        $incomingArray = is_array($incoming) ? $incoming : [];

        if ($existingArray === [] && $incomingArray === []) {
            return null;
        }

        return array_replace_recursive($existingArray, $incomingArray);
    }

    private function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    private function subjectLooksLikeOtp(string $subject): bool
    {
        $needle = strtolower($subject);

        return str_contains($needle, 'otp')
            || str_contains($needle, 'verification code')
            || str_contains($needle, 'one-time')
            || str_contains($needle, 'one time');
    }

    private function shouldLogOnThisNode(): bool
    {
        return (string) config('cluster.node_role', 'admin') === 'admin';
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function limitString(string $value, int $max): ?string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        return Str::limit($trimmed, $max, '');
    }
}
