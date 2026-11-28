<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Services\MailcowProvisioningService;
use App\Services\Pop3Client;
use App\Services\ServerConnector;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class MailcowProvisioningThroughAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // ServerConnector signs admin → node calls as the registered admin node.
        $adminNode = ServerNode::query()->create([
            'uuid' => 'admin-node-uuid',
            'name' => 'Admin Node',
            'url' => 'https://admin.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);
        config()->set('cluster.admin_url', (string) $adminNode->url);
    }

    private function fakeMailcow(): void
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
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response(['success' => true], 200),
        ]);
    }

    private function clientNode(string $name = 'europe-1'): ServerNode
    {
        return ServerNode::query()->create([
            'name' => $name,
            'url' => "https://{$name}.example.test",
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);
    }

    private function adminReturns(int $status, array $body): void
    {
        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('postToAdmin')
            ->once()
            ->with('/api/internal/mailcow/tenant-domain/provision', Mockery::on(
                fn (array $payload): bool => $payload['custom_domain'] === 'theirgym.com'
                    && $payload['reply_local_part'] === 'hello'
            ), 120)
            ->andReturn(new Response(new PsrResponse($status, ['Content-Type' => 'application/json'], json_encode($body))));

        $this->app->instance(ServerConnector::class, $connector);
    }

    public function test_client_node_provisions_through_the_admin_node_and_stores_the_record(): void
    {
        $gym = Gym::factory()->create(['custom_domain' => 'theirgym.com']);
        config()->set('cluster.node_role', 'client');

        $this->adminReturns(200, [
            'success' => true,
            'provisioning' => [
                'status' => 'provisioned',
                'domain' => 'theirgym.com',
                'reply_mailbox' => 'hello@theirgym.com',
            ],
        ]);

        $result = app(MailcowProvisioningService::class)->provisionTenantDomain($gym, 'hello');

        $this->assertSame('provisioned', $result['status']);
        $gym->refresh();
        $this->assertSame('provisioned', data_get($gym->settings, 'mailcow.provisioning.status'));
        $this->assertSame('hello@theirgym.com', data_get($gym->settings, 'mailcow.provisioning.reply_mailbox'));
        $this->assertSame('admin', data_get($gym->settings, 'mailcow.provisioning.managed_by'));
        Http::assertNothingSent();
    }

    public function test_client_node_keeps_its_record_when_the_admin_node_refuses(): void
    {
        $gym = Gym::factory()->create([
            'custom_domain' => 'theirgym.com',
            'settings' => ['mailcow' => ['provisioning' => ['status' => 'provisioned', 'reply_mailbox' => 'reply@theirgym.com']]],
        ]);
        config()->set('cluster.node_role', 'client');

        $this->adminReturns(403, ['success' => false, 'message' => 'This gym is hosted on a different node.']);

        $result = app(MailcowProvisioningService::class)->provisionTenantDomain($gym, 'hello');

        $this->assertSame('failed', $result['status']);
        $this->assertSame('This gym is hosted on a different node.', $result['message']);
        $this->assertSame('reply@theirgym.com', data_get($gym->fresh()->settings, 'mailcow.provisioning.reply_mailbox'));
    }

    public function test_admin_endpoint_provisions_a_gym_for_the_node_that_hosts_it(): void
    {
        config()->set('cluster.node_role', 'admin');
        $this->fakeMailcow();

        $node = $this->clientNode();
        $gym = Gym::factory()->create(['server_node_id' => $node->id, 'custom_domain' => null]);
        $this->app->instance('cluster_caller', $node);

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/mailcow/tenant-domain/provision', [
                'gym_uuid' => $gym->uuid,
                'custom_domain' => 'TheirGym.com',
                'reply_local_part' => 'reply',
            ]);

        $response->assertOk()->assertJson([
            'success' => true,
            'provisioning' => ['status' => 'provisioned', 'reply_mailbox' => 'reply@theirgym.com'],
        ]);

        $gym->refresh();
        $this->assertSame('theirgym.com', $gym->custom_domain);
        $this->assertSame('provisioned', data_get($gym->settings, 'mailcow.provisioning.status'));
    }

    public function test_admin_endpoint_refuses_a_gym_hosted_on_another_node(): void
    {
        config()->set('cluster.node_role', 'admin');
        $this->fakeMailcow();

        $gym = Gym::factory()->create(['server_node_id' => $this->clientNode()->id, 'custom_domain' => 'theirgym.com']);
        $this->app->instance('cluster_caller', $this->clientNode('europe-2'));

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/mailcow/tenant-domain/provision', [
                'gym_uuid' => $gym->uuid,
                'custom_domain' => 'theirgym.com',
            ])
            ->assertForbidden()
            ->assertJsonMissingPath('provisioning');

        Http::assertNotSent(fn (HttpClientRequest $request): bool => str_starts_with($request->url(), 'https://ms01.gyms.software'));
    }

    public function test_admin_page_provisioning_sends_the_record_to_the_hosting_node(): void
    {
        config()->set('cluster.node_role', 'admin');
        $this->fakeMailcow();

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create(['server_node_id' => $this->clientNode()->id, 'custom_domain' => 'theirgym.com']);

        $this->actingAs($admin)
            ->post("/admin/gyms/{$gym->slug}/mailcow/provision")
            ->assertRedirect(route('admin.gyms.edit', $gym));

        Http::assertSent(function (HttpClientRequest $request) use ($gym): bool {
            return str_starts_with($request->url(), 'https://europe-1.example.test/api/internal/tenants/provision')
                && data_get($request['gym'], 'uuid') === $gym->uuid
                && data_get($request['gym'], 'settings.mailcow.provisioning.reply_mailbox') === 'reply@theirgym.com'
                && data_get($request['gym'], 'settings.mailcow.provisioning.managed_by') === 'admin';
        });
    }

    public function test_node_mailbox_puller_leaves_admin_provisioned_mailboxes_to_the_admin(): void
    {
        Bus::fake();
        config()->set('cluster.node_role', 'admin');
        Setting::set('mail.inbound_provider', 'mailcow');
        Setting::set('mail.mailcow.inbound.mx_host', 'mail.gyms.software');

        Gym::factory()->create([
            'custom_domain' => 'theirgym.com',
            'settings' => ['mailcow' => ['provisioning' => [
                'status' => 'provisioned',
                'domain' => 'theirgym.com',
                'reply_mailbox' => 'reply@theirgym.com',
                'managed_by' => 'admin',
            ]]],
        ]);
        Gym::factory()->create([
            'custom_domain' => 'localgym.com',
            'settings' => ['mailcow' => ['provisioning' => [
                'status' => 'provisioned',
                'domain' => 'localgym.com',
                'reply_mailbox' => 'reply@localgym.com',
            ]]],
        ]);

        $client = new class extends Pop3Client
        {
            /** @var array<int,string> */
            public array $logins = [];

            public function connect(string $host, int $port = 995, int $timeoutSeconds = 15): void {}

            public function login(string $username, string $password): void
            {
                $this->logins[] = $username;
            }

            public function listMessages(): array
            {
                return [];
            }

            public function quit(): void {}
        };
        $this->app->bind(Pop3Client::class, fn () => $client);

        $this->artisan('reach:pull-mailcow-inbound')->assertSuccessful();

        $this->assertSame(['reply@localgym.com'], $client->logins);
    }
}
