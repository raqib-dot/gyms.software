<?php

namespace Tests\Feature;

use App\Jobs\LaunchServerNodeJob;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Models\Setting;
use App\Models\User;
use App\Services\CloudflareSaasService;
use App\Services\ServerNodeLaunchConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AdminServerNodeLaunchFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_software_admin_can_view_launch_form(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $response = $this->get(route('admin.servers.launch.create'));

        $response->assertOk();
        $response->assertSeeText('Launch New Node');
        $response->assertSee('id="admin-server-launch-root"', false);
        $response->assertSee('id="admin-server-launch-props"', false);
    }

    public function test_launch_form_prefers_database_runtime_settings_for_cloudflare_and_launch_defaults(): void
    {
        config()->set('cluster.cloudflare.base_domain', 'env.example.test');

        Setting::set('cluster.cloudflare.base_domain', 'db.example.test');
        Setting::set('cluster.launch.nodepanel.defaults', [
            'siteType' => 'laravel',
            'phpVersion' => '8.5',
            'databaseEngine' => 'mysql',
        ], 'json');

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $response = $this->getJson(route('admin.servers.launch.create'));

        $response->assertOk();
        $response->assertJsonPath('cloudflareBaseDomain', 'db.example.test');
        $response->assertJsonPath('launchDefaults.siteType', 'laravel');
        $response->assertJsonPath('launchDefaults.phpVersion', '8.5');
        $response->assertJsonPath('launchDefaults.databaseEngine', 'mysql');
    }

    public function test_store_creates_launch_and_dispatches_job(): void
    {
        Queue::fake();

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $response = $this->post(route('admin.servers.launch.store'), [
            'name' => 'London Node',
            'region' => 'eu-west',
            'node_subdomain' => 'london-node-1',
            'vultr_account_id' => 'uk-main',
            'vultr_region' => 'lhr',
            'vultr_plan' => 'vc2-2c-4gb',
            'vultr_os_id' => '1743',
            'is_default_assignment' => '1',
            'max_tenants' => '150',
            'repo_owner' => 'acme',
            'repo_name' => 'gym-software',
            'repo_branch' => 'main',
        ]);

        $launch = ServerNodeLaunch::query()->first();
        $this->assertNotNull($launch);
        $this->assertSame('London Node', (string) data_get($launch?->request_payload, 'name'));
        $this->assertSame('uk-main', (string) data_get($launch?->request_payload, 'vultr_account_id'));
        $this->assertSame('pending', (string) $launch?->status);

        $response->assertRedirect(route('admin.servers.launches.show', $launch));

        Queue::assertPushed(LaunchServerNodeJob::class, function (LaunchServerNodeJob $job) use ($launch): bool {
            return $job->launchId === (int) $launch->id;
        });
    }

    public function test_store_persists_hardware_feedback_prompt_inputs(): void
    {
        Queue::fake();

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $response = $this->post(route('admin.servers.launch.store'), [
            'name' => 'Door Node',
            'region' => 'eu-west',
            'node_subdomain' => 'door-node-1',
            'vultr_account_id' => 'uk-main',
            'vultr_region' => 'lhr',
            'vultr_plan' => 'vc2-2c-4gb',
            'vultr_os_id' => '1743',
            'hardware_required' => '1',
            'hardware_requirements' => 'Fingerprint reader and relay kit',
        ]);

        $launch = ServerNodeLaunch::query()->first();
        $this->assertNotNull($launch);

        $response->assertRedirect(route('admin.servers.launches.show', $launch));

        $this->assertTrue((bool) data_get($launch?->request_payload, 'hardware_required'));
        $this->assertSame(
            'Fingerprint reader and relay kit',
            (string) data_get($launch?->request_payload, 'hardware_requirements')
        );
    }

    public function test_store_rejects_duplicate_node_name_against_existing_server_node(): void
    {
        Queue::fake();

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        ServerNode::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'London Node',
            'url' => 'https://existing-london.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => 'hash',
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $response = $this->post(route('admin.servers.launch.store'), [
            'name' => 'London Node',
            'region' => 'eu-west',
            'node_subdomain' => 'london-node-2',
            'vultr_account_id' => 'uk-main',
            'vultr_region' => 'lhr',
            'vultr_plan' => 'vc2-2c-4gb',
            'vultr_os_id' => '1743',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['name']);
        $this->assertDatabaseCount('server_node_launches', 0);
        Queue::assertNothingPushed();
    }

    public function test_store_rejects_duplicate_node_subdomain_when_launch_is_already_active(): void
    {
        Queue::fake();

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        ServerNodeLaunch::query()->create([
            'status' => ServerNodeLaunch::STATUS_PENDING,
            'request_payload' => [
                'name' => 'Queued London Node',
                'node_subdomain' => 'london-node-1',
                'vultr_account_id' => 'uk-main',
            ],
        ]);

        $response = $this->post(route('admin.servers.launch.store'), [
            'name' => 'Another London Node',
            'region' => 'eu-west',
            'node_subdomain' => 'london-node-1',
            'vultr_account_id' => 'uk-main',
            'vultr_region' => 'lhr',
            'vultr_plan' => 'vc2-2c-4gb',
            'vultr_os_id' => '1743',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['node_subdomain']);
        $this->assertDatabaseCount('server_node_launches', 1);
        Queue::assertNothingPushed();
    }

    public function test_store_rejects_node_subdomain_a_gym_already_uses(): void
    {
        Queue::fake();

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        Gym::factory()->create(['subdomain' => 'london']);
        Gym::factory()->create(['subdomain' => 'origin-leeds']);

        foreach (['london', 'leeds'] as $index => $subdomain) {
            $response = $this->post(route('admin.servers.launch.store'), [
                'name' => 'Gym Clash Node ' . $index,
                'region' => 'eu-west',
                'node_subdomain' => $subdomain,
                'vultr_account_id' => 'uk-main',
                'vultr_region' => 'lhr',
                'vultr_plan' => 'vc2-2c-4gb',
                'vultr_os_id' => '1743',
            ]);

            $response->assertRedirect();
            $response->assertSessionHasErrors(['node_subdomain']);
        }

        $this->assertDatabaseCount('server_node_launches', 0);
        Queue::assertNothingPushed();
    }

    public function test_store_rejects_node_subdomain_reserved_for_the_platform(): void
    {
        Queue::fake();

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        foreach (['www', 'mail', 'origin-london-node-1'] as $index => $subdomain) {
            $response = $this->post(route('admin.servers.launch.store'), [
                'name' => 'Reserved Node ' . $index,
                'region' => 'eu-west',
                'node_subdomain' => $subdomain,
                'vultr_account_id' => 'uk-main',
                'vultr_region' => 'lhr',
                'vultr_plan' => 'vc2-2c-4gb',
                'vultr_os_id' => '1743',
            ]);

            $response->assertRedirect();
            $response->assertSessionHasErrors(['node_subdomain']);
        }

        $this->assertDatabaseCount('server_node_launches', 0);
        Queue::assertNothingPushed();
    }

    public function test_launch_job_refuses_a_node_subdomain_a_gym_already_uses(): void
    {
        Gym::factory()->create(['subdomain' => 'london']);

        // The launch's own row must not count against it.
        ServerNodeLaunch::query()->create([
            'status' => ServerNodeLaunch::STATUS_RUNNING,
            'request_payload' => ['name' => 'London Node', 'node_subdomain' => 'london'],
        ]);

        $assert = new \ReflectionMethod(LaunchServerNodeJob::class, 'assertLaunchConfiguration');
        $assert->setAccessible(true);

        foreach (['london', 'www'] as $subdomain) {
            try {
                $assert->invoke(
                    new LaunchServerNodeJob(1),
                    ['name' => 'London Node', 'node_subdomain' => $subdomain],
                    app(ServerNodeLaunchConfigService::class),
                    app(CloudflareSaasService::class)
                );
                $this->fail('The launch should have been refused for "' . $subdomain . '".');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('subdomain', $exception->getMessage());
            }
        }
    }

    public function test_store_rejects_node_name_longer_than_24_characters(): void
    {
        Queue::fake();

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $response = $this->post(route('admin.servers.launch.store'), [
            'name' => str_repeat('A', 25),
            'region' => 'eu-west',
            'node_subdomain' => 'long-name-node',
            'vultr_account_id' => 'uk-main',
            'vultr_region' => 'lhr',
            'vultr_plan' => 'vc2-2c-4gb',
            'vultr_os_id' => '1743',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['name']);
        $this->assertDatabaseCount('server_node_launches', 0);
        Queue::assertNothingPushed();
    }

    public function test_launch_form_payload_includes_react_page_data(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $response = $this->getJson(route('admin.servers.launch.create'));

        $response->assertOk();
        $response->assertJsonStructure([
            'meta' => ['title', 'subtitle'],
            'routes' => ['store', 'index', 'launches', 'register', 'support'],
            'cloudflareBaseDomain',
            'regionOptions',
            'vultrRegionMap',
            'vultrAccounts',
            'vultrAccountDefaults',
            'catalog' => ['loadError', 'regions', 'plans', 'operatingSystems'],
            'repoDefaults' => ['owner', 'name', 'branch'],
            'launchDefaults' => ['siteType', 'phpVersion', 'databaseEngine'],
            'form' => ['vultr_account_id', 'vultr_region', 'vultr_plan', 'vultr_os_id'],
        ]);
        $response->assertJsonPath('routes.store', route('admin.servers.launch.store', absolute: false));
        $response->assertJsonPath('routes.register', route('admin.servers.create', absolute: false));
        $response->assertJsonPath('routes.launches', route('admin.servers.launches.index', absolute: false));
        $response->assertJsonPath('vultrRegionMap.lhr', 'eu-west');
        $response->assertJsonPath('vultrRegionMap.ewr', 'us-east');
        $this->assertContains('eu-west', array_column($response->json('regionOptions'), 'value'));
    }

    public function test_store_returns_json_with_redirect_url_for_json_requests(): void
    {
        Queue::fake();

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $response = $this->postJson(route('admin.servers.launch.store'), [
            'name' => 'JSON Node',
            'region' => 'eu-west',
            'node_subdomain' => 'json-node-1',
            'vultr_account_id' => 'uk-main',
            'vultr_region' => 'lhr',
            'vultr_plan' => 'vc2-2c-4gb',
            'vultr_os_id' => '1743',
            'max_tenants' => null,
        ]);

        $launch = ServerNodeLaunch::query()->first();
        $this->assertNotNull($launch);

        $response->assertCreated();
        $response->assertJsonPath('redirectUrl', route('admin.servers.launches.show', $launch, absolute: false));

        Queue::assertPushed(LaunchServerNodeJob::class);
    }

    public function test_store_returns_validation_json_for_duplicate_name_on_json_requests(): void
    {
        Queue::fake();

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        ServerNode::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'London Node',
            'url' => 'https://existing-london.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => 'hash',
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $response = $this->postJson(route('admin.servers.launch.store'), [
            'name' => 'London Node',
            'node_subdomain' => 'london-node-9',
            'vultr_account_id' => 'uk-main',
            'vultr_region' => 'lhr',
            'vultr_plan' => 'vc2-2c-4gb',
            'vultr_os_id' => '1743',
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['name']);
        $this->assertDatabaseCount('server_node_launches', 0);
        Queue::assertNothingPushed();
    }

    public function test_status_endpoint_sanitizes_error_context_secrets(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $launch = ServerNodeLaunch::query()->create([
            'status' => 'failed',
            'current_step' => 'validate_settings',
            'progress_percent' => 5,
            'error_context' => [
                'token' => 'abc',
                'nested' => [
                    'password' => 'secret',
                    'safe' => 'ok',
                ],
            ],
            'request_payload' => [],
        ]);

        $response = $this->getJson(route('admin.servers.launches.status', $launch));
        $response->assertOk();
        $response->assertJsonPath('error_context.token', '[redacted]');
        $response->assertJsonPath('error_context.nested.password', '[redacted]');
        $response->assertJsonPath('error_context.nested.safe', 'ok');
    }

    public function test_status_endpoint_includes_done_completion_prompt_for_succeeded_launches(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $launch = ServerNodeLaunch::query()->create([
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'progress_percent' => 100,
            'message' => 'Node launch completed successfully.',
            'request_payload' => [
                'name' => 'London Node',
                'node_subdomain' => 'london-node-1',
            ],
        ]);

        $response = $this->getJson(route('admin.servers.launches.status', $launch));

        $response->assertOk();
        $response->assertJsonPath('completion_prompt.message', 'done');
        $response->assertJsonPath('completion_prompt.hardware_required', false);
        $response->assertJsonPath('completion_prompt.feedback_email', null);
    }

    public function test_status_endpoint_generates_feedback_email_when_completion_requires_hardware(): void
    {
        config()->set('mail.feedback.address', 'feedback@example.test');

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $launch = ServerNodeLaunch::query()->create([
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'progress_percent' => 100,
            'message' => 'Node launch completed successfully.',
            'request_payload' => [
                'name' => 'Door Access Node',
                'node_subdomain' => 'door-access-node',
                'hardware_required' => true,
                'hardware_requirements' => ['Fingerprint reader', 'Door relay'],
            ],
        ]);

        $response = $this->getJson(route('admin.servers.launches.status', $launch));

        $response->assertOk();
        $response->assertJsonPath('completion_prompt.message', 'done');
        $response->assertJsonPath('completion_prompt.hardware_required', true);
        $response->assertJsonPath('completion_prompt.feedback_email.to', 'feedback@example.test');
        $response->assertJsonPath('completion_prompt.feedback_email.subject', 'Hardware required for launch #' . $launch->id);
        $this->assertStringStartsWith(
            'mailto:feedback@example.test?',
            (string) $response->json('completion_prompt.feedback_email.mailto_url')
        );
        $this->assertStringContainsString(
            'Door%20Access%20Node',
            (string) $response->json('completion_prompt.feedback_email.mailto_url')
        );
    }

    public function test_launch_show_page_mounts_react_root_with_payload(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $node = ServerNode::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'Launch Node',
            'url' => 'https://launch-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => 'hash',
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'stats' => ['app_env' => 'production', 'php_version' => '8.5.1', 'laravel_version' => '12.0.0'],
        ]);

        $launch = ServerNodeLaunch::query()->create([
            'status' => ServerNodeLaunch::STATUS_RUNNING,
            'current_step' => 'create_nodepanel_database',
            'progress_percent' => 55,
            'message' => 'Creating NodePanel database and user.',
            'server_node_id' => $node->id,
            'requested_by_user_id' => $admin->id,
            'request_payload' => [
                'name' => 'Launch Node',
                'node_subdomain' => 'launch-node',
                'region' => 'eu-west',
                'vultr_region' => 'lhr',
                'vultr_plan' => 'vc2-1c-1gb',
                'repo_owner' => 'acme',
                'repo_name' => 'gym-software',
                'repo_branch' => 'master',
            ],
            'state_payload' => [
                'steps' => [
                    'validate_settings' => ['status' => 'completed', 'completed_at' => '2026-08-18T13:00:00+00:00'],
                    'create_server_node_record' => ['status' => 'completed', 'completed_at' => '2026-08-18T13:00:05+00:00'],
                ],
            ],
            'vultr_instance_id' => 'vultr-123',
        ]);

        $response = $this->get(route('admin.servers.launches.show', $launch));

        $response->assertOk();
        $response->assertSee('id="admin-node-launch-root"', false);
        $response->assertSee('id="admin-node-launch-props"', false);

        $payload = $response->viewData('nodeLaunchPayload');

        $this->assertSame('Node Launch', $payload['meta']['title']);
        $this->assertSame($launch->id, $payload['launch']['id']);
        $this->assertSame('manual', $payload['launch']['source']);
        $this->assertSame('launch-node', $payload['launch']['node']['subdomain']);
        $this->assertSame('acme/gym-software@master', $payload['launch']['node']['repo']);
        $this->assertSame($admin->id, $payload['requestedBy']['id']);
        $this->assertSame(route('admin.servers.launches.status', $launch), $payload['urls']['status']);
        $this->assertSame(route('admin.servers.launches.retry', $launch), $payload['urls']['retry']);
        $this->assertSame(route('admin.servers.launches.cleanup', $launch), $payload['urls']['cleanup']);
        $this->assertSame(route('admin.servers.launches.show', $launch), $payload['urls']['self']);
        $this->assertArrayHasKey('validate_settings', $payload['stepLabels']);

        $status = $payload['status'];
        $this->assertSame('running', $status['status']);
        $this->assertSame('Create Database and DB User', $status['current_step_label']);
        $this->assertSame('vultr-123', $status['external_ids']['vultr_instance_id']);
        $this->assertSame($node->id, $status['server_node']['id']);
        $this->assertSame('production', $status['server_node']['environment']);
        $this->assertSame('8.5.1', $status['server_node']['php_version']);
        $this->assertSame(route('admin.servers.show', $node), $status['server_node']['show_url']);

        $steps = collect($status['steps'])->keyBy('key');
        $this->assertCount(count(\App\Services\ServerNodeLaunchService::STEP_LABELS), $status['steps']);
        $this->assertSame('completed', $steps['validate_settings']['status']);
        $this->assertSame('2026-08-18T13:00:00+00:00', $steps['validate_settings']['completed_at']);
        // Earlier steps without tracking metadata still count as done.
        $this->assertSame('completed', $steps['create_vultr_instance']['status']);
        $this->assertSame('running', $steps['create_nodepanel_database']['status']);
        $this->assertSame('pending', $steps['create_nodepanel_site']['status']);
        $this->assertSame('pending', $steps['verify_cluster_connectivity']['status']);
    }

    public function test_launch_show_page_returns_json_payload_for_json_requests(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $launch = ServerNodeLaunch::query()->create([
            'status' => ServerNodeLaunch::STATUS_PENDING,
            'request_payload' => [],
        ]);

        $response = $this->getJson(route('admin.servers.launches.show', $launch));

        $response->assertOk();
        $response->assertJsonPath('launch.id', $launch->id);
        $response->assertJsonPath('status.status', 'pending');
        $response->assertJsonPath('status.steps.0.key', 'validate_settings');
        $response->assertJsonPath('status.steps.0.status', 'pending');
    }

    public function test_status_endpoint_marks_failed_step_and_keeps_completed_ones(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $launch = ServerNodeLaunch::query()->create([
            'status' => ServerNodeLaunch::STATUS_FAILED,
            'current_step' => 'install_nodepanel_agent',
            'progress_percent' => 40,
            'error_message' => 'SSH timed out.',
            'request_payload' => [],
            'state_payload' => [
                'steps' => [
                    'create_vultr_instance' => ['status' => 'completed', 'completed_at' => '2026-08-18T13:00:00+00:00'],
                ],
            ],
        ]);

        $response = $this->getJson(route('admin.servers.launches.status', $launch));
        $response->assertOk();

        $steps = collect($response->json('steps'))->keyBy('key');
        $this->assertSame('failed', $steps['install_nodepanel_agent']['status']);
        $this->assertSame('completed', $steps['create_vultr_instance']['status']);
        $this->assertSame('completed', $steps['create_nodepanel_server']['status']);
        $this->assertSame('pending', $steps['create_nodepanel_database']['status']);
        $this->assertSame('Install NodePanel Agent', $response->json('current_step_label'));
        $this->assertNull($response->json('server_node'));
    }

    public function test_status_endpoint_marks_every_step_completed_when_launch_succeeded(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $launch = ServerNodeLaunch::query()->create([
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'current_step' => 'verify_cluster_connectivity',
            'progress_percent' => 100,
            'request_payload' => [],
        ]);

        $response = $this->getJson(route('admin.servers.launches.status', $launch));
        $response->assertOk();

        $statuses = collect($response->json('steps'))->pluck('status')->unique()->all();
        $this->assertSame(['completed'], $statuses);
    }

    public function test_retry_only_allows_failed_launches(): void
    {
        Queue::fake();

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $pendingLaunch = ServerNodeLaunch::query()->create([
            'status' => 'pending',
            'request_payload' => [],
        ]);

        $response = $this->post(route('admin.servers.launches.retry', $pendingLaunch));
        $response->assertRedirect();
        $response->assertSessionHas('error');

        Queue::assertNothingPushed();

        $failedLaunch = ServerNodeLaunch::query()->create([
            'status' => 'failed',
            'current_step' => 'validate_settings',
            'progress_percent' => 5,
            'request_payload' => [],
            'error_message' => 'boom',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
            'failed_at' => now(),
        ]);

        $response = $this->post(route('admin.servers.launches.retry', $failedLaunch));
        $response->assertRedirect(route('admin.servers.launches.show', $failedLaunch));
        $response->assertSessionHas('success');

        $failedLaunch->refresh();
        $this->assertSame('pending', $failedLaunch->status);
        $this->assertSame(0, (int) $failedLaunch->progress_percent);
        $this->assertNull($failedLaunch->current_step);
        $this->assertNull($failedLaunch->started_at);
        $this->assertNull($failedLaunch->finished_at);
        $this->assertNull($failedLaunch->failed_at);
        $this->assertNull($failedLaunch->error_message);
        $this->assertNull($failedLaunch->error_context);

        Queue::assertPushed(LaunchServerNodeJob::class, function (LaunchServerNodeJob $job) use ($failedLaunch): bool {
            return $job->launchId === (int) $failedLaunch->id;
        });
    }

    public function test_cleanup_removes_stale_server_node_row_when_safe(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $node = ServerNode::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'Stale Launch Node',
            'url' => 'https://stale-node.test',
            'api_token_hash' => 'hash',
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'status' => 'maintenance',
            'health_status' => 'degraded',
        ]);

        $launch = ServerNodeLaunch::query()->create([
            'status' => 'failed',
            'server_node_id' => $node->id,
            'request_payload' => [],
        ]);

        $response = $this->post(route('admin.servers.launches.cleanup', $launch));
        $response->assertRedirect(route('admin.servers.launches.show', $launch));
        $response->assertSessionHas('success');

        $this->assertDatabaseMissing('server_nodes', [
            'id' => $node->id,
        ]);

        $launch->refresh();
        $this->assertNull($launch->server_node_id);
    }
}
