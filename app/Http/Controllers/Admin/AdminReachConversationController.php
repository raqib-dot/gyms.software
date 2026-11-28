<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\ReachConversationReplyMail;
use App\Models\ReachConversation;
use App\Models\ReachConversationAttachment;
use App\Models\ReachConversationMessage;
use App\Models\ReachEmailCampaign;
use App\Services\GymMailSenderResolver;
use App\Services\ReachConversationAliasService;
use App\Services\ReachConversationMailboxService;
use App\Services\StoredFileDownloadResponder;
use App\Support\ReachConversationWorkspacePayload;
use App\Support\ReachMailWorkspacePayload;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;

class AdminReachConversationController extends Controller
{
    use ReadsScalarQueryInput;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', ReachEmailCampaign::class);

        return $this->renderIndex($request);
    }

    public function show(
        Request $request,
        ReachConversation $conversation,
        ReachConversationMailboxService $mailbox,
    ): View {
        $this->authorize('viewAny', ReachEmailCampaign::class);
        abort_unless((string) $conversation->scope === ReachConversationMailboxService::SCOPE_PLATFORM, 404);
        $mailbox->markConversationRead($conversation);

        return $this->renderIndex(
            $request,
            ReachConversation::query()->withoutGlobalScope('gym')->where('id', $conversation->id)->firstOrFail()
        );
    }

    public function reply(
        Request $request,
        ReachConversation $conversation,
        ReachConversationMailboxService $mailbox,
    ): RedirectResponse {
        $this->authorize('viewAny', ReachEmailCampaign::class);
        abort_unless((string) $conversation->scope === ReachConversationMailboxService::SCOPE_PLATFORM, 404);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:50000'],
            'subject' => ['nullable', 'string', 'max:255'],
            'attachments' => ['nullable', 'array'],
            'attachments.*' => ['file', 'max:10240'],
        ]);

        $replyTo = $mailbox->ensureConversationAlias($conversation) ?? $conversation->recipient_email;
        $defaultReplySubject = $mailbox->preferredReplySubject($conversation);
        $subject = $mailbox->preferredReplySubject($conversation, $validated['subject'] ?? null);
        $subjectWasCustomized = is_string($validated['subject'] ?? null)
            && trim((string) $validated['subject']) !== ''
            && trim($subject) !== trim($defaultReplySubject);
        $body = trim((string) $validated['body']);
        $htmlBody = nl2br(e($body));

        $draftMessage = $mailbox->createDraftOutboundMessage($conversation, [
            'subject' => $subject,
            'text_body' => $body,
            'html_body' => $htmlBody,
            'to_addresses' => [[
                'email' => $conversation->external_email,
                'name' => $conversation->external_name,
            ]],
            'reply_to_addresses' => $replyTo ? [[
                'email' => $replyTo,
                'name' => null,
            ]] : [],
            'created_by_user_id' => $request->user()?->id,
            'metadata' => [
                'source' => 'admin_conversation_reply',
                'subject_was_customized' => $subjectWasCustomized,
            ],
        ]);

        $mailbox->persistDraftAttachments($draftMessage, collect($request->file('attachments', []))
            ->map(fn ($file): array => [
                'uploaded_file' => $file,
            ])
            ->all());

        $latestOutbound = ReachConversationMessage::query()
            ->withoutGlobalScope('gym')
            ->where('reach_conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->whereNotNull('message_id_header')
            ->orderByDesc('id')
            ->first();

        // The outgoing email quotes the previous message like a normal mail
        // client; the stored draft keeps only the typed reply.
        $quoted = $mailbox->quotedReplyHistory($conversation, $draftMessage->id);
        $mailable = new ReachConversationReplyMail(
            $subject,
            $quoted ? $htmlBody.'<br><br>'.$quoted['html'] : $htmlBody,
            $quoted ? $body."\n\n".$quoted['text'] : $body,
        );
        // We are writing, often to a gym owner. Without this the owner's own
        // gym mailbox is found from their address and becomes the sender.
        $mailable->with(GymMailSenderResolver::FORCE_PLATFORM_DATA_KEY, true);
        if (is_string($replyTo) && trim($replyTo) !== '') {
            $mailable->replyTo(trim($replyTo));
        }

        foreach ($draftMessage->attachments as $attachment) {
            $mailable->attachFromStorageDisk(
                (string) $attachment->disk,
                (string) $attachment->path,
                $attachment->filename
            );
        }

        $mailable->withSymfonyMessage(function (\Symfony\Component\Mime\Email $message) use ($mailbox, $conversation, $draftMessage, $latestOutbound): void {
            $mailbox->stampOutgoingHeaders($message, $conversation, $draftMessage);

            $headers = $message->getHeaders();
            if ($latestOutbound instanceof ReachConversationMessage && is_string($latestOutbound->message_id_header) && trim($latestOutbound->message_id_header) !== '') {
                $headers->addTextHeader('In-Reply-To', trim((string) $latestOutbound->message_id_header));

                $references = trim((string) ($latestOutbound->references_header ?: $latestOutbound->message_id_header));
                if ($references !== '') {
                    if (! str_contains($references, trim((string) $latestOutbound->message_id_header))) {
                        $references = trim($references.' '.trim((string) $latestOutbound->message_id_header));
                    }

                    $headers->addTextHeader('References', $references);
                }
            }
        });

        Mail::to((string) $conversation->external_email)->send($mailable);

        return redirect()
            ->route('admin.reach.conversations.show', $conversation)
            ->with('success', 'Reply sent.');
    }

    public function downloadAttachment(
        string $attachment,
        StoredFileDownloadResponder $downloads,
    ): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $this->authorize('viewAny', ReachEmailCampaign::class);

        $record = ReachConversationAttachment::query()
            ->withoutGlobalScope('gym')
            ->where('uuid', $attachment)
            ->firstOrFail();
        $record->loadMissing('message.conversation');

        abort_unless(
            $record->message
                && $record->message->conversation
                && (string) $record->message->conversation->scope === ReachConversationMailboxService::SCOPE_PLATFORM,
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

    private function renderIndex(Request $request, ?ReachConversation $selectedConversation = null): View
    {
        $folder = $this->normalizeFolder($this->scalarInput($request, 'folder', 'inbox'));
        $search = trim($this->scalarInput($request, 'q', ''));

        $conversations = ReachConversation::query()
            ->withoutGlobalScope('gym')
            ->where('scope', ReachConversationMailboxService::SCOPE_PLATFORM)
            ->whereNull('gym_id')
            ->when($folder === 'events', fn ($query) => $query->where('has_events', true)->orderByDesc('last_event_at'))
            ->when($folder !== 'events', fn ($query) => $query->orderByDesc('last_message_at'))
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($subQuery) use ($search): void {
                    $subQuery->where('subject', 'like', '%'.$search.'%')
                        ->orWhere('external_email', 'like', '%'.$search.'%')
                        ->orWhere('recipient_email', 'like', '%'.$search.'%')
                        ->orWhere('preview', 'like', '%'.$search.'%');
                });
            })
            ->paginate(20)
            ->withQueryString();

        if ($selectedConversation instanceof ReachConversation) {
            $selectedConversation->load([
                'messages' => function ($query) use ($folder): void {
                    $query->withoutGlobalScope('gym')
                        ->when($folder === 'events', fn ($builder) => $builder->where('kind', 'event'))
                        ->when($folder !== 'events', fn ($builder) => $builder->where('kind', 'message'))
                        ->with('attachments')
                        ->orderBy('occurred_at');
                },
            ]);
        }

        $conversationPayload = ReachConversationWorkspacePayload::make([
            'scope' => 'admin',
            'folder' => $folder,
            'search' => $search,
            'conversations' => $conversations,
            'selectedConversation' => $selectedConversation,
            'replySubject' => $selectedConversation instanceof ReachConversation
                ? app(ReachConversationMailboxService::class)->preferredReplySubject($selectedConversation)
                : null,
            'showAdminColumns' => true,
            'routes' => [
                'index' => route('admin.reach.conversations.index'),
                'show' => ReachConversationWorkspacePayload::conversationRouteTemplate('admin.reach.conversations.show'),
                'reply' => $selectedConversation instanceof ReachConversation
                    ? route('admin.reach.conversations.reply', $selectedConversation)
                    : null,
                'attachment' => ReachConversationWorkspacePayload::attachmentRouteTemplate('admin.reach.conversations.attachments.download'),
            ],
        ]);

        return view('admin.reach.conversations.index', [
            'workspacePayload' => ReachMailWorkspacePayload::make([
                'mode' => 'inbox',
                'scope' => 'admin',
                'csrfToken' => csrf_token(),
                'conversationPayload' => $conversationPayload,
                'routes' => [
                    'compose' => route('admin.reach.send-email.index'),
                ],
            ]),
        ]);
    }

    private function normalizeFolder(string $folder): string
    {
        return $folder === 'events' ? 'events' : 'inbox';
    }
}
