<?php

namespace Tests\Unit;

use App\Models\ReachConversation;
use App\Models\ReachConversationAttachment;
use App\Models\ReachConversationMessage;
use App\Support\ReachConversationWorkspacePayload;
use Illuminate\Pagination\LengthAwarePaginator;
use Tests\TestCase;

class ReachConversationWorkspacePayloadTest extends TestCase
{
    public function test_attachment_route_template_uses_a_safe_placeholder_for_conversation_download_routes(): void
    {
        $adminTemplate = ReachConversationWorkspacePayload::attachmentRouteTemplate('admin.reach.conversations.attachments.download');
        $gymTemplate = ReachConversationWorkspacePayload::attachmentRouteTemplate('reach.conversations.attachments.download');

        $this->assertStringContainsString('__ATTACHMENT__', $adminTemplate);
        $this->assertStringContainsString('__ATTACHMENT__', $gymTemplate);
        $this->assertStringContainsString('/admin/reach/conversations/attachments/__ATTACHMENT__', $adminTemplate);
        $this->assertStringContainsString('/reach/conversations/attachments/__ATTACHMENT__', $gymTemplate);
    }

    public function test_workspace_payload_normalizes_conversations_and_selected_thread_for_admin_scope(): void
    {
        $conversation = new ReachConversation([
            'id' => 10,
            'uuid' => 'conversation-uuid',
            'scope' => 'platform',
            'external_name' => 'Said',
            'external_email' => 'said@example.com',
            'subject' => 'Dashboard issue',
            'preview' => 'The dashboard is not working',
            'unread_count' => 2,
            'recipient_email' => 'help@gyms.software',
            'has_events' => true,
            'last_message_at' => now()->subHour(),
            'last_event_at' => now()->subMinutes(30),
            'last_inbound_at' => now()->subMinutes(90),
        ]);

        $message = new ReachConversationMessage([
            'id' => 44,
            'uuid' => 'message-uuid',
            'direction' => 'inbound',
            'kind' => 'message',
            'event_type' => null,
            'from_name' => 'Said',
            'from_email' => 'said@example.com',
            'to_addresses' => [
                ['email' => 'help@gyms.software', 'name' => 'Gyms Software Support'],
            ],
            'reply_to_addresses' => [
                ['email' => 'reply@gyms.software', 'name' => 'Gyms Software Replies'],
            ],
            'text_body' => 'Can you please help?',
            'html_body' => '<p>Can you please help?</p>',
            'occurred_at' => now()->subMinutes(55),
        ]);

        $attachment = new ReachConversationAttachment([
            'id' => 99,
            'uuid' => 'attachment-uuid',
            'filename' => 'screenshot.png',
            'mime_type' => 'image/png',
            'size' => 102400,
            'disk' => 'private',
            'path' => 'reach/conversations/screenshot.png',
            'is_inline' => false,
        ]);

        $message->setRelation('attachments', collect([$attachment]));
        $conversation->setRelation('messages', collect([$message]));

        $paginator = new LengthAwarePaginator(
            collect([$conversation]),
            1,
            20,
            1,
            ['path' => '/admin/reach/conversations']
        );

        $payload = ReachConversationWorkspacePayload::make([
            'scope' => 'admin',
            'folder' => 'inbox',
            'search' => 'said',
            'conversations' => $paginator,
            'selectedConversation' => $conversation,
            'replySubject' => 'Re: Dashboard issue',
            'showAdminColumns' => true,
            'routes' => [
                'index' => route('admin.reach.conversations.index'),
                'show' => route('admin.reach.conversations.show', ['conversation' => 'conversation-uuid']),
                'reply' => route('admin.reach.conversations.reply', ['conversation' => 'conversation-uuid']),
                'attachment' => route('admin.reach.conversations.attachments.download', ['attachment' => 'attachment-uuid']),
            ],
        ]);

        $this->assertSame('admin', $payload['scope']);
        $this->assertSame('inbox', $payload['folder']);
        $this->assertSame('said', $payload['search']);
        $this->assertSame('conversation-uuid', $payload['selectedConversationId']);
        $this->assertTrue($payload['showAdminColumns']);
        $this->assertCount(1, $payload['conversations']);
        $this->assertSame('Said', $payload['conversations'][0]['name']);
        $this->assertSame('said@example.com', $payload['conversations'][0]['email']);
        $this->assertSame(2, $payload['conversations'][0]['unreadCount']);
        $this->assertSame('message-uuid', $payload['selectedConversation']['messages'][0]['id']);
        $this->assertSame('Can you please help?', $payload['selectedConversation']['messages'][0]['body']);
        $this->assertSame('help@gyms.software', $payload['selectedConversation']['messages'][0]['toAddresses'][0]['email']);
        $this->assertSame('Gyms Software Support', $payload['selectedConversation']['messages'][0]['toAddresses'][0]['name']);
        $this->assertSame('reply@gyms.software', $payload['selectedConversation']['messages'][0]['replyToAddresses'][0]['email']);
        $this->assertSame('attachment-uuid', $payload['selectedConversation']['messages'][0]['attachments'][0]['id']);
        $this->assertSame('screenshot.png', $payload['selectedConversation']['messages'][0]['attachments'][0]['filename']);
        $this->assertStringContainsString('/admin/reach/conversations', $payload['routes']['index']);
        $this->assertStringContainsString('/admin/reach/conversations/conversation-uuid/reply', $payload['routes']['reply']);
        $this->assertStringContainsString('/admin/reach/conversations/conversation-uuid', $payload['conversations'][0]['displayRoute']);
    }
}
