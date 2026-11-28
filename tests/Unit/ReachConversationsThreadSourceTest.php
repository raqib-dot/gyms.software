<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ReachConversationsThreadSourceTest extends TestCase
{
    public function test_thread_source_contains_mobile_back_button_sticky_header_and_message_direction_hooks(): void
    {
        $thread = @file_get_contents(dirname(__DIR__, 2) . '/resources/js/reach-conversations/components/ConversationThreadPane.tsx') ?: '';
        $header = @file_get_contents(dirname(__DIR__, 2) . '/resources/js/reach-conversations/components/ConversationThreadHeader.tsx') ?: '';
        $message = @file_get_contents(dirname(__DIR__, 2) . '/resources/js/reach-conversations/components/MessageCard.tsx') ?: '';
        $composer = @file_get_contents(dirname(__DIR__, 2) . '/resources/js/reach-conversations/components/ReplyComposer.tsx') ?: '';
        $empty = @file_get_contents(dirname(__DIR__, 2) . '/resources/js/reach-conversations/components/ConversationEmptyState.tsx') ?: '';

        $this->assertStringContainsString('Back to conversations', $thread . $header);
        $this->assertStringContainsString('sticky', $thread . $header);
        $this->assertStringContainsString('direction', $message);
        $this->assertStringContainsString('Select a conversation', $empty . $thread);
        $this->assertStringContainsString('Message history', $thread . $header);
        $this->assertStringContainsString('Conversation details', $thread . $header);
        $this->assertStringContainsString('From', $thread . $header . $message);
        $this->assertStringContainsString('To', $thread . $header . $message);
        $this->assertStringContainsString('bg-gradient-to-r from-amber-50 via-white to-orange-100', $header . $composer);
        $this->assertStringContainsString('bg-gradient-to-br from-amber-50/80 via-white to-orange-100/70', $thread);
    }
}
