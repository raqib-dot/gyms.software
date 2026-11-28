<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DashboardReactCardPrimitiveTest extends TestCase
{
    #[Test]
    public function dashboard_react_uses_local_card_primitives_without_static_design_system_imports(): void
    {
        $dashboardSource = file_get_contents(resource_path('js/dashboard-modern.jsx'));
        $monitoringSource = file_get_contents(resource_path('js/monitoring-station/index.jsx'));
        $kioskSource = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($dashboardSource);
        $this->assertIsString($monitoringSource);
        $this->assertIsString($kioskSource);

        $this->assertStringContainsString('const DashboardCard =', $dashboardSource);
        $this->assertStringContainsString('const DashboardCardHeader =', $dashboardSource);
        $this->assertStringContainsString('const DashboardMetricCard =', $dashboardSource);
        $this->assertStringContainsString('function StatTiles', $monitoringSource);
        $this->assertStringContainsString('function FocusPanel', $monitoringSource);
        $this->assertStringContainsString("import '../../css/monitoring-station.css'", $monitoringSource);

        foreach ([$dashboardSource, $monitoringSource, $kioskSource] as $source) {
            $this->assertStringNotContainsString("from '../design-system", $source);
            $this->assertStringNotContainsString("from './design-system", $source);
            $this->assertStringNotContainsString('resources/design-system', $source);
        }
    }
}
