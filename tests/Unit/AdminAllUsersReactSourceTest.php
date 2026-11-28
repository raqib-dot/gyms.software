<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class AdminAllUsersReactSourceTest extends TestCase
{
    public function test_all_users_react_source_is_modular_and_api_wired(): void
    {
        $root = dirname(__DIR__, 2);
        $indexPath = $root . '/resources/js/admin-users/index.jsx';
        $servicePath = $root . '/resources/js/admin-users/services/adminUsersApi.js';
        $hookPath = $root . '/resources/js/admin-users/hooks/useAdminUsers.js';

        $componentPaths = [
            '/resources/js/admin-users/components/UsersMetricGrid.jsx',
            '/resources/js/admin-users/components/UsersFilterBar.jsx',
            '/resources/js/admin-users/components/UsersTable.jsx',
            '/resources/js/admin-users/components/UserBadges.jsx',
            '/resources/js/admin-users/components/UserActionsMenu.jsx',
            '/resources/js/admin-users/components/BulkActionsMenu.jsx',
            '/resources/js/admin-users/components/PaginationControls.jsx',
            '/resources/js/admin-users/components/RoleDistributionCard.jsx',
            '/resources/js/admin-users/components/RecentUserActivityCard.jsx',
            '/resources/js/admin-users/components/UserFormModal.jsx',
            '/resources/js/admin-users/components/ConfirmUserActionModal.jsx',
            '/resources/js/admin-users/components/UsersStates.jsx',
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

        $this->assertStringContainsString('useAdminUsers', $index);
        $this->assertStringContainsString('UserFormModal', $index);
        $this->assertStringContainsString('ConfirmUserActionModal', $index);
        $this->assertStringContainsString('/api/super-admin/users', $service);
        $this->assertStringContainsString('fetchAdminUsers', $service);
        $this->assertStringContainsString('createAdminUser', $service);
        $this->assertStringContainsString('updateAdminUser', $service);
        $this->assertStringContainsString('deleteAdminUser', $service);
        $this->assertStringContainsString('restoreAdminUser', $service);
        $this->assertStringContainsString('bulkAdminUserAction', $service);
        $this->assertStringContainsString('downloadAdminUsersExport', $service);
        $this->assertStringContainsString('syncAdminUsersUrl', $hook);
        $this->assertStringContainsString('setTimeout', $hook);
        $this->assertStringContainsString('300', $hook);
        $this->assertStringContainsString('selectedIds', $hook);
    }

    public function test_all_users_react_source_preserves_theme_and_polished_controls(): void
    {
        $root = dirname(__DIR__, 2);
        $indexPath = $root . '/resources/js/admin-users/index.jsx';
        $filterPath = $root . '/resources/js/admin-users/components/UsersFilterBar.jsx';
        $tablePath = $root . '/resources/js/admin-users/components/UsersTable.jsx';
        $cssPath = $root . '/resources/css/admin-users.css';

        $index = file_get_contents($indexPath);
        $filter = file_get_contents($filterPath);
        $table = file_get_contents($tablePath);
        $css = file_get_contents($cssPath);

        $this->assertIsString($index);
        $this->assertIsString($filter);
        $this->assertIsString($table);
        $this->assertIsString($css);

        $this->assertStringContainsString('data-theme', $index);
        $this->assertStringContainsString('theme:changed', $index);
        $this->assertStringContainsString('gym-software-theme', $index);
        $this->assertStringContainsString('[data-theme="light"]', $css);
        $this->assertStringContainsString('[data-theme="dark"]', $css);

        foreach (['min-width: 300px', 'min-width: 132px', 'min-width: 150px', 'min-width: 155px', 'min-width: 165px'] as $widthRule) {
            $this->assertStringContainsString($widthRule, $css);
        }

        $this->assertStringContainsString('white-space: nowrap', $css);
        $this->assertStringContainsString('appearance: none', $css);
        $this->assertStringContainsString('background-color: transparent', $css);
        $this->assertStringContainsString('background-color: var(--aus-blue)', $css);
        $this->assertStringNotContainsString('truncate', $filter);
        $this->assertStringNotContainsString('overflow-hidden', $filter);
        $this->assertStringContainsString('aria-label={`Select ${user.name || user.email}`}', $table);
        $this->assertStringContainsString('No users match your filters', $table);
    }
}
