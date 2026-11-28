<?php

namespace Tests\Feature;

use App\Jobs\LaunchServerNodeJob;
use App\Models\ServerNodeLaunch;
use App\Models\Setting;
use App\Services\NodePanelApiClient;
use App\Services\NodePanelIngressService;
use App\Services\NodeTlsCoverageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A failed launch is retried on the same launch row, so each step has to do
 * the right thing on its second run.
 *
 * NodePanel replays the first response to an Idempotency-Key for 24 hours,
 * whatever became of the work behind it. A retry that repeats the key of a
 * failed deployment or operation is therefore handed the same failure again
 * and never starts new work.
 */
class LaunchServerNodeJobRetryTest extends TestCase
{
    use RefreshDatabase;

    private const PANEL = 'https://panel.example.test';
    private const SITE = 'site_01test';

    private const STEPS = [
        'validate_settings',
        'create_server_node_record',
        'create_vultr_instance',
        'wait_for_vultr_instance',
        'create_nodepanel_server',
        'install_nodepanel_agent',
        'create_nodepanel_database',
        'create_nodepanel_site',
        'configure_nodepanel_git',
        'configure_github_deploy_key',
        'configure_deploy_commands',
        'configure_github_webhook',
        'render_node_env',
        'ensure_php_cli_runtime',
        'trigger_initial_deploy',
        'wait_for_initial_deploy_artifacts',
        'sync_node_cluster_registry',
        'create_cloudflare_hostname',
        'wait_for_cloudflare_hostname',
        'configure_nodepanel_ingress_post_deploy',
        'verify_cluster_connectivity',
    ];

    /** @var array<string, array<string, mixed>> first response per Idempotency-Key, as NodePanel keeps it */
    private array $replays = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        Setting::set('cluster.cloudflare.base_domain', 'example.test');
        Setting::set('cluster.launch.nodepanel.base_url', self::PANEL);
        Setting::set('cluster.launch.nodepanel.api_token', 'np_test_token');
        Setting::set('cluster.launch.vultr.accounts', json_encode([
            ['id' => 'acct-1', 'label' => 'Main', 'token' => 'vultr_test_token'],
        ]));
    }

    public function test_a_retry_after_a_failed_initial_deploy_starts_a_new_deployment(): void
    {
        $launch = $this->launchReadyFor('trigger_initial_deploy', ['nodepanel_site_id' => self::SITE]);
        $this->fakePanel(fn (Request $request, int $number): array => [
            'id' => 'dep_' . $number,
            'status' => 'failed',
            'failureStage' => 'build',
            'failureMessage' => 'npm run build exited 137',
        ]);

        $first = $this->runLaunch($launch);
        $second = $this->runLaunch($launch);

        $this->assertStringContainsString("'dep_1'", $first->getMessage());
        $this->assertStringContainsString("'dep_2'", $second->getMessage(), 'The retry was handed the first, failed deployment again.');
        $this->assertCount(2, array_unique($this->keysPostedTo('/git-binding/actions/deploy')));
    }

    public function test_a_retry_after_a_failed_database_operation_asks_for_a_new_one(): void
    {
        $launch = $this->launchReadyFor('create_nodepanel_database', ['nodepanel_server_id' => 'srv_01']);
        $this->fakePanel(fn (Request $request, int $number): array => $this->failedOperation($number, 'database'));

        $this->runLaunch($launch);
        $second = $this->runLaunch($launch);

        $this->assertStringContainsString("'op_2'", $second->getMessage());
        $this->assertCount(2, array_unique($this->keysPostedTo('/v1/databases')));
    }

    public function test_a_retry_after_a_failed_database_user_operation_asks_for_a_new_one(): void
    {
        $launch = $this->launchReadyFor('create_nodepanel_database', ['nodepanel_server_id' => 'srv_01']);
        $this->fakePanel(function (Request $request, int $number): array {
            if (str_ends_with($request->url(), '/users')) {
                return $this->failedOperation($number, 'database_user');
            }

            return [
                'id' => 'op_' . $number,
                'type' => 'database.create',
                'status' => 'succeeded',
                'resource' => ['type' => 'database', 'id' => 'db_01'],
            ];
        });

        $this->runLaunch($launch);
        $this->runLaunch($launch);

        $this->assertCount(1, $this->keysPostedTo('/v1/databases'), 'The database itself was created once and must not be asked for again.');
        $this->assertCount(2, array_unique($this->keysPostedTo('/v1/databases/db_01/users')));
    }

    public function test_a_retry_after_a_failed_site_operation_asks_for_a_new_one(): void
    {
        $launch = $this->launchReadyFor('create_nodepanel_site', ['nodepanel_server_id' => 'srv_01']);
        $this->fakePanel(fn (Request $request, int $number): array => $this->failedOperation($number, 'site'));

        $this->runLaunch($launch);
        $second = $this->runLaunch($launch);

        $this->assertStringContainsString("'op_2'", $second->getMessage());
        $this->assertCount(2, array_unique($this->keysPostedTo('/v1/sites')));
    }

    /**
     * The key is what stops a duplicate site when NodePanel accepted the
     * request but the answer never arrived, so it has to survive that.
     */
    public function test_a_retry_after_an_unanswered_site_request_repeats_the_same_key(): void
    {
        $launch = $this->launchReadyFor('create_nodepanel_site', ['nodepanel_server_id' => 'srv_01']);
        Http::fake([
            self::PANEL . '/v1/sites' => Http::response(['title' => 'Bad gateway'], 502),
        ]);

        $this->runLaunch($launch);
        $this->runLaunch($launch);

        $keys = $this->keysPostedTo('/v1/sites');
        $this->assertCount(2, $keys);
        $this->assertCount(1, array_unique($keys));
    }

    public function test_a_retry_after_failed_certificate_requests_asks_for_new_ones(): void
    {
        $launch = $this->launchReadyFor('configure_nodepanel_ingress_post_deploy', [
            'nodepanel_site_id' => self::SITE,
            'vultr_instance_ip' => '45.76.10.10',
        ]);

        $this->app->bind(NodePanelIngressService::class, fn (): NodePanelIngressService => new class (app(NodePanelApiClient::class)) extends NodePanelIngressService {
            protected function pause(int $seconds): void
            {
            }
        });
        $this->mock(NodeTlsCoverageService::class)
            ->shouldReceive('uncoveredHosts')
            ->andReturnUsing(fn (array $hosts): array => $hosts);

        $this->fakePanel(
            fn (Request $request, int $number): array => $this->failedOperation($number, 'ssl_certificate'),
            [
                self::PANEL . '/v1/domains*' => Http::response(['data' => [
                    ['id' => 'dom_origin', 'domain' => 'origin-uk-test-1.example.test'],
                    ['id' => 'dom_wildcard', 'domain' => '*.example.test'],
                ]]),
                self::PANEL . '/v1/sites/' . self::SITE => Http::response([
                    'data' => ['id' => self::SITE, 'primaryDomain' => 'uk-test-1.example.test'],
                ]),
            ],
        );

        $this->runLaunch($launch);
        $this->runLaunch($launch);

        $keys = $this->keysPostedTo('/sites/' . self::SITE . '/ssl-certificates');
        $this->assertCount(6, $keys);
        $this->assertCount(6, array_unique($keys), 'The retry repeated the keys of the three failed certificate requests.');
    }

    /**
     * Vultr has no idempotency key. When the answer to the create request is
     * lost the server may exist anyway, and a second create leaves the first
     * one running and billed with nothing pointing at it.
     */
    public function test_a_retry_after_a_lost_vultr_create_response_uses_the_server_that_was_created(): void
    {
        $launch = $this->launchReadyFor('create_vultr_instance');

        $creates = [];
        $lists = 0;
        Http::fake(function (Request $request) use (&$creates, &$lists) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if ($request->method() === 'POST' && $path === '/v2/instances') {
                $creates[] = $request->data();

                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            if ($request->method() === 'GET' && $path === '/v2/instances') {
                $lists++;

                return Http::response([
                    'instances' => [
                        // Another launch's server with the same label must never be taken over.
                        ['id' => 'inst_other', 'label' => 'UK Test 1', 'main_ip' => '45.76.10.99', 'tags' => ['gsl-another-launch']],
                        ['id' => 'inst_lost', 'label' => 'UK Test 1', 'main_ip' => '0.0.0.0', 'tags' => (array) ($creates[0]['tags'] ?? [])],
                    ],
                    'meta' => ['total' => 2, 'links' => ['next' => '', 'prev' => '']],
                ]);
            }

            // The next step polls the instance; stop the launch there.
            return Http::response(['error' => 'stop here'], 500);
        });

        $first = $this->runLaunch($launch);
        $this->assertStringContainsString('timed out', $first->getMessage());
        $this->assertSame(0, $lists, 'A first attempt has nothing to look for.');
        $this->assertNull($launch->refresh()->vultr_instance_id);

        $this->runLaunch($launch);

        $this->assertCount(1, $creates, 'The retry created a second server.');
        $this->assertSame(['gsl-' . $launch->uuid], $creates[0]['tags'] ?? null);
        $this->assertSame('inst_lost', $launch->refresh()->vultr_instance_id);
        $this->assertTrue($launch->isStepCompleted('create_vultr_instance'));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function launchReadyFor(string $step, array $attributes = []): ServerNodeLaunch
    {
        $steps = [];
        foreach (self::STEPS as $name) {
            if ($name === $step) {
                break;
            }
            $steps[$name] = ['status' => 'completed', 'completed_at' => now()->toIso8601String()];
        }

        return ServerNodeLaunch::query()->create(array_merge([
            'status' => ServerNodeLaunch::STATUS_PENDING,
            'vultr_account_id' => 'acct-1',
            'request_payload' => [
                'name' => 'UK Test 1',
                'node_subdomain' => 'uk-test-1',
                'vultr_account_id' => 'acct-1',
                'vultr_region' => 'lhr',
                'vultr_plan' => 'vc2-1c-1gb',
                'vultr_os_id' => '2284',
            ],
            'state_payload' => ['steps' => $steps],
        ], $attributes));
    }

    /**
     * Run the job the way the Retry button does: put the launch back to
     * pending and hand it to a worker. Every run in these tests ends in a
     * failure, which is returned.
     */
    private function runLaunch(ServerNodeLaunch $launch): \Throwable
    {
        $launch->refresh()->update(['status' => ServerNodeLaunch::STATUS_PENDING]);

        try {
            app()->call([new LaunchServerNodeJob((int) $launch->id), 'handle']);
        } catch (\Throwable $e) {
            return $e;
        }

        $this->fail('Expected the launch to stop with an error.');
    }

    /**
     * Fake NodePanel, including its idempotency: a repeated key gets the
     * first response back and no new work is started.
     *
     * @param callable(Request, int): array<string, mixed> $accept builds the 202 body for a key seen for the first time
     * @param array<string, mixed> $reads extra GET stubs
     */
    private function fakePanel(callable $accept, array $reads = []): void
    {
        Http::fake(array_merge($reads, [
            self::PANEL . '/*' => function (Request $request) use ($accept) {
                if ($request->method() !== 'POST') {
                    return Http::response(['data' => []]);
                }

                $key = (string) ($request->header('Idempotency-Key')[0] ?? '');
                if (!isset($this->replays[$key])) {
                    $this->replays[$key] = $accept($request, count($this->replays) + 1);
                }

                return Http::response(['data' => $this->replays[$key]], 202);
            },
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function failedOperation(int $number, string $resourceType): array
    {
        return [
            'id' => 'op_' . $number,
            'type' => $resourceType . '.provision',
            'status' => 'failed',
            'resource' => ['type' => $resourceType, 'id' => $resourceType . '_' . $number],
            'error' => ['message' => 'The agent reported an error.'],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function keysPostedTo(string $pathSuffix): array
    {
        $keys = [];
        foreach (Http::recorded() as [$request]) {
            if ($request->method() === 'POST' && str_ends_with($request->url(), $pathSuffix)) {
                $keys[] = (string) ($request->header('Idempotency-Key')[0] ?? '');
            }
        }

        return $keys;
    }
}
