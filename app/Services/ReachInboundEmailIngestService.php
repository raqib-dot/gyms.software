<?php

namespace App\Services;

use App\Jobs\ProcessReachInboundEmailJob;
use App\Models\ReachConversationIngressEvent;

/**
 * Shared ingestion path for inbound Mailcow email: stores the raw MIME,
 * resolves the conversation route, records an ingress event and queues
 * processing. Used by both the inbound webhook and the mailbox puller,
 * so a message is handled identically no matter how it arrived.
 */
class ReachInboundEmailIngestService
{
    /**
     * Length of the ingress event's string columns.
     */
    private const MAX_COLUMN_LENGTH = 255;

    public function __construct(
        private readonly ReachConversationRouteRegistry $routes,
        private readonly ReachIncomingEmailParser $parser,
        private readonly InboundRawMimeStorageService $storage,
        private readonly EnquiryInboundMailRouter $enquiryMail,
    ) {}

    /**
     * Idempotent per provider message id: re-ingesting the same message
     * updates its existing ingress event instead of creating a duplicate.
     *
     * @param  array{provider_message_id?:string|null, mail?:array<string,mixed>|null, source_node_uuid?:string|null}  $meta
     * @return array{queued:bool, event:ReachConversationIngressEvent, message:string}
     */
    public function ingest(string $rawMime, array $meta = []): array
    {
        $parsed = $this->parser->parse($rawMime);
        $recipientEmail = $this->resolveRecipientEmail($meta, $parsed);

        $providerMessageId = trim((string) ($meta['provider_message_id'] ?? ''));
        if ($providerMessageId === '') {
            $providerMessageId = trim((string) ($parsed['message_id_header'] ?? ''));
        }
        if ($providerMessageId === '') {
            $providerMessageId = 'mailcow-'.hash('sha256', $rawMime);
        }

        // The column holds 255 characters of valid text. A longer or garbled
        // Message-ID (only a broken or hostile sender writes one) failed the
        // save after the enquiry or the stored copy was already made, so the
        // puller retried it every minute and nothing behind it got through.
        // A hash of it stays unique and is the same on every retry.
        if (mb_strlen($providerMessageId) > self::MAX_COLUMN_LENGTH || ! mb_check_encoding($providerMessageId, 'UTF-8')) {
            $providerMessageId = 'message-id-'.hash('sha256', $providerMessageId);
        }

        // The puller only deletes a message after ingest returns, so a failure
        // in between means the same mail comes round again. Without this it
        // would be posted onto the enquiry twice.
        $alreadyHandled = ReachConversationIngressEvent::query()
            ->where('provider_message_id', $providerMessageId)
            ->where('event_type', 'routed_to_enquiry')
            ->first();

        if ($alreadyHandled !== null) {
            return [
                'queued' => false,
                'event' => $alreadyHandled,
                'message' => 'Already added to an enquiry.',
            ];
        }

        // Mail that belongs to an enquiry - a reply carrying its reference, or
        // anything sent to an address we advertise for contact - goes to
        // Admin -> Enquiries, not into a Reach conversation. Checked before the
        // route is resolved, because the platform fallback route (the domain
        // catch-all) would otherwise swallow it.
        $enquiryMessage = $this->enquiryMail->handle($parsed);
        if ($enquiryMessage !== null) {
            return [
                'queued' => false,
                'event' => $this->recordEnquiryReplyEvent($providerMessageId, $recipientEmail, $enquiryMessage),
                'message' => 'Added to enquiry '.$enquiryMessage->enquiry->reference().'.',
            ];
        }

        $route = $recipientEmail ? $this->routes->resolveByRecipient($recipientEmail) : null;
        if ($route === null) {
            $route = $this->routes->resolveAdminFallbackRoute($recipientEmail);
        }

        $location = $this->storage->storeMailcowRawMime($rawMime);

        $ingressEvent = ReachConversationIngressEvent::query()->firstOrNew([
            'provider_message_id' => $providerMessageId,
        ]);

        // Addresses are copied as the sender wrote them. Bytes that are not
        // valid text would make the JSON column refuse the whole save.
        $mailMetadata = is_array($meta['mail'] ?? null) ? $meta['mail'] : [];
        if (! isset($mailMetadata['destination'])) {
            $mailMetadata['destination'] = array_values(array_map(
                static fn (array $recipient): string => mb_scrub((string) ($recipient['email'] ?? ''), 'UTF-8'),
                (array) ($parsed['ordered_recipients'] ?? []),
            ));
        }
        if (! isset($mailMetadata['source']) && is_string($parsed['from_email'] ?? null)) {
            $mailMetadata['source'] = mb_scrub($parsed['from_email'], 'UTF-8');
        }

        try {
            $ingressEvent->fill([
                'gym_id' => is_numeric($route['gym_id'] ?? null) ? (int) $route['gym_id'] : null,
                'scope' => (string) ($route['scope'] ?? 'unknown'),
                'status' => 'queued',
                'route_status' => $this->routeStatus($route),
                'inbound_mode' => $route['inbound_mode'] ?? null,
                'inbound_domain' => $route['inbound_domain'] ?? null,
                'recipient_email' => $recipientEmail,
                'bucket' => $location['bucket'],
                'object_key' => $location['object_key'],
                'source_node_uuid' => $meta['source_node_uuid'] ?? null,
                'spam_verdict' => 'PASS',
                'virus_verdict' => 'PASS',
                'mail_metadata' => $mailMetadata,
                'receipt_metadata' => [
                    'provider' => 'mailcow',
                    'received_at' => now()->toIso8601String(),
                ],
                'queued_at' => now(),
                'last_error' => null,
            ]);
            $ingressEvent->save();
        } catch (\Throwable $exception) {
            // Nothing points at the stored copy without the event, and the
            // puller keeps the email to try again, so each failed try left
            // another copy on disk. Remove this one before giving up.
            try {
                $this->storage->deleteRawMimeLocation($location['bucket'], $location['object_key']);
            } catch (\Throwable) {
                // The save error below is the one worth reporting.
            }

            throw $exception;
        }

        if ($route === null) {
            $ingressEvent->forceFill([
                'status' => 'ignored',
                'event_type' => 'inactive_route',
                'processed_at' => now(),
                'raw_deleted_at' => now(),
            ])->save();
            $this->storage->deleteRawMimeLocation($location['bucket'], $location['object_key']);

            return [
                'queued' => false,
                'event' => $ingressEvent,
                'message' => 'Inbound route is inactive.',
            ];
        }

        ProcessReachInboundEmailJob::dispatch($ingressEvent->id);

        return [
            'queued' => true,
            'event' => $ingressEvent,
            'message' => 'Queued for processing.',
        ];
    }

    /**
     * Audit trail for a reply that went to Admin -> Enquiries. The raw MIME is
     * not kept: the readable body is already on the enquiry thread.
     */
    private function recordEnquiryReplyEvent(
        string $providerMessageId,
        ?string $recipientEmail,
        \App\Models\EnquiryMessage $enquiryReply,
    ): ReachConversationIngressEvent {
        $event = ReachConversationIngressEvent::query()->firstOrNew([
            'provider_message_id' => $providerMessageId,
        ]);

        $event->fill([
            'gym_id' => null,
            'scope' => 'platform',
            'status' => 'ignored',
            'route_status' => 'active',
            'event_type' => 'routed_to_enquiry',
            'recipient_email' => $recipientEmail,
            'spam_verdict' => 'PASS',
            'virus_verdict' => 'PASS',
            'receipt_metadata' => [
                'provider' => 'mailcow',
                'received_at' => now()->toIso8601String(),
                'enquiry_id' => $enquiryReply->enquiry_id,
                'enquiry_message_id' => $enquiryReply->id,
            ],
            'queued_at' => now(),
            'processed_at' => now(),
            'raw_deleted_at' => now(),
            'last_error' => null,
        ]);
        $event->save();

        return $event;
    }

    /**
     * @param  array<string,mixed>  $meta
     * @param  array<string,mixed>  $parsed
     */
    private function resolveRecipientEmail(array $meta, array $parsed): ?string
    {
        $destination = collect((array) data_get($meta, 'mail.destination', []))
            ->map(fn ($value): string => strtolower(trim((string) $value)))
            ->first(fn (string $email): bool => $this->storableAddress($email));

        if (is_string($destination) && $destination !== '') {
            return $destination;
        }

        foreach ((array) ($parsed['ordered_recipients'] ?? []) as $recipient) {
            $email = strtolower(trim((string) ($recipient['email'] ?? '')));
            if ($this->storableAddress($email)) {
                return $email;
            }
        }

        return null;
    }

    /**
     * No real address is longer than 254 characters. A longer or garbled one
     * cannot be one of our mailboxes, and saving it failed the whole email,
     * so it is passed over for the next recipient.
     */
    private function storableAddress(string $email): bool
    {
        return $email !== ''
            && mb_check_encoding($email, 'UTF-8')
            && mb_strlen($email) <= self::MAX_COLUMN_LENGTH - 1;
    }

    /**
     * @param  array<string,mixed>|null  $route
     */
    private function routeStatus(?array $route): string
    {
        if ($route === null) {
            return 'inactive_route';
        }

        return (bool) ($route['is_fallback'] ?? false) ? 'fallback_platform' : 'active';
    }
}
