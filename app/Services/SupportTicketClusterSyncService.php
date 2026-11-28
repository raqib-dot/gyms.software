<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class SupportTicketClusterSyncService
{
    public function __construct(
        private readonly ClusterSyncJobService $syncJobs,
    ) {
    }

    /**
     * Send the ticket as it now stands to the admin node. The message is left
     * out when the owner only closed or reopened the ticket.
     */
    public function syncOwnerActivityToAdmin(SupportTicket $ticket, ?SupportTicketMessage $message = null): void
    {
        if (!$ticket->isPlatformSupport()) {
            return;
        }

        if (!$this->shouldSyncOwnerActivityToAdmin()) {
            return;
        }

        $ticket->loadMissing(['gym', 'creator', 'closer']);
        $message?->loadMissing('user');

        $gym = $ticket->gym;
        if (!$gym || !is_string($gym->uuid) || $gym->uuid === '') {
            Log::warning('Skipping support ticket sync to admin: gym UUID is missing', [
                'support_ticket_id' => $ticket->id,
                'gym_id' => $ticket->gym_id,
            ]);

            return;
        }

        $payload = [
            'gym' => [
                'uuid' => (string) $gym->uuid,
                'name' => (string) $gym->name,
                'slug' => $gym->slug ?: null,
                'email' => $gym->email ?: null,
                'phone' => $gym->phone ?: null,
                'is_active' => (bool) $gym->is_active,
            ],
            'ticket' => [
                'uuid' => (string) $ticket->uuid,
                'gym_uuid' => (string) $gym->uuid,
                'created_by_uuid' => $ticket->creator?->uuid,
                'requester_user_uuid' => $ticket->requester?->uuid ?? $ticket->creator?->uuid,
                'closed_by_uuid' => $ticket->closer?->uuid,
                'scope' => (string) $ticket->scope,
                'subject' => (string) $ticket->subject,
                'status' => (string) $ticket->status,
                'priority' => (string) $ticket->priority,
                'category' => $ticket->category ?: null,
                'impact_level' => $ticket->impact_level ?: null,
                'notify_via_email' => (bool) $ticket->notify_via_email,
                'last_reply_at' => $this->normalizeDate($ticket->last_reply_at),
                'closed_at' => $this->normalizeDate($ticket->closed_at),
                'created_at' => $this->normalizeDate($ticket->created_at),
                'updated_at' => $this->normalizeDate($ticket->updated_at),
            ],
        ];

        if ($message !== null) {
            $payload['message'] = [
                'user_uuid' => $message->user?->uuid,
                'body' => (string) $message->body,
                'is_admin_reply' => $message->isStaffReply(),
                'is_staff_reply' => $message->isStaffReply(),
                'attachments' => $this->serializeAttachmentsForSync($message),
                'created_at' => $this->normalizeDate($message->created_at),
                'updated_at' => $this->normalizeDate($message->updated_at),
            ];
        }

        $syncedUsers = array_filter([
            'creator' => $this->serializeUserForSync($ticket->creator),
            'closer' => $this->serializeUserForSync($ticket->closer),
            'message_author' => $this->serializeUserForSync($message?->user),
        ], fn (mixed $value): bool => is_array($value));

        if ($syncedUsers !== []) {
            $payload['users'] = $syncedUsers;
        }

        $dispatch = $this->syncJobs->dispatchToAdminOrQueue(
            eventType: 'support_ticket_owner_activity',
            endpoint: '/api/internal/support-tickets/sync',
            payload: $payload,
            direction: 'client_to_admin',
            timeoutSeconds: 15,
        );

        if (($dispatch['success'] ?? false) && !(bool) ($dispatch['queued'] ?? false)) {
            return;
        }

        if ((bool) ($dispatch['queued'] ?? false)) {
            Log::warning('Support ticket sync to admin queued for retry', [
                'support_ticket_uuid' => $ticket->uuid,
                'job_id' => $dispatch['job_id'] ?? null,
                'message' => $dispatch['message'] ?? null,
                'target_url' => $this->resolveAdminSyncEndpointForLog(),
                'node_id' => (string) config('cluster.node_id', ''),
                'node_role' => (string) config('cluster.node_role', ''),
            ]);

            return;
        }

        Log::warning('Support ticket sync to admin failed without queue', [
            'support_ticket_uuid' => $ticket->uuid,
            'message' => (string) ($dispatch['message'] ?? 'unknown error'),
            'response_json' => is_array($dispatch['response_json'] ?? null) ? $dispatch['response_json'] : null,
            'target_url' => $this->resolveAdminSyncEndpointForLog(),
            'node_id' => (string) config('cluster.node_id', ''),
            'node_role' => (string) config('cluster.node_role', ''),
        ]);
    }

    public function syncAdminUpdateToSourceNode(SupportTicket $ticket, ?SupportTicketMessage $message = null): void
    {
        if (!$ticket->isPlatformSupport()) {
            return;
        }

        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return;
        }

        $ticket->loadMissing(['gym', 'closer', 'creator']);
        $message?->loadMissing('user');

        $sourceNode = $this->resolveSourceNode($ticket->gym);
        if (!$sourceNode) {
            return;
        }

        $payload = [
            'ticket_uuid' => (string) $ticket->uuid,
            'status' => (string) $ticket->status,
            'closed_at' => $this->normalizeDate($ticket->closed_at),
            'closed_by_uuid' => $ticket->closer?->uuid,
        ];

        // A ticket platform support opened is not on the gym's node until it
        // is sent there, so what the node needs to create it goes with every
        // update. The node only uses this when it does not have the ticket.
        $gymUuid = $ticket->gym?->uuid;
        if ($ticket->creator?->isSoftwareAdmin() && is_string($gymUuid) && $gymUuid !== '') {
            $payload['ticket'] = [
                'gym_uuid' => $gymUuid,
                // Tickets opened before the subject was capped at 180 can be
                // longer. The node takes 180, and so does the admin node when
                // the owner's reply comes back with the subject.
                'subject' => mb_substr((string) $ticket->subject, 0, 180),
                'priority' => (string) $ticket->priority,
                'category' => $ticket->category ?: null,
                'requester_name' => $ticket->requester_name ?: null,
                'requester_email' => $ticket->requester_email ?: null,
                'created_at' => $this->normalizeDate($ticket->created_at),
            ];
        }

        if ($message !== null) {
            $payload['message'] = [
                'user_uuid' => $message->user?->uuid,
                'body' => (string) $message->body,
                'is_admin_reply' => $message->isStaffReply(),
                'is_staff_reply' => $message->isStaffReply(),
                'attachments' => $this->serializeAttachmentsForSync($message),
                'created_at' => $this->normalizeDate($message->created_at),
                'updated_at' => $this->normalizeDate($message->updated_at),
            ];
        }

        $dispatch = $this->syncJobs->dispatchToNodeOrQueue(
            node: $sourceNode,
            eventType: 'support_ticket_admin_update',
            endpoint: '/api/internal/support-tickets/apply-admin-update',
            payload: $payload,
            direction: 'admin_to_client',
            timeoutSeconds: 15,
        );

        if (($dispatch['success'] ?? false) && !(bool) ($dispatch['queued'] ?? false)) {
            return;
        }

        if ((bool) ($dispatch['queued'] ?? false)) {
            Log::warning('Support ticket back-sync to source node queued for retry', [
                'support_ticket_uuid' => $ticket->uuid,
                'source_node_id' => $sourceNode->id,
                'job_id' => $dispatch['job_id'] ?? null,
                'message' => $dispatch['message'] ?? null,
            ]);

            return;
        }

        Log::warning('Support ticket back-sync to source node failed without queue', [
            'support_ticket_uuid' => $ticket->uuid,
            'source_node_id' => $sourceNode->id,
            'message' => (string) ($dispatch['message'] ?? 'unknown error'),
            'response_json' => is_array($dispatch['response_json'] ?? null) ? $dispatch['response_json'] : null,
        ]);
    }

    /**
     * True when syncAdminUpdateToSourceNode() sends this ticket's changes to
     * another node. That node tells the owner, with a link to their own copy
     * of the ticket, so the admin node must not notify them as well.
     */
    public function isHostedOnClientNode(SupportTicket $ticket): bool
    {
        if (!$ticket->isPlatformSupport()) {
            return false;
        }

        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return false;
        }

        $ticket->loadMissing('gym');

        return $this->resolveSourceNode($ticket->gym) !== null;
    }

    private function resolveSourceNode(?Gym $gym): ?ServerNode
    {
        if (!$gym || !$gym->server_node_id) {
            return null;
        }

        $node = ServerNode::find($gym->server_node_id);
        if (!$node || $node->is_admin_node) {
            return null;
        }

        return $node;
    }

    private function shouldSyncOwnerActivityToAdmin(): bool
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return true;
        }

        $nodeId = trim((string) config('cluster.node_id', ''));
        if ($nodeId === '') {
            return false;
        }

        $selfNode = ServerNode::query()->where('uuid', $nodeId)->first();
        if (!$selfNode) {
            return false;
        }

        return !$selfNode->is_admin_node;
    }

    private function normalizeDate(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        if ($value === null) {
            return null;
        }

        $stringValue = trim((string) $value);

        return $stringValue === '' ? null : $stringValue;
    }

    private function serializeUserForSync(?User $user): ?array
    {
        if (!$user || !is_string($user->uuid) || trim($user->uuid) === '') {
            return null;
        }

        return [
            'uuid' => trim((string) $user->uuid),
            'name' => $user->name,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'role' => $user->role,
            'is_active' => (bool) $user->is_active,
        ];
    }

    /**
     * What the other node needs to list a message's files: the name, the size
     * and the link to the file on this node, where it stays. The disk and path
     * are not sent. Ticket ids differ between nodes, so on the other node that
     * path could name another gym's file.
     *
     * @return array<int, array<string, mixed>>
     */
    private function serializeAttachmentsForSync(SupportTicketMessage $message): array
    {
        $files = [];

        foreach ($message->attachments ?? [] as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }

            $files[] = [
                'url' => $attachment['url'] ?? null,
                'original_name' => $attachment['original_name'] ?? $attachment['filename'] ?? null,
                'mime_type' => $attachment['mime_type'] ?? null,
                'size' => $attachment['size'] ?? null,
                'human_size' => $attachment['human_size'] ?? null,
                'uploaded_at' => $attachment['uploaded_at'] ?? null,
            ];
        }

        return $files;
    }

    private function resolveAdminSyncEndpointForLog(): ?string
    {
        $adminUuid = trim((string) config('cluster.admin_node_uuid', ''));
        if ($adminUuid === '') {
            return null;
        }

        $node = ServerNode::query()
            ->where('uuid', $adminUuid)
            ->where('is_admin_node', true)
            ->first(['url']);
        $url = trim((string) ($node?->url ?? ''));

        return $url !== '' ? rtrim($url, '/') . '/api/internal/support-tickets/sync' : null;
    }
}
