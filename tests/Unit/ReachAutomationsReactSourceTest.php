<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ReachAutomationsReactSourceTest extends TestCase
{
    public function test_reach_automations_react_source_contains_major_page_components(): void
    {
        $root = dirname(__DIR__, 2);
        $jsxPath = $root . '/resources/js/reach-automations/index.jsx';
        $cssPath = $root . '/resources/css/reach-automations.css';

        $this->assertFileExists($jsxPath);
        $this->assertFileExists($cssPath);

        $jsx = file_get_contents($jsxPath);
        $css = file_get_contents($cssPath);

        $this->assertIsString($jsx);
        $this->assertIsString($css);

        foreach ([
            'function ReachAutomationsPage',
            'function AutomationMetricCards',
            'function AutomationTabs',
            'function AutomationFilters',
            'function AutomationWorkflowTable',
            'function AutomationStatusBadge',
            'function AutomationChannelBadge',
            'function AutomationTemplateSelect',
            'function AutomationRowActions',
            'function AutomationAnalyticsDrawer',
            'function AutomationCreateEditForm',
            'function EmptyState',
            'function LoadingState',
            'function ErrorState',
            'function RecentActivityPanel',
            'export const mountReachAutomations',
        ] as $componentName) {
            $this->assertStringContainsString($componentName, $jsx);
        }

        foreach ([
            'reach-automations-root',
            'reach-automations-props',
            'reach-automations-react',
            'ra-workflows-table',
            'ra-recent-activity',
            'theme:changed',
            'gym-software-theme',
        ] as $sourceNeedle) {
            $this->assertStringContainsString($sourceNeedle, $jsx . $css);
        }
    }

    public function test_reach_automations_css_supports_light_and_dark_mockup_states(): void
    {
        $root = dirname(__DIR__, 2);
        $css = file_get_contents($root . '/resources/css/reach-automations.css');

        $this->assertIsString($css);

        foreach ([
            'body:has(#reach-automations-root) .app-page-content',
            'html.dark body:has(#reach-automations-root) .app-page-content',
            '.reach-automations-react',
            'html.dark .reach-automations-react',
            '.ra-metric-card',
            '.ra-workflows-panel',
            '.ra-status-pill.is-active',
            '.ra-status-pill.is-paused',
            '.ra-channel-pill.is-sms',
            '.ra-channel-pill.is-email',
            '.ra-pagination-button.is-active',
        ] as $cssNeedle) {
            $this->assertStringContainsString($cssNeedle, $css);
        }
    }
}
