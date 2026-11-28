<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ReachConversationsMountSourceTest extends TestCase
{
    public function test_app_bundle_registers_the_reach_mail_workspace_mount(): void
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/resources/js/app.js');

        $this->assertIsString($content);
        $this->assertStringContainsString('reach-mail-root', $content);
        $this->assertStringContainsString('initReachMailWorkspace', $content);
        $this->assertStringContainsString("./reach-mail/index.tsx", str_replace("'", '"', $content));
    }

    public function test_reach_mail_entry_reads_the_payload_mount_node_and_exports_a_mount_function(): void
    {
        $content = @file_get_contents(dirname(__DIR__, 2) . '/resources/js/reach-mail/index.tsx') ?: '';

        $this->assertStringContainsString('mountReachMailWorkspace', $content);
        $this->assertStringContainsString('reach-mail-payload', $content);
        $this->assertStringContainsString('createRoot', $content);
    }
}
