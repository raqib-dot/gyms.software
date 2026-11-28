<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\ReachConversation;
use App\Models\ReachConversationMessage;
use App\Models\Setting;
use App\Support\ReachConversationHeaders;
use App\Support\ReachConversationPreviewText;
use App\Support\ReachInboundAttachments;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;

class ReachConversationMailboxService
{
    public const SCOPE_GYM = 'gym';

    public const SCOPE_PLATFORM = 'platform';

    public function __construct(
        private readonly ReachConversationAliasService $aliases,
        private readonly MailcowInboundSettingsService $inboundSettings,
    ) {}

    /**
     * @param  array<string,mixed>  $payload
     * @return array{conversation: ReachConversation, message: ReachConversationMessage, reply_to: string}
     */
    public function startOutboundThread(array $payload): array
    {
        $scope = $this->normalizeScope((string) ($payload['scope'] ?? self::SCOPE_GYM));
        $gymId = is_numeric($payload['gym_id'] ?? null) ? (int) $payload['gym_id'] : null;

        $this->applyScopeContext($scope, $gymId);

        $inbound = $this->resolveOutboundInboundState($scope, $gymId);
        $conversation = $this->createConversationRecord([
            'gym_id' => $scope === self::SCOPE_GYM ? $gymId : null,
            'scope' => $scope,
            'inbound_mode' => $inbound['mode'],
            'inbound_domain' => $inbound['domain'],
            'recipient_email' => $inbound['recipient_email'],
            'alias_local_part' => $inbound['alias_local_part'],
            'external_email' => strtolower(trim((string) ($payload['recipient_email'] ?? ''))),
            'external_name' => $this->nullableTrimmed($payload['recipient_name'] ?? null),
            'subject' => $this->nullableTrimmed($payload['subject'] ?? null),
            'preview' => $this->buildPreview((string) ($payload['text_body'] ?? ''), (string) ($payload['html_body'] ?? '')),
            'folder' => $this->normalizeMailboxFolder((string) ($payload['folder'] ?? 'sent')),
            'status' => $this->normalizeStatus((string) ($payload['status'] ?? 'pending')),
            'priority' => $this->normalizePriority((string) ($payload['priority'] ?? 'medium')),
            'category' => $this->nullableTrimmed($payload['category'] ?? null),
            'customer_id' => is_numeric($payload['customer_id'] ?? null) ? (int) $payload['customer_id'] : null,
            'assigned_to' => is_numeric($payload['assigned_to'] ?? null) ? (int) $payload['assigned_to'] : null,
            'is_read' => true,
            'is_starred' => (bool) ($payload['is_starred'] ?? false),
            'is_snoozed' => false,
            'unread_count' => 0,
            'has_events' => false,
            'is_open' => ! in_array((string) ($payload['status'] ?? 'pending'), ['closed', 'resolved'], true),
            'created_by_user_id' => is_numeric($payload['created_by_user_id'] ?? null) ? (int) $payload['created_by_user_id'] : null,
            'last_message_at' => now(),
        ]);

        $message = $this->createDraftOutboundMessage($conversation, $payload);

        return [
            'conversation' => $conversation,
            'message' => $message,
            'reply_to' => (string) $conversation->recipient_email,
        ];
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    public function createDraftOutboundMessage(ReachConversation $conversation, array $payload): ReachConversationMessage
    {
        $this->applyScopeContext((string) $conversation->scope, $conversation->gym_id);

        return $conversation->messages()->create([
            'gym_id' => $conversation->gym_id,
            'direction' => 'outbound',
            'kind' => 'message',
            'event_type' => null,
            'from_email' => $this->nullableTrimmed($payload['from_email'] ?? null),
            'from_name' => $this->nullableTrimmed($payload['from_name'] ?? null),
            'to_addresses' => $this->normalizeAddressPayload($payload['to_addresses'] ?? [
                [
                    'email' => $conversation->external_email,
                    'name' => $conversation->external_name,
                ],
            ]),
            'cc_addresses' => $this->normalizeAddressPayload($payload['cc_addresses'] ?? []),
            'bcc_addresses' => $this->normalizeAddressPayload($payload['bcc_addresses'] ?? []),
            'reply_to_addresses' => $this->normalizeAddressPayload($payload['reply_to_addresses'] ?? []),
            'subject' => $this->nullableTrimmed($payload['subject'] ?? $conversation->subject),
            'text_body' => (string) ($payload['text_body'] ?? ''),
            'html_body' => (string) ($payload['html_body'] ?? ''),
            'provider_message_id' => null,
            'message_id_header' => null,
            'in_reply_to_header' => $this->nullableTrimmed($payload['in_reply_to_header'] ?? null),
            'references_header' => $this->nullableTrimmed($payload['references_header'] ?? null),
            'metadata' => is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [],
            'created_by_user_id' => is_numeric($payload['created_by_user_id'] ?? null) ? (int) $payload['created_by_user_id'] : null,
            'occurred_at' => now(),
        ]);
    }

    /**
     * @param  array<int,array<string,mixed>>  $attachments
     */
    public function persistDraftAttachments(ReachConversationMessage $message, array $attachments): void
    {
        if ($attachments === []) {
            return;
        }

        $this->applyScopeContext((string) $message->conversation->scope, $message->gym_id);

        foreach ($attachments as $index => $attachment) {
            $uploaded = $attachment['uploaded_file'] ?? null;
            if (! $uploaded instanceof \Illuminate\Http\UploadedFile) {
                continue;
            }

            $filename = trim((string) ($attachment['filename'] ?? $uploaded->getClientOriginalName()));
            if ($filename === '') {
                $filename = 'attachment-'.($index + 1);
            }

            $extension = trim((string) $uploaded->getClientOriginalExtension());
            $storageName = Str::uuid()->toString().($extension !== '' ? '.'.$extension : '');
            $path = $uploaded->storeAs(
                'reach/conversations/'.$message->conversation->uuid.'/'.$message->uuid,
                $storageName,
                'local'
            );

            $message->attachments()->create([
                'disk' => 'local',
                'path' => $path,
                'filename' => $filename,
                'mime_type' => trim((string) ($attachment['mime_type'] ?? $uploaded->getMimeType() ?? 'application/octet-stream')),
                'size' => (int) ($attachment['size'] ?? $uploaded->getSize() ?? 0),
                'content_id' => null,
                'disposition' => 'attachment',
                'is_inline' => false,
            ]);
        }
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    public function persistInboundPayload(array $payload): ?ReachConversation
    {
        $scope = $this->normalizeScope((string) ($payload['scope'] ?? self::SCOPE_GYM));
        $gymId = is_numeric($payload['gym_id'] ?? null) ? (int) $payload['gym_id'] : null;
        $providerMessageId = $this->nullableTrimmed($payload['provider_message_id'] ?? null);

        $this->applyScopeContext($scope, $gymId);

        if ($providerMessageId !== null) {
            $existing = ReachConversationMessage::query()
                ->where('direction', 'inbound')
                ->where('provider_message_id', $providerMessageId)
                ->first();

            if ($existing instanceof ReachConversationMessage) {
                return $existing->conversation;
            }
        }

        $kind = (string) ($payload['kind'] ?? 'message');
        $eventType = $this->nullableTrimmed($payload['event_type'] ?? null);
        $conversation = null;

        if (is_string($payload['matched_conversation_uuid'] ?? null) && trim((string) $payload['matched_conversation_uuid']) !== '') {
            $conversation = ReachConversation::query()
                ->where('uuid', trim((string) $payload['matched_conversation_uuid']))
                ->first();
        }

        if (! $conversation instanceof ReachConversation) {
            if ($kind === 'event' && ! $this->shouldPersistUnmatchedInboundEvent($eventType, $payload['metadata'] ?? null)) {
                return null;
            }

            $inboundDomain = strtolower(trim((string) ($payload['inbound_domain'] ?? '')));
            $aliasLocalPart = $this->aliases->generateLocalPart();
            $conversation = $this->createConversationRecord([
                'gym_id' => $scope === self::SCOPE_GYM ? $gymId : null,
                'scope' => $scope,
                'inbound_mode' => (string) ($payload['inbound_mode'] ?? ReachConversationAliasService::MODE_OFF),
                'inbound_domain' => $inboundDomain !== '' ? $inboundDomain : null,
                'recipient_email' => strtolower(trim((string) ($payload['recipient_email'] ?? ''))),
                'alias_local_part' => $aliasLocalPart,
                'external_email' => strtolower(trim((string) ($payload['from_email'] ?? ''))),
                'external_name' => $this->nullableColumnText($payload['from_name'] ?? null),
                'subject' => $this->nullableColumnText($payload['subject'] ?? null),
                'preview' => $this->buildPreview((string) ($payload['text_body'] ?? ''), (string) ($payload['html_body'] ?? '')),
                'folder' => $this->normalizeMailboxFolder((string) ($payload['folder'] ?? 'inbox')),
                'status' => $this->normalizeStatus((string) ($payload['status'] ?? 'open')),
                'priority' => $this->normalizePriority((string) ($payload['priority'] ?? 'medium')),
                'category' => $this->nullableTrimmed($payload['category'] ?? null),
                'customer_id' => is_numeric($payload['customer_id'] ?? null) ? (int) $payload['customer_id'] : null,
                'assigned_to' => is_numeric($payload['assigned_to'] ?? null) ? (int) $payload['assigned_to'] : null,
                'is_read' => false,
                'is_starred' => false,
                'is_snoozed' => false,
                'unread_count' => 0,
                'has_events' => false,
                'is_open' => true,
                'last_message_at' => null,
                'last_event_at' => null,
                'last_inbound_at' => now(),
            ]);
        }

        $message = $conversation->messages()->create([
            'gym_id' => $conversation->gym_id,
            'direction' => 'inbound',
            'kind' => $kind,
            'event_type' => $eventType,
            'from_email' => $this->nullableTrimmed($payload['from_email'] ?? null),
            'from_name' => $this->nullableColumnText($payload['from_name'] ?? null),
            'to_addresses' => $this->normalizeAddressPayload($payload['to_addresses'] ?? []),
            'cc_addresses' => $this->normalizeAddressPayload($payload['cc_addresses'] ?? []),
            'bcc_addresses' => $this->normalizeAddressPayload($payload['bcc_addresses'] ?? []),
            'reply_to_addresses' => $this->normalizeAddressPayload($payload['reply_to_addresses'] ?? []),
            'subject' => $this->nullableColumnText($payload['subject'] ?? null),
            'text_body' => (string) ($payload['text_body'] ?? ''),
            'html_body' => (string) ($payload['html_body'] ?? ''),
            'provider_message_id' => $providerMessageId,
            'message_id_header' => $this->nullableColumnText($payload['message_id_header'] ?? null),
            'in_reply_to_header' => $this->nullableTrimmed($payload['in_reply_to_header'] ?? null),
            'references_header' => $this->nullableTrimmed($payload['references_header'] ?? null),
            'metadata' => is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [],
            'occurred_at' => $payload['occurred_at'] ?? now(),
        ]);

        $this->persistInboundAttachments($message, is_array($payload['attachments'] ?? null) ? $payload['attachments'] : []);

        $updates = [
            'external_email' => $conversation->external_email ?: strtolower(trim((string) ($payload['from_email'] ?? ''))),
            'external_name' => $conversation->external_name ?: $this->nullableColumnText($payload['from_name'] ?? null),
            'subject' => $this->nullableColumnText($payload['subject'] ?? $conversation->subject),
            'preview' => $this->buildPreview((string) ($payload['text_body'] ?? ''), (string) ($payload['html_body'] ?? '')),
            'last_inbound_at' => now(),
            'folder' => $conversation->folder ?: $this->normalizeMailboxFolder((string) ($payload['folder'] ?? 'inbox')),
            'status' => $conversation->status ?: $this->normalizeStatus((string) ($payload['status'] ?? 'open')),
            'priority' => $conversation->priority ?: $this->normalizePriority((string) ($payload['priority'] ?? 'medium')),
            'is_read' => false,
            'unread_count' => (int) $conversation->unread_count + 1,
        ];

        if ($kind === 'event') {
            $updates['has_events'] = true;
            $updates['last_event_at'] = now();
        } else {
            $updates['last_message_at'] = now();
        }

        $conversation->fill($updates);
        $conversation->save();

        return $conversation->fresh(['messages.attachments']);
    }

    public function resolveConversationForInbound(
        string $scope,
        ?int $gymId,
        ?string $recipientEmail,
        ?string $inReplyToHeader,
        ?string $referencesHeader,
    ): ?ReachConversation {
        $this->applyScopeContext($scope, $gymId);

        $aliasMatch = $this->resolveConversationByAlias($recipientEmail);
        if ($aliasMatch instanceof ReachConversation) {
            return $aliasMatch;
        }

        return $this->resolveConversationByMessageHeaders($inReplyToHeader, $referencesHeader);
    }

    /**
     * The previous message of the conversation quoted for an outgoing
     * reply, the way mail clients do ("On ..., X wrote:" + quoted body).
     * Only the outgoing email carries the quote — stored conversation
     * messages keep just the typed reply so the thread stays readable.
     *
     * @return array{text: string, html: string}|null
     */
    public function quotedReplyHistory(ReachConversation $conversation, ?int $excludeMessageId = null): ?array
    {
        $previous = ReachConversationMessage::query()
            ->withoutGlobalScope('gym')
            ->where('reach_conversation_id', $conversation->id)
            ->where('kind', 'message')
            ->whereIn('direction', ['inbound', 'outbound'])
            ->when($excludeMessageId !== null, fn ($query) => $query->where('id', '!=', $excludeMessageId))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first();

        if (! $previous instanceof ReachConversationMessage) {
            return null;
        }

        $email = trim((string) $previous->from_email);
        $name = trim((string) $previous->from_name);
        $author = $name !== ''
            ? ($email !== '' ? "{$name} <{$email}>" : $name)
            : ($email !== '' ? $email : 'they');
        $when = $previous->occurred_at?->format('D, j M Y \a\t H:i');
        $attribution = $when !== null
            ? "On {$when}, {$author} wrote:"
            : "{$author} wrote:";

        $text = trim((string) ($previous->text_body ?: strip_tags((string) $previous->html_body)));
        $quotedText = $attribution."\n".implode("\n", array_map(
            static fn (string $line): string => '> '.$line,
            preg_split('/\r?\n/', $text) ?: []
        ));

        $html = trim((string) ($previous->html_body ?: nl2br(e((string) $previous->text_body))));
        $quotedHtml = '<div class="gym-quote">'.e($attribution)
            .'<blockquote style="margin:0.5em 0 0 0.8ex;border-left:2px solid #d4d4d8;padding-left:1ex;color:#52525b">'
            .$html
            .'</blockquote></div>';

        return ['text' => $quotedText, 'html' => $quotedHtml];
    }

    public function markConversationRead(ReachConversation $conversation): void
    {
        $this->applyScopeContext((string) $conversation->scope, $conversation->gym_id);

        $conversation->forceFill([
            'unread_count' => 0,
            'is_read' => true,
        ])->save();
    }

    public function preferredReplySubject(ReachConversation $conversation, mixed $requestedSubject = null): string
    {
        $requestedSubject = $this->nullableTrimmed($requestedSubject);
        $subject = $requestedSubject
            ?? $this->latestReplyThreadSubject($conversation)
            ?? $this->nullableTrimmed($conversation->subject)
            ?? 'Conversation update';

        return $this->normalizeReplySubject($subject);
    }

    /**
     * The conversation's reply alias (c-...@domain), generating and saving
     * one when the conversation does not have it yet — e.g. threads created
     * from inbound mail to a plain address like support@. Returns null only
     * when no inbound domain is available for the scope.
     */
    public function ensureConversationAlias(ReachConversation $conversation): ?string
    {
        $existing = $this->aliases->conversationAliasEmail($conversation);
        if ($existing !== null) {
            return $existing;
        }

        $domain = null;
        if ((string) $conversation->scope === self::SCOPE_PLATFORM) {
            $domain = strtolower(trim((string) Setting::get('mail.mailcow.inbound.platform_domain', 'gyms.software')));
        } elseif ($conversation->gym_id !== null) {
            $domain = $this->provisionedCatchAllDomainForGym((int) $conversation->gym_id);
        }

        if ($domain === null || $domain === '') {
            return null;
        }

        $localPart = trim((string) ($conversation->alias_local_part ?? ''));
        if ($localPart === '') {
            $localPart = $this->aliases->generateLocalPart();
        }

        $conversation->forceFill([
            'alias_local_part' => $localPart,
            'inbound_domain' => $domain,
        ])->save();

        return $localPart.'@'.$domain;
    }

    public function stampOutgoingHeaders(Email $message, ReachConversation $conversation, ReachConversationMessage $conversationMessage): void
    {
        $headers = $message->getHeaders();
        $headers->addTextHeader(ReachConversationHeaders::CONVERSATION_UUID, (string) $conversation->uuid);
        $headers->addTextHeader(ReachConversationHeaders::MESSAGE_UUID, (string) $conversationMessage->uuid);
        $headers->addTextHeader(ReachConversationHeaders::SCOPE, (string) $conversation->scope);

        if ($conversation->gym_id !== null) {
            $headers->addTextHeader(ReachConversationHeaders::GYM_ID, (string) $conversation->gym_id);
        }

        // Conversation mail replies must route back through the alias — make
        // it the ONLY Reply-To, replacing the platform-wide default (e.g.
        // support@) that the mailer stamps on every message.
        $aliasEmail = $this->aliases->conversationAliasEmail($conversation);
        if ($aliasEmail !== null) {
            if ($headers->has('Reply-To')) {
                $headers->remove('Reply-To');
            }
            $message->addReplyTo($aliasEmail);
        }
    }

    public function finalizeSentMessage(
        string $conversationUuid,
        string $messageUuid,
        string $scope,
        ?int $gymId,
        array $payload,
    ): ?ReachConversationMessage {
        $this->applyScopeContext($scope, $gymId);

        $message = ReachConversationMessage::query()
            ->where('uuid', $messageUuid)
            ->first();

        if (! $message instanceof ReachConversationMessage) {
            return null;
        }

        $message->fill([
            'from_email' => $this->nullableTrimmed($payload['from_email'] ?? $message->from_email),
            'from_name' => $this->nullableTrimmed($payload['from_name'] ?? $message->from_name),
            'to_addresses' => $this->normalizeAddressPayload($payload['to_addresses'] ?? $message->to_addresses ?? []),
            'cc_addresses' => $this->normalizeAddressPayload($payload['cc_addresses'] ?? $message->cc_addresses ?? []),
            'bcc_addresses' => $this->normalizeAddressPayload($payload['bcc_addresses'] ?? $message->bcc_addresses ?? []),
            'reply_to_addresses' => $this->normalizeAddressPayload($payload['reply_to_addresses'] ?? $message->reply_to_addresses ?? []),
            'subject' => $this->nullableTrimmed($payload['subject'] ?? $message->subject),
            'text_body' => (string) ($payload['text_body'] ?? $message->text_body ?? ''),
            'html_body' => (string) ($payload['html_body'] ?? $message->html_body ?? ''),
            'provider_message_id' => $this->nullableTrimmed($payload['provider_message_id'] ?? $message->provider_message_id),
            'message_id_header' => $this->nullableTrimmed($payload['message_id_header'] ?? $message->message_id_header),
            'occurred_at' => now(),
        ]);
        $message->save();

        $conversation = $message->conversation;
        if ($conversation instanceof ReachConversation) {
            $subjectWasCustomized = (bool) data_get($message->metadata, 'subject_was_customized', false);

            $conversation->forceFill([
                'subject' => $subjectWasCustomized
                    ? $this->nullableTrimmed($message->subject)
                        ?? $this->latestMessageSubject($conversation, 'inbound')
                        ?? $this->nullableTrimmed($conversation->subject)
                    : $this->latestMessageSubject($conversation, 'inbound')
                        ?? $this->nullableTrimmed($conversation->subject)
                        ?? $this->nullableTrimmed($message->subject),
                'preview' => $this->buildPreview($message->text_body ?? '', $message->html_body ?? ''),
                'last_message_at' => now(),
                'is_read' => true,
            ])->save();
        }

        return $message->fresh(['conversation', 'attachments']);
    }

    private function applyScopeContext(string $scope, ?int $gymId): void
    {
        if ($scope === self::SCOPE_GYM && $gymId !== null) {
            TenantContext::setCurrentGym($gymId);

            return;
        }

        TenantContext::clearCurrentGym();
    }

    /**
     * @return array{mode:string,domain:string|null,recipient_email:string,alias_local_part:string}
     */
    private function resolveOutboundInboundState(string $scope, ?int $gymId): array
    {
        if ($scope === self::SCOPE_PLATFORM) {
            $platformDomain = strtolower(trim((string) data_get($this->inboundSettings->adminRuntimeSettings(), 'platform_domain', '')));
            $aliasLocalPart = $this->aliases->generateLocalPart();

            return [
                'mode' => 'platform',
                'domain' => $platformDomain !== '' ? $platformDomain : null,
                'recipient_email' => $platformDomain !== '' ? $aliasLocalPart.'@'.$platformDomain : $aliasLocalPart,
                'alias_local_part' => $aliasLocalPart,
            ];
        }

        $aliasLocalPart = $this->aliases->generateLocalPart();
        $byodDomain = $gymId !== null ? $this->provisionedCatchAllDomainForGym($gymId) : null;
        if ($byodDomain !== null) {
            return [
                'mode' => ReachConversationAliasService::MODE_CATCH_ALL_DOMAIN,
                'domain' => $byodDomain,
                'recipient_email' => $aliasLocalPart.'@'.$byodDomain,
                'alias_local_part' => $aliasLocalPart,
            ];
        }

        return [
            'mode' => ReachConversationAliasService::MODE_OFF,
            'domain' => null,
            'recipient_email' => $aliasLocalPart,
            'alias_local_part' => $aliasLocalPart,
        ];
    }

    private function provisionedCatchAllDomainForGym(int $gymId): ?string
    {
        $gym = Gym::query()
            ->select(['id', 'custom_domain', 'settings'])
            ->find($gymId);

        if (! $gym instanceof Gym) {
            return null;
        }

        $domain = strtolower(trim((string) ($gym->custom_domain ?? ''), '.'));
        if ($domain === '') {
            return null;
        }

        $provisioning = is_array(data_get($gym->settings, 'mailcow.provisioning'))
            ? data_get($gym->settings, 'mailcow.provisioning')
            : [];

        $status = strtolower(trim((string) data_get($provisioning, 'status', '')));
        $mode = $this->aliases->normalizeInboundMode((string) data_get($provisioning, 'mode', ReachConversationAliasService::MODE_OFF));
        $provisionedDomain = strtolower(trim((string) data_get($provisioning, 'domain', $domain), '.'));

        if ($status !== 'provisioned'
            || $mode !== ReachConversationAliasService::MODE_CATCH_ALL_DOMAIN
            || $provisionedDomain !== $domain) {
            return null;
        }

        return $domain;
    }

    /**
     * Stores an inbound message's files on the private disk. The parser has
     * already applied ReachInboundAttachments on the admin node; it runs again
     * here because a client node receives these files over the cluster sync,
     * and this is the last step before they are saved for staff to download.
     *
     * @param  array<int,mixed>  $attachments
     */
    private function persistInboundAttachments(ReachConversationMessage $message, array $attachments): void
    {
        $policy = new ReachInboundAttachments();

        foreach ($attachments as $attachment) {
            if (! is_array($attachment)) {
                continue;
            }

            $contentBase64 = $attachment['content_base64'] ?? null;
            if (! is_string($contentBase64) || $contentBase64 === '') {
                continue;
            }

            // Too long to be within the limit: counted, never decoded.
            $binary = strlen($contentBase64) > ReachInboundAttachments::maxBase64Length()
                ? null
                : base64_decode($contentBase64, true);
            if ($binary === false || $binary === '') {
                continue;
            }

            $file = $policy->accept([
                'filename' => is_string($attachment['filename'] ?? null) ? $attachment['filename'] : null,
                'mime_type' => is_string($attachment['mime_type'] ?? null) ? $attachment['mime_type'] : null,
                'content_id' => is_string($attachment['content_id'] ?? null) ? $attachment['content_id'] : null,
                'disposition' => is_string($attachment['disposition'] ?? null) ? $attachment['disposition'] : null,
                'content' => $binary,
                'size' => $binary !== null ? strlen($binary) : intdiv(strlen($contentBase64) * 3, 4),
            ]);
            if ($file === null) {
                continue;
            }

            $path = 'reach/conversations/'.$message->conversation->uuid.'/'.$message->uuid.'/'.Str::uuid()->toString().'.'.$file['extension'];
            if (! Storage::disk('local')->put($path, $file['content'])) {
                Log::warning('Inbound email attachment could not be stored.', [
                    'message_uuid' => $message->uuid,
                    'filename' => $file['filename'],
                    'size' => $file['size'],
                ]);

                continue;
            }

            $message->attachments()->create([
                'disk' => 'local',
                'path' => $path,
                'filename' => $file['filename'],
                'mime_type' => $file['mime_type'],
                'size' => $file['size'],
                'content_id' => $file['content_id'],
                'disposition' => $file['disposition'],
                'is_inline' => $file['is_inline'],
            ]);
        }

        foreach ($policy->dropped() as $dropped) {
            Log::warning('Inbound email attachment dropped.', $dropped + [
                'message_uuid' => $message->uuid,
                'provider_message_id' => $message->provider_message_id,
            ]);
        }
    }

    private function resolveConversationByAlias(?string $recipientEmail): ?ReachConversation
    {
        $recipientEmail = strtolower(trim((string) $recipientEmail));
        if ($recipientEmail === '' || ! str_contains($recipientEmail, '@')) {
            return null;
        }

        [$localPart, $domain] = explode('@', $recipientEmail, 2);

        return ReachConversation::query()
            ->where('alias_local_part', $localPart)
            ->where('inbound_domain', $domain)
            ->first();
    }

    private function resolveConversationByMessageHeaders(?string $inReplyToHeader, ?string $referencesHeader): ?ReachConversation
    {
        $identifiers = [];

        foreach ([$inReplyToHeader, $referencesHeader] as $headerValue) {
            if (! is_string($headerValue) || trim($headerValue) === '') {
                continue;
            }

            preg_match_all('/<[^>]+>/', $headerValue, $matches);
            $tokens = $matches[0] ?? [];
            if ($tokens === []) {
                $tokens = preg_split('/\s+/', trim($headerValue)) ?: [];
            }

            foreach ($tokens as $token) {
                $token = trim((string) $token);
                if ($token !== '') {
                    $identifiers[] = $token;
                }
            }
        }

        $identifiers = array_values(array_unique($identifiers));
        if ($identifiers === []) {
            return null;
        }

        $message = ReachConversationMessage::query()
            ->where('direction', 'outbound')
            ->where(function ($query) use ($identifiers): void {
                $query->whereIn('provider_message_id', $identifiers)
                    ->orWhereIn('message_id_header', $identifiers);
            })
            ->orderByDesc('id')
            ->first();

        return $message?->conversation;
    }

    private function shouldPersistUnmatchedInboundEvent(?string $eventType, mixed $metadata): bool
    {
        $eventType = strtolower(trim((string) $eventType));

        if (in_array($eventType, ['bounce', 'delivery_status', 'complaint', 'feedback_report'], true)) {
            return true;
        }

        if (! is_array($metadata)) {
            return false;
        }

        $suppressedRecipients = $metadata['suppressed_recipients'] ?? [];

        return is_array($suppressedRecipients) && $suppressedRecipients !== [];
    }

    private function latestReplyThreadSubject(ReachConversation $conversation): ?string
    {
        return $this->latestMessageSubject($conversation, 'inbound')
            ?? $this->latestMessageSubject($conversation);
    }

    private function latestMessageSubject(ReachConversation $conversation, ?string $direction = null): ?string
    {
        $query = $conversation->messages()
            ->where('kind', 'message')
            ->whereNotNull('subject')
            ->where('subject', '!=', '');

        if ($direction !== null) {
            $query->where('direction', $direction);
        }

        $subject = $query
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->value('subject');

        return $this->nullableTrimmed($subject);
    }

    private function normalizeReplySubject(string $subject): string
    {
        $subject = trim($subject);

        return Str::startsWith(Str::lower($subject), 're:') ? $subject : 'Re: '.$subject;
    }

    /**
     * @return array<int,array{email:string,name:?string}>
     */
    private function normalizeAddressPayload(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $normalized = [];
        foreach ($value as $address) {
            if (! is_array($address)) {
                continue;
            }

            $email = strtolower(trim((string) ($address['email'] ?? '')));
            if ($email === '') {
                continue;
            }

            $normalized[] = [
                'email' => $email,
                'name' => $this->nullableTrimmed($address['name'] ?? null),
            ];
        }

        return $normalized;
    }

    private function normalizeScope(string $scope): string
    {
        return $scope === self::SCOPE_PLATFORM ? self::SCOPE_PLATFORM : self::SCOPE_GYM;
    }

    private function normalizeMailboxFolder(string $folder): string
    {
        $folder = strtolower(trim($folder));

        return in_array($folder, ['inbox', 'sent', 'drafts', 'junk', 'archive'], true) ? $folder : 'inbox';
    }

    private function normalizeStatus(string $status): string
    {
        $status = strtolower(trim($status));

        return in_array($status, ['open', 'closed', 'pending', 'replied'], true) ? $status : 'open';
    }

    private function normalizePriority(string $priority): string
    {
        $priority = strtolower(trim($priority));
        if ($priority === 'normal') {
            return 'medium';
        }

        return in_array($priority, ['low', 'medium', 'high', 'urgent'], true) ? $priority : 'medium';
    }

    private function buildPreview(string $textBody, string $htmlBody): ?string
    {
        return ReachConversationPreviewText::fromBodies($textBody, $htmlBody);
    }

    private function nullableTrimmed(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }

    /**
     * Trimmed and cut to the 255 characters a string column holds. A sender
     * can write a longer subject, name or Message-ID; storing it whole failed
     * the insert and the email never reached the inbox.
     */
    private function nullableColumnText(mixed $value): ?string
    {
        $value = $this->nullableTrimmed($value);

        return $value !== null ? rtrim(mb_substr($value, 0, 255)) : null;
    }

    /**
     * @param  array<string,mixed>  $attributes
     */
    private function createConversationRecord(array $attributes): ReachConversation
    {
        $attempts = 0;
        $currentAlias = (string) ($attributes['alias_local_part'] ?? '');

        beginning:
        try {
            return ReachConversation::query()->create($attributes);
        } catch (QueryException $e) {
            $attempts++;
            if ($attempts >= 5) {
                throw $e;
            }

            $previousAlias = $currentAlias;
            $currentAlias = $this->aliases->generateLocalPart();
            $attributes['alias_local_part'] = $currentAlias;
            $domain = strtolower(trim((string) ($attributes['inbound_domain'] ?? '')));
            $recipientEmail = (string) ($attributes['recipient_email'] ?? '');
            if ($domain !== '' && $recipientEmail === $previousAlias.'@'.$domain) {
                $attributes['recipient_email'] = $currentAlias.'@'.$domain;
            }

            goto beginning;
        }
    }
}
