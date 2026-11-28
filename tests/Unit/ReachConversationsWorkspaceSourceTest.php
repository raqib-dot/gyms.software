<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ReachConversationsWorkspaceSourceTest extends TestCase
{
    public function test_workspace_source_contains_the_responsive_split_layout_and_mobile_navigation_state(): void
    {
        $content = @file_get_contents(dirname(__DIR__, 2) . '/resources/js/reach-conversations/workspace.tsx') ?: '';

        $this->assertStringContainsString('lg:grid-cols-[380px_minmax(0,1fr)]', $content);
        $this->assertStringContainsString('md:grid-cols-[320px_minmax(0,1fr)]', $content);
        $this->assertStringContainsString('mobileView', $content);
        $this->assertStringContainsString('Back to conversations', $content);
    }
}
