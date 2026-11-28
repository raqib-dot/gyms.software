<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ReachConversationsComposerSourceTest extends TestCase
{
    public function test_composer_source_contains_auto_resize_attachment_and_reply_action_hooks(): void
    {
        $composer = @file_get_contents(dirname(__DIR__, 2) . '/resources/js/reach-conversations/components/ReplyComposer.tsx') ?: '';
        $hook = @file_get_contents(dirname(__DIR__, 2) . '/resources/js/reach-conversations/hooks/useAutoResizeTextarea.ts') ?: '';

        $this->assertStringContainsString('useAutoResizeTextarea', $composer . $hook);
        $this->assertStringContainsString('attachments[]', $composer);
        $this->assertStringContainsString('replyAction', $composer);
        $this->assertStringContainsString('Replying as', $composer);
        $this->assertTrue(
            str_contains($composer, 'sticky bottom-0') || str_contains($composer, 'fixed bottom-0'),
            'Expected mobile-safe bottom-pinned composer behavior.'
        );
    }
}
