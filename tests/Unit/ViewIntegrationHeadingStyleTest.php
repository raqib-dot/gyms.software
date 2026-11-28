<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ViewIntegrationHeadingStyleTest extends TestCase
{
    public function test_owner_integrations_view_mounts_the_react_page_with_its_payload(): void
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/resources/views/settings/integrations.blade.php');

        $this->assertIsString($content);

        $this->assertStringContainsString('id="settings-integrations-root"', $content);
        $this->assertStringContainsString('id="settings-integrations-props"', $content);
        $this->assertStringContainsString('$integrationsPayload', $content);

        $payloadBuilder = file_get_contents(dirname(__DIR__, 2) . '/app/Http/Controllers/SettingsController.php');
        $this->assertIsString($payloadBuilder);
        $this->assertStringContainsString("__('pages/settings_integrations.payment_methods_title')", $payloadBuilder);
        $this->assertStringContainsString("'title' => 'Email delivery'", $payloadBuilder);
        // No gym API key exists to show, so the payload must not make one up.
        $this->assertStringNotContainsString('sk_live_', $payloadBuilder);
        $this->assertStringContainsString("'apiAccess' => null", $payloadBuilder);
    }

    public function test_admin_integrations_view_mounts_the_react_page_with_each_section(): void
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/resources/views/admin/settings/integrations.blade.php');

        $this->assertIsString($content);
        $this->assertStringContainsString('id="admin-settings-integrations-root"', $content);
        $this->assertStringContainsString('id="admin-settings-integrations-props"', $content);
        $this->assertStringContainsString('$adminIntegrationsPayload', $content);

        $payloadBuilder = file_get_contents(dirname(__DIR__, 2) . '/app/Http/Controllers/Admin/AdminSettingsController.php');
        $this->assertIsString($payloadBuilder);

        foreach ([
            'Cloudflare Turnstile',
            'Cloudflare SaaS Custom Hostnames',
            'NodePanel / Vultr — Infrastructure Launch Automation',
            'Stripe Recurring Billing',
            'MailCast Reach Editor',
            'Inbound Mail',
            'Platform Outbound Mailer',
            'Twilio Platform SMS',
        ] as $heading) {
            $this->assertStringContainsString("'title' => '" . $heading . "'", $payloadBuilder);
        }
    }
}
