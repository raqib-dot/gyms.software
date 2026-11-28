<?php

namespace App\Jobs;

use App\Models\ReachConversation;
use App\Models\ReachConversationIngressEvent;
use App\Models\ServerNode;
use App\Services\ClusterSyncJobService;
use App\Services\EmailRecipientComplianceService;
use App\Services\InboundRawMimeStorageService;
use App\Services\ReachConversationMailboxService;
use App\Services\ReachConversationRouteRegistry;
use App\Services\ReachIncomingEmailParser;
use App\Services\ReachInboundMessageClassifier;
use App\Support\ReachInboundAttachments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;

class ProcessReachInboundEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $backoff = 60;

    public function __construct(
        public int $ingressEventId,
    ) {
        $this->onQueue('gym-emails');
    }

    public function handle(
        ReachConversationRouteRegistry $routes,
        ReachIncomingEmailParser $parser,
        ReachInboundMessageClassifier $classifier,
        ReachConversationMailboxService $mailbox,
        InboundRawMimeStorageService $storage,
        ClusterSyncJobService $clusterSyncJobs,
        EmailRecipientComplianceService $emailCompliance,
    ): void {
        $event = ReachConversationIngressEvent::query()->find($this->ingressEventId);
        if (! $event instanceof ReachConversationIngressEvent) {
            return;
        }

        $event->forceFill([
            'status' => 'processing',
            'attempts' => (int) $event->attempts + 1,
        ])->save();

        try {
            if (in_array(strtoupper((string) $event->virus_verdict), ['FAIL'], true)) {
                $event->forceFill([
                    'status' => 'ignored',
                    'route_status' => 'blocked',
                    'last_error' => null,
                    'next_attempt_at' => null,
                    'processed_at' => now(),
                ])->save();
                $this->deleteRawMime($event, $storage);

                return;
            }

            $rawMime = $storage->fetchRawMime($event);
            $parsed = $parser->parse($rawMime);
            $classification = $classifier->classify($parsed['message'], [
                'spam' => $event->spam_verdict,
                'virus' => $event->virus_verdict,
            ]);
            $suppressedRecipients = $emailCompliance->suppressRecipientsFromInboundEvent(
                parsed: $parsed,
                classification: $classification,
                providerMessageId: (string) $event->provider_message_id,
            );

            $primaryRoute = $this->resolvePrimaryRoute($routes, $parsed, $event, $suppressedRecipients);
            if ($primaryRoute === null) {
                $event->forceFill([
                    'status' => 'ignored',
                    'route_status' => 'inactive_route',
                    'event_type' => 'inactive_route',
                    'last_error' => null,
                    'next_attempt_at' => null,
                    'processed_at' => now(),
                ])->save();
                $this->deleteRawMime($event, $storage);

                return;
            }

            $this->logDroppedAttachments($parsed, $event);

            if (($primaryRoute['scope'] ?? null) === ReachConversationMailboxService::SCOPE_GYM
                && is_numeric($primaryRoute['server_node_id'] ?? null)
                && (int) $primaryRoute['server_node_id'] > 0
                && (string) config('cluster.node_role', 'admin') === 'admin') {
                $this->syncToClientNode($clusterSyncJobs, $primaryRoute, $parsed, $classification, $event, $suppressedRecipients);
                $event->forceFill([
                    'status' => 'processed',
                    'route_status' => 'remote_synced',
                    'event_type' => $classification['event_type'] ?? null,
                    'last_error' => null,
                    'next_attempt_at' => null,
                    'processed_at' => now(),
                ])->save();
                $this->deleteRawMime($event, $storage);

                return;
            }

            $persistedConversation = $this->persistLocally($mailbox, $primaryRoute, $parsed, $classification, $event, $suppressedRecipients);

            $event->forceFill([
                'gym_id' => is_numeric($primaryRoute['gym_id'] ?? null) ? (int) $primaryRoute['gym_id'] : null,
                'scope' => (string) ($primaryRoute['scope'] ?? ReachConversationMailboxService::SCOPE_GYM),
                'status' => 'processed',
                'route_status' => $this->routeStatus($primaryRoute),
                'event_type' => $classification['event_type'] ?? null,
                'inbound_mode' => $primaryRoute['inbound_mode'] ?? null,
                'inbound_domain' => $primaryRoute['inbound_domain'] ?? null,
                'matched_conversation_uuid' => $persistedConversation?->uuid,
                'last_error' => null,
                'next_attempt_at' => null,
                'processed_at' => now(),
            ])->save();
            $this->deleteRawMime($event, $storage);
        } catch (\Throwable $e) {
            $event->forceFill([
                'status' => 'failed',
                'last_error' => mb_substr($e->getMessage(), 0, 2000),
                'next_attempt_at' => now()->addSeconds($this->backoff),
            ])->save();

            throw $e;
        }
    }

    /**
     * @param  array<string,mixed>  $route
     * @param  array<string,mixed>  $parsed
     * @param  array<string,mixed>  $classification
     */
    private function persistLocally(
        ReachConversationMailboxService $mailbox,
        array $route,
        array $parsed,
        array $classification,
        ReachConversationIngressEvent $event,
        array $suppressedRecipients = [],
    ): ?ReachConversation {
        $matchedConversation = $mailbox->resolveConversationForInbound(
            scope: (string) ($route['scope'] ?? ReachConversationMailboxService::SCOPE_GYM),
            gymId: is_numeric($route['gym_id'] ?? null) ? (int) $route['gym_id'] : null,
            recipientEmail: $this->resolvePrimaryRecipientEmail($parsed, $event),
            inReplyToHeader: $this->nullableString($parsed['in_reply_to_header'] ?? null),
            referencesHeader: $this->nullableString($parsed['references_header'] ?? null),
        );

        $conversation = $mailbox->persistInboundPayload([
            'scope' => (string) ($route['scope'] ?? ReachConversationMailboxService::SCOPE_GYM),
            'gym_id' => $route['gym_id'] ?? null,
            'matched_conversation_uuid' => $matchedConversation?->uuid,
            'inbound_mode' => $route['inbound_mode'] ?? null,
            'inbound_domain' => $route['inbound_domain'] ?? null,
            'recipient_email' => $this->resolvePrimaryRecipientEmail($parsed, $event),
            'from_email' => $parsed['from_email'] ?? null,
            'from_name' => $parsed['from_name'] ?? null,
            'subject' => $parsed['subject'] ?? null,
            'folder' => $classification['folder'] ?? 'inbox',
            'category' => $classification['category'] ?? null,
            'to_addresses' => $parsed['to'] ?? [],
            'cc_addresses' => $parsed['cc'] ?? [],
            'bcc_addresses' => $parsed['bcc'] ?? [],
            'reply_to_addresses' => $parsed['reply_to'] ?? [],
            'text_body' => $parsed['text_body'] ?? '',
            'html_body' => $parsed['html_body'] ?? '',
            'provider_message_id' => $event->provider_message_id,
            'message_id_header' => $parsed['message_id_header'] ?? null,
            'in_reply_to_header' => $parsed['in_reply_to_header'] ?? null,
            'references_header' => $parsed['references_header'] ?? null,
            'kind' => $classification['kind'] ?? 'message',
            'event_type' => $classification['event_type'] ?? null,
            'attachments' => $parsed['attachments'] ?? [],
            'occurred_at' => now(),
            'metadata' => [
                'provider_mail' => $event->mail_metadata,
                'provider_receipt' => $event->receipt_metadata,
                'auto_submitted' => $parsed['auto_submitted'] ?? null,
                'return_path' => $parsed['return_path'] ?? null,
                'suppressed_recipients' => $suppressedRecipients,
                'dropped_attachments' => $parsed['dropped_attachments'] ?? [],
            ],
        ]);

        $this->recordMultiRecipientConflict($mailbox, $route, $parsed, $event, $conversation);

        return $conversation;
    }

    /**
     * @param  array<string,mixed>  $route
     * @param  array<string,mixed>  $parsed
     * @param  array<string,mixed>  $classification
     */
    private function syncToClientNode(
        ClusterSyncJobService $clusterSyncJobs,
        array $route,
        array $parsed,
        array $classification,
        ReachConversationIngressEvent $event,
        array $suppressedRecipients = [],
    ): void {
        $node = ServerNode::query()->find((int) $route['server_node_id']);
        if (! $node instanceof ServerNode) {
            throw new \RuntimeException('Client node for inbound conversation sync could not be found.');
        }

        $payload = [
            'provider_message_id' => (string) $event->provider_message_id,
            'gym_uuid' => (string) ($route['gym_uuid'] ?? ''),
            'scope' => (string) ($route['scope'] ?? ReachConversationMailboxService::SCOPE_GYM),
            'inbound_mode' => $route['inbound_mode'] ?? null,
            'inbound_domain' => $route['inbound_domain'] ?? null,
            'recipient_email' => $this->resolvePrimaryRecipientEmail($parsed, $event),
            'from_email' => $parsed['from_email'] ?? null,
            // The client node refuses a name or subject over 255 characters
            // and cannot store a longer Message-ID, so they are cut here.
            'from_name' => $this->cutToColumn($parsed['from_name'] ?? null),
            'subject' => $this->cutToColumn($parsed['subject'] ?? null),
            'folder' => $classification['folder'] ?? 'inbox',
            'category' => $classification['category'] ?? null,
            'to_addresses' => $parsed['to'] ?? [],
            'cc_addresses' => $parsed['cc'] ?? [],
            'bcc_addresses' => $parsed['bcc'] ?? [],
            'reply_to_addresses' => $parsed['reply_to'] ?? [],
            'text_body' => $parsed['text_body'] ?? '',
            'html_body' => $parsed['html_body'] ?? '',
            'message_id_header' => $this->cutToColumn($parsed['message_id_header'] ?? null),
            'in_reply_to_header' => $parsed['in_reply_to_header'] ?? null,
            'references_header' => $parsed['references_header'] ?? null,
            'kind' => $classification['kind'] ?? 'message',
            'event_type' => $classification['event_type'] ?? null,
            'attachments' => $parsed['attachments'] ?? [],
            'metadata' => [
                'provider_mail' => $event->mail_metadata,
                'provider_receipt' => $event->receipt_metadata,
                'auto_submitted' => $parsed['auto_submitted'] ?? null,
                'return_path' => $parsed['return_path'] ?? null,
                'suppressed_recipients' => $suppressedRecipients,
                'dropped_attachments' => $parsed['dropped_attachments'] ?? [],
            ],
        ];

        $dispatch = $this->dispatchInboundSync($clusterSyncJobs, $node, $event, $payload);

        // Last try with the files: send the message on without them, so the
        // text is not lost to a long node outage. The files are listed in its
        // metadata as not synced.
        if (($dispatch['success'] ?? false) !== true
            && $payload['attachments'] !== []
            && $this->attempts() >= $this->tries) {
            $dispatch = $this->dispatchInboundSync($clusterSyncJobs, $node, $event, $this->withoutAttachments($payload));
        }

        if (($dispatch['success'] ?? false) !== true || (bool) ($dispatch['queued'] ?? false)) {
            throw new \RuntimeException((string) ($dispatch['message'] ?? 'Client conversation sync failed.'));
        }
    }

    /**
     * A failed sync is queued in cluster_sync_jobs and retried from there,
     * with its whole payload stored as JSON. A message with files is never
     * queued: its files can be 20 MB once base64-encoded, a row is written
     * again on every retry of this job, and a row that size can pass the
     * database's packet limit. This job retries it instead, from the raw MIME
     * still on disk, and only a copy without the file contents is recorded.
     *
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    private function dispatchInboundSync(
        ClusterSyncJobService $clusterSyncJobs,
        ServerNode $node,
        ReachConversationIngressEvent $event,
        array $payload,
    ): array {
        $carriesFiles = ($payload['attachments'] ?? []) !== [];

        return $clusterSyncJobs->dispatchToNodeOrQueue(
            node: $node,
            eventType: 'reach_conversation_inbound_sync',
            endpoint: '/api/internal/reach/conversations/inbound-sync',
            payload: $payload,
            direction: 'admin_to_client',
            timeoutSeconds: 20,
            // idempotency_key is a uuid column. The old 'reach-inbound-<id>'
            // string never fit, so no failed sync was ever queued or recorded.
            idempotencyKey: Uuid::uuid5(Uuid::NAMESPACE_URL, 'reach-inbound:'.$event->provider_message_id)->toString(),
            queueOnFailure: ! $carriesFiles,
            auditPayload: $carriesFiles ? $this->withoutAttachments($payload) : null,
            persistDelivered: false,
        );
    }

    /**
     * The payload with its files moved into metadata.dropped_attachments.
     *
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    private function withoutAttachments(array $payload): array
    {
        foreach ((array) ($payload['attachments'] ?? []) as $attachment) {
            $payload['metadata']['dropped_attachments'][] = [
                'filename' => (string) ($attachment['filename'] ?? ''),
                'mime_type' => (string) ($attachment['mime_type'] ?? ''),
                'size' => (int) ($attachment['size'] ?? 0),
                'reason' => ReachInboundAttachments::REASON_NOT_SYNCED,
            ];
        }

        $payload['attachments'] = [];

        return $payload;
    }

    /**
     * @param  array<string,mixed>  $parsed
     */
    private function logDroppedAttachments(array $parsed, ReachConversationIngressEvent $event): void
    {
        foreach ((array) ($parsed['dropped_attachments'] ?? []) as $dropped) {
            Log::warning('Inbound email attachment dropped.', (array) $dropped + [
                'ingress_event_id' => $event->id,
                'provider_message_id' => $event->provider_message_id,
            ]);
        }
    }

    private function deleteRawMime(ReachConversationIngressEvent $event, InboundRawMimeStorageService $storage): void
    {
        $storage->deleteRawMime($event);
        $event->forceFill([
            'raw_deleted_at' => now(),
        ])->save();
    }

    /**
     * @param  array<string,mixed>  $parsed
     * @return array<string,mixed>|null
     */
    private function resolvePrimaryRoute(
        ReachConversationRouteRegistry $routes,
        array $parsed,
        ReachConversationIngressEvent $event,
        array $suppressedRecipients = [],
    ): ?array {
        foreach ($suppressedRecipients as $suppressedRecipient) {
            $route = $routes->resolveBySuppressedRecipient((string) $suppressedRecipient);
            if ($route !== null) {
                return $route;
            }
        }

        foreach ((array) ($parsed['ordered_recipients'] ?? []) as $recipient) {
            $email = strtolower(trim((string) ($recipient['email'] ?? '')));
            if ($email === '') {
                continue;
            }

            $route = $routes->resolveByRecipient($email);
            if ($route !== null) {
                return $route;
            }
        }

        $recipient = strtolower(trim((string) ($event->recipient_email ?? '')));

        $route = $recipient !== '' ? $routes->resolveByRecipient($recipient) : null;

        return $route ?? $routes->resolveAdminFallbackRoute($this->resolvePrimaryRecipientEmail($parsed, $event));
    }

    /**
     * @param  array<string,mixed>  $parsed
     */
    private function resolvePrimaryRecipientEmail(array $parsed, ReachConversationIngressEvent $event): ?string
    {
        foreach ((array) ($parsed['ordered_recipients'] ?? []) as $recipient) {
            $email = strtolower(trim((string) ($recipient['email'] ?? '')));
            if ($email !== '') {
                return $email;
            }
        }

        return $this->nullableString($event->recipient_email);
    }

    /**
     * @param  array<string,mixed>  $route
     * @param  array<string,mixed>  $parsed
     */
    private function recordMultiRecipientConflict(
        ReachConversationMailboxService $mailbox,
        array $route,
        array $parsed,
        ReachConversationIngressEvent $event,
        ?ReachConversation $primaryConversation,
    ): void {
        if (! $primaryConversation instanceof ReachConversation) {
            return;
        }

        $matched = [];
        foreach ((array) ($parsed['ordered_recipients'] ?? []) as $recipient) {
            $email = strtolower(trim((string) ($recipient['email'] ?? '')));
            if ($email === '') {
                continue;
            }

            $conversation = $mailbox->resolveConversationForInbound(
                scope: (string) ($route['scope'] ?? ReachConversationMailboxService::SCOPE_GYM),
                gymId: is_numeric($route['gym_id'] ?? null) ? (int) $route['gym_id'] : null,
                recipientEmail: $email,
                inReplyToHeader: null,
                referencesHeader: null,
            );

            if ($conversation instanceof ReachConversation) {
                $matched[$conversation->uuid][] = $email;
            }
        }

        if (count($matched) <= 1) {
            return;
        }

        $otherAliases = [];
        foreach ($matched as $conversationUuid => $emails) {
            if ($conversationUuid === $primaryConversation->uuid) {
                continue;
            }

            $otherAliases = array_merge($otherAliases, $emails);
        }

        $mailbox->persistInboundPayload([
            'scope' => (string) ($route['scope'] ?? ReachConversationMailboxService::SCOPE_GYM),
            'gym_id' => $route['gym_id'] ?? null,
            'matched_conversation_uuid' => $primaryConversation->uuid,
            'inbound_mode' => $route['inbound_mode'] ?? null,
            'inbound_domain' => $route['inbound_domain'] ?? null,
            'recipient_email' => $this->resolvePrimaryRecipientEmail($parsed, $event),
            'from_email' => $parsed['from_email'] ?? null,
            'from_name' => $parsed['from_name'] ?? null,
            'subject' => $parsed['subject'] ?? null,
            'to_addresses' => $parsed['to'] ?? [],
            'cc_addresses' => $parsed['cc'] ?? [],
            'bcc_addresses' => $parsed['bcc'] ?? [],
            'reply_to_addresses' => $parsed['reply_to'] ?? [],
            'text_body' => '',
            'html_body' => '',
            'provider_message_id' => (string) $event->provider_message_id.'-multi-conflict',
            'kind' => 'event',
            'event_type' => 'multi_recipient_conflict',
            'attachments' => [],
            'metadata' => [
                'other_matched_aliases' => array_values(array_unique($otherAliases)),
            ],
        ]);
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }

    private function cutToColumn(mixed $value): ?string
    {
        return $value === null ? null : rtrim(mb_substr((string) $value, 0, 255));
    }

    /**
     * @param  array<string,mixed>  $route
     */
    private function routeStatus(array $route): string
    {
        return (bool) ($route['is_fallback'] ?? false) ? 'fallback_platform' : 'active';
    }
}
