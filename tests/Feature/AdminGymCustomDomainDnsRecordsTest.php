<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Setting;
use App\Models\User;
use App\Services\CloudflareSaasService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminGymCustomDomainDnsRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_edit_payload_lists_the_dns_records_a_custom_domain_needs(): void
    {
        config()->set('cluster.node_role', 'admin');
        Setting::set('mail.mailcow.inbound.mx_host', 'mail.example.test');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'i4i-gym',
            'custom_domain' => 'members.i4i-gym.example.test',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.edit', $gym));

        $response->assertOk();

        $setup = $response->viewData('adminGymEditPayload')['domain']['customDomainSetup'];
        $baseDomain = trim(mb_strtolower((string) app(CloudflareSaasService::class)->baseDomain()), '.');

        $this->assertSame('i4i-gym.'.$baseDomain, $setup['cnameTarget']);
        $this->assertContains([
            'type' => 'CNAME',
            'name' => 'members.i4i-gym.example.test',
            'value' => 'i4i-gym.'.$baseDomain,
        ], $setup['dnsRecords']);
        $this->assertContains([
            'type' => 'CNAME',
            'name' => 'www.members.i4i-gym.example.test',
            'value' => 'i4i-gym.'.$baseDomain,
        ], $setup['dnsRecords']);

        $emailRecords = collect($setup['mailcow']['dns_records']);

        $this->assertSame(
            ['MX', 'TXT', 'TXT'],
            $emailRecords->pluck('type')->all()
        );
        $this->assertSame('mail.example.test', $emailRecords->firstWhere('type', 'MX')['value']);
        $this->assertSame(
            '_dmarc.members.i4i-gym.example.test',
            $emailRecords->last()['name']
        );
    }

    public function test_edit_payload_has_no_records_without_a_custom_domain(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'i4i-gym',
            'custom_domain' => null,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.edit', $gym));

        $response->assertOk();

        $setup = $response->viewData('adminGymEditPayload')['domain']['customDomainSetup'];

        $this->assertFalse($setup['enabled']);
        $this->assertSame([], $setup['dnsRecords']);
        $this->assertNull($setup['cnameTarget']);
    }

    public function test_saving_a_custom_domain_returns_the_refreshed_dns_records(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'i4i-gym',
            'custom_domain' => null,
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'subscription_status' => 'active',
        ]);

        $response = $this->actingAs($admin)->putJson(route('admin.gyms.update', $gym), [
            'name' => $gym->name,
            'subdomain' => 'i4i-gym',
            'custom_domain' => 'members.i4i-gym.example.test',
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'subscription_status' => 'active',
        ]);

        $response->assertOk();

        $baseDomain = trim(mb_strtolower((string) app(CloudflareSaasService::class)->baseDomain()), '.');
        $setup = $response->json('customDomainSetup');

        $this->assertSame('members.i4i-gym.example.test', $setup['domain']);
        $this->assertContains([
            'type' => 'CNAME',
            'name' => 'members.i4i-gym.example.test',
            'value' => 'i4i-gym.'.$baseDomain,
        ], $setup['dnsRecords']);
        $this->assertContains([
            'type' => 'CNAME',
            'name' => 'www.members.i4i-gym.example.test',
            'value' => 'i4i-gym.'.$baseDomain,
        ], $setup['dnsRecords']);
    }
}
