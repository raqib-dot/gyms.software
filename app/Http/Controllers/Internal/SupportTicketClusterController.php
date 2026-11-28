<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Notifications\SupportTicketOwnerMessageNotification;
use App\Notifications\SupportTicketRepliedNotification;
use App\Notifications\SupportTicketStatusChangedNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SupportTicketClusterController extends Controller
{
    private static ?bool $supportTicketsHasNotifyViaEmail = null;

    public function syncFromClient(Request $request): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Support ticket sync is only accepted by the admin node.',
            ], 403);
        }

        $validated = $request->validate([
            'gym' => 'required|array',
            'gym.uuid' => 'required|string',
            'gym.name' => 'required|string|max:255',
            'gym.slug' => 'nullable|string|max:255',
            'gym.email' => 'nullable|string|max:255',
            'gym.phone' => 'nullable|string|max:50',
            'gym.is_active' => 'nullable|boolean',

            'ticket' => 'required|array',
            'ticket.uuid' => 'required|string',
            'ticket.gym_uuid' => 'required|string',
            'ticket.created_by_uuid' => 'nullable|string',
            'ticket.requester_user_uuid' => 'nullable|string',
            'ticket.closed_by_uuid' => 'nullable|string',
            'ticket.scope' => 'nullable|string|in:' . implode(',', SupportTicket::SCOPES),
            'ticket.subject' => 'required|string|max:180',
            'ticket.status' => 'required|string|in:' . implode(',', SupportTicket::STATUSES),
            'ticket.priority' => 'required|string|in:' . implode(',', SupportTicket::PRIORITIES),
            'ticket.category' => 'nullable|string|max:255',
            'ticket.impact_level' => 'nullable|string|max:255',
            'ticket.notify_via_email' => 'nullable|boolean',
            'ticket.last_reply_at' => 'nullable|date',
            'ticket.closed_at' => 'nullable|date',
            'ticket.created_at' => 'nullable|date',
            'ticket.updated_at' => 'nullable|date',

            // Left out when the owner only closed or reopened the ticket.
            'message' => 'nullable|array',
            'message.user_uuid' => 'nullable|string',
            'message.body' => 'required_with:message|string|max:5000',
            'message.is_admin_reply' => 'required_with:message|boolean',
            'message.is_staff_reply' => 'nullable|boolean',
            'message.attachments' => 'nullable|array',
            'message.created_at' => 'required_with:message|date',
            'message.updated_at' => 'nullable|date',

            'users' => 'nullable|array',
            'users.creator' => 'nullable|array',
            'users.creator.uuid' => 'required_with:users.creator|string',
            'users.creator.name' => 'nullable|string|max:255',
            'users.creator.first_name' => 'nullable|string|max:255',
            'users.creator.last_name' => 'nullable|string|max:255',
            'users.creator.email' => 'nullable|string|max:255',
            'users.creator.role' => 'nullable|string|in:software_admin,gym_owner,gym_trainer,member',
            'users.creator.is_active' => 'nullable|boolean',

            'users.closer' => 'nullable|array',
            'users.closer.uuid' => 'required_with:users.closer|string',
            'users.closer.name' => 'nullable|string|max:255',
            'users.closer.first_name' => 'nullable|string|max:255',
            'users.closer.last_name' => 'nullable|string|max:255',
            'users.closer.email' => 'nullable|string|max:255',
            'users.closer.role' => 'nullable|string|in:software_admin,gym_owner,gym_trainer,member',
            'users.closer.is_active' => 'nullable|boolean',

            'users.message_author' => 'nullable|array',
            'users.message_author.uuid' => 'required_with:users.message_author|string',
            'users.message_author.name' => 'nullable|string|max:255',
            'users.message_author.first_name' => 'nullable|string|max:255',
            'users.message_author.last_name' => 'nullable|string|max:255',
            'users.message_author.email' => 'nullable|string|max:255',
            'users.message_author.role' => 'nullable|string|in:software_admin,gym_owner,gym_trainer,member',
            'users.message_author.is_active' => 'nullable|boolean',
        ]);

        $messagePayload = !empty($validated['message']) && is_array($validated['message']) ? $validated['message'] : null;

        // A status change says nothing about what the ticket is for. If the
        // ticket has not reached the admin yet, refuse it so the node sends it
        // again after the message that opens the ticket.
        if ($messagePayload === null
            && !SupportTicket::query()->where('uuid', (string) $validated['ticket']['uuid'])->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Support ticket not found on the admin node.',
            ], 404);
        }

        try {
            /** @var \App\Models\ServerNode|null $callerNode */
            $callerNode = app()->has('cluster_caller') ? app('cluster_caller') : null;

            $gymPayload = $validated['gym'];
            $gym = Gym::query()->withTrashed()->where('uuid', (string) $gymPayload['uuid'])->first();
            // Whether the caller may also write the people on this ticket onto
            // the admin as new accounts. Only the gym's own node may do that.
            $callerMayWriteGym = true;

            if (!$gym) {
                $requestedSlug = array_key_exists('slug', $gymPayload) ? $gymPayload['slug'] : null;
                $slug = $this->resolveIncomingGymSlug($requestedSlug);
                if ($slug !== null) {
                    $slugTaken = Gym::withTrashed()
                        ->where('slug', $slug)
                        ->exists();

                    if ($slugTaken) {
                        $slug = null;
                    }
                }

                $gym = Gym::query()->create([
                    'uuid' => (string) $gymPayload['uuid'],
                    'name' => (string) $gymPayload['name'],
                    'slug' => $slug,
                    'email' => $gymPayload['email'] ?? null,
                    'phone' => $gymPayload['phone'] ?? null,
                    'subscription_status' => 'trial',
                    'is_active' => array_key_exists('is_active', $gymPayload) ? (bool) $gymPayload['is_active'] : true,
                    'server_node_id' => $callerNode?->id,
                ]);
            } elseif (!$this->callerHostsGym($gym, $callerNode)) {
                // Which node hosts a gym is decided on the admin (provisioning
                // and a move's cutover), never by a support ticket. A reply
                // queued on the old node before a move reaches the admin after
                // the cutover, and an owner can still reach the copy a move left
                // behind. Taking the gym's record from either would tell the old
                // node to bill the gym again and the new one to stop. So the
                // gym row, and who may sign in to it, stay as they are. The
                // owner's message is still recorded, and the reply is a success
                // so the old node does not keep retrying it.
                $callerMayWriteGym = false;
                Log::warning('Support ticket sync from a node that does not host the gym: gym record left unchanged.', [
                    'gym_uuid' => $gym->uuid,
                    'caller_node_id' => $callerNode?->id,
                    'server_node_id' => $gym->server_node_id,
                    'pending_server_node_id' => $gym->pending_server_node_id,
                    'ticket_uuid' => data_get($validated, 'ticket.uuid'),
                ]);
            } else {
                if ($gym->trashed()) {
                    $gym->restore();
                }

                Gym::withoutEvents(function () use ($gym, $gymPayload): void {
                    $gym->fill([
                        'name' => (string) $gymPayload['name'],
                        'email' => $gymPayload['email'] ?? $gym->email,
                        'phone' => $gymPayload['phone'] ?? $gym->phone,
                        'is_active' => array_key_exists('is_active', $gymPayload) ? (bool) $gymPayload['is_active'] : $gym->is_active,
                    ]);

                    if (array_key_exists('slug', $gymPayload) && is_string($gymPayload['slug']) && $gymPayload['slug'] !== '') {
                        $incomingSlug = $this->resolveIncomingGymSlug($gymPayload['slug']);
                        if ($incomingSlug !== null) {
                            $slugTaken = Gym::withTrashed()
                                ->where('slug', $incomingSlug)
                                ->where('id', '!=', $gym->id)
                                ->exists();

                            if (!$slugTaken) {
                                $gym->slug = $incomingSlug;
                            }
                        }
                    }

                    $gym->save();
                });
            }

            $ticketPayload = $validated['ticket'];
            $userPayloads = is_array($validated['users'] ?? null) ? $validated['users'] : [];
            $ticket = SupportTicket::query()->where('uuid', (string) $ticketPayload['uuid'])->first();
            $ticketWasCreated = false;

            if (!$ticket) {
                $ticket = new SupportTicket();
                $ticket->uuid = (string) $ticketPayload['uuid'];
                $ticketWasCreated = true;
            }

            if (!$callerMayWriteGym && !$ticketWasCreated) {
                // A node that does not host the gym only adds its message to a
                // ticket the admin already has. Its copy of the ticket can be
                // older than the admin's: a reply queued before a move would
                // otherwise reopen a ticket the admin has since closed, or put
                // back an old subject or priority.
                $this->moveLastReplyForward($ticket, $this->parseDate($ticketPayload['last_reply_at'] ?? null));
            } else {
                $ticket->gym_id = (int) $gym->id;
                $ticket->created_by = $this->resolveUserId(
                    $ticketPayload['created_by_uuid'] ?? null,
                    $callerMayWriteGym ? ($userPayloads['creator'] ?? null) : null,
                    $callerMayWriteGym ? (int) $gym->id : null,
                    'gym_owner',
                );
                $ticket->requester_user_id = $this->resolveUserId(
                    $ticketPayload['requester_user_uuid'] ?? ($ticketPayload['created_by_uuid'] ?? null),
                    $callerMayWriteGym ? ($userPayloads['creator'] ?? null) : null,
                    $callerMayWriteGym ? (int) $gym->id : null,
                    'gym_owner',
                );
                $ticket->scope = (string) ($ticketPayload['scope'] ?? SupportTicket::SCOPE_PLATFORM_SUPPORT);
                $ticket->closed_by = $this->resolveUserId(
                    $ticketPayload['closed_by_uuid'] ?? null,
                    $callerMayWriteGym ? ($userPayloads['closer'] ?? null) : null,
                    $callerMayWriteGym ? (int) $gym->id : null,
                    'gym_owner',
                );
                $ticket->subject = (string) $ticketPayload['subject'];
                $ticket->status = (string) $ticketPayload['status'];
                $ticket->priority = (string) $ticketPayload['priority'];
                // A node on older code sends neither; the values here then stay.
                if (!empty($ticketPayload['category'])) {
                    $ticket->category = (string) $ticketPayload['category'];
                }
                if (!empty($ticketPayload['impact_level'])) {
                    $ticket->impact_level = (string) $ticketPayload['impact_level'];
                }
                if ($this->supportTicketsHasNotifyViaEmailColumn()) {
                    $ticket->notify_via_email = array_key_exists('notify_via_email', $ticketPayload)
                        ? (bool) $ticketPayload['notify_via_email']
                        : true;
                }
                $ticket->last_reply_at = $this->parseDate($ticketPayload['last_reply_at'] ?? null);
                $ticket->closed_at = $this->parseDate($ticketPayload['closed_at'] ?? null);
                $ticket->save();

                $ticketCreatedAt = $this->parseDate($ticketPayload['created_at'] ?? null);
                $ticketUpdatedAt = $this->parseDate($ticketPayload['updated_at'] ?? null);

                if ($ticketWasCreated && $ticketCreatedAt !== null) {
                    $ticket->timestamps = false;
                    $ticket->created_at = $ticketCreatedAt;
                    $ticket->updated_at = $ticketUpdatedAt ?? $ticketCreatedAt;
                    $ticket->save();
                    $ticket->timestamps = true;
                } elseif ($ticketUpdatedAt !== null) {
                    $ticket->timestamps = false;
                    $ticket->updated_at = $ticketUpdatedAt;
                    $ticket->save();
                    $ticket->timestamps = true;
                }
            }

            if ($messagePayload === null) {
                return response()->json([
                    'success' => true,
                    'ticket_id' => $ticket->id,
                    'message_id' => null,
                    'message_created' => false,
                ]);
            }

            $messageCreatedAt = $this->parseDate($messagePayload['created_at']);
            $messageUpdatedAt = $this->parseDate($messagePayload['updated_at'] ?? null);

            $existingMessageQuery = SupportTicketMessage::query()
                ->where('support_ticket_id', $ticket->id)
                ->where(
                    SupportTicketMessage::replyFlagColumn(),
                    (bool) ($messagePayload['is_staff_reply'] ?? $messagePayload['is_admin_reply'])
                )
                ->where('body', (string) $messagePayload['body']);

            if ($messageCreatedAt !== null) {
                $existingMessageQuery->whereIn('created_at', $this->storedMessageTimes($messagePayload['created_at'], $messageCreatedAt));
            }

            $message = $existingMessageQuery->first();
            $messageWasCreated = false;

            if (!$message) {
                $message = $ticket->messages()->create([
                    'user_id' => $this->resolveUserId(
                        $messagePayload['user_uuid'] ?? null,
                        $callerMayWriteGym ? ($userPayloads['message_author'] ?? null) : null,
                        $callerMayWriteGym ? (int) $gym->id : null,
                        'gym_owner',
                    ),
                    'body' => (string) $messagePayload['body'],
                    'is_staff_reply' => (bool) ($messagePayload['is_staff_reply'] ?? $messagePayload['is_admin_reply']),
                    'attachments' => $this->incomingAttachments($messagePayload['attachments'] ?? null),
                ]);
                $messageWasCreated = true;

                if ($messageCreatedAt !== null) {
                    $message->timestamps = false;
                    $message->created_at = $messageCreatedAt;
                    $message->updated_at = $messageUpdatedAt ?? $messageCreatedAt;
                    $message->save();
                    $message->timestamps = true;
                }
            }

            if ($messageWasCreated && !$message->isStaffReply()) {
                $softwareAdmins = User::query()
                    ->withoutGlobalScope('gym')
                    ->where('role', 'software_admin')
                    ->get();

                foreach ($softwareAdmins as $softwareAdmin) {
                    $softwareAdmin->notify(new SupportTicketOwnerMessageNotification(
                        $ticket,
                        (string) $message->body,
                        $ticketWasCreated,
                    ));
                }
            }

            return response()->json([
                'success' => true,
                'ticket_id' => $ticket->id,
                'message_id' => $message->id,
                'message_created' => $messageWasCreated,
            ]);
        } catch (\Throwable $e) {
            Log::error('Support ticket syncFromClient failed on admin node.', [
                'message' => $e->getMessage(),
                'exception' => get_class($e),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'caller_node_id' => app()->has('cluster_caller_node_id') ? app('cluster_caller_node_id') : null,
                'payload_ticket_uuid' => data_get($validated, 'ticket.uuid'),
                'payload_gym_uuid' => data_get($validated, 'gym.uuid'),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Support ticket sync failed on admin node: ' . mb_substr($e->getMessage(), 0, 300),
            ], 500);
        }
    }

    public function applyAdminUpdate(Request $request): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Admin updates should be applied on client nodes only.',
            ], 403);
        }

        $validated = $request->validate([
            'ticket_uuid' => 'required|string',
            'status' => 'required|string|in:' . implode(',', SupportTicket::STATUSES),
            'closed_at' => 'nullable|date',
            'closed_by_uuid' => 'nullable|string',

            // Sent with a ticket platform support opened, which this node
            // does not have until the first update for it arrives.
            'ticket' => 'nullable|array',
            'ticket.gym_uuid' => 'required_with:ticket|string',
            'ticket.subject' => 'required_with:ticket|string|max:180',
            'ticket.priority' => 'required_with:ticket|string|in:' . implode(',', SupportTicket::PRIORITIES),
            'ticket.category' => 'nullable|string|max:255',
            'ticket.requester_name' => 'nullable|string|max:255',
            'ticket.requester_email' => 'nullable|string|max:255',
            'ticket.created_at' => 'nullable|date',

            'message' => 'nullable|array',
            'message.user_uuid' => 'nullable|string',
            'message.body' => 'required_with:message|string|max:5000',
            'message.is_admin_reply' => 'required_with:message|boolean',
            'message.is_staff_reply' => 'nullable|boolean',
            'message.attachments' => 'nullable|array',
            'message.created_at' => 'required_with:message|date',
            'message.updated_at' => 'nullable|date',
        ]);

        $ticket = SupportTicket::query()->where('uuid', (string) $validated['ticket_uuid'])->first();
        if (!$ticket && is_array($validated['ticket'] ?? null)) {
            $ticket = $this->createTicketOpenedByPlatformSupport(
                (string) $validated['ticket_uuid'],
                $validated['ticket'],
                (string) $validated['status'],
            );
        }
        if (!$ticket) {
            return response()->json([
                'success' => false,
                'message' => 'Support ticket not found on this node.',
            ], 404);
        }

        $previousStatus = SupportTicket::normalizeStatus($ticket->status);

        $ticket->status = (string) $validated['status'];
        $ticket->closed_at = $this->parseDate($validated['closed_at'] ?? null);
        $ticket->closed_by = $this->resolveUserId($validated['closed_by_uuid'] ?? null);
        $ticket->save();

        $newStatus = SupportTicket::normalizeStatus($ticket->status);
        $closedChanged = $previousStatus !== $newStatus
            && ($previousStatus === SupportTicket::STATUS_CLOSED || $newStatus === SupportTicket::STATUS_CLOSED);

        if ($closedChanged && ($ticket->requester ?? $ticket->creator)) {
            ($ticket->requester ?? $ticket->creator)->notify(
                new SupportTicketStatusChangedNotification($ticket, $newStatus),
            );
        }

        $messageWasCreated = false;
        $message = null;

        if (isset($validated['message']) && is_array($validated['message'])) {
            $messagePayload = $validated['message'];
            $messageCreatedAt = $this->parseDate($messagePayload['created_at'] ?? null);
            $messageUpdatedAt = $this->parseDate($messagePayload['updated_at'] ?? null);

            $existingMessageQuery = SupportTicketMessage::query()
                ->where('support_ticket_id', $ticket->id)
                ->where(
                    SupportTicketMessage::replyFlagColumn(),
                    (bool) ($messagePayload['is_staff_reply'] ?? $messagePayload['is_admin_reply'])
                )
                ->where('body', (string) $messagePayload['body']);

            if ($messageCreatedAt !== null) {
                $existingMessageQuery->whereIn('created_at', $this->storedMessageTimes($messagePayload['created_at'], $messageCreatedAt));
            }

            $message = $existingMessageQuery->first();

            if (!$message) {
                $message = $ticket->messages()->create([
                    'user_id' => $this->resolveUserId($messagePayload['user_uuid'] ?? null),
                    'body' => (string) $messagePayload['body'],
                    'is_staff_reply' => (bool) ($messagePayload['is_staff_reply'] ?? $messagePayload['is_admin_reply']),
                    'attachments' => $this->incomingAttachments($messagePayload['attachments'] ?? null),
                ]);
                $messageWasCreated = true;

                if ($messageCreatedAt !== null) {
                    $message->timestamps = false;
                    $message->created_at = $messageCreatedAt;
                    $message->updated_at = $messageUpdatedAt ?? $messageCreatedAt;
                    $message->save();
                    $message->timestamps = true;
                }
            }
        }

        if ($messageWasCreated && $message !== null && $message->isStaffReply() && ($ticket->requester ?? $ticket->creator)) {
            ($ticket->requester ?? $ticket->creator)->notify(new SupportTicketRepliedNotification($ticket, $message));
        }

        return response()->json([
            'success' => true,
            'ticket_id' => $ticket->id,
            'message_created' => $messageWasCreated,
        ]);
    }

    /**
     * A ticket platform support opened for a gym on this node. It is given to
     * one of the gym's owners here (the one whose email the admin typed,
     * otherwise the first), because an owner only sees and answers tickets
     * they are the requester of. Null when this node has no such gym or the
     * gym has no owner account.
     */
    private function createTicketOpenedByPlatformSupport(string $uuid, array $payload, string $status): ?SupportTicket
    {
        $gym = Gym::query()->where('uuid', (string) $payload['gym_uuid'])->first();
        if (!$gym) {
            return null;
        }

        $owners = User::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gym->id)
            ->where('role', 'gym_owner')
            ->orderBy('id')
            ->get();

        $email = $this->normalizeClusterString($payload['requester_email'] ?? null);
        $owner = $owners->first(fn (User $user): bool => $email !== null && strcasecmp((string) $user->email, $email) === 0)
            ?? $owners->first();
        if (!$owner) {
            return null;
        }

        $ticket = new SupportTicket();
        $ticket->uuid = $uuid;
        $ticket->gym_id = (int) $gym->id;
        $ticket->created_by = $owner->id;
        $ticket->requester_user_id = $owner->id;
        $ticket->requester_name = $this->normalizeClusterString($payload['requester_name'] ?? null);
        $ticket->requester_email = $email;
        $ticket->scope = SupportTicket::SCOPE_PLATFORM_SUPPORT;
        $ticket->subject = (string) $payload['subject'];
        $ticket->status = $status;
        $ticket->priority = (string) $payload['priority'];
        if (!empty($payload['category'])) {
            $ticket->category = (string) $payload['category'];
        }
        $ticket->save();

        $createdAt = $this->parseDate($payload['created_at'] ?? null);
        if ($createdAt !== null) {
            $ticket->timestamps = false;
            $ticket->created_at = $createdAt;
            $ticket->updated_at = $createdAt;
            $ticket->save();
            $ticket->timestamps = true;
        }

        return $ticket;
    }

    /**
     * The files on a message another node sent. Each file stays on the node
     * that took the upload, so this node keeps only what it needs to list the
     * file and link to it there. A disk or path from the sender is dropped:
     * ticket ids differ between nodes, and a gym purge or move here reads a
     * stored path as a file on this node's own disk. Only http and https
     * links are kept, because the link is shown to staff and owners.
     *
     * @return array<int, array<string, mixed>>
     */
    private function incomingAttachments(mixed $attachments): array
    {
        if (!is_array($attachments)) {
            return [];
        }

        $files = [];

        foreach ($attachments as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }

            $url = is_string($attachment['url'] ?? null) ? trim($attachment['url']) : '';
            $size = is_numeric($attachment['size'] ?? null) ? max(0, (int) $attachment['size']) : null;

            $files[] = [
                'url' => preg_match('#^https?://#i', $url) === 1 && strlen($url) <= 2048 ? $url : null,
                'original_name' => $this->normalizeClusterString($attachment['original_name'] ?? null),
                'mime_type' => $this->normalizeClusterString($attachment['mime_type'] ?? null),
                'size' => $size,
                'human_size' => $this->normalizeClusterString($attachment['human_size'] ?? null),
                'uploaded_at' => $this->normalizeClusterString($attachment['uploaded_at'] ?? null),
            ];
        }

        return $files;
    }

    private function moveLastReplyForward(SupportTicket $ticket, ?Carbon $lastReplyAt): void
    {
        if ($lastReplyAt === null) {
            return;
        }

        if ($ticket->last_reply_at !== null && !$lastReplyAt->gt($ticket->last_reply_at)) {
            return;
        }

        $ticket->last_reply_at = $lastReplyAt;
        $ticket->save();
    }

    /**
     * The same rule the admin applies to gym directory and billing syncs: only
     * the node the admin has on record as the gym's host may change the gym.
     * A gym with no host on record belongs to the admin, so no client node
     * hosts it.
     */
    private function callerHostsGym(Gym $gym, mixed $callerNode): bool
    {
        return $callerNode instanceof ServerNode
            && $gym->server_node_id !== null
            && (int) $gym->server_node_id === (int) $callerNode->id;
    }

    private function resolveUserId(
        ?string $uuid,
        ?array $userPayload = null,
        ?int $gymId = null,
        string $defaultRole = 'member'
    ): ?int
    {
        if (!is_string($uuid) || trim($uuid) === '') {
            return null;
        }

        $normalizedUuid = trim($uuid);
        $userQuery = User::query()
            ->withoutGlobalScope('gym')
            ->withTrashed()
            ->where('uuid', $normalizedUuid);

        $existingId = $userQuery->value('id');
        if (is_numeric($existingId)) {
            return (int) $existingId;
        }

        $syncedUser = $this->upsertClusterUser(
            uuid: $normalizedUuid,
            payload: $userPayload,
            gymId: $gymId,
            defaultRole: $defaultRole,
        );

        return $syncedUser?->id;
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value;
        }

        $stringValue = trim((string) $value);

        // The sender writes its times with its gym's UTC offset ("10:00+01:00").
        // Eloquent stores a date's clock time as it stands, so the time is put
        // into this node's timezone first. Without that it is stored out by
        // the gym's offset.
        return $stringValue === ''
            ? null
            : Carbon::parse($stringValue)->setTimezone(date_default_timezone_get());
    }

    /**
     * The created_at values a message that was sent before may be stored
     * under: its time in this node's timezone, and the sender's own clock
     * time, which is what older code stored.
     *
     * @return array<int, string>
     */
    private function storedMessageTimes(mixed $sentAt, Carbon $createdAt): array
    {
        return array_values(array_unique([
            $createdAt->toDateTimeString(),
            Carbon::parse(trim((string) $sentAt))->toDateTimeString(),
        ]));
    }

    private function resolveIncomingGymSlug(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $slug = trim($value);

        return $slug === '' ? null : $slug;
    }

    private function supportTicketsHasNotifyViaEmailColumn(): bool
    {
        if (self::$supportTicketsHasNotifyViaEmail !== null) {
            return self::$supportTicketsHasNotifyViaEmail;
        }

        try {
            self::$supportTicketsHasNotifyViaEmail = Schema::hasColumn('support_tickets', 'notify_via_email');
        } catch (\Throwable $e) {
            Log::warning('Could not inspect support_tickets.notify_via_email column.', [
                'message' => $e->getMessage(),
            ]);
            self::$supportTicketsHasNotifyViaEmail = false;
        }

        return self::$supportTicketsHasNotifyViaEmail;
    }

    private function upsertClusterUser(
        string $uuid,
        ?array $payload,
        ?int $gymId,
        string $defaultRole
    ): ?User {
        if (!is_array($payload) && $gymId === null) {
            return null;
        }

        $payload = is_array($payload) ? $payload : [];

        $existing = User::query()
            ->withoutGlobalScope('gym')
            ->withTrashed()
            ->where('uuid', $uuid)
            ->first();

        $attributes = $this->buildClusterUserAttributes(
            uuid: $uuid,
            payload: $payload,
            gymId: $gymId,
            defaultRole: $defaultRole,
            isCreate: $existing === null,
        );

        // A platform admin account is never created from what a client node
        // sends. The admin's own staff already exist here under their uuid,
        // so an unknown one claiming that role would be a new admin account
        // with an email the node chose, one password reset away from full
        // control of the platform.
        if ($existing === null && ($attributes['role'] ?? null) === 'software_admin') {
            Log::warning('Support ticket sync did not create a platform admin account sent by a client node.', [
                'uuid' => $uuid,
                'gym_id' => $gymId,
            ]);

            return null;
        }

        if ($existing) {
            $existing->fill($attributes);
            $existing->save();

            return $existing;
        }

        try {
            return User::query()
                ->withoutGlobalScope('gym')
                ->create($attributes);
        } catch (\Throwable $e) {
            $attributes['email'] = $this->buildClusterFallbackEmail($uuid);

            try {
                return User::query()
                    ->withoutGlobalScope('gym')
                    ->create($attributes);
            } catch (\Throwable $inner) {
                Log::warning('Could not create support ticket cluster shadow user.', [
                    'uuid' => $uuid,
                    'gym_id' => $gymId,
                    'message' => $inner->getMessage(),
                ]);

                return null;
            }
        }
    }

    private function buildClusterUserAttributes(
        string $uuid,
        array $payload,
        ?int $gymId,
        string $defaultRole,
        bool $isCreate
    ): array {
        $firstName = $this->normalizeClusterString($payload['first_name'] ?? null);
        $lastName = $this->normalizeClusterString($payload['last_name'] ?? null);
        $name = $this->normalizeClusterString($payload['name'] ?? null);
        if ($name === null) {
            $name = trim(implode(' ', array_filter([$firstName, $lastName])));
            if ($name === '') {
                $name = 'Gym Owner';
            }
        }

        $email = $this->normalizeClusterString($payload['email'] ?? null);
        if ($email === null) {
            $email = $this->buildClusterFallbackEmail($uuid);
        } elseif ($this->clusterEmailBelongsToAnotherUser($email, $uuid)) {
            $email = $this->buildClusterFallbackEmail($uuid);
        }

        $role = $this->normalizeClusterString($payload['role'] ?? null) ?? $defaultRole;
        $allowedRoles = ['software_admin', 'gym_owner', 'gym_trainer', 'member'];
        if (!in_array($role, $allowedRoles, true)) {
            $role = $defaultRole;
        }

        $attributes = [
            'uuid' => $uuid,
            'gym_id' => $role === 'software_admin' ? null : $gymId,
            'name' => $name,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'role' => $role,
            'is_active' => array_key_exists('is_active', $payload)
                ? (bool) $payload['is_active']
                : true,
        ];

        if ($isCreate) {
            $attributes['password'] = Str::random(48);
            $attributes['email_verified_at'] = now();
            if ($role === 'member' && $gymId !== null) {
                $attributes['approved_at'] = now();
            }
        }

        return $attributes;
    }

    private function normalizeClusterString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $normalized = trim($value);
        if ($normalized === '') {
            return null;
        }

        return mb_substr($normalized, 0, 255);
    }

    private function buildClusterFallbackEmail(string $uuid): string
    {
        $compactUuid = strtolower(str_replace('-', '', $uuid));

        return "cluster+{$compactUuid}@internal.invalid";
    }

    private function clusterEmailBelongsToAnotherUser(string $email, string $uuid): bool
    {
        return User::query()
            ->withoutGlobalScope('gym')
            ->withTrashed()
            ->where('email', $email)
            ->where('uuid', '!=', $uuid)
            ->exists();
    }
}
