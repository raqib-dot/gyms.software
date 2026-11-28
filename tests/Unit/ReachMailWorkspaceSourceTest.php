<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ReachMailWorkspaceSourceTest extends TestCase
{
    public function test_workspace_source_contains_required_modes_and_panels(): void
    {
        $root = dirname(__DIR__, 2);
        $workspace = (@file_get_contents($root . '/resources/js/reach-mail/ReachMailWorkspace.tsx') ?: '')
            . (@file_get_contents($root . '/resources/js/reach-mail/components/MailShell.tsx') ?: '');

        foreach (['inbox', 'sent', 'junk', 'compose'] as $mode) {
            $this->assertStringContainsString($mode, $workspace);
        }

        $this->assertStringContainsString('CustomerFoldersPanel', $workspace);
        $this->assertStringContainsString('ComposeMailPanel', $workspace);
        $this->assertStringContainsString('ConversationDetailPanel', $workspace);
    }

    public function test_conversation_views_keep_approved_live_workspace_and_existing_route_usage(): void
    {
        $root = dirname(__DIR__, 2);
        $sources = '';
        foreach ([
            '/resources/js/reach-mail/components/MailShell.tsx',
            '/resources/js/reach-mail/components/MailSidebar.tsx',
            '/resources/js/reach-mail/components/MailList.tsx',
            '/resources/js/reach-mail/components/EmailPreview.tsx',
            '/resources/js/reach-mail/components/ConversationDetailPanel.tsx',
            '/resources/js/reach-mail/components/CustomerFoldersPanel.tsx',
        ] as $path) {
            $sources .= @file_get_contents($root.$path) ?: '';
        }

        foreach (['Customer Folders', 'Quick Reply'] as $label) {
            $this->assertStringContainsString($label, $sources);
        }
        $this->assertStringNotContainsString('Activity Timeline', $sources);
        $this->assertStringNotContainsString('Customer Snapshot', $sources);
        $this->assertStringNotContainsString('Conversation Details', $sources);

        $this->assertStringContainsString('EmailPreview', $sources);
        $this->assertStringContainsString('getConversationPreview', $sources);
        $this->assertStringContainsString('reach-mail-detail-scroll', $sources);
        $this->assertStringContainsString('reach-mail-email-preview-card', $sources);
        $this->assertStringContainsString('conversation.displayRoute', $sources);
        $this->assertStringContainsString('attachment.downloadUrl', $sources);
    }

    public function test_inbox_view_uses_live_api_hooks_without_production_mock_rows(): void
    {
        $root = dirname(__DIR__, 2);
        $workspace = @file_get_contents($root . '/resources/js/reach-mail/ReachMailWorkspace.tsx') ?: '';
        $shell = @file_get_contents($root . '/resources/js/reach-mail/components/MailShell.tsx') ?: '';
        $list = @file_get_contents($root . '/resources/js/reach-mail/components/MailList.tsx') ?: '';
        $detail = @file_get_contents($root . '/resources/js/reach-mail/components/ConversationDetailPanel.tsx') ?: '';
        $hooks = @file_get_contents($root . '/resources/js/reach-mail/hooks/useConversations.ts') ?: '';
        $api = @file_get_contents($root . '/resources/js/reach-mail/services/conversationsApi.ts') ?: '';

        foreach ([
            'useConversations',
            'useConversation(',
            'useConversationFolders',
            'useSendReply',
            'useSendEmail',
            'useSaveDraft',
            'useMoveConversation',
            'useDeleteConversation',
            'useRestoreConversation',
            'useForceDeleteConversation',
            'unreadOnly',
            'unread: unreadOnly',
            'onUnreadOnlyChange',
            'Manage folders',
            'reach-mail-list-toggle',
            'reach-mail-list-overlay',
        ] as $needle) {
            $this->assertStringContainsString($needle, $workspace . $shell . $list . $detail . $hooks . $api);
        }

        foreach ([
            'ConversationInsightsPanel',
            'reach-mail-insights-panel',
            'Activity Timeline',
            'Customer Snapshot',
            '<MailMetrics',
            'MailMetrics',
            'useConversationMetrics',
            'fetchConversationMetrics',
            'ReachMailMetrics',
            '/api/admin/conversations/metrics',
            'Conversation Details',
            'SAMPLE_INBOX_CONVERSATIONS',
            'sample-premium-fitness-kiosk-pin',
            '5687 9021',
            'Kiosk_Setup_Screenshot.png',
        ] as $needle) {
            $this->assertStringNotContainsString($needle, $workspace . $shell . $list . $detail . $hooks . $api);
        }

        $this->assertStringContainsString('is-folders-open', $shell);
        $this->assertStringNotContainsString('<CustomerFoldersPanel />', $shell);
    }

    public function test_deleted_folder_source_contains_live_restore_and_force_delete_wiring(): void
    {
        $root = dirname(__DIR__, 2);
        $sources = '';
        foreach ([
            '/resources/js/reach-mail/ReachMailWorkspace.tsx',
            '/resources/js/reach-mail/components/MailShell.tsx',
            '/resources/js/reach-mail/components/MailSidebar.tsx',
            '/resources/js/reach-mail/components/ConversationDetailPanel.tsx',
            '/resources/js/reach-mail/hooks/useConversations.ts',
            '/resources/js/reach-mail/services/conversationsApi.ts',
            '/resources/js/reach-mail/types.ts',
        ] as $path) {
            $sources .= @file_get_contents($root.$path) ?: '';
        }

        foreach ([
            'Deleted',
            "id: 'deleted'",
            'Trash2',
            'forceDeleteConversation',
            'useForceDeleteConversation',
            'onRestoreConversation',
            'onForceDeleteConversation',
            'Restore this conversation before replying.',
            'This conversation is in Deleted.',
            'Delete forever',
            'deletedAt',
            'deletedFromFolder',
        ] as $needle) {
            $this->assertStringContainsString($needle, $sources);
        }
    }

    public function test_inbox_source_removes_right_sidebar_panels_and_metrics(): void
    {
        $root = dirname(__DIR__, 2);
        $sources = '';
        foreach ([
            '/resources/js/reach-mail/ReachMailWorkspace.tsx',
            '/resources/js/reach-mail/index.tsx',
            '/resources/js/reach-mail/types.ts',
            '/resources/js/reach-mail/hooks/useConversations.ts',
            '/resources/js/reach-mail/services/conversationsApi.ts',
            '/resources/js/reach-mail/components/MailShell.tsx',
            '/resources/js/reach-mail/components/MailSidebar.tsx',
            '/resources/js/reach-mail/components/ConversationDetailPanel.tsx',
        ] as $path) {
            $sources .= @file_get_contents($root.$path) ?: '';
        }

        foreach ([
            'reach-mail-conversation-grid',
            'ConversationDetailPanel',
        ] as $needle) {
            $this->assertStringContainsString($needle, $sources);
        }

        foreach ([
            'ConversationInsightsPanel',
            'reach-mail-insights-panel',
            'Activity Timeline',
            'Customer Snapshot',
            '/api/admin/conversations/metrics',
            'useConversationMetrics',
            'fetchConversationMetrics',
            'ReachMailMetrics',
            'MailMetrics',
            'Conversation Details',
        ] as $needle) {
            $this->assertStringNotContainsString($needle, $sources);
        }
    }

    public function test_inbox_shell_renders_conversation_grid_without_right_sidebar_or_metrics(): void
    {
        $root = dirname(__DIR__, 2);
        $shell = @file_get_contents($root . '/resources/js/reach-mail/components/MailShell.tsx') ?: '';

        foreach ([
            'reach-mail-conversation-grid',
        ] as $needle) {
            $this->assertStringContainsString($needle, $shell);
        }

        $this->assertStringNotContainsString('ConversationInsightsPanel', $shell);
        $this->assertStringNotContainsString('reach-mail-insights-panel', $shell);
        $this->assertStringNotContainsString('<MailMetrics', $shell);
        $this->assertStringNotContainsString('metrics={metrics}', $shell);
    }

    public function test_compose_view_keeps_existing_send_search_and_template_wiring(): void
    {
        $root = dirname(__DIR__, 2);
        $compose = @file_get_contents($root . '/resources/js/reach-mail/components/ComposeMailPanel.tsx') ?: '';
        $hook = @file_get_contents($root . '/resources/js/reach-mail/hooks/useRecipientSearch.ts') ?: '';

        $this->assertStringContainsString('recipient_ids[]', $compose);
        $this->assertStringContainsString('name="subject"', $compose);
        $this->assertStringContainsString('name="body"', $compose);
        $this->assertStringContainsString('compose.routes.send', $compose);
        $this->assertStringContainsString('compose.routes.search', $hook);
        $this->assertStringContainsString('Load Template', $compose);
        $this->assertStringContainsString('Send Email', $compose);
    }

}
