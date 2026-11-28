<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Setting;
use App\Services\MailcowProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MailcowProvisioningServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_domain_provisioning_creates_reply_mailbox_and_catch_all_alias(): void
    {
        config()->set('services.mailcow.provisioning.enabled', true);
        config()->set('services.mailcow.provisioning.base_url', 'https://ms01.gyms.software');
        config()->set('services.mailcow.provisioning.api_key', 'mailcow-api-key');
        config()->set('services.mailcow.provisioning.local_parts', ['reply']);
        config()->set('services.mailcow.provisioning.aliases', []);

        Http::fake([
            'https://ms01.gyms.software/api/v1/add/domain' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/edit/domain' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/add/mailbox' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/add/alias' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/get/dkim/theirgym.com' => Http::response([
                'dkim_txt' => 'v=DKIM1; k=rsa; p=abc123',
            ], 200),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Their Gym',
            'custom_domain' => 'theirgym.com',
        ]);

        $result = app(MailcowProvisioningService::class)->ensureTenantDomain($gym);

        $this->assertTrue((bool) $result['success']);
        $this->assertSame('reply@theirgym.com', $result['reply_mailbox']);
        $this->assertSame('@theirgym.com', $result['catch_all_alias']['address']);
        $this->assertSame('reply@theirgym.com', $result['catch_all_alias']['goto']);

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/add/mailbox'
                && $request['local_part'] === 'reply'
                && $request['domain'] === 'theirgym.com';
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/add/alias'
                && $request['address'] === '@theirgym.com'
                && $request['goto'] === 'reply@theirgym.com';
        });
    }

    public function test_platform_provisioning_explains_mailcow_forbidden_response(): void
    {
        config()->set('services.mailcow.provisioning.enabled', true);
        config()->set('services.mailcow.provisioning.base_url', 'https://ms01.gyms.software');
        config()->set('services.mailcow.provisioning.api_key', 'mailcow-api-key');

        Http::fake([
            'https://ms01.gyms.software/api/v1/add/domain' => Http::response([
                'type' => 'error',
                'msg' => 'authentication failed',
            ], 403),
        ]);

        $result = app(MailcowProvisioningService::class)->provisionPlatformDomain('gyms.software');

        $this->assertSame('failed', $result['status']);
        $this->assertStringContainsString('read-write Mailcow REST API key', $result['message']);
        $this->assertStringContainsString('API whitelist', $result['message']);
    }

    public function test_platform_outbound_provisioning_handles_mailcow_array_messages_for_existing_objects(): void
    {
        config()->set('services.mailcow.provisioning.enabled', true);
        config()->set('services.mailcow.provisioning.base_url', 'https://ms01.gyms.software');
        config()->set('services.mailcow.provisioning.api_key', 'mailcow-api-key');
        Setting::set('mail.mailcow.inbound.mx_host', 'ms01.gyms.software');

        Http::fake([
            'https://ms01.gyms.software/api/v1/add/domain' => Http::response([[
                'type' => 'danger',
                'msg' => ['object_exists', 'domain', 'gyms.software'],
            ]], 200),
            'https://ms01.gyms.software/api/v1/edit/domain' => Http::response([[
                'type' => 'success',
                'msg' => ['domain_modified', 'gyms.software'],
            ]], 200),
            'https://ms01.gyms.software/api/v1/add/mailbox' => Http::response([[
                'type' => 'danger',
                'msg' => ['is_alias_or_mailbox', 'noreply@gyms.software'],
            ]], 200),
            'https://ms01.gyms.software/api/v1/edit/mailbox' => Http::response([['type' => 'success']], 200),
        ]);

        $result = app(MailcowProvisioningService::class)->provisionPlatformOutboundMailer('gyms.software');

        $this->assertSame('provisioned', $result['status']);
        $this->assertSame('noreply@gyms.software', $result['mailbox']);
        $this->assertSame('mailcow', Setting::get('mail.platform_mailer'));
        $this->assertSame('noreply@gyms.software', Setting::get('mail.mailers.mailcow.username'));

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/edit/mailbox'
                && $request['items'] === ['noreply@gyms.software'];
        });
    }

    public function test_platform_outbound_provisioning_refreshes_domain_capacity_before_adding_mailbox(): void
    {
        config()->set('services.mailcow.provisioning.enabled', true);
        config()->set('services.mailcow.provisioning.base_url', 'https://ms01.gyms.software');
        config()->set('services.mailcow.provisioning.api_key', 'mailcow-api-key');
        config()->set('services.mailcow.provisioning.mailbox_quota_mb', 1024);
        Setting::set('mail.mailcow.inbound.mx_host', 'ms01.gyms.software');

        Http::fake([
            'https://ms01.gyms.software/api/v1/add/domain' => Http::response([[
                'type' => 'danger',
                'msg' => ['object_exists', 'domain', 'gyms.software'],
            ]], 200),
            'https://ms01.gyms.software/api/v1/edit/domain' => Http::response([[
                'type' => 'success',
                'msg' => ['domain_modified', 'gyms.software'],
            ]], 200),
            'https://ms01.gyms.software/api/v1/add/mailbox' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/edit/mailbox' => Http::response([['type' => 'success']], 200),
        ]);

        $result = app(MailcowProvisioningService::class)->provisionPlatformOutboundMailer('gyms.software');

        $this->assertSame('provisioned', $result['status']);
        $this->assertSame('noreply@gyms.software', $result['mailbox']);

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/edit/domain'
                && $request['items'] === ['gyms.software']
                && $request['attr']['mailboxes'] === 10
                && $request['attr']['defquota'] === 1024
                && $request['attr']['maxquota'] === 1024
                && $request['attr']['quota'] === 10240;
        });
    }
}
