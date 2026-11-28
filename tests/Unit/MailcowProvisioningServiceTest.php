<?php

namespace Tests\Unit;

use App\Models\Gym;
use App\Services\MailcowProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MailcowProvisioningServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_provisions_a_tenant_domain_with_mailboxes_and_aliases(): void
    {
        config()->set('services.mailcow.provisioning.enabled', true);
        config()->set('services.mailcow.provisioning.base_url', 'https://mail.example.test');
        config()->set('services.mailcow.provisioning.api_key', 'mailcow-rw-key');
        config()->set('services.mailcow.provisioning.mailbox_password', 'tenant-mailbox-secret');
        config()->set('services.mailcow.provisioning.mailbox_quota_mb', 2048);
        config()->set('services.mailcow.provisioning.local_parts', ['noreply', 'reply']);
        config()->set('services.mailcow.provisioning.aliases', [
            'support' => 'reply',
        ]);

        Http::fake([
            'https://mail.example.test/api/v1/add/domain' => Http::response([['type' => 'success']], 200),
            'https://mail.example.test/api/v1/edit/domain' => Http::response([['type' => 'success']], 200),
            'https://mail.example.test/api/v1/add/mailbox' => Http::response([['type' => 'success']], 200),
            'https://mail.example.test/api/v1/add/alias' => Http::response([['type' => 'success']], 200),
            'https://mail.example.test/api/v1/get/dkim/ironparadise.example' => Http::response([
                'dkim_txt' => 'v=DKIM1; k=rsa; p=abc123',
            ], 200),
        ]);

        $gym = Gym::factory()->make([
            'name' => 'Iron Paradise',
            'custom_domain' => ' IronParadise.example ',
        ]);

        $result = app(MailcowProvisioningService::class)->ensureTenantDomain($gym);

        $this->assertTrue($result['success']);
        $this->assertSame('ironparadise.example', $result['domain']);
        $this->assertSame(['noreply@ironparadise.example', 'reply@ironparadise.example'], $result['mailboxes']);
        $this->assertSame(['support@ironparadise.example'], $result['aliases']);
        $this->assertSame('v=DKIM1; k=rsa; p=abc123', data_get($result, 'dkim.value'));

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://mail.example.test/api/v1/add/domain'
                && data_get($request->headers(), 'X-API-Key.0') === 'mailcow-rw-key'
                && data_get($request->data(), 'domain') === 'ironparadise.example'
                && data_get($request->data(), 'mailboxes') >= 2;
        });

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://mail.example.test/api/v1/add/mailbox'
                && data_get($request->data(), 'local_part') === 'noreply'
                && data_get($request->data(), 'domain') === 'ironparadise.example'
                && data_get($request->data(), 'quota') === 2048
                && data_get($request->data(), 'password') === 'tenant-mailbox-secret';
        });

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://mail.example.test/api/v1/add/alias'
                && data_get($request->data(), 'address') === 'support@ironparadise.example'
                && data_get($request->data(), 'goto') === 'reply@ironparadise.example';
        });
    }

    public function test_gym_creation_auto_provisions_custom_domain_when_enabled(): void
    {
        config()->set('services.mailcow.provisioning.enabled', true);
        config()->set('services.mailcow.provisioning.auto_provision_tenant_domains', true);
        config()->set('services.mailcow.provisioning.base_url', 'https://mail.example.test');
        config()->set('services.mailcow.provisioning.api_key', 'mailcow-rw-key');
        config()->set('services.mailcow.provisioning.mailbox_password', 'tenant-mailbox-secret');

        Http::fake([
            'https://mail.example.test/api/v1/add/domain' => Http::response([['type' => 'success']], 200),
            'https://mail.example.test/api/v1/edit/domain' => Http::response([['type' => 'success']], 200),
            'https://mail.example.test/api/v1/add/mailbox' => Http::response([['type' => 'success']], 200),
            'https://mail.example.test/api/v1/add/alias' => Http::response([['type' => 'success']], 200),
            'https://mail.example.test/api/v1/get/dkim/ironparadise.example' => Http::response([], 404),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Iron Paradise',
            'custom_domain' => 'ironparadise.example',
        ]);

        $gym->refresh();

        $this->assertSame('provisioned', data_get($gym->settings, 'mailcow.provisioning.status'));
        $this->assertSame('ironparadise.example', data_get($gym->settings, 'mailcow.provisioning.domain'));

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://mail.example.test/api/v1/add/domain');
    }

    public function test_existing_mailcow_objects_are_treated_as_idempotent_success(): void
    {
        config()->set('services.mailcow.provisioning.enabled', true);
        config()->set('services.mailcow.provisioning.base_url', 'https://mail.example.test');
        config()->set('services.mailcow.provisioning.api_key', 'mailcow-rw-key');
        config()->set('services.mailcow.provisioning.mailbox_password', 'tenant-mailbox-secret');

        Http::fake([
            'https://mail.example.test/api/v1/add/domain' => Http::response([[
                'type' => 'danger',
                'msg' => 'domain already exists',
            ]], 200),
            'https://mail.example.test/api/v1/edit/domain' => Http::response([['type' => 'success']], 200),
            'https://mail.example.test/api/v1/add/mailbox' => Http::response([[
                'type' => 'danger',
                'msg' => 'mailbox already exists',
            ]], 200),
            'https://mail.example.test/api/v1/add/alias' => Http::response([[
                'type' => 'danger',
                'msg' => 'alias already exists',
            ]], 200),
            'https://mail.example.test/api/v1/get/dkim/ironparadise.example' => Http::response([], 404),
        ]);

        $gym = Gym::factory()->make([
            'name' => 'Iron Paradise',
            'custom_domain' => 'ironparadise.example',
        ]);

        $result = app(MailcowProvisioningService::class)->ensureTenantDomain($gym);

        $this->assertTrue($result['success']);
        $this->assertSame('ironparadise.example', $result['domain']);
    }
}
