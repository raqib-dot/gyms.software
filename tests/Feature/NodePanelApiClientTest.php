<?php

namespace Tests\Feature;

use App\Services\NodePanelApiClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Wire-protocol spec for the NodePanel public API v1 client: base path /v1,
 * Bearer auth, Idempotency-Key on creates, {"data": ...} envelopes,
 * operation polling, and RFC 9457 problem documents on errors.
 */
class NodePanelApiClientTest extends TestCase
{
    private const BASE = 'https://panel.example.test';

    public function test_test_connection_calls_me_with_bearer_token(): void
    {
        Http::fake([
            self::BASE . '/v1/me' => Http::response([
                'data' => [
                    'workspace' => ['id' => 'ws_01', 'name' => 'Acme'],
                    'effectiveScopes' => ['servers:read'],
                ],
            ]),
        ]);

        $client = new NodePanelApiClient();
        $payload = $client->testConnection(self::BASE, 'npk_prefix_secret');

        $this->assertSame('Acme', data_get($payload, 'workspace.name'));

        Http::assertSent(function ($request): bool {
            return $request->url() === self::BASE . '/v1/me'
                && $request->hasHeader('Authorization', 'Bearer npk_prefix_secret');
        });
    }

    public function test_base_url_is_normalized_with_https_and_no_trailing_slash(): void
    {
        Http::fake([
            'https://panel.example.test/v1/me' => Http::response(['data' => []]),
        ]);

        (new NodePanelApiClient())->testConnection('panel.example.test/', 'token');

        Http::assertSent(fn ($request): bool => $request->url() === 'https://panel.example.test/v1/me');
    }

    public function test_create_server_sends_idempotency_key_and_unwraps_data(): void
    {
        Http::fake([
            self::BASE . '/v1/servers' => Http::response([
                'data' => [
                    'id' => 'srv_01hxyz',
                    'name' => 'web-1',
                    'publicIp' => '203.0.113.10',
                    'agent' => ['status' => 'installing'],
                ],
            ], 201),
        ]);

        $client = new NodePanelApiClient();
        $server = $client->createServer(self::BASE, 'token', 'web-1', '203.0.113.10', 'gsl-uuid-server-0');

        $this->assertSame('srv_01hxyz', $server['id']);

        Http::assertSent(function ($request): bool {
            return $request->url() === self::BASE . '/v1/servers'
                && $request->hasHeader('Idempotency-Key', 'gsl-uuid-server-0')
                && $request['name'] === 'web-1'
                && $request['publicIp'] === '203.0.113.10';
        });
    }

    public function test_short_idempotency_keys_are_padded_to_minimum_length(): void
    {
        Http::fake([
            self::BASE . '/v1/servers' => Http::response(['data' => ['id' => 'srv_01']], 201),
        ]);

        (new NodePanelApiClient())->createServer(self::BASE, 'token', 'web-1', '203.0.113.10', 'short');

        Http::assertSent(function ($request): bool {
            $key = $request->header('Idempotency-Key')[0] ?? '';

            return strlen($key) >= 16 && preg_match('/^[A-Za-z0-9_.\-]+$/', $key) === 1;
        });
    }

    public function test_find_server_by_public_ip_filters_the_listing(): void
    {
        Http::fake([
            self::BASE . '/v1/servers*' => Http::response([
                'data' => [
                    ['id' => 'srv_a', 'publicIp' => '198.51.100.1'],
                    ['id' => 'srv_b', 'publicIp' => '203.0.113.10'],
                ],
                'meta' => ['nextPageToken' => null],
            ]),
        ]);

        $server = (new NodePanelApiClient())->findServerByPublicIp(self::BASE, 'token', '203.0.113.10');

        $this->assertSame('srv_b', $server['id'] ?? null);
    }

    public function test_installer_run_returns_one_time_command(): void
    {
        Http::fake([
            self::BASE . '/v1/servers/srv_01/installer-runs' => Http::response([
                'data' => [
                    'run' => ['id' => 'run_01', 'status' => 'pending', 'stage' => 'created'],
                    'command' => "curl -fsSL 'https://panel.example.test/install/tok' | bash",
                    'installUrl' => 'https://panel.example.test/install/tok',
                ],
            ], 201),
        ]);

        $result = (new NodePanelApiClient())->createInstallerRun(self::BASE, 'token', 'srv_01');

        $this->assertSame('run_01', $result['run']['id']);
        $this->assertStringContainsString('curl -fsSL', $result['command']);
    }

    public function test_installer_run_without_command_throws(): void
    {
        Http::fake([
            self::BASE . '/v1/servers/srv_01/installer-runs' => Http::response([
                'data' => ['run' => ['id' => 'run_01']],
            ], 201),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('install command');

        (new NodePanelApiClient())->createInstallerRun(self::BASE, 'token', 'srv_01');
    }

    public function test_create_database_returns_operation_with_resource_id(): void
    {
        Http::fake([
            self::BASE . '/v1/databases' => Http::response([
                'data' => [
                    'id' => 'op_01',
                    'type' => 'database.create',
                    'status' => 'pending',
                    'resource' => ['type' => 'database', 'id' => 'db_01'],
                ],
            ], 202),
        ]);

        $client = new NodePanelApiClient();
        $operation = $client->createDatabase(self::BASE, 'token', 'srv_01', 'gym_node', 'mariadb', 'gsl-uuid-database0');

        $this->assertSame('db_01', $client->operationResourceId($operation, 'database'));

        Http::assertSent(function ($request): bool {
            return $request['engine'] === 'mariadb' && $request['serverId'] === 'srv_01';
        });
    }

    public function test_operation_resource_id_rejects_mismatched_type(): void
    {
        $client = new NodePanelApiClient();

        $this->expectException(\RuntimeException::class);

        $client->operationResourceId([
            'resource' => ['type' => 'site', 'id' => 'site_01'],
        ], 'database');
    }

    public function test_wait_for_operation_polls_until_succeeded(): void
    {
        Http::fake([
            self::BASE . '/v1/operations/op_01' => Http::sequence()
                ->push(['data' => ['id' => 'op_01', 'status' => 'running']])
                ->push(['data' => ['id' => 'op_01', 'status' => 'succeeded']]),
        ]);

        $client = new NodePanelApiClient();
        $terminal = $client->waitForOperation(
            self::BASE,
            'token',
            ['id' => 'op_01', 'status' => 'pending'],
            timeoutSeconds: 30,
            pollIntervalSeconds: 1,
        );

        $this->assertSame('succeeded', $terminal['status']);
    }

    public function test_wait_for_operation_throws_on_failed_with_error_message(): void
    {
        Http::fake([
            self::BASE . '/v1/operations/op_01' => Http::response([
                'data' => [
                    'id' => 'op_01',
                    'type' => 'site.provision',
                    'status' => 'failed',
                    'error' => ['code' => 'agent_error', 'message' => 'nginx reload failed'],
                ],
            ]),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('nginx reload failed');

        (new NodePanelApiClient())->waitForOperation(
            self::BASE,
            'token',
            ['id' => 'op_01', 'status' => 'pending'],
            timeoutSeconds: 30,
            pollIntervalSeconds: 1,
        );
    }

    public function test_create_git_binding_returns_deploy_key_and_webhook(): void
    {
        Http::fake([
            self::BASE . '/v1/sites/site_01/git-binding' => Http::response([
                'data' => [
                    'repositoryUrl' => 'git@github.com:acme/app.git',
                    'branch' => 'main',
                    'deployKeyPublic' => 'ssh-ed25519 AAAA nodepanel-app',
                    'webhook' => [
                        'url' => 'https://panel.example.test/webhooks/git/uuid-1',
                        'secret' => 'whsecret-value',
                        'setupState' => 'pending_verification',
                    ],
                ],
            ], 201),
        ]);

        $binding = (new NodePanelApiClient())->createGitBinding(
            self::BASE,
            'token',
            'site_01',
            ['repositoryUrl' => 'git@github.com:acme/app.git', 'branch' => 'main', 'provider' => 'github'],
            'gsl-uuid-git-binding',
        );

        $this->assertSame('ssh-ed25519 AAAA nodepanel-app', $binding['deployKeyPublic']);
        $this->assertSame('whsecret-value', data_get($binding, 'webhook.secret'));
    }

    public function test_create_git_binding_conflict_falls_back_to_reading_existing_binding(): void
    {
        Http::fake([
            self::BASE . '/v1/sites/site_01/git-binding' => Http::sequence()
                ->push(['title' => 'Conflict', 'status' => 409, 'code' => 'conflict'], 409)
                ->push(['data' => ['repositoryUrl' => 'git@github.com:acme/app.git', 'deployKeyPublic' => 'ssh-ed25519 BBB']]),
        ]);

        $binding = (new NodePanelApiClient())->createGitBinding(
            self::BASE,
            'token',
            'site_01',
            ['repositoryUrl' => 'git@github.com:acme/app.git', 'branch' => 'main', 'provider' => 'github'],
            'gsl-uuid-git-binding',
        );

        $this->assertSame('ssh-ed25519 BBB', $binding['deployKeyPublic']);
    }

    public function test_trigger_deployment_returns_deployment_payload(): void
    {
        Http::fake([
            self::BASE . '/v1/sites/site_01/git-binding/actions/deploy' => Http::response([
                'data' => ['id' => 'dep_01', 'status' => 'queued', 'branch' => 'main'],
            ], 202),
        ]);

        $deployment = (new NodePanelApiClient())->triggerDeployment(self::BASE, 'token', 'site_01', 'gsl-uuid-initial-deploy');

        $this->assertSame('dep_01', $deployment['id']);
        $this->assertSame('queued', $deployment['status']);
    }

    public function test_site_deletion_is_plan_then_confirm(): void
    {
        Http::fake([
            self::BASE . '/v1/sites/site_01/deletion-plans' => Http::response([
                'data' => [
                    'siteId' => 'site_01',
                    'name' => 'app',
                    'dependencies' => ['databases' => 1],
                    'confirmationToken' => 'confirm-token-hash',
                ],
            ]),
            self::BASE . '/v1/sites/site_01/actions/delete' => Http::response([
                'data' => ['id' => 'op_02', 'type' => 'site.destroy', 'status' => 'pending'],
            ], 202),
        ]);

        $client = new NodePanelApiClient();
        $plan = $client->createSiteDeletionPlan(self::BASE, 'token', 'site_01');
        $this->assertSame('confirm-token-hash', $plan['confirmationToken']);

        $operation = $client->deleteSite(self::BASE, 'token', 'site_01', $plan['confirmationToken'], 'gsl-uuid-cleanup-site');
        $this->assertSame('op_02', $operation['id'] ?? null);

        Http::assertSent(function ($request): bool {
            if (!str_ends_with($request->url(), '/actions/delete')) {
                return true;
            }

            return $request['confirmationToken'] === 'confirm-token-hash';
        });
    }

    public function test_server_decommission_204_returns_null(): void
    {
        Http::fake([
            self::BASE . '/v1/servers/srv_01/decommission-plans' => Http::response([
                'data' => [
                    'serverId' => 'srv_01',
                    'modes' => ['panel_remove', 'agent_uninstall'],
                    'dependencies' => [],
                    'confirmationToken' => 'server-confirm',
                ],
            ]),
            self::BASE . '/v1/servers/srv_01/actions/decommission' => Http::response(null, 204),
        ]);

        $client = new NodePanelApiClient();
        $plan = $client->createServerDecommissionPlan(self::BASE, 'token', 'srv_01');
        $this->assertContains('panel_remove', $plan['modes']);

        $result = $client->decommissionServer(self::BASE, 'token', 'srv_01', 'panel_remove', $plan['confirmationToken'], 'gsl-uuid-cleanup-server');
        $this->assertNull($result);
    }

    public function test_errors_surface_problem_json_code_and_detail(): void
    {
        Http::fake([
            self::BASE . '/v1/sites' => Http::response([
                'type' => 'https://panel.example.test/problems/validation_failed',
                'title' => 'The request is invalid',
                'status' => 422,
                'detail' => 'Unknown fields: stack.',
                'code' => 'validation_failed',
                'requestId' => 'req_123',
            ], 422),
        ]);

        try {
            (new NodePanelApiClient())->createSite(self::BASE, 'token', ['stack' => 'nativenginx'], 'gsl-uuid-site');
            $this->fail('Expected a RuntimeException for the 422 problem document.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('HTTP 422', $e->getMessage());
            $this->assertStringContainsString('validation_failed', $e->getMessage());
            $this->assertStringContainsString('Unknown fields: stack.', $e->getMessage());
            $this->assertStringContainsString('req_123', $e->getMessage());
        }
    }

    public function test_domain_listing_follows_page_tokens(): void
    {
        Http::fake([
            self::BASE . '/v1/domains*' => Http::sequence()
                ->push([
                    'data' => [['id' => 'dom_1', 'domain' => 'a.example.test']],
                    'meta' => ['nextPageToken' => 'tok2'],
                ])
                ->push([
                    'data' => [['id' => 'dom_2', 'domain' => 'b.example.test']],
                    'meta' => ['nextPageToken' => null],
                ]),
        ]);

        $domains = (new NodePanelApiClient())->listDomains(self::BASE, 'token', 'site_01');

        $this->assertCount(2, $domains);
        $this->assertSame(['dom_1', 'dom_2'], array_column($domains, 'id'));
    }
}
