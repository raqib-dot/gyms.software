<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ReachConversationWorkspaceBladeShellTest extends TestCase
{
    public function test_shared_workspace_blade_uses_react_mount_shell(): void
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/resources/views/reach/conversations/_workspace.blade.php');

        $this->assertIsString($content);
        $this->assertStringContainsString('reach-mail-root', $content);
        $this->assertStringContainsString('reach-mail-payload', $content);
        $this->assertStringContainsString('workspacePayload', $content);
    }

    public function test_admin_and_owner_conversation_pages_both_include_the_shared_workspace(): void
    {
        $adminContent = file_get_contents(dirname(__DIR__, 2) . '/resources/views/admin/reach/conversations/index.blade.php');
        $ownerContent = file_get_contents(dirname(__DIR__, 2) . '/resources/views/reach/conversations/index.blade.php');

        $this->assertIsString($adminContent);
        $this->assertIsString($ownerContent);

        $this->assertStringContainsString("@include('reach.conversations._workspace')", $adminContent);
        $this->assertStringContainsString("@include('reach.conversations._workspace')", $ownerContent);
    }

    public function test_send_email_view_uses_react_mail_workspace_shell(): void
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/resources/views/admin/reach/send-email/index.blade.php');

        $this->assertIsString($content);
        $this->assertStringContainsString("@include('reach.conversations._workspace')", $content);
        $this->assertStringNotContainsString('recipient-search', $content);
        $this->assertStringNotContainsString('template-load-btn', $content);
        $this->assertStringNotContainsString('fetch(`{{ route', $content);
    }
}
