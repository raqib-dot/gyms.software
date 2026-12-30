<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\ReachConversationReplyMail;
use App\Models\ConversationFolder;
use App\Models\ReachConversation;
use App\Models\ReachConversationAttachment;
use App\Models\ReachConversationMessage;
use App\Models\ReachEmailCampaign;
use App\Services\GymMailSenderResolver;
use App\Services\ReachConversationAliasService;
use App\Services\ReachConversationMailboxService;
use App\Services\StoredFileDownloadResponder;
use App\Support\ReachConversationPreviewText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminConversationApiController extends Controller
{
    private const STANDARD_FOLDERS = ['inbox', 'sent', 'drafts', 'junk', 'archive'];

    public function index(Request $request): JsonResponse
    {
        $this->authorizeConversations();

        $validated = $request->validate([
            'folder' => ['nullable', 'string', 'max:80'],
            'status' => ['nullable', 'string', Rule::in(['open', 'closed', 'pending', 'all'])],
            'unread' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:255'],
            'customer_id' => ['nullable', 'integer', 'exists:gyms,id'],
            'priority' => ['nullable', 'string', Rule::in(['low', 'medium', 'high', 'urgent'])],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sort' => ['nullable', 'string', Rule::in(['newest', 'oldest', 'priority', 'unread'])],
        ]);

        $query = $this->baseConversationQuery()
            ->with([
                'customer:id,name,subscription_status,gym_package_id,created_at',
                'assignee:id,name,email',
                'folders:id,name,slug,type,color,description,rule',
            ])
            ->withCount([
                'attachments as attachments_count',
                'messages as message_count' => fn (Builder $query) => $query->where('kind', 'message'),
            ]);

        $this->applyConversationFilters($query, $validated);
        $this->applyConversationSort($query, (string) ($validated['sort'] ?? 'newest'));

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 25))->withQueryString();

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (ReachConversation $conversation): array => $this->mapConversationSummary($conversation))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(string $conversation): JsonResponse
    {
        $this->authorizeConversations();

        return response()->json([
            'data' => $this->mapConversationDetail($this->findConversation($conversation, withTrashed: true)),
        ]);
    }

    public function metrics(): JsonResponse
    {
        $this->authorizeConversations();

        $base = $this->baseConversationQuery();
        $inboxUnread = (clone $base)
            ->where('folder', 'inbox')
            ->where(fn (Builder $query) => $query->where('is_read', false)->orWhere('unread_count', '>', 0))
            ->count();

        $openConversations = (clone $base)
            ->where('status', 'open')
            ->count();

        $resolvedToday = (clone $base)
            ->where('status', 'closed')
            ->whereDate('updated_at', today())
            ->count();

        $slaRows = (clone $base)
            ->whereNotNull('sla_due_at')
            ->get(['status', 'sla_due_at']);
        $breached = $slaRows
            ->filter(fn (ReachConversation $conversation): bool => ! in_array((string) $conversation->status, ['closed', 'resolved'], true)
                && $conversation->sla_due_at instanceof Carbon
                && $conversation->sla_due_at->isPast())
            ->count();
        $slaCompliance = $slaRows->isEmpty()
            ? 100.0
            : round((($slaRows->count() - $breached) / max(1, $slaRows->count())) * 100, 1);

        $responseRows = (clone $base)
            ->whereNotNull('first_response_at')
            ->get(['created_at', 'first_response_at']);
        $avgFirstResponse = $responseRows->isEmpty()
            ? 0
            : (int) round($responseRows->avg(function (ReachConversation $conversation): int {
                $created = $conversation->created_at instanceof Carbon ? $conversation->created_at : now();
                $responded = $conversation->first_response_at instanceof Carbon ? $conversation->first_response_at : $created;

                return max(0, $created->diffInMinutes($responded, false));
            }));

        return response()->json([
            'data' => [
                'inbox_unread' => $inboxUnread,
                'sla_compliance' => $slaCompliance,
                'sla_change' => 0.0,
                'avg_first_response_minutes' => $avgFirstResponse,
                'avg_first_response_change_minutes' => 0,
                'open_conversations' => $openConversations,
                'resolved_today' => $resolvedToday,
                'resolved_today_change' => 0,
                'folder_counts' => $this->folderCounts(),
            ],
        ]);
    }

    public function folders(): JsonResponse
    {
        $this->authorizeConversations();
        $this->ensureDefaultFolders();

        $folders = $this->scopedFoldersQuery()
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $folders->map(fn (ConversationFolder $folder): array => $this->mapFolder($folder))->all(),
            'meta' => [
                'folder_counts' => $this->folderCounts(),
            ],
        ]);
    }

    public function storeFolder(Request $request): JsonResponse
    {
        $this->authorizeConversations();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['nullable', 'string', 'max:40'],
            'color' => ['nullable', 'string', 'max:40'],
            'description' => ['nullable', 'string', 'max:500'],
            'rule' => ['nullable', 'array'],
        ]);

        $slug = $this->uniqueFolderSlug($validated['name']);
        $scope = $this->workspaceScope();
        $folder = ConversationFolder::query()->create([
            'name' => $validated['name'],
            'slug' => $slug,
            'type' => $validated['type'] ?? 'custom',
            'color' => $validated['color'] ?? null,
            'description' => $validated['description'] ?? null,
            'rule' => $validated['rule'] ?? null,
            'created_by' => $request->user()?->id,
            'scope' => $scope,
            'gym_id' => $scope === ReachConversationMailboxService::SCOPE_GYM ? $this->currentGymId() : null,
        ]);

        return response()->json(['data' => $this->mapFolder($folder)], 201);
    }

    public function updateFolder(Request $request, ConversationFolder $folder): JsonResponse
    {
        $this->authorizeConversations();
        abort_unless($this->scopedFoldersQuery()->whereKey($folder->id)->exists(), 404);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'type' => ['sometimes', 'nullable', 'string', 'max:40'],
            'color' => ['sometimes', 'nullable', 'string', 'max:40'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'rule' => ['sometimes', 'nullable', 'array'],
        ]);

        if (isset($validated['name']) && $validated['name'] !== $folder->name) {
            $validated['slug'] = $this->uniqueFolderSlug($validated['name'], $folder->id);
        }

        $folder->fill($validated)->save();

        return response()->json(['data' => $this->mapFolder($folder->fresh())]);
    }

    public function destroyFolder(ConversationFolder $folder): JsonResponse
    {
        $this->authorizeConversations();
        abort_unless($this->scopedFoldersQuery()->whereKey($folder->id)->exists(), 404);
        $folder->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function reply(
        Request $request,
        string $conversation,
        ReachConversationMailboxService $mailbox,
    ): JsonResponse {
        $this->authorizeConversations();

        $conversationModel = $this->findConversation($conversation);
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:50000'],
            'body_html' => ['nullable', 'string', 'max:100000'],
            'internal_note' => ['nullable', 'boolean'],
            'attachments' => ['nullable', 'array'],
            'attachments.*' => ['file', 'max:10240'],
        ]);

        $body = trim((string) $validated['body']);
        $htmlBody = trim((string) ($validated['body_html'] ?? ''));
        if ($htmlBody === '') {
            $htmlBody = nl2br(e($body));
        }

        if ((bool) ($validated['internal_note'] ?? false)) {
            $conversationModel->messages()->create([
                'direction' => 'internal',
                'kind' => 'message',
                'event_type' => null,
                'from_email' => $request->user()?->email,
                'from_name' => $request->user()?->name,
                'to_addresses' => [],
                'subject' => 'Internal note',
                'text_body' => $body,
                'html_body' => $htmlBody,
                'created_by_user_id' => $request->user()?->id,
                'occurred_at' => now(),
            ]);
            $this->recordConversationEvent($conversationModel, 'internal_note_added', 'Internal note added', $request->user()?->name, $request->user()?->id);
            $conversationModel->forceFill([
                'last_message_at' => now(),
                'preview' => ReachConversationPreviewText::fromBodies($body, $htmlBody),
            ])->save();

            return response()->json(['data' => $this->mapConversationDetail($this->findConversation((string) $conversationModel->id))]);
        }

        $replyTo = $mailbox->ensureConversationAlias($conversationModel) ?? $conversationModel->recipient_email;
        $subject = $mailbox->preferredReplySubject($conversationModel);
        $draftMessage = $mailbox->createDraftOutboundMessage($conversationModel, [
            'subject' => $subject,
            'text_body' => $body,
            'html_body' => $htmlBody,
            'to_addresses' => [[
                'email' => $conversationModel->external_email,
                'name' => $conversationModel->external_name,
            ]],
            'reply_to_addresses' => $replyTo ? [[
                'email' => $replyTo,
                'name' => null,
            ]] : [],
            'created_by_user_id' => $request->user()?->id,
            'metadata' => ['source' => 'admin_conversation_reply_api'],
        ]);

        $mailbox->persistDraftAttachments($draftMessage, collect($request->file('attachments', []))
            ->map(fn ($file): array => ['uploaded_file' => $file])
            ->all());

        // The outgoing email quotes the previous message like a normal mail
        // client; the stored draft keeps only the typed reply.
        $quoted = $mailbox->quotedReplyHistory($conversationModel, $draftMessage->id);
        $mailable = new ReachConversationReplyMail(
            $subject,
            $quoted ? $htmlBody.'<br><br>'.$quoted['html'] : $htmlBody,
            $quoted ? $body."\n\n".$quoted['text'] : $body,
        );
        if ((string) $conversationModel->scope === ReachConversationMailboxService::SCOPE_PLATFORM) {
            // We are writing, often to a gym owner. Without this the owner's
            // own gym mailbox is found from their address and becomes the
            // sender.
            $mailable->with(GymMailSenderResolver::FORCE_PLATFORM_DATA_KEY, true);
        }
        if ($replyTo) {
            $mailable->replyTo($replyTo);
        }

        $draftMessage->loadMissing('attachments');
        foreach ($draftMessage->attachments as $attachment) {
            $mailable->attachFromStorageDisk(
                (string) $attachment->disk,
                (string) $attachment->path,
                (string) $attachment->filename
            );
        }

        $mailable->withSymfonyMessage(function (\Symfony\Component\Mime\Email $message) use ($mailbox, $conversationModel, $draftMessage): void {
            $mailbox->stampOutgoingHeaders($message, $conversationModel, $draftMessage);
        });

        try {
            Mail::to((string) $conversationModel->external_email)->send($mailable);
        } catch (\Throwable $e) {
            Log::error('Admin conversation reply failed', [
                'conversation_id' => $conversationModel->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'We could not send that reply. Please try again.',
            ], 422);
        }

        $conversationModel->forceFill([
            'status' => 'pending',
            'is_open' => true,
            'is_read' => true,
            'unread_count' => 0,
            'first_response_at' => $conversationModel->first_response_at ?? now(),
            'last_message_at' => now(),
            'preview' => ReachConversationPreviewText::fromBodies($body, $htmlBody),
        ])->save();
        $this->recordConversationEvent($conversationModel, 'email_sent', 'Email sent', $request->user()?->email, $request->user()?->id);

        return response()->json(['data' => $this->mapConversationDetail($this->findConversation((string) $conversationModel->id))]);
    }

    public function send(Request $request, ReachConversationMailboxService $mailbox): JsonResponse
    {
        $this->authorizeConversations();

        $validated = $request->validate([
            'to' => ['required', 'array', 'min:1', 'max:100'],
            'to.*' => ['required', 'email:rfc', 'max:255'],
            'cc' => ['nullable', 'array', 'max:50'],
            'cc.*' => ['email:rfc', 'max:255'],
            'bcc' => ['nullable', 'array', 'max:50'],
            'bcc.*' => ['email:rfc', 'max:255'],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:50000'],
            'body_html' => ['nullable', 'string', 'max:100000'],
            'folder_id' => ['nullable', 'integer', 'exists:conversation_folders,id'],
            'customer_id' => ['nullable', 'integer', 'exists:gyms,id'],
            'template_id' => ['nullable'],
            'track_opens' => ['nullable', 'boolean'],
            'track_clicks' => ['nullable', 'boolean'],
            'schedule_at' => ['nullable', 'date'],
            'attachments' => ['nullable', 'array'],
            'attachments.*' => ['file', 'max:10240'],
        ]);

        $body = trim((string) $validated['body']);
        $htmlBody = trim((string) ($validated['body_html'] ?? ''));
        if ($htmlBody === '') {
            $htmlBody = nl2br(e($body));
        }

        $to = array_values(array_unique(array_map('strtolower', $validated['to'])));
        $cc = array_values(array_unique(array_map('strtolower', $validated['cc'] ?? [])));
        $bcc = array_values(array_unique(array_map('strtolower', $validated['bcc'] ?? [])));
        if (isset($validated['folder_id'])) {
            abort_unless($this->scopedFoldersQuery()->whereKey((int) $validated['folder_id'])->exists(), 422, 'The selected folder is not available.');
        }

        $scope = $this->workspaceScope();
        $gymId = $scope === ReachConversationMailboxService::SCOPE_GYM ? $this->currentGymId() : null;

        $thread = $mailbox->startOutboundThread([
            'scope' => $scope,
            'gym_id' => $gymId,
            'customer_id' => $scope === ReachConversationMailboxService::SCOPE_PLATFORM ? ($validated['customer_id'] ?? null) : null,
            'recipient_email' => $to[0],
            'recipient_name' => null,
            'subject' => $validated['subject'],
            'text_body' => $body,
            'html_body' => $htmlBody,
            'folder' => 'sent',
            'status' => 'pending',
            'to_addresses' => array_map(fn (string $email): array => ['email' => $email, 'name' => null], $to),
            'cc_addresses' => array_map(fn (string $email): array => ['email' => $email, 'name' => null], $cc),
            'bcc_addresses' => array_map(fn (string $email): array => ['email' => $email, 'name' => null], $bcc),
            'created_by_user_id' => $request->user()?->id,
            'metadata' => [
                'source' => $scope === ReachConversationMailboxService::SCOPE_PLATFORM
                    ? 'admin_conversation_send_api'
                    : 'gym_conversation_send_api',
                'template_id' => $validated['template_id'] ?? null,
                'track_opens' => (bool) ($validated['track_opens'] ?? true),
                'track_clicks' => (bool) ($validated['track_clicks'] ?? true),
                'schedule_at' => $validated['schedule_at'] ?? null,
            ],
        ]);

        /** @var ReachConversation $conversation */
        $conversation = $thread['conversation'];
        /** @var ReachConversationMessage $message */
        $message = $thread['message'];

        $mailbox->persistDraftAttachments($message, collect($request->file('attachments', []))
            ->map(fn ($file): array => ['uploaded_file' => $file])
            ->all());

        if (isset($validated['folder_id'])) {
            $conversation->folders()->syncWithoutDetaching([(int) $validated['folder_id']]);
        }

        $mailable = new ReachConversationReplyMail((string) $validated['subject'], $htmlBody, $body);
        if ($scope === ReachConversationMailboxService::SCOPE_PLATFORM) {
            // From us, not from a recipient gym owner's own gym mailbox.
            $mailable->with(GymMailSenderResolver::FORCE_PLATFORM_DATA_KEY, true);
        }
        $mailable->withSymfonyMessage(function (\Symfony\Component\Mime\Email $email) use ($mailbox, $conversation, $message): void {
            $mailbox->stampOutgoingHeaders($email, $conversation, $message);
        });

        try {
            $pending = Mail::to($to);
            if ($cc !== []) {
                $pending->cc($cc);
            }
            if ($bcc !== []) {
                $pending->bcc($bcc);
            }
            $pending->send($mailable);
        } catch (\Throwable $e) {
            Log::error('Admin conversation send failed', [
                'conversation_id' => $conversation->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'We could not send that email. Please try again.',
            ], 422);
        }

        $conversation->forceFill([
            'folder' => 'sent',
            'status' => 'pending',
            'is_read' => true,
            'unread_count' => 0,
            'first_response_at' => $conversation->first_response_at ?? now(),
            'last_message_at' => now(),
            'preview' => ReachConversationPreviewText::fromBodies($body, $htmlBody),
        ])->save();
        $this->recordConversationEvent($conversation, 'email_sent', 'Email sent', implode(', ', $to), $request->user()?->id);

        return response()->json(['data' => $this->mapConversationDetail($this->findConversation((string) $conversation->id))], 201);
    }

    public function draft(Request $request, ReachConversationMailboxService $mailbox): JsonResponse
    {
        $this->authorizeConversations();

        $validated = $request->validate([
            'to' => ['nullable', 'array', 'max:100'],
            'to.*' => ['email:rfc', 'max:255'],
            'cc' => ['nullable', 'array', 'max:50'],
            'cc.*' => ['email:rfc', 'max:255'],
            'bcc' => ['nullable', 'array', 'max:50'],
            'bcc.*' => ['email:rfc', 'max:255'],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'max:50000'],
            'body_html' => ['nullable', 'string', 'max:100000'],
            'folder_id' => ['nullable', 'integer', 'exists:conversation_folders,id'],
            'customer_id' => ['nullable', 'integer', 'exists:gyms,id'],
            'template_id' => ['nullable'],
            'track_opens' => ['nullable', 'boolean'],
            'track_clicks' => ['nullable', 'boolean'],
            'schedule_at' => ['nullable', 'date'],
            'attachments' => ['nullable', 'array'],
            'attachments.*' => ['file', 'max:10240'],
        ]);

        $to = array_values(array_unique(array_map('strtolower', $validated['to'] ?? [])));
        $cc = array_values(array_unique(array_map('strtolower', $validated['cc'] ?? [])));
        $bcc = array_values(array_unique(array_map('strtolower', $validated['bcc'] ?? [])));
        $body = trim((string) ($validated['body'] ?? ''));
        $htmlBody = trim((string) ($validated['body_html'] ?? ''));
        if ($htmlBody === '' && $body !== '') {
            $htmlBody = nl2br(e($body));
        }

        $subject = trim((string) ($validated['subject'] ?? ''));
        if ($subject === '') {
            $subject = 'Untitled draft';
        }
        if (isset($validated['folder_id'])) {
            abort_unless($this->scopedFoldersQuery()->whereKey((int) $validated['folder_id'])->exists(), 422, 'The selected folder is not available.');
        }

        abort_if($to === [] && $body === '' && trim(strip_tags($htmlBody)) === '' && $subject === 'Untitled draft', 422, 'Add a recipient, subject, or message before saving a draft.');

        $scope = $this->workspaceScope();
        $gymId = $scope === ReachConversationMailboxService::SCOPE_GYM ? $this->currentGymId() : null;

        $thread = $mailbox->startOutboundThread([
            'scope' => $scope,
            'gym_id' => $gymId,
            'customer_id' => $scope === ReachConversationMailboxService::SCOPE_PLATFORM ? ($validated['customer_id'] ?? null) : null,
            'recipient_email' => $to[0] ?? null,
            'recipient_name' => null,
            'subject' => $subject,
            'text_body' => $body,
            'html_body' => $htmlBody,
            'folder' => 'drafts',
            'status' => 'open',
            'to_addresses' => array_map(fn (string $email): array => ['email' => $email, 'name' => null], $to),
            'cc_addresses' => array_map(fn (string $email): array => ['email' => $email, 'name' => null], $cc),
            'bcc_addresses' => array_map(fn (string $email): array => ['email' => $email, 'name' => null], $bcc),
            'created_by_user_id' => $request->user()?->id,
            'metadata' => [
                'source' => $scope === ReachConversationMailboxService::SCOPE_PLATFORM
                    ? 'admin_conversation_draft_api'
                    : 'gym_conversation_draft_api',
                'template_id' => $validated['template_id'] ?? null,
                'track_opens' => (bool) ($validated['track_opens'] ?? true),
                'track_clicks' => (bool) ($validated['track_clicks'] ?? true),
                'schedule_at' => $validated['schedule_at'] ?? null,
            ],
        ]);

        /** @var ReachConversation $conversation */
        $conversation = $thread['conversation'];
        /** @var ReachConversationMessage $message */
        $message = $thread['message'];

        $mailbox->persistDraftAttachments($message, collect($request->file('attachments', []))
            ->map(fn ($file): array => ['uploaded_file' => $file])
            ->all());

        if (isset($validated['folder_id'])) {
            $conversation->folders()->syncWithoutDetaching([(int) $validated['folder_id']]);
        }

        $conversation->forceFill([
            'folder' => 'drafts',
            'status' => 'open',
            'is_read' => true,
            'unread_count' => 0,
            'last_message_at' => now(),
            'preview' => ReachConversationPreviewText::fromBodies($body, $htmlBody),
        ])->save();
        $this->recordConversationEvent($conversation, 'draft_saved', 'Draft saved', $request->user()?->email, $request->user()?->id);

        return response()->json(['data' => $this->mapConversationDetail($this->findConversation((string) $conversation->id))], 201);
    }

    public function update(Request $request, string $conversation): JsonResponse
    {
        $this->authorizeConversations();
        $conversationModel = $this->findConversation($conversation);

        $validated = $request->validate([
            'status' => ['sometimes', 'string', Rule::in(['open', 'closed', 'pending', 'replied'])],
            'priority' => ['sometimes', 'string', Rule::in(['low', 'medium', 'high', 'urgent'])],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'category' => ['sometimes', 'nullable', 'string', 'max:255'],
            'folder' => ['sometimes', 'string', 'max:80'],
            'is_starred' => ['sometimes', 'boolean'],
            'is_read' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['folder'])) {
            $this->applyFolder($conversationModel, (string) $validated['folder']);
            unset($validated['folder']);
        }

        if (array_key_exists('is_read', $validated)) {
            $conversationModel->unread_count = (bool) $validated['is_read'] ? 0 : max(1, (int) $conversationModel->unread_count);
        }

        if (isset($validated['status'])) {
            $conversationModel->is_open = ! in_array($validated['status'], ['closed'], true);
        }

        $conversationModel->fill($validated)->save();
        $this->recordConversationEvent($conversationModel, 'conversation_updated', 'Conversation updated', null, $request->user()?->id);

        return response()->json(['data' => $this->mapConversationDetail($this->findConversation((string) $conversationModel->id))]);
    }

    public function move(Request $request, string $conversation): JsonResponse
    {
        $this->authorizeConversations();

        $validated = $request->validate([
            'folder' => ['required', 'string', 'max:80'],
        ]);

        $conversationModel = $this->findConversation($conversation);
        $this->applyFolder($conversationModel, $validated['folder']);
        $this->recordConversationEvent($conversationModel, 'conversation_moved', 'Conversation moved', $validated['folder'], $request->user()?->id);

        return response()->json(['data' => $this->mapConversationDetail($this->findConversation((string) $conversationModel->id))]);
    }

    public function markRead(Request $request, string $conversation): JsonResponse
    {
        $this->authorizeConversations();
        $conversationModel = $this->findConversation($conversation);
        $isRead = $request->boolean('is_read', true);

        $conversationModel->forceFill([
            'is_read' => $isRead,
            'unread_count' => $isRead ? 0 : max(1, (int) $conversationModel->unread_count),
        ])->save();

        return response()->json(['data' => $this->mapConversationSummary($conversationModel->fresh(['customer', 'assignee']))]);
    }

    public function star(Request $request, string $conversation): JsonResponse
    {
        $this->authorizeConversations();
        $conversationModel = $this->findConversation($conversation);
        $conversationModel->forceFill([
            'is_starred' => $request->boolean('is_starred', ! (bool) $conversationModel->is_starred),
        ])->save();

        return response()->json(['data' => $this->mapConversationSummary($conversationModel->fresh(['customer', 'assignee']))]);
    }

    public function blockSender(string $conversation): JsonResponse
    {
        $this->authorizeConversations();
        $conversationModel = $this->findConversation($conversation);

        Log::notice('Conversation block sender requested but no blocked sender store is configured.', [
            'conversation_id' => $conversationModel->id,
            'sender' => $conversationModel->external_email,
        ]);

        return response()->json([
            'message' => 'Block sender is not configured yet. Add a blocked senders store before enabling this action.',
        ], 501);
    }

    public function restore(string $conversation): JsonResponse
    {
        $this->authorizeConversations();
        $conversationModel = $this->findConversation($conversation, withTrashed: true);
        $wasTrashed = $conversationModel->trashed();

        if ($wasTrashed) {
            $restoreFolder = $conversationModel->deleted_from_folder ?: $this->fallbackRestoreFolder($conversationModel);
            $conversationModel->restore();
            $this->restoreConversationToFolder($conversationModel, $restoreFolder);
            $conversationModel->forceFill(['deleted_from_folder' => null])->save();
            $this->recordConversationEvent($conversationModel, 'conversation_restored', 'Conversation restored', $restoreFolder);
        }

        if (! $wasTrashed && (string) $conversationModel->folder === 'junk') {
            $conversationModel->forceFill([
                'folder' => 'inbox',
                'is_read' => true,
                'unread_count' => 0,
            ])->save();
            $this->recordConversationEvent($conversationModel, 'conversation_restored', 'Conversation restored', 'Moved from junk to inbox');
        }

        return response()->json(['data' => $this->mapConversationDetail($this->findConversation((string) $conversationModel->id))]);
    }

    public function destroy(string $conversation): JsonResponse
    {
        $this->authorizeConversations();
        $conversationModel = $this->findConversation($conversation);
        $conversationModel->loadMissing('folders');
        $conversationModel->forceFill([
            'deleted_from_folder' => $this->folderValue($conversationModel),
        ])->save();
        $this->recordConversationEvent($conversationModel, 'conversation_deleted', 'Conversation moved to Deleted', $conversationModel->deleted_from_folder);
        $conversationModel->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function forceDestroy(string $conversation): JsonResponse
    {
        $this->authorizeConversations();
        $conversationModel = $this->findConversation($conversation, withTrashed: true);
        abort_unless($conversationModel->trashed(), 422, 'Only deleted conversations can be permanently deleted.');

        $conversationModel->forceDelete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function downloadAttachment(
        string $attachment,
        StoredFileDownloadResponder $downloads,
    ): StreamedResponse {
        $this->authorizeConversations();

        $record = ReachConversationAttachment::query()
            ->withoutGlobalScope('gym')
            ->where(function (Builder $query) use ($attachment): void {
                if (ctype_digit($attachment)) {
                    $query->where('id', (int) $attachment);
                }
                $query->orWhere('uuid', $attachment);
            })
            ->firstOrFail();
        $record->loadMissing('message.conversation');

        abort_unless(
            $record->message
                && $record->message->conversation
                && $this->conversationIsInCurrentWorkspace($record->message->conversation),
            404
        );

        return $downloads->streamDownload(
            disk: (string) $record->disk,
            path: (string) $record->path,
            filename: (string) $record->filename,
            mimeType: $record->mime_type ? (string) $record->mime_type : null,
            size: is_numeric($record->size) ? (int) $record->size : null,
        );
    }

    private function authorizeConversations(): void
    {
        if ($this->workspaceScope() === ReachConversationMailboxService::SCOPE_PLATFORM) {
            $this->authorize('viewAny', ReachEmailCampaign::class);

            return;
        }

        $user = request()->user();
        abort_unless($user && ($user->isGymOwner() || $user->isSoftwareAdmin()) && $this->currentGymId() !== null, 403);
    }

    private function baseConversationQuery(bool $withTrashed = false): Builder
    {
        $scope = $this->workspaceScope();
        $query = ReachConversation::query()
            ->withoutGlobalScope('gym')
            ->where('scope', $scope);

        if ($scope === ReachConversationMailboxService::SCOPE_PLATFORM) {
            $query->whereNull('gym_id');
        } else {
            $query->where('gym_id', $this->currentGymId());
        }

        if ($withTrashed) {
            $query->withTrashed();
        }

        return $query;
    }

    private function workspaceScope(): string
    {
        return request()->is('api/reach*')
            ? ReachConversationMailboxService::SCOPE_GYM
            : ReachConversationMailboxService::SCOPE_PLATFORM;
    }

    private function currentGymId(): ?int
    {
        $gymId = request()->user()?->gym_id;

        return is_numeric($gymId) ? (int) $gymId : null;
    }

    private function conversationIsInCurrentWorkspace(ReachConversation $conversation): bool
    {
        if ($this->workspaceScope() === ReachConversationMailboxService::SCOPE_PLATFORM) {
            return (string) $conversation->scope === ReachConversationMailboxService::SCOPE_PLATFORM
                && $conversation->gym_id === null;
        }

        return (string) $conversation->scope === ReachConversationMailboxService::SCOPE_GYM
            && (int) $conversation->gym_id === (int) $this->currentGymId();
    }

    private function scopedFoldersQuery(): Builder
    {
        $scope = $this->workspaceScope();

        return ConversationFolder::query()
            ->where('scope', $scope)
            ->when(
                $scope === ReachConversationMailboxService::SCOPE_GYM,
                fn (Builder $query) => $query->where('gym_id', $this->currentGymId()),
                fn (Builder $query) => $query->whereNull('gym_id'),
            );
    }

    /**
     * @return array<string,int>
     */
    private function folderCounts(): array
    {
        $base = $this->baseConversationQuery();
        $counts = [];

        foreach (self::STANDARD_FOLDERS as $folder) {
            $counts[$folder] = (clone $base)->where('folder', $folder)->count();
        }

        $counts['starred'] = (clone $base)->where('is_starred', true)->count();
        $counts['snoozed'] = (clone $base)->where('is_snoozed', true)->count();
        $counts['deleted'] = (clone $base)->onlyTrashed()->count();

        return $counts;
    }

    private function findConversation(string $conversation, bool $withTrashed = false): ReachConversation
    {
        return $this->baseConversationQuery($withTrashed)
            ->where(function (Builder $query) use ($conversation): void {
                if (ctype_digit($conversation)) {
                    $query->where('id', (int) $conversation);
                }
                $query->orWhere('uuid', $conversation);
            })
            ->with([
                'customer:id,name,subscription_status,gym_package_id,created_at',
                'customer.gymPackage:id,name',
                'assignee:id,name,email',
                'folders:id,name,slug,type,color,description,rule',
                'messages' => fn ($query) => $query
                    ->withoutGlobalScope('gym')
                    ->with('attachments')
                    ->orderBy('occurred_at')
                    ->orderBy('id'),
            ])
            ->firstOrFail();
    }

    /**
     * @param  array<string,mixed>  $filters
     */
    private function applyConversationFilters(Builder $query, array $filters): void
    {
        $folder = strtolower(trim((string) ($filters['folder'] ?? 'inbox')));
        if (str_starts_with($folder, 'custom:')) {
            $folderId = (int) Str::after($folder, 'custom:');
            $query->whereHas('folders', fn (Builder $folderQuery) => $folderQuery->where('conversation_folders.id', $folderId));
        } elseif ($folder === 'deleted') {
            $query->onlyTrashed();
        } elseif ($folder === 'starred') {
            $query->where('is_starred', true);
        } elseif ($folder === 'snoozed') {
            $query->where('is_snoozed', true);
        } elseif (in_array($folder, self::STANDARD_FOLDERS, true)) {
            $query->where('folder', $folder);
        }

        $status = strtolower(trim((string) ($filters['status'] ?? 'all')));
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        if ((bool) ($filters['unread'] ?? false)) {
            $query->where(fn (Builder $builder) => $builder->where('is_read', false)->orWhere('unread_count', '>', 0));
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('subject', 'like', '%'.$search.'%')
                    ->orWhere('preview', 'like', '%'.$search.'%')
                    ->orWhere('external_name', 'like', '%'.$search.'%')
                    ->orWhere('external_email', 'like', '%'.$search.'%')
                    ->orWhere('recipient_email', 'like', '%'.$search.'%')
                    ->orWhereHas('customer', fn (Builder $customer) => $customer->where('name', 'like', '%'.$search.'%'));
            });
        }

        if (isset($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }

        if (isset($filters['priority'])) {
            $query->where('priority', $filters['priority']);
        }

        if (isset($filters['assigned_to'])) {
            $query->where('assigned_to', (int) $filters['assigned_to']);
        }
    }

    private function applyConversationSort(Builder $query, string $sort): void
    {
        match ($sort) {
            'oldest' => $query->orderBy('last_message_at')->orderBy('id'),
            'priority' => $query
                ->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 WHEN 'low' THEN 3 ELSE 4 END")
                ->orderByDesc('last_message_at')
                ->orderByDesc('id'),
            'unread' => $query
                ->orderByRaw('CASE WHEN is_read = 0 OR unread_count > 0 THEN 0 ELSE 1 END')
                ->orderByDesc('last_message_at')
                ->orderByDesc('id'),
            default => $query->orderByDesc('last_message_at')->orderByDesc('id'),
        };
    }

    private function mapConversationSummary(ReachConversation $conversation): array
    {
        $customer = $conversation->relationLoaded('customer') ? $conversation->customer : null;
        $assignee = $conversation->relationLoaded('assignee') ? $conversation->assignee : null;

        $name = $this->firstNonEmpty([
            $customer?->name,
            $conversation->external_name,
            $conversation->external_email,
            $conversation->recipient_email,
        ]);

        return [
            'id' => $conversation->id,
            'conversation_id' => $this->conversationDisplayId($conversation),
            'subject' => (string) ($conversation->subject ?? ''),
            'preview' => (string) (ReachConversationPreviewText::clean($conversation->preview) ?? ''),
            'from_name' => (string) ($conversation->external_name ?? $conversation->external_email ?? ''),
            'from_email' => (string) ($conversation->external_email ?? ''),
            'to_email' => (string) ($conversation->recipient_email ?? ''),
            'customer_name' => $customer?->name,
            'customer_id' => $customer?->id,
            'initials' => $this->initials($name),
            'folder' => $this->folderValue($conversation),
            'status' => (string) ($conversation->status ?? 'open'),
            'priority' => (string) ($conversation->priority ?? 'medium'),
            'category' => $conversation->category,
            'assigned_to' => $assignee ? [
                'id' => $assignee->id,
                'name' => (string) $assignee->name,
                'initials' => $this->initials((string) $assignee->name),
            ] : null,
            'is_read' => (bool) ($conversation->is_read ?? ((int) $conversation->unread_count === 0)),
            'is_starred' => (bool) $conversation->is_starred,
            'has_attachments' => ((int) ($conversation->attachments_count ?? 0)) > 0,
            'message_count' => (int) ($conversation->message_count ?? $conversation->messages()->where('kind', 'message')->count()),
            'last_message_at' => $this->timestamp($conversation->last_message_at ?? $conversation->updated_at),
            'created_at' => $this->timestamp($conversation->created_at),
            'deleted_at' => $this->timestamp($conversation->deleted_at),
            'deleted_from_folder' => $conversation->deleted_from_folder,
        ];
    }

    private function mapConversationDetail(ReachConversation $conversation): array
    {
        $summary = $this->mapConversationSummary($conversation);
        $customer = $conversation->customer;
        $assignee = $conversation->assignee;

        return array_merge($summary, [
            'sla_due_at' => $this->timestamp($conversation->sla_due_at),
            'customer' => $customer ? [
                'id' => $customer->id,
                'name' => (string) $customer->name,
                'status' => (string) ($customer->subscription_status ?? ''),
                'plan' => (string) ($customer->gymPackage?->name ?? Str::headline((string) ($customer->subscription_status ?? ''))),
                'members_count' => $customer->members()->count(),
                'created_at' => $this->timestamp($customer->created_at),
            ] : null,
            'assigned_to' => $assignee ? [
                'id' => $assignee->id,
                'name' => (string) $assignee->name,
                'initials' => $this->initials((string) $assignee->name),
            ] : null,
            'messages' => $conversation->messages
                ->filter(fn (ReachConversationMessage $message): bool => (string) $message->kind === 'message')
                ->map(fn (ReachConversationMessage $message): array => $this->mapMessage($message))
                ->values()
                ->all(),
            'events' => $this->mapEvents($conversation),
            'folders' => $conversation->folders->map(fn (ConversationFolder $folder): array => $this->mapFolder($folder, includeCount: false))->values()->all(),
        ]);
    }

    private function mapMessage(ReachConversationMessage $message): array
    {
        $to = $this->addressEmails($message->to_addresses);

        return [
            'id' => $message->id,
            'direction' => (string) $message->direction,
            'from_name' => $message->from_name,
            'from_email' => (string) ($message->from_email ?? ''),
            'to_email' => $to[0] ?? null,
            'to' => $to,
            'cc' => $this->addressEmails($message->cc_addresses),
            'bcc' => $this->addressEmails($message->bcc_addresses),
            'subject' => (string) ($message->subject ?? ''),
            'body_html' => $message->html_body,
            'body_text' => $message->text_body,
            'sent_at' => $this->timestamp($message->occurred_at ?? $message->created_at),
            'received_at' => $this->timestamp($message->direction === 'inbound' ? ($message->occurred_at ?? $message->created_at) : null),
            'opened_at' => $this->timestamp($message->metadata['opened_at'] ?? null),
            'attachments' => $message->attachments
                ->map(fn (ReachConversationAttachment $attachment): array => $this->mapAttachment($attachment))
                ->values()
                ->all(),
        ];
    }

    private function mapAttachment(ReachConversationAttachment $attachment): array
    {
        return [
            'id' => $attachment->id,
            'file_name' => (string) $attachment->filename,
            'mime_type' => $attachment->mime_type,
            'size' => (int) $attachment->size,
            'download_url' => ($this->workspaceScope() === ReachConversationMailboxService::SCOPE_GYM
                ? '/api/reach/conversations/attachments/'
                : '/api/admin/conversations/attachments/').$attachment->id.'/download',
        ];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function mapEvents(ReachConversation $conversation): array
    {
        $events = collect();

        foreach ($conversation->messages as $message) {
            if ((string) $message->kind === 'event') {
                $type = (string) ($message->event_type ?: 'conversation_event');
                $events->push([
                    'id' => $message->id,
                    'type' => $type,
                    'label' => (string) data_get($message->metadata, 'label', Str::headline(str_replace('_', ' ', $type))),
                    'description' => data_get($message->metadata, 'description', $message->text_body ?: $message->from_email),
                    'created_at' => $this->timestamp($message->occurred_at ?? $message->created_at),
                ]);

                continue;
            }

            $type = $message->direction === 'inbound' ? 'email_received' : ($message->direction === 'outbound' ? 'email_sent' : 'internal_note');
            $events->push([
                'id' => $message->id,
                'type' => $type,
                'label' => match ($type) {
                    'email_received' => 'Email received',
                    'email_sent' => 'Email sent',
                    default => 'Internal note',
                },
                'description' => $message->from_email ?: $message->subject,
                'created_at' => $this->timestamp($message->occurred_at ?? $message->created_at),
            ]);
        }

        return $events
            ->sortBy('created_at')
            ->values()
            ->all();
    }

    private function mapFolder(ConversationFolder $folder, bool $includeCount = true): array
    {
        $payload = [
            'id' => $folder->id,
            'name' => (string) $folder->name,
            'type' => (string) ($folder->type ?? 'custom'),
            'color' => $folder->color,
            'description' => $folder->description,
            'rule' => $folder->rule,
        ];

        if ($includeCount) {
            $pivotCount = $folder->conversations()
                ->where('scope', $this->workspaceScope())
                ->when(
                    $this->workspaceScope() === ReachConversationMailboxService::SCOPE_GYM,
                    fn (Builder $query) => $query->where('gym_id', $this->currentGymId()),
                    fn (Builder $query) => $query->whereNull('gym_id'),
                )
                ->count();

            $payload['count'] = $pivotCount > 0 ? $pivotCount : $this->smartFolderCount($folder);
        }

        return $payload;
    }

    private function ensureDefaultFolders(): void
    {
        if ($this->scopedFoldersQuery()->exists()) {
            return;
        }

        $scope = $this->workspaceScope();
        $gymId = $scope === ReachConversationMailboxService::SCOPE_GYM ? $this->currentGymId() : null;
        $userId = request()->user()?->id;

        foreach ($this->defaultFolderDefinitions() as $definition) {
            ConversationFolder::query()->create([
                'name' => $definition['name'],
                'slug' => $this->uniqueFolderSlug($definition['name']),
                'scope' => $scope,
                'gym_id' => $gymId,
                'type' => 'customer',
                'color' => $definition['color'],
                'description' => $definition['description'],
                'rule' => $definition['rule'],
                'created_by' => $userId,
            ]);
        }
    }

    /**
     * @return array<int,array{name:string,color:string,description:string,rule:?array<string,string>}>
     */
    private function defaultFolderDefinitions(): array
    {
        if ($this->workspaceScope() === ReachConversationMailboxService::SCOPE_GYM) {
            return [
                ['name' => 'All Customers', 'color' => 'purple', 'description' => 'All member and prospect conversations', 'rule' => null],
                ['name' => 'Support', 'color' => 'green', 'description' => 'Support requests and inquiries', 'rule' => ['field' => 'category', 'operator' => 'contains', 'value' => 'support']],
                ['name' => 'Billing', 'color' => 'yellow', 'description' => 'Payments, invoices and billing messages', 'rule' => ['field' => 'category', 'operator' => 'contains', 'value' => 'billing']],
                ['name' => 'Leads', 'color' => 'cyan', 'description' => 'New leads and prospects', 'rule' => ['field' => 'category', 'operator' => 'contains', 'value' => 'lead']],
            ];
        }

        return [
            ['name' => 'All Gyms', 'color' => 'purple', 'description' => 'All active and onboarded gyms', 'rule' => null],
            ['name' => 'Onboarding', 'color' => 'blue', 'description' => 'Gym onboarding pipeline', 'rule' => ['field' => 'status', 'operator' => '=', 'value' => 'onboarding']],
            ['name' => 'Premium Gyms', 'color' => 'green', 'description' => 'High-tier / Premium plan gyms', 'rule' => ['field' => 'plan', 'operator' => '=', 'value' => 'premium']],
            ['name' => 'Support', 'color' => 'orange', 'description' => 'Support tickets and inquiries', 'rule' => ['field' => 'category', 'operator' => 'contains', 'value' => 'support']],
            ['name' => 'Billing & Payments', 'color' => 'yellow', 'description' => 'Invoices, payments and billing', 'rule' => ['field' => 'category', 'operator' => 'contains', 'value' => 'billing']],
            ['name' => 'Churn Prevention', 'color' => 'red', 'description' => 'At-risk gyms and win-backs', 'rule' => ['field' => 'category', 'operator' => 'contains', 'value' => 'churn']],
            ['name' => 'Leads', 'color' => 'cyan', 'description' => 'New leads and prospects', 'rule' => ['field' => 'category', 'operator' => 'contains', 'value' => 'lead']],
        ];
    }

    private function smartFolderCount(ConversationFolder $folder): int
    {
        $rule = is_array($folder->rule) ? $folder->rule : null;
        $query = $this->baseConversationQuery();

        if ($rule === null) {
            return str_starts_with((string) $folder->slug, 'all-') ? $query->count() : 0;
        }

        $field = strtolower((string) ($rule['field'] ?? ''));
        $value = strtolower((string) ($rule['value'] ?? ''));
        if ($value === '') {
            return 0;
        }

        return match ($field) {
            'category' => $query->where('category', 'like', '%'.$value.'%')->count(),
            'status' => $query->where('status', $value)->count(),
            'plan' => $query->whereHas('customer.gymPackage', fn (Builder $package) => $package->where('name', 'like', '%'.$value.'%'))->count(),
            default => 0,
        };
    }

    private function restoreConversationToFolder(ReachConversation $conversation, string $folder): void
    {
        $folder = strtolower(trim($folder));

        if (str_starts_with($folder, 'custom:')) {
            $folderId = (int) Str::after($folder, 'custom:');
            if ($this->scopedFoldersQuery()->whereKey($folderId)->exists()) {
                $this->applyFolder($conversation, $folder);

                return;
            }

            $folder = $this->fallbackRestoreFolder($conversation);
        }

        if (! in_array($folder, self::STANDARD_FOLDERS, true)) {
            $folder = $this->fallbackRestoreFolder($conversation);
        }

        $this->applyFolder($conversation, $folder);
    }

    private function fallbackRestoreFolder(ReachConversation $conversation): string
    {
        $hasInbound = $conversation->messages()
            ->withoutGlobalScope('gym')
            ->where('kind', 'message')
            ->where('direction', 'inbound')
            ->exists();

        if ($hasInbound) {
            return 'inbox';
        }

        $hasOutbound = $conversation->messages()
            ->withoutGlobalScope('gym')
            ->where('kind', 'message')
            ->where('direction', 'outbound')
            ->exists();

        return $hasOutbound ? 'sent' : 'inbox';
    }

    private function applyFolder(ReachConversation $conversation, string $folder): void
    {
        $folder = strtolower(trim($folder));

        if (str_starts_with($folder, 'custom:')) {
            $folderId = (int) Str::after($folder, 'custom:');
            $customFolder = $this->scopedFoldersQuery()->findOrFail($folderId);
            $conversation->folders()->syncWithoutDetaching([$customFolder->id]);
            $conversation->forceFill(['folder' => 'inbox'])->save();

            return;
        }

        abort_unless(in_array($folder, array_merge(self::STANDARD_FOLDERS, ['starred', 'snoozed']), true), 422);

        if ($folder === 'starred') {
            $conversation->forceFill(['is_starred' => true])->save();

            return;
        }

        if ($folder === 'snoozed') {
            $conversation->forceFill(['is_snoozed' => true])->save();

            return;
        }

        $conversation->forceFill([
            'folder' => $folder,
            'is_snoozed' => false,
        ])->save();
    }

    private function recordConversationEvent(
        ReachConversation $conversation,
        string $type,
        string $label,
        ?string $description = null,
        ?int $userId = null,
    ): void {
        $conversation->messages()->create([
            'gym_id' => $conversation->gym_id,
            'direction' => 'internal',
            'kind' => 'event',
            'event_type' => $type,
            'from_email' => null,
            'from_name' => null,
            'subject' => $label,
            'text_body' => $description,
            'metadata' => [
                'label' => $label,
                'description' => $description,
            ],
            'created_by_user_id' => $userId,
            'occurred_at' => now(),
        ]);

        $conversation->forceFill([
            'has_events' => true,
            'last_event_at' => now(),
        ])->save();
    }

    private function conversationDisplayId(ReachConversation $conversation): string
    {
        $createdAt = $conversation->created_at instanceof Carbon ? $conversation->created_at : now();

        return 'CONV-'.$createdAt->year.'-'.$conversation->id;
    }

    private function folderValue(ReachConversation $conversation): string
    {
        if ($conversation->trashed()) {
            return 'deleted';
        }

        if ($conversation->relationLoaded('folders') && $conversation->folders->isNotEmpty()) {
            return 'custom:'.$conversation->folders->first()->id;
        }

        return (string) ($conversation->folder ?? 'inbox');
    }

    /**
     * @param  array<int,mixed>|null  $addresses
     * @return array<int,string>
     */
    private function addressEmails(?array $addresses): array
    {
        if (! is_array($addresses)) {
            return [];
        }

        return collect($addresses)
            ->map(fn ($address): ?string => is_array($address) ? strtolower(trim((string) ($address['email'] ?? ''))) : null)
            ->filter()
            ->values()
            ->all();
    }

    private function timestamp(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        try {
            return Carbon::parse((string) $value)->format(DATE_ATOM);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int,mixed>  $values
     */
    private function firstNonEmpty(array $values): string
    {
        foreach ($values as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                return $value;
            }
        }

        return 'Unknown';
    }

    private function initials(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return 'NA';
        }

        $parts = preg_split('/[\s._-]+/', $value) ?: [];
        $initials = collect($parts)
            ->filter()
            ->take(2)
            ->map(fn (string $part): string => Str::upper(Str::substr($part, 0, 1)))
            ->implode('');

        return $initials !== '' ? $initials : Str::upper(Str::substr($value, 0, 2));
    }

    private function uniqueFolderSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'folder';
        $slug = $base;
        $suffix = 2;

        while (ConversationFolder::query()
            ->when($ignoreId !== null, fn (Builder $query) => $query->where('id', '!=', $ignoreId))
            ->where('slug', $slug)
            ->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
