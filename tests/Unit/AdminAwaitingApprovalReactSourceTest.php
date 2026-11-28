<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class AdminAwaitingApprovalReactSourceTest extends TestCase
{
    public function test_awaiting_approval_react_source_owns_light_and_dark_theme_state(): void
    {
        $root = dirname(__DIR__, 2);
        $jsxPath = $root . '/resources/js/admin-awaiting-approval/index.jsx';
        $cssPath = $root . '/resources/css/admin-awaiting-approval.css';

        $this->assertFileExists($jsxPath);
        $this->assertFileExists($cssPath);

        $jsx = file_get_contents($jsxPath);
        $css = file_get_contents($cssPath);

        $this->assertIsString($jsx);
        $this->assertIsString($css);

        $this->assertStringContainsString('data-theme', $jsx);
        $this->assertStringContainsString('theme:changed', $jsx);
        $this->assertStringContainsString('gym-software-theme', $jsx);
        $this->assertStringContainsString('[data-theme="light"]', $css);
        $this->assertStringContainsString('[data-theme="dark"]', $css);
    }

    public function test_awaiting_approval_react_source_is_modular_and_live_api_wired(): void
    {
        $root = dirname(__DIR__, 2);
        $indexPath = $root . '/resources/js/admin-awaiting-approval/index.jsx';
        $servicePath = $root . '/resources/js/admin-awaiting-approval/services/adminApprovalsApi.js';
        $hookPath = $root . '/resources/js/admin-awaiting-approval/hooks/useApprovalQueue.js';

        $componentPaths = [
            '/resources/js/admin-awaiting-approval/components/ApprovalSummaryCards.jsx',
            '/resources/js/admin-awaiting-approval/components/ApprovalAlertBanner.jsx',
            '/resources/js/admin-awaiting-approval/components/ApprovalFilterBar.jsx',
            '/resources/js/admin-awaiting-approval/components/ApprovalQueueTable.jsx',
            '/resources/js/admin-awaiting-approval/components/ApprovalSidePanel.jsx',
            '/resources/js/admin-awaiting-approval/components/ApprovalDetailsDrawer.jsx',
            '/resources/js/admin-awaiting-approval/components/ApprovalDecisionModal.jsx',
            '/resources/js/admin-awaiting-approval/components/ApprovalBadges.jsx',
            '/resources/js/admin-awaiting-approval/components/ApprovalStates.jsx',
        ];

        $this->assertFileExists($indexPath);
        $this->assertFileExists($servicePath);
        $this->assertFileExists($hookPath);

        foreach ($componentPaths as $componentPath) {
            $this->assertFileExists($root . $componentPath);
        }

        $index = file_get_contents($indexPath);
        $service = file_get_contents($servicePath);
        $hook = file_get_contents($hookPath);

        $this->assertIsString($index);
        $this->assertIsString($service);
        $this->assertIsString($hook);

        $this->assertStringContainsString('useApprovalQueue', $index);
        $this->assertStringContainsString('ApprovalDetailsDrawer', $index);
        $this->assertStringContainsString('fetchApprovalQueue', $hook);
        $this->assertStringContainsString('/api/super-admin/approvals', $service);
        $this->assertStringContainsString('syncApprovalUrl', $hook);
        $this->assertStringContainsString('approveApproval', $service);
        $this->assertStringContainsString('rejectApproval', $service);
        $this->assertStringContainsString('bulkApprovalAction', $service);
    }

    public function test_awaiting_approval_ui_refinements_keep_filters_checkboxes_and_single_row_state_polished(): void
    {
        $root = dirname(__DIR__, 2);
        $filterPath = $root . '/resources/js/admin-awaiting-approval/components/ApprovalFilterBar.jsx';
        $tablePath = $root . '/resources/js/admin-awaiting-approval/components/ApprovalQueueTable.jsx';
        $sidePanelPath = $root . '/resources/js/admin-awaiting-approval/components/ApprovalSidePanel.jsx';
        $cssPath = $root . '/resources/css/admin-awaiting-approval.css';

        $filter = file_get_contents($filterPath);
        $table = file_get_contents($tablePath);
        $sidePanel = file_get_contents($sidePanelPath);
        $css = file_get_contents($cssPath);

        $this->assertIsString($filter);
        $this->assertIsString($table);
        $this->assertIsString($sidePanel);
        $this->assertIsString($css);

        foreach (['role', 'gym', 'status', 'risk', 'sort'] as $control) {
            $this->assertStringContainsString("control=\"{$control}\"", $filter);
            $this->assertStringContainsString(".aap-select-control.is-{$control}", $css);
        }

        $this->assertStringContainsString('min-width: 300px', $css);
        $this->assertStringContainsString('min-width: 132px', $css);
        $this->assertStringContainsString('min-width: 150px', $css);
        $this->assertStringContainsString('min-width: 155px', $css);
        $this->assertStringContainsString('min-width: 145px', $css);
        $this->assertStringContainsString('min-width: 165px', $css);
        $this->assertStringContainsString('min-width: 150px', $css);
        $this->assertStringContainsString('white-space: nowrap', $css);
        $this->assertStringNotContainsString('grid-template-columns: minmax(240px, 1.25fr) repeat(5, minmax(128px, 0.48fr));', $css);

        $this->assertStringContainsString('appearance: none', $css);
        $this->assertStringContainsString('background-color: transparent', $css);
        $this->assertStringContainsString('background-color: var(--aap-blue)', $css);
        $this->assertStringContainsString('aria-label={`Select ${approval.user?.name || approval.user?.email || \'approval request\'}`}', $table);

        $this->assertStringContainsString('aap-row-context', $table);
        $this->assertStringContainsString('Waiting for admin review', $table);
        $this->assertStringContainsString('aap-package-warning', $table);
        $this->assertStringContainsString('aap-pagination button:disabled:hover', $css);
        $this->assertStringContainsString('min-width: 1280px', $css);
        $this->assertStringContainsString('.aap-table-scroll.is-scrollable', $css);
        $this->assertStringContainsString('@media (max-width: 1180px)', $css);

        $this->assertStringContainsString('No ready approvals available', $sidePanel);
        $this->assertStringContainsString('aap-quick-helper', $sidePanel);
        $this->assertStringContainsString('.aap-row-primary.is-manual', $css);
        $this->assertStringContainsString('rgba(251, 133, 0', $css);
    }
}
