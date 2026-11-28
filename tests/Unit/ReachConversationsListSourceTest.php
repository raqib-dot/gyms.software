<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ReachConversationsListSourceTest extends TestCase
{
    public function test_list_source_contains_sticky_filters_load_more_and_mobile_touch_targets(): void
    {
        $workspace = @file_get_contents(dirname(__DIR__, 2) . '/resources/js/reach-conversations/components/ConversationListPane.tsx') ?: '';
        $list = @file_get_contents(dirname(__DIR__, 2) . '/resources/js/reach-conversations/components/ConversationList.tsx') ?: '';
        $item = @file_get_contents(dirname(__DIR__, 2) . '/resources/js/reach-conversations/components/ConversationListItem.tsx') ?: '';
        $hook = @file_get_contents(dirname(__DIR__, 2) . '/resources/js/reach-conversations/hooks/useConversationListWindow.ts') ?: '';

        $this->assertStringContainsString('sticky', $workspace . $list);
        $this->assertStringContainsString('IntersectionObserver', $hook);
        $this->assertStringContainsString('unreadCount', $list . $item);
        $this->assertTrue(
            str_contains($item, 'min-h-11') || str_contains($item, 'min-h-[44px]'),
            'Expected mobile-sized touch targets in conversation list item markup.'
        );
    }
}
