<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\MailcowInboundSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MailcowInboundMxHostResolutionTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_default_mx_host_follows_api_base_url_host(): void
    {
        Setting::set('services.mailcow.provisioning.base_url', 'https://mail.superfasthost.co.uk');
        Setting::set('services.mailcow.provisioning.mx_host', 'ms01.gym.software');
        Setting::set('mail.mailcow.inbound.mx_host', 'ms01.gym.software');

        $service = app(MailcowInboundSettingsService::class);

        $this->assertSame('mail.superfasthost.co.uk', $service->resolveMxHost());
    }

    public function test_expected_dns_records_use_api_base_url_host_when_mx_host_is_legacy_default(): void
    {
        Setting::set('services.mailcow.provisioning.base_url', 'https://mail.superfasthost.co.uk');
        Setting::set('services.mailcow.provisioning.mx_host', 'ms01.gym.software');
        Setting::set('mail.mailcow.inbound.mx_host', 'ms01.gym.software');

        $records = app(MailcowInboundSettingsService::class)->buildExpectedDnsRecordsForDomain('example.com');

        $values = array_column($records, 'value');
        $this->assertContains('mail.superfasthost.co.uk', $values);
        $this->assertNotContains('ms01.gym.software', $values);

        $mx = collect($records)->firstWhere('type', 'MX');
        $this->assertSame('mail.superfasthost.co.uk', $mx['value']);
    }

    public function test_explicitly_customized_mx_host_wins_over_api_base_url(): void
    {
        Setting::set('services.mailcow.provisioning.base_url', 'https://mail.superfasthost.co.uk');
        Setting::set('mail.mailcow.inbound.mx_host', 'mx.custom.example');

        $this->assertSame('mx.custom.example', app(MailcowInboundSettingsService::class)->resolveMxHost());
    }

    public function test_platform_default_install_still_resolves_to_ms01(): void
    {
        Setting::set('services.mailcow.provisioning.base_url', 'https://ms01.gym.software');
        Setting::set('services.mailcow.provisioning.mx_host', 'ms01.gym.software');
        Setting::set('mail.mailcow.inbound.mx_host', 'ms01.gym.software');

        $this->assertSame('ms01.gym.software', app(MailcowInboundSettingsService::class)->resolveMxHost());
    }

    public function test_fresh_install_has_no_mx_host_and_no_expected_records(): void
    {
        $service = app(MailcowInboundSettingsService::class);

        $this->assertSame('', $service->resolveMxHost());
        $this->assertSame([], $service->buildExpectedDnsRecordsForDomain('example.com'));
        $this->assertSame([], $service->buildInboundMxRecordsForDomain('example.com'));
        $this->assertFalse($service->adminRuntimeReady());
    }

    public function test_admin_runtime_settings_report_resolved_mx_host(): void
    {
        Setting::set('services.mailcow.provisioning.base_url', 'https://mail.superfasthost.co.uk');
        Setting::set('services.mailcow.provisioning.mx_host', 'ms01.gym.software');
        Setting::set('mail.mailcow.inbound.mx_host', 'ms01.gym.software');
        Setting::set('mail.mailcow.inbound.platform_domain', 'example.com');

        $inspector = new class extends \App\Services\DnsRecordInspector
        {
            protected function lookupRecords(string $name, string $type): array
            {
                return [];
            }
        };

        $runtime = (new MailcowInboundSettingsService($inspector))->adminRuntimeSettings();

        $this->assertSame('mail.superfasthost.co.uk', $runtime['mx_host']);
    }
}
