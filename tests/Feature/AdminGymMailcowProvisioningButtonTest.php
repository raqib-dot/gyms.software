<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminGymMailcowProvisioningButtonTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_gym_edit_page_shows_mailcow_provision_button_for_byod_domains(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'custom_domain' => 'theirgym.com',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.edit', $gym));

        $response->assertOk();

        $payload = $response->viewData('adminGymEditPayload');

        $this->assertSame(
            route('admin.gyms.mailcow.provision', $gym, false),
            $payload['routes']['provisionMailcowReply']
        );

        $setup = $payload['domain']['customDomainSetup'];
        $this->assertTrue($setup['enabled']);
        $this->assertSame('theirgym.com', $setup['domain']);
        $this->assertSame('not_provisioned', $setup['mailcow']['status']);
        $this->assertSame('reply@theirgym.com', $setup['mailcow']['reply_mailbox']);
    }

    public function test_admin_gym_edit_page_shows_configurable_mailcow_reply_address(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'custom_domain' => 'theirgym.com',
            'settings' => [
                'mailcow' => [
                    'provisioning' => [
                        'status' => 'provisioned',
                        'domain' => 'theirgym.com',
                        'reply_mailbox' => 'hello@theirgym.com',
                        'catch_all_alias' => [
                            'address' => '@theirgym.com',
                            'goto' => 'hello@theirgym.com',
                        ],
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.edit', $gym));

        $response->assertOk();

        $payload = $response->viewData('adminGymEditPayload');
        $mailcow = $payload['domain']['customDomainSetup']['mailcow'];

        $this->assertSame('provisioned', $mailcow['status']);
        $this->assertSame('hello@theirgym.com', $mailcow['reply_mailbox']);
        $this->assertSame('@theirgym.com', $mailcow['catch_all_alias']['address']);
        $this->assertSame('hello@theirgym.com', $mailcow['catch_all_alias']['goto']);
    }

    public function test_admin_can_manually_provision_mailcow_reply_inbox_for_byod_domain(): void
    {
        config()->set('cluster.node_role', 'admin');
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

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'custom_domain' => 'theirgym.com',
        ]);

        $response = $this->actingAs($admin)->post("/admin/gyms/{$gym->slug}/mailcow/provision");

        $response->assertRedirect(route('admin.gyms.edit', $gym));

        $gym->refresh();
        $this->assertSame('provisioned', data_get($gym->settings, 'mailcow.provisioning.status'));
        $this->assertSame('reply@theirgym.com', data_get($gym->settings, 'mailcow.provisioning.reply_mailbox'));
        $this->assertSame('@theirgym.com', data_get($gym->settings, 'mailcow.provisioning.catch_all_alias.address'));

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/add/alias'
                && $request['address'] === '@theirgym.com'
                && $request['goto'] === 'reply@theirgym.com';
        });
    }

    public function test_admin_can_change_mailcow_reply_address_when_provisioning_byod_domain(): void
    {
        config()->set('cluster.node_role', 'admin');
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

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'custom_domain' => 'theirgym.com',
        ]);

        $response = $this->actingAs($admin)->post("/admin/gyms/{$gym->slug}/mailcow/provision", [
            'mailcow_reply_address' => 'hello@theirgym.com',
        ]);

        $response->assertRedirect(route('admin.gyms.edit', $gym));

        $gym->refresh();
        $this->assertSame('provisioned', data_get($gym->settings, 'mailcow.provisioning.status'));
        $this->assertSame('hello@theirgym.com', data_get($gym->settings, 'mailcow.provisioning.reply_mailbox'));
        $this->assertSame('@theirgym.com', data_get($gym->settings, 'mailcow.provisioning.catch_all_alias.address'));
        $this->assertSame('hello@theirgym.com', data_get($gym->settings, 'mailcow.provisioning.catch_all_alias.goto'));

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/add/mailbox'
                && $request['local_part'] === 'hello'
                && $request['domain'] === 'theirgym.com';
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/add/alias'
                && $request['address'] === '@theirgym.com'
                && $request['goto'] === 'hello@theirgym.com';
        });
    }

    public function test_admin_cannot_set_mailcow_reply_address_outside_gym_domain(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('services.mailcow.provisioning.enabled', true);
        config()->set('services.mailcow.provisioning.base_url', 'https://ms01.gyms.software');
        config()->set('services.mailcow.provisioning.api_key', 'mailcow-api-key');

        Http::fake();

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'custom_domain' => 'theirgym.com',
        ]);

        $response = $this->actingAs($admin)->from(route('admin.gyms.edit', $gym))->post("/admin/gyms/{$gym->slug}/mailcow/provision", [
            'mailcow_reply_address' => 'hello@othergym.com',
        ]);

        $response->assertRedirect(route('admin.gyms.edit', $gym));
        $response->assertSessionHasErrors('mailcow_reply_address');
        Http::assertNothingSent();
    }

    public function test_byod_mailcow_provisioning_deletes_existing_managed_platform_sender_mailbox(): void
    {
        config()->set('cluster.node_role', 'admin');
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
            'https://ms01.gyms.software/api/v1/delete/mailbox' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/get/dkim/theirgym.com' => Http::response([
                'dkim_txt' => 'v=DKIM1; k=rsa; p=abc123',
            ], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'custom_domain' => 'theirgym.com',
            'settings' => [
                'mail' => [
                    'managed_sender' => [
                        'status' => 'provisioned',
                        'address' => 'shgym@gyms.software',
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($admin)->post("/admin/gyms/{$gym->slug}/mailcow/provision");

        $response->assertRedirect(route('admin.gyms.edit', $gym));

        $gym->refresh();
        $this->assertNull(data_get($gym->settings, 'mail.managed_sender'));
        $this->assertSame('reply@theirgym.com', data_get($gym->settings, 'mailcow.provisioning.reply_mailbox'));

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/delete/mailbox'
                && $request['items'] === ['shgym@gyms.software'];
        });
    }
}
