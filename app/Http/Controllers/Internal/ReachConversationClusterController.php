<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Services\ReachConversationMailboxService;
use App\Services\TenantContext;
use App\Support\ReachInboundAttachments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReachConversationClusterController extends Controller
{
    public function inboundSync(Request $request, ReachConversationMailboxService $mailbox): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Inbound conversation sync is intended for client nodes only.',
            ], 400);
        }

        $validated = $request->validate([
            'provider_message_id' => ['required', 'string', 'max:255'],
            'gym_uuid' => ['required', 'uuid'],
            'scope' => ['required', 'string', 'in:gym,platform'],
            'inbound_mode' => ['nullable', 'string', 'max:255'],
            'inbound_domain' => ['nullable', 'string', 'max:255'],
            'recipient_email' => ['nullable', 'email:rfc', 'max:255'],
            'from_email' => ['nullable', 'email:rfc', 'max:255'],
            'from_name' => ['nullable', 'string', 'max:255'],
            'subject' => ['nullable', 'string', 'max:255'],
            'folder' => ['nullable', 'string', 'max:40'],
            'category' => ['nullable', 'string', 'max:255'],
            'to_addresses' => ['nullable', 'array'],
            'cc_addresses' => ['nullable', 'array'],
            'bcc_addresses' => ['nullable', 'array'],
            'reply_to_addresses' => ['nullable', 'array'],
            'text_body' => ['nullable', 'string'],
            'html_body' => ['nullable', 'string'],
            'message_id_header' => ['nullable', 'string'],
            'in_reply_to_header' => ['nullable', 'string'],
            'references_header' => ['nullable', 'string'],
            'kind' => ['required', 'string', 'in:message,event'],
            'event_type' => ['nullable', 'string', 'max:100'],
            // The admin node sends only files ReachInboundAttachments kept;
            // persistInboundPayload() checks each file again before storing.
            'attachments' => ['nullable', 'array', 'max:'.ReachInboundAttachments::MAX_FILES],
            'attachments.*' => ['array'],
            'attachments.*.filename' => ['nullable', 'string', 'max:255'],
            'attachments.*.mime_type' => ['nullable', 'string', 'max:150'],
            'attachments.*.content_id' => ['nullable', 'string', 'max:255'],
            'attachments.*.disposition' => ['nullable', 'string', 'in:inline,attachment'],
            'attachments.*.is_inline' => ['nullable', 'boolean'],
            'attachments.*.size' => ['nullable', 'integer', 'min:0', 'max:'.ReachInboundAttachments::MAX_FILE_BYTES],
            'attachments.*.content_base64' => ['required', 'string', 'max:'.ReachInboundAttachments::maxBase64Length()],
            'metadata' => ['nullable', 'array'],
        ]);

        $gym = Gym::query()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym instanceof Gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym not found for inbound conversation sync.',
            ], 404);
        }

        TenantContext::setCurrentGym((int) $gym->id);

        $matchedConversation = $mailbox->resolveConversationForInbound(
            scope: ReachConversationMailboxService::SCOPE_GYM,
            gymId: (int) $gym->id,
            recipientEmail: (string) ($validated['recipient_email'] ?? ''),
            inReplyToHeader: $validated['in_reply_to_header'] ?? null,
            referencesHeader: $validated['references_header'] ?? null,
        );

        $conversation = $mailbox->persistInboundPayload([
            'scope' => ReachConversationMailboxService::SCOPE_GYM,
            'gym_id' => (int) $gym->id,
            'matched_conversation_uuid' => $matchedConversation?->uuid,
            'inbound_mode' => $validated['inbound_mode'] ?? null,
            'inbound_domain' => $validated['inbound_domain'] ?? null,
            'recipient_email' => $validated['recipient_email'] ?? null,
            'from_email' => $validated['from_email'] ?? null,
            'from_name' => $validated['from_name'] ?? null,
            'subject' => $validated['subject'] ?? null,
            'folder' => $validated['folder'] ?? 'inbox',
            'category' => $validated['category'] ?? null,
            'to_addresses' => $validated['to_addresses'] ?? [],
            'cc_addresses' => $validated['cc_addresses'] ?? [],
            'bcc_addresses' => $validated['bcc_addresses'] ?? [],
            'reply_to_addresses' => $validated['reply_to_addresses'] ?? [],
            'text_body' => $validated['text_body'] ?? '',
            'html_body' => $validated['html_body'] ?? '',
            'provider_message_id' => (string) $validated['provider_message_id'],
            'message_id_header' => $validated['message_id_header'] ?? null,
            'in_reply_to_header' => $validated['in_reply_to_header'] ?? null,
            'references_header' => $validated['references_header'] ?? null,
            'kind' => (string) $validated['kind'],
            'event_type' => $validated['event_type'] ?? null,
            'attachments' => $validated['attachments'] ?? [],
            'metadata' => $validated['metadata'] ?? [],
        ]);

        return response()->json([
            'success' => true,
            'conversation_uuid' => $conversation?->uuid,
        ]);
    }
}
