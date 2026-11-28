<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class AdminAwaitingOnboardingReactSourceTest extends TestCase
{
    public function test_awaiting_onboarding_react_source_owns_light_and_dark_theme_state(): void
    {
        $root = dirname(__DIR__, 2);
        $jsxPath = $root . '/resources/js/admin-awaiting-onboarding/index.jsx';
        $cssPath = $root . '/resources/css/admin-awaiting-onboarding.css';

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

    public function test_awaiting_onboarding_source_has_polished_empty_loading_and_error_components(): void
    {
        $root = dirname(__DIR__, 2);
        $jsx = file_get_contents($root . '/resources/js/admin-awaiting-onboarding/index.jsx');
        $css = file_get_contents($root . '/resources/css/admin-awaiting-onboarding.css');

        $this->assertIsString($jsx);
        $this->assertIsString($css);

        foreach ([
            'function AwaitingOnboardingPage',
            'function OnboardingMetricCards',
            'function OnboardingToolbar',
            'function OnboardingStatusTabs',
            'function OnboardingGymsTable',
            'function OnboardingEmptyState',
            'function OnboardingProgressSteps',
            'function ChecklistHealthCard',
            'function NextUpCard',
            'function NeedsAttentionCard',
            'function QuickActionsCard',
            'function RecentOnboardingActivityCard',
            'function OnboardingFunnelCard',
            'function CommonBlockersCard',
            'function LoadingSkeleton',
            'function ErrorState',
        ] as $componentName) {
            $this->assertStringContainsString($componentName, $jsx);
        }

        $this->assertStringContainsString('All gyms are active', $jsx);
        $this->assertStringContainsString('There are no gyms waiting to complete onboarding right now.', $jsx);
        $this->assertStringContainsString('No pending gyms available.', $jsx);
        $this->assertStringContainsString('No recent onboarding activity.', $jsx);
        $this->assertStringContainsString('Unable to load onboarding gyms', $jsx);
        $this->assertStringContainsString('aob-table-scroll is-empty', $jsx);
        $this->assertStringContainsString('if ((table?.total || 0) <= 0)', $jsx);

        $this->assertStringContainsString('.aob-table-scroll.is-empty', $css);
        $this->assertStringContainsString('overflow-x: hidden', $css);
        $this->assertStringContainsString('.aob-empty-actions', $css);
        $this->assertStringContainsString('.aob-skeleton', $css);
        $this->assertStringContainsString('[disabled]', $css);
    }

    public function test_awaiting_onboarding_final_polish_avoids_clipped_sort_and_fake_zero_sparklines(): void
    {
        $root = dirname(__DIR__, 2);
        $jsx = file_get_contents($root . '/resources/js/admin-awaiting-onboarding/index.jsx');
        $css = file_get_contents($root . '/resources/css/admin-awaiting-onboarding.css');

        $this->assertIsString($jsx);
        $this->assertIsString($css);

        $this->assertStringContainsString('const hasSparkline = Array.isArray(metric.sparkline) && metric.sparkline.length > 1;', $jsx);
        $this->assertStringContainsString('hasSparkline ? <Sparkline values={metric.sparkline} /> : null', $jsx);
        $this->assertStringContainsString('const controlClassName = `aob-select-control${name ? ` is-${name}` : \'\'}`;', $jsx);

        $this->assertStringContainsString('.aob-select-control.is-sort', $css);
        $this->assertStringContainsString('min-width: 176px;', $css);
        $this->assertStringContainsString('.aob-metric-card.is-neutral:not(.has-visual)', $css);
    }
}
