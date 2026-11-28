<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class OwnerOperationalIntegrationsRemovalTest extends TestCase
{
    public function test_owner_integrations_view_no_longer_renders_operational_integrations_section_or_cards(): void
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/resources/views/settings/integrations.blade.php');

        $this->assertIsString($content);
        $this->assertStringNotContainsString('Operational Integrations', $content);
        $this->assertStringNotContainsString('@foreach ($otherIntegrations as $integration)', $content);

        $payloadBuilder = file_get_contents(dirname(__DIR__, 2) . '/app/Http/Controllers/SettingsController.php');
        $this->assertIsString($payloadBuilder);
        $this->assertStringNotContainsString('Operational Integrations', $payloadBuilder);
        // No gym API key exists to show, so the payload must not make one up.
        $this->assertStringNotContainsString('sk_live_', $payloadBuilder);
        $this->assertStringContainsString("'apiAccess' => null", $payloadBuilder);
    }
}
