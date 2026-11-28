<?php

namespace App\Jobs;

use App\Exceptions\NodePanelOperationFailedException;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Services\CloudflareSaasService;
use App\Services\ClusterContext;
use App\Services\GitHubDeployKeyService;
use App\Services\NodeBootstrapSshService;
use App\Services\NodePanelApiClient;
use App\Services\NodePanelIngressService;
use App\Services\NodeTlsCoverageService;
use App\Services\ServerConnector;
use App\Services\ServerNodeLaunchConfigService;
use App\Services\ServerNodeLaunchService;
use App\Services\VultrApiClient;
use App\Support\PlatformSubdomains;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class LaunchServerNodeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /**
     * @var array<int, int>
     */
    public array $backoff = [60, 180, 600, 1800, 3600];

    public int $timeout = 3600;

    private const SYSTEM_USERNAME_MAX_LENGTH = 32;

    /**
     * Mirrors NodePanel's SystemUsernamePolicy::RESERVED. Kept here so an
     * unusable username is caught before the site-create call rather than
     * coming back as a 422; if the lists drift, the worst case is that
     * validation error, which names the offending field plainly.
     *
     * @var array<int, string>
     */
    private const RESERVED_SYSTEM_USERNAMES = [
        'root', 'runcloud', 'nodepanel', 'nodepanelapp', 'wwwdata', 'nginx',
        'apache', 'mysql', 'postgres', 'redis', 'git', 'nobody', 'daemon',
        'bin', 'sys', 'sync', 'games', 'man', 'lp', 'mail', 'news', 'uucp',
        'proxy', 'backup', 'list', 'irc', 'gnats', 'sshd', 'ftp', 'admin',
        'ubuntu', 'debian', 'centos',
    ];

    public function __construct(public readonly int $launchId)
    {
        $this->onQueue('launches');
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('server-node-launch:' . $this->launchId))
                ->expireAfter(3600)
                ->releaseAfter(20),
        ];
    }

    public function handle(
        ServerNodeLaunchService $launchService,
        ServerNodeLaunchConfigService $configService,
        VultrApiClient $vultr,
        NodePanelApiClient $nodePanel,
        GitHubDeployKeyService $github,
        NodeBootstrapSshService $ssh,
        CloudflareSaasService $cloudflare,
        ClusterContext $clusterContext,
        ServerConnector $connector,
    ): void {
        $launch = ServerNodeLaunch::query()->find($this->launchId);
        if (!$launch) {
            return;
        }

        if ($launch->status === ServerNodeLaunch::STATUS_SUCCEEDED) {
            return;
        }

        // A gym's own node has nobody watching the launch page, so the queue's
        // backoff retries resume it (each step is idempotent). Admin launches
        // keep the explicit Retry button.
        if ($launch->status === ServerNodeLaunch::STATUS_FAILED && $launch->gym_id !== null && $this->attempts() > 1) {
            $launch->update([
                'status' => ServerNodeLaunch::STATUS_PENDING,
                'message' => 'Automatic retry '.$this->attempts().' of '.$this->tries.'.',
                'error_message' => null,
                'error_context' => null,
                'failed_at' => null,
            ]);
            $launch = $launchService->appendDiagnostic($launch->refresh(), 'Automatic retry after a failed attempt.', 'info', [
                'attempt' => $this->attempts(),
            ]);
        }

        // Skip stale queued duplicates after a failed run; explicit retry flips status back to pending.
        if (!in_array($launch->status, [ServerNodeLaunch::STATUS_PENDING, ServerNodeLaunch::STATUS_RUNNING], true)) {
            return;
        }

        $request = is_array($launch->request_payload) ? $launch->request_payload : [];
        $launch = $launchService->appendDiagnostic($launch, 'Launch job picked by worker.', 'info', [
            'job_attempt' => $this->attempts(),
            'status' => $launch->status,
        ]);

        try {
            $launch = $this->runStep($launchService, $launch, 'validate_settings', 5, 'Validating launch configuration.', function () use (
                $launch,
                $request,
                $configService,
                $cloudflare
            ) {
                $this->assertLaunchConfiguration($request, $configService, $cloudflare);

                return $launch;
            });

            $launch = $this->runStep($launchService, $launch, 'create_server_node_record', 10, 'Creating cluster server record.', function () use (
                $launch,
                $request,
                $launchService,
                $cloudflare
            ) {
                if ($launch->server_node_id !== null) {
                    return $launch;
                }

                $hostname = $cloudflare->hostnameForSubdomain((string) $request['node_subdomain']);
                $requestedName = trim((string) ($request['name'] ?? ''));
                $normalizedRequestedName = mb_strtolower($requestedName);
                $normalizedUrl = rtrim(mb_strtolower('https://' . $hostname), '/');

                $existingByName = ServerNode::query()
                    ->whereRaw('LOWER(TRIM(name)) = ?', [$normalizedRequestedName])
                    ->first(['id', 'name']);
                if ($existingByName !== null) {
                    throw new \RuntimeException('A server node with this name already exists.');
                }

                $existingByUrl = ServerNode::query()
                    ->where(function ($query) use ($normalizedUrl): void {
                        $query
                            ->whereRaw('LOWER(TRIM(url)) = ?', [$normalizedUrl])
                            ->orWhereRaw('LOWER(TRIM(url)) = ?', [$normalizedUrl . '/']);
                    })
                    ->first(['id', 'url']);
                if ($existingByUrl !== null) {
                    throw new \RuntimeException('A server node with this URL already exists.');
                }

                $plainToken = Str::random(64);

                $node = ServerNode::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'name' => $requestedName,
                    'url' => 'https://' . $hostname,
                    'region' => isset($request['region']) ? trim((string) $request['region']) : null,
                    'api_token_hash' => Hash::make($plainToken),
                    'api_token_encrypted' => encrypt($plainToken),
                    'is_admin_node' => false,
                    'is_default_assignment' => (bool) ($request['is_default_assignment'] ?? false),
                    'status' => 'maintenance',
                    'health_status' => 'degraded',
                    'max_tenants' => isset($request['max_tenants']) ? (int) $request['max_tenants'] : null,
                    'notes' => 'Provisioned by launch ' . $launch->uuid,
                ]);

                $launch->server_node_id = $node->id;
                $launch->vultr_account_id = trim((string) ($request['vultr_account_id'] ?? ''));
                $launch->save();

                $launchService->putState($launch, 'resolved.hostname', $hostname);

                $this->pointGymAtDedicatedNode($launch, $node);

                return $launch->refresh();
            });

            // Remaining orchestration steps continue below.
            $launch = $this->executeProvisioningSteps(
                launch: $launch,
                request: $request,
                launchService: $launchService,
                configService: $configService,
                vultr: $vultr,
                nodePanel: $nodePanel,
                github: $github,
                ssh: $ssh,
                cloudflare: $cloudflare,
                clusterContext: $clusterContext,
                connector: $connector,
            );

            if ($launch->server_node_id !== null) {
                $node = ServerNode::query()->find($launch->server_node_id);
                if ($node) {
                    $node->update([
                        'status' => 'active',
                        'health_status' => 'healthy',
                    ]);
                }
            }

            $launch = $launchService->markSucceeded($launch->refresh(), 'Node launch completed successfully.');
            $launchService->appendDiagnostic($launch, 'Launch completed successfully.', 'info');

            if ($launch->gym_id !== null && $launch->server_node_id !== null) {
                MigrateGymToDedicatedNodeJob::dispatch((int) $launch->gym_id, (int) $launch->server_node_id)
                    ->delay(now()->addSeconds(15));
            }
        } catch (\Throwable $e) {
            $launch = $launchService->markFailed($launch->refresh(), $e->getMessage(), [
                'step' => (string) ($launch->current_step ?? ''),
                'attempt' => $this->attempts(),
                'exception' => get_class($e),
            ]);
            $launchService->appendDiagnostic($launch, 'Launch failed: ' . $e->getMessage(), 'error', [
                'exception' => get_class($e),
                'attempt' => $this->attempts(),
            ]);

            if ($launch->server_node_id !== null) {
                $node = ServerNode::query()->find($launch->server_node_id);
                if ($node) {
                    $node->update([
                        'status' => 'maintenance',
                        'health_status' => 'degraded',
                    ]);
                }
            }

            throw $e;
        }
    }

    /**
     * Block until TCP/22 accepts connections on the new instance, returning
     * the seconds waited. Gives up after ten minutes.
     */
    protected function waitForSshPort(string $host, int $port = 22, int $timeoutSeconds = 600): int
    {
        $started = time();
        while (true) {
            $errno = 0;
            $errstr = '';
            $socket = @fsockopen($host, $port, $errno, $errstr, 5);
            if (is_resource($socket)) {
                fclose($socket);

                return time() - $started;
            }

            if (time() - $started >= $timeoutSeconds) {
                throw new \RuntimeException(sprintf(
                    'SSH port %d on %s did not open within %d seconds (%s).',
                    $port,
                    $host,
                    $timeoutSeconds,
                    $errstr !== '' ? $errstr : 'no response'
                ));
            }

            sleep(10);
        }
    }

    /**
     * A launch queued for a gym (auto-launch after paid signup) provisions
     * that gym's own node, so the gym's pending handoff target becomes the
     * node as soon as its record exists. Once the launch finishes the gym is
     * moved there (MigrateGymToDedicatedNodeJob).
     */
    private function pointGymAtDedicatedNode(ServerNodeLaunch $launch, ServerNode $node): void
    {
        if ($launch->gym_id === null) {
            return;
        }

        $gym = Gym::query()->withoutGlobalScopes()->find((int) $launch->gym_id);
        if (! $gym || $gym->server_node_id !== null) {
            return;
        }

        $gym->update(['pending_server_node_id' => $node->id]);
    }

    /**
     * @param array<string, mixed> $request
     */
    private function executeProvisioningSteps(
        ServerNodeLaunch $launch,
        array $request,
        ServerNodeLaunchService $launchService,
        ServerNodeLaunchConfigService $configService,
        VultrApiClient $vultr,
        NodePanelApiClient $nodePanel,
        GitHubDeployKeyService $github,
        NodeBootstrapSshService $ssh,
        CloudflareSaasService $cloudflare,
        ClusterContext $clusterContext,
        ServerConnector $connector,
    ): ServerNodeLaunch {
        $launch = $this->runStep($launchService, $launch, 'create_vultr_instance', 20, 'Creating Vultr instance.', function () use (
            $launch,
            $request,
            $configService,
            $vultr,
            $launchService
        ) {
            if (is_string($launch->vultr_instance_id) && trim($launch->vultr_instance_id) !== '') {
                return $launch;
            }

            $account = $configService->vultrAccountById((string) $request['vultr_account_id']);
            if (!$account) {
                throw new \RuntimeException('Selected Vultr account configuration was not found.');
            }

            // Vultr has no idempotency key, and a create request whose answer
            // is lost may still have made the server. Every instance is tagged
            // with its launch, and once a create has been sent a retry looks
            // for that tag before it creates anything.
            $tag = 'gsl-' . $launch->uuid;
            $instance = null;
            if ((bool) data_get($launch->state_payload, 'runtime.vultr_create_requested')) {
                $existing = $vultr->listInstancesByTag((string) $account['token'], $tag);
                if ($existing !== []) {
                    $instance = $existing[0];
                    $launch = $launchService->appendDiagnostic(
                        $launch,
                        'Found the Vultr instance an earlier attempt created. Using it instead of creating another.',
                        'info',
                        ['instance_id' => (string) ($instance['id'] ?? '')]
                    );
                }
                if (count($existing) > 1) {
                    $launch = $launchService->appendDiagnostic(
                        $launch,
                        'More than one Vultr instance has this launch\'s tag. The oldest is being used. Delete the others in the Vultr dashboard.',
                        'warning',
                        ['tag' => $tag, 'instance_ids' => array_column($existing, 'id')]
                    );
                }
            }

            if ($instance === null) {
                $launchService->putState($launch, 'runtime.vultr_create_requested', true);

                $instance = $vultr->createInstance(
                    apiToken: (string) $account['token'],
                    label: $this->buildVultrLabel((string) $request['name'], (string) $request['node_subdomain']),
                    region: (string) $request['vultr_region'],
                    plan: (string) $request['vultr_plan'],
                    osId: (string) $request['vultr_os_id'],
                    sshKeyId: $account['ssh_key_id'] ?? null,
                    tags: [$tag],
                );
            }

            $instanceId = (string) ($instance['id'] ?? '');
            if ($instanceId === '') {
                throw new \RuntimeException('Vultr create-instance response did not include an instance ID.');
            }

            $launchService->setExternalId($launch, 'vultr_instance_id', $instanceId);
            $mainIp = trim((string) ($instance['main_ip'] ?? ''));
            if ($this->isUsablePublicIpv4($mainIp)) {
                $launchService->setExternalId($launch, 'vultr_instance_ip', $mainIp);
            }

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'wait_for_vultr_instance', 30, 'Waiting for Vultr instance networking.', function () use (
            $launch,
            $request,
            $configService,
            $vultr,
            $launchService
        ) {
            $existingIp = trim((string) $launch->vultr_instance_ip);
            if ($this->isUsablePublicIpv4($existingIp)) {
                return $launch;
            }

            $instanceId = trim((string) $launch->vultr_instance_id);
            if ($instanceId === '') {
                throw new \RuntimeException('Vultr instance ID missing from launch state.');
            }

            $account = $configService->vultrAccountById((string) $request['vultr_account_id']);
            if (!$account) {
                throw new \RuntimeException('Selected Vultr account configuration was not found.');
            }

            $mainIp = '';
            for ($attempt = 1; $attempt <= 72; $attempt++) {
                $instance = $vultr->getInstance((string) $account['token'], $instanceId);
                $status = strtolower(trim((string) ($instance['status'] ?? '')));
                $mainIp = trim((string) ($instance['main_ip'] ?? ''));

                if ($attempt === 1 || $attempt % 6 === 0) {
                    $launch = $launchService->appendDiagnostic($launch, 'Polling Vultr instance status.', 'info', [
                        'attempt' => $attempt,
                        'status' => $status,
                        'main_ip' => $mainIp !== '' ? $mainIp : null,
                    ]);
                }

                if ($status === 'active' && $mainIp !== '') {
                    break;
                }

                sleep(10);
            }

            if (!$this->isUsablePublicIpv4($mainIp)) {
                throw new \RuntimeException('Timed out waiting for Vultr instance to become active with a public IP.');
            }

            $launchService->setExternalId($launch, 'vultr_instance_ip', $mainIp);

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'create_nodepanel_server', 38, 'Registering server in NodePanel.', function () use (
            $launch,
            $configService,
            $nodePanel,
            $launchService,
            $request
        ) {
            if ($launch->nodepanel_server_id !== null) {
                return $launch;
            }

            $ipAddress = trim((string) $launch->vultr_instance_ip);
            if ($ipAddress === '') {
                throw new \RuntimeException('Vultr instance IP is unavailable.');
            }

            $server = $this->createOrResolveNodePanelServer(
                nodePanel: $nodePanel,
                baseUrl: $configService->nodePanelBaseUrl(),
                apiToken: $configService->nodePanelApiToken(),
                launch: $launch,
                requestedName: (string) $request['name'],
                ipAddress: $ipAddress,
            );

            $serverId = trim((string) ($server['id'] ?? ''));
            if ($serverId === '') {
                throw new \RuntimeException('NodePanel server ID was not returned by the create-server API.');
            }

            $launchService->setExternalId($launch, 'nodepanel_server_id', $serverId);
            $launchService->putState($launch, 'runtime.nodepanel_server_name', trim((string) ($server['name'] ?? $request['name'])));
            $launch = $launchService->appendDiagnostic($launch, 'NodePanel server resolved.', 'info', [
                'nodepanel_server_id' => $serverId,
                'name' => trim((string) ($server['name'] ?? $request['name'])),
                'ip' => $ipAddress,
            ]);

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'install_nodepanel_agent', 45, 'Installing NodePanel agent via SSH.', function () use (
            $launch,
            $configService,
            $nodePanel,
            $ssh,
            $launchService
        ) {
            $already = data_get($launch->state_payload, 'runtime.nodepanel_agent_installed');
            if ((bool) $already) {
                return $launch;
            }

            if ($launch->nodepanel_server_id === null) {
                throw new \RuntimeException('NodePanel server ID is unavailable.');
            }

            $baseUrl = $configService->nodePanelBaseUrl();
            $apiToken = $configService->nodePanelApiToken();
            $serverId = (string) $launch->nodepanel_server_id;

            $server = $nodePanel->getServer($baseUrl, $apiToken, $serverId);
            if ($this->nodePanelAgentIsReady((string) data_get($server, 'agent.status', ''))) {
                $launchService->putState($launch, 'runtime.nodepanel_agent_installed', true);
                $launch = $launchService->appendDiagnostic($launch, 'NodePanel agent is already connected; skipping installer run.', 'info', [
                    'agent_status' => strtolower(trim((string) data_get($server, 'agent.status', ''))),
                ]);

                return $launch->refresh();
            }

            $host = trim((string) $launch->vultr_instance_ip);
            if (!$this->isUsablePublicIpv4($host)) {
                throw new \RuntimeException('Vultr instance IP is unavailable or invalid for SSH bootstrap.');
            }

            // Vultr reports the instance "active" before sshd is listening;
            // connecting straight away fails with "Connection refused".
            $launch = $launchService->appendDiagnostic($launch, 'Waiting for SSH on the new instance.', 'info', ['host' => $host]);
            $sshWaitSeconds = $this->waitForSshPort($host);
            $launch = $launchService->appendDiagnostic($launch, 'SSH port is open.', 'info', [
                'host' => $host,
                'waited_seconds' => $sshWaitSeconds,
            ]);

            // The install command embeds a one-time token (4h validity) and is
            // returned exactly once — mint a fresh run on every attempt and
            // never write the command itself into diagnostics.
            $installerRun = $nodePanel->createInstallerRun($baseUrl, $apiToken, $serverId);
            $script = $installerRun['command'];
            $runId = trim((string) data_get($installerRun, 'run.id', ''));
            if ($runId !== '') {
                $launchService->putState($launch, 'runtime.nodepanel_installer_run_id', $runId);
            }
            $launch = $launchService->appendDiagnostic($launch, 'Minted NodePanel installer run.', 'info', [
                'installer_run_id' => $runId !== '' ? $runId : null,
                'host' => $host,
                'username' => $configService->bootstrapSshUsername(),
            ]);

            $launch = $launchService->appendDiagnostic($launch, 'Executing NodePanel agent installer over SSH. This may take several minutes.', 'info');

            $sshOutputLinesLogged = 0;
            $sshOutputSuppressed = 0;
            $sshOutputTruncated = false;
            $lastSuppressedHeartbeat = microtime(true);
            $maxLoggedLines = 120;

            $ssh->runScript(
                host: $host,
                username: $configService->bootstrapSshUsername(),
                privateKey: $configService->bootstrapSshPrivateKey(),
                script: $script,
                timeoutSeconds: 1800,
                onOutput: function (string $type, string $buffer) use (
                    &$launch,
                    $launchService,
                    &$sshOutputLinesLogged,
                    &$sshOutputSuppressed,
                    &$sshOutputTruncated,
                    &$lastSuppressedHeartbeat,
                    $maxLoggedLines
                ): void {
                    $lines = preg_split('/\r\n|\r|\n/', $buffer) ?: [];
                    foreach ($lines as $line) {
                        $clean = trim((string) $line);
                        if ($clean === '') {
                            continue;
                        }

                        if ($sshOutputTruncated) {
                            $sshOutputSuppressed++;
                            $now = microtime(true);
                            if (
                                $sshOutputSuppressed % 40 === 0
                                || ($now - $lastSuppressedHeartbeat) >= 30
                            ) {
                                $launch = $launchService->appendDiagnostic(
                                    $launch,
                                    'SSH install still running; output is being condensed.',
                                    'debug',
                                    ['suppressed_lines' => $sshOutputSuppressed]
                                );
                                $lastSuppressedHeartbeat = $now;
                            }

                            continue;
                        }

                        if ($sshOutputLinesLogged >= $maxLoggedLines) {
                            $launch = $launchService->appendDiagnostic(
                                $launch,
                                'SSH output truncated for readability; live condensed updates will continue.',
                                'debug',
                                ['max_logged_lines' => $maxLoggedLines]
                            );
                            $sshOutputTruncated = true;
                            $sshOutputSuppressed++;
                            continue;
                        }

                        $launch = $launchService->appendDiagnostic(
                            $launch,
                            mb_substr('SSH[' . $type . ']: ' . $clean, 0, 450),
                            'debug'
                        );
                        $sshOutputLinesLogged++;
                    }
                }
            );

            $launch = $launchService->appendDiagnostic($launch, 'NodePanel agent installer script completed; waiting for the agent to come online.', 'info', [
                'logged_lines' => $sshOutputLinesLogged,
                'suppressed_lines' => $sshOutputSuppressed,
            ]);

            $agentStatus = '';
            for ($attempt = 1; $attempt <= 60; $attempt++) {
                $server = $nodePanel->getServer($baseUrl, $apiToken, $serverId);
                $agentStatus = strtolower(trim((string) data_get($server, 'agent.status', '')));

                if ($attempt === 1 || $attempt % 6 === 0) {
                    $launch = $launchService->appendDiagnostic($launch, 'Polling NodePanel agent status.', 'info', [
                        'attempt' => $attempt,
                        'agent_status' => $agentStatus !== '' ? $agentStatus : null,
                    ]);
                }

                if ($this->nodePanelAgentIsReady($agentStatus)) {
                    break;
                }

                sleep(10);
            }

            if (!$this->nodePanelAgentIsReady($agentStatus)) {
                throw new \RuntimeException(
                    'Timed out waiting for the NodePanel agent to connect (last status: '
                    . ($agentStatus !== '' ? $agentStatus : 'unknown')
                    . '). Expected "online" or "poll_only".'
                );
            }

            if ($agentStatus === 'poll_only') {
                $launch = $launchService->appendDiagnostic(
                    $launch,
                    'NodePanel agent connected over polling; the panel could not verify its push path, so agent tasks run with heartbeat-interval latency. '
                    . 'Provisioning continues normally. To promote it to "online", allow the panel IP to reach the agent push port on this node.',
                    'info',
                    ['agent_status' => $agentStatus]
                );
            }

            $launchService->putState($launch, 'runtime.nodepanel_agent_status', $agentStatus);
            $launchService->putState($launch, 'runtime.nodepanel_agent_installed', true);

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'create_nodepanel_database', 55, 'Creating NodePanel database and user.', function () use (
            $launch,
            $configService,
            $nodePanel,
            $launchService,
            $request
        ) {
            if ($launch->nodepanel_database_id !== null && (bool) data_get($launch->state_payload, 'runtime.database.user_created')) {
                return $launch;
            }

            if ($launch->nodepanel_server_id === null) {
                throw new \RuntimeException('NodePanel server ID is unavailable.');
            }

            $baseUrl = $configService->nodePanelBaseUrl();
            $apiToken = $configService->nodePanelApiToken();
            $subdomain = (string) $request['node_subdomain'];

            // Persist generated credentials before any API call so job retries
            // replay the same idempotent request body instead of drifting.
            $databaseName = trim((string) data_get($launch->state_payload, 'runtime.database.name', ''));
            if ($databaseName === '') {
                $databaseName = $this->buildDatabaseName($subdomain);
                $launchService->putState($launch, 'runtime.database.name', $databaseName);
            }

            $databaseUsername = trim((string) data_get($launch->state_payload, 'runtime.database.username', ''));
            if ($databaseUsername === '') {
                $databaseUsername = $this->buildDatabaseUsername($subdomain);
                $launchService->putState($launch, 'runtime.database.username', $databaseUsername);
            }

            $databasePassword = '';
            $passwordEncrypted = trim((string) data_get($launch->state_payload, 'runtime.database.password_encrypted', ''));
            if ($passwordEncrypted !== '') {
                try {
                    $databasePassword = (string) decrypt($passwordEncrypted);
                } catch (\Throwable) {
                    $databasePassword = '';
                }
            }
            if ($databasePassword === '') {
                $databasePassword = Str::random(24);
                $launchService->putState($launch, 'runtime.database.password_encrypted', encrypt($databasePassword));
            }

            if ($launch->nodepanel_database_id === null) {
                $operation = $nodePanel->createDatabase(
                    baseUrl: $baseUrl,
                    apiToken: $apiToken,
                    serverId: (string) $launch->nodepanel_server_id,
                    databaseName: $databaseName,
                    engine: (string) $configService->nodePanelDefaults()['databaseEngine'],
                    idempotencyKey: $this->idempotencyKey($launch, 'database'),
                );
                $databaseId = $nodePanel->operationResourceId($operation, 'database');
                $this->waitForKeyedOperation($nodePanel, $launchService, $launch, 'database', $baseUrl, $apiToken, $operation, 600);

                $launchService->setExternalId($launch, 'nodepanel_database_id', $databaseId);
                $launch = $launch->refresh();
            }

            if (!(bool) data_get($launch->state_payload, 'runtime.database.user_created')) {
                $operation = $nodePanel->createDatabaseUser(
                    baseUrl: $baseUrl,
                    apiToken: $apiToken,
                    databaseId: (string) $launch->nodepanel_database_id,
                    username: $databaseUsername,
                    password: $databasePassword,
                    idempotencyKey: $this->idempotencyKey($launch, 'database-user'),
                );
                // Grants are implicit: NodePanel applies full CRUD/DDL for the
                // user on this database via the agent.
                $this->waitForKeyedOperation($nodePanel, $launchService, $launch, 'database-user', $baseUrl, $apiToken, $operation, 600);
                $launchService->putState($launch, 'runtime.database.user_created', true);
            }

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'create_nodepanel_site', 66, 'Creating NodePanel site.', function () use (
            $launch,
            $configService,
            $nodePanel,
            $launchService,
            $request,
            $cloudflare
        ) {
            if ($launch->nodepanel_site_id !== null) {
                return $launch;
            }

            if ($launch->nodepanel_server_id === null) {
                throw new \RuntimeException('NodePanel server ID is unavailable.');
            }

            $baseUrl = $configService->nodePanelBaseUrl();
            $apiToken = $configService->nodePanelApiToken();
            $defaults = $configService->nodePanelDefaults();
            $hostname = $cloudflare->hostnameForSubdomain((string) $request['node_subdomain']);
            $siteName = $this->buildWebAppName((string) $request['node_subdomain']);
            $systemUsername = $this->buildSystemUsername((string) $request['node_subdomain']);
            $phpVersion = (string) $defaults['phpVersion'];

            // Home-layout sites live at /home/{user}/webapps/{appDirectory}
            // where appDirectory is the slug of the site name — our site name
            // is already that slug, so the path is fully deterministic.
            $appRoot = '/home/' . $systemUsername . '/webapps/' . $siteName;
            $documentRoot = $appRoot . '/public';

            // NodePanel creates the system user, directories, PHP-FPM pool and
            // nginx vhost as part of a single site.provision operation.
            $operation = $nodePanel->createSite($baseUrl, $apiToken, [
                'name' => $siteName,
                'serverId' => (string) $launch->nodepanel_server_id,
                'primaryDomain' => $hostname,
                'systemUsername' => $systemUsername,
                'type' => (string) $defaults['siteType'],
                'phpVersion' => $phpVersion,
                'documentRoot' => $documentRoot,
            ], $this->idempotencyKey($launch, 'site'));

            $siteId = $nodePanel->operationResourceId($operation, 'site');
            $this->waitForKeyedOperation($nodePanel, $launchService, $launch, 'site', $baseUrl, $apiToken, $operation, 900);

            $launchService->setExternalId($launch, 'nodepanel_site_id', $siteId);
            $launchService->putState($launch, 'runtime.system_username', $systemUsername);
            $launchService->putState($launch, 'runtime.webapp.name', $siteName);
            $launchService->putState($launch, 'runtime.webapp.php_version', $phpVersion);
            $launchService->putState($launch, 'runtime.webapp.path', $appRoot);
            $launchService->putState($launch, 'runtime.webapp.public_path', $documentRoot);
            $launchService->putState($launch, 'runtime.webapp.type', (string) $defaults['siteType']);

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'configure_nodepanel_git', 72, 'Configuring NodePanel git binding.', function () use (
            $launch,
            $configService,
            $nodePanel,
            $launchService
        ) {
            $repo = $this->resolveRepository($launch, $configService);
            $launchService->putState($launch, 'runtime.repo', $repo);

            if ((bool) data_get($launch->state_payload, 'runtime.git_binding.created')) {
                return $launch;
            }

            if ($launch->nodepanel_site_id === null) {
                throw new \RuntimeException('NodePanel site ID is unavailable.');
            }

            $baseUrl = $configService->nodePanelBaseUrl();
            $apiToken = $configService->nodePanelApiToken();

            // The binding mints the deploy keypair and (for GitHub HMAC mode)
            // the auto-deploy webhook credentials in the same response.
            $binding = $nodePanel->createGitBinding(
                baseUrl: $baseUrl,
                apiToken: $apiToken,
                siteId: (string) $launch->nodepanel_site_id,
                payload: [
                    'repositoryUrl' => 'git@github.com:' . $repo['owner'] . '/' . $repo['name'] . '.git',
                    'branch' => $repo['branch'],
                    'provider' => 'github',
                ],
                idempotencyKey: $this->idempotencyKey($launch, 'git-binding'),
            );

            $launch = $this->storeGitBindingRuntime($launch, $launchService, $binding);

            if (trim((string) data_get($launch->state_payload, 'runtime.git_binding.deploy_key_public', '')) === '') {
                throw new \RuntimeException('NodePanel git binding did not return a deploy key public half.');
            }

            $launchService->putState($launch, 'runtime.git_binding.created', true);

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'configure_github_deploy_key', 76, 'Configuring GitHub deploy key.', function () use (
            $launch,
            $configService,
            $nodePanel,
            $github,
            $launchService
        ) {
            if ($launch->github_deploy_key_id !== null) {
                return $launch;
            }

            $repo = $this->resolveRepository($launch, $configService);
            $publicKey = trim((string) data_get($launch->state_payload, 'runtime.git_binding.deploy_key_public', ''));
            if ($publicKey === '') {
                $binding = $nodePanel->getGitBinding(
                    $configService->nodePanelBaseUrl(),
                    $configService->nodePanelApiToken(),
                    (string) $launch->nodepanel_site_id,
                );
                $launch = $this->storeGitBindingRuntime($launch, $launchService, $binding);
                $publicKey = trim((string) data_get($launch->state_payload, 'runtime.git_binding.deploy_key_public', ''));
            }

            if ($publicKey === '') {
                throw new \RuntimeException('NodePanel deploy key public half is unavailable for GitHub registration.');
            }

            $deployKey = $github->createDeployKey(
                apiToken: $configService->githubApiToken(),
                owner: $repo['owner'],
                repo: $repo['name'],
                title: 'gym-node-launch-' . $launch->uuid,
                publicKey: $publicKey,
                readOnly: true,
            );

            $deployKeyId = $this->extractId($deployKey, ['id']);
            if ($deployKeyId === null) {
                throw new \RuntimeException('GitHub deploy key ID was not returned.');
            }

            $launchService->setExternalId($launch, 'github_deploy_key_id', $deployKeyId);

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'configure_deploy_commands', 80, 'Setting NodePanel deploy commands.', function () use (
            $launch,
            $configService,
            $nodePanel,
            $launchService
        ) {
            if ((bool) data_get($launch->state_payload, 'runtime.git_binding.deploy_commands_configured')) {
                return $launch;
            }

            if ($launch->nodepanel_site_id === null) {
                throw new \RuntimeException('NodePanel site ID is unavailable.');
            }

            $nodePanel->updateGitBinding(
                $configService->nodePanelBaseUrl(),
                $configService->nodePanelApiToken(),
                (string) $launch->nodepanel_site_id,
                ['deployCommands' => self::nodeDeployCommands()],
            );

            $launchService->putState($launch, 'runtime.git_binding.deploy_commands_configured', true);

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'configure_github_webhook', 84, 'Configuring GitHub webhook for auto-deploy.', function () use (
            $launch,
            $configService,
            $nodePanel,
            $github,
            $launchService
        ) {
            if ($launch->nodepanel_site_id === null) {
                throw new \RuntimeException('NodePanel site ID is unavailable.');
            }

            $repo = $this->resolveRepository($launch, $configService);
            if ($repo['owner'] === '' || $repo['name'] === '') {
                throw new \RuntimeException('GitHub repository owner/name is unavailable for webhook setup.');
            }

            $webhookUrl = trim((string) data_get($launch->state_payload, 'runtime.git_binding.webhook_url', ''));
            $webhookSecret = $this->decryptedGitBindingWebhookSecret($launch);
            if ($webhookUrl === '' || $webhookSecret === '') {
                $binding = $nodePanel->getGitBinding(
                    $configService->nodePanelBaseUrl(),
                    $configService->nodePanelApiToken(),
                    (string) $launch->nodepanel_site_id,
                );
                $launch = $this->storeGitBindingRuntime($launch, $launchService, $binding);
                $webhookUrl = trim((string) data_get($launch->state_payload, 'runtime.git_binding.webhook_url', ''));
                $webhookSecret = $this->decryptedGitBindingWebhookSecret($launch);
            }

            if ($webhookUrl === '') {
                throw new \RuntimeException('NodePanel webhook URL is unavailable; cannot configure GitHub auto-deploy webhook.');
            }

            $webhook = $github->ensurePushWebhook(
                apiToken: $configService->githubApiToken(),
                owner: $repo['owner'],
                repo: $repo['name'],
                url: $webhookUrl,
                secret: $webhookSecret !== '' ? $webhookSecret : null,
            );

            $webhookId = $this->extractId($webhook, ['id', 'hookId', 'hook_id']);
            if ($webhookId !== null) {
                $launchService->putState($launch, 'runtime.github_webhook.id', (string) $webhookId);
            }
            $launchService->putState($launch, 'runtime.github_webhook.configured_at', now()->toIso8601String());
            $launch = $launchService->appendDiagnostic($launch, 'GitHub push webhook configured for NodePanel auto-deploy.', 'info', [
                'repo' => $repo['owner'] . '/' . $repo['name'],
                'github_hook_id' => $webhookId,
                'signed' => $webhookSecret !== '',
            ]);

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'render_node_env', 88, 'Rendering and uploading node .env file.', function () use (
            $launch,
            $request,
            $configService,
            $launchService,
            $ssh,
            $clusterContext,
            $cloudflare
        ) {
            $already = data_get($launch->state_payload, 'runtime.env_uploaded');
            if ((bool) $already) {
                return $launch;
            }

            if ($launch->server_node_id === null) {
                throw new \RuntimeException('Server node reference is missing from launch.');
            }

            $node = ServerNode::query()->find($launch->server_node_id);
            if (!$node) {
                throw new \RuntimeException('Server node not found.');
            }

            $clusterApiToken = '';
            if (is_string($node->api_token_encrypted) && trim($node->api_token_encrypted) !== '') {
                try {
                    $clusterApiToken = (string) decrypt($node->api_token_encrypted);
                } catch (\Throwable) {
                    $clusterApiToken = '';
                }
            }
            if ($clusterApiToken === '') {
                throw new \RuntimeException('Unable to decrypt node CLUSTER_API_TOKEN for env generation.');
            }

            $databaseName = trim((string) data_get($launch->state_payload, 'runtime.database.name', ''));
            $databaseUsername = trim((string) data_get($launch->state_payload, 'runtime.database.username', ''));
            $databasePasswordEncrypted = trim((string) data_get($launch->state_payload, 'runtime.database.password_encrypted', ''));
            if ($databaseName === '' || $databaseUsername === '' || $databasePasswordEncrypted === '') {
                throw new \RuntimeException('Database credentials were not recorded in launch state.');
            }

            $databasePassword = '';
            try {
                $databasePassword = (string) decrypt($databasePasswordEncrypted);
            } catch (\Throwable) {
                $databasePassword = '';
            }
            if ($databasePassword === '') {
                throw new \RuntimeException('Unable to decrypt generated database password.');
            }

            $hostname = $cloudflare->hostnameForSubdomain((string) $request['node_subdomain']);
            $appUrl = 'https://' . $hostname;
            $adminUrl = rtrim($clusterContext->adminUrl(), '/');
            if ($adminUrl === '') {
                $adminUrl = rtrim((string) config('app.url', ''), '/');
            }
            $adminNodeUuid = (string) $this->resolveAdminNodeForRuntimeRepair()->uuid;
            $phpVersion = trim((string) data_get($launch->state_payload, 'runtime.webapp.php_version', ''));
            if ($phpVersion === '') {
                $defaults = $configService->nodePanelDefaults();
                $phpVersion = $configService->normalizeNodePanelPhpVersion((string) ($defaults['phpVersion'] ?? ''));
            }

            $envContents = $this->renderNodeEnv([
                'app_url' => $appUrl,
                'node_id' => (string) $node->uuid,
                'cluster_admin_url' => $adminUrl,
                'cluster_admin_node_uuid' => $adminNodeUuid,
                'cluster_api_token' => $clusterApiToken,
                'db_database' => $databaseName,
                'db_username' => $databaseUsername,
                'db_password' => $databasePassword,
                'tenancy_mode' => (string) config('tenancy.mode', 'single_db'),
                'php_version' => $phpVersion,
                'mail_from_address' => (string) config('mail.from.address', ''),
                'mail_from_name' => (string) config('mail.from.name', ''),
                'timezone' => (string) ($request['timezone'] ?? ''),
            ]);

            $webappPathCandidates = $this->resolveWebAppPathCandidatesForLaunch($launch, $request, $cloudflare);
            $command = $this->buildRemoteEnvWriteCommand(
                $webappPathCandidates,
                $envContents,
                $this->resolveSystemUsernameForLaunch($launch, $request),
            );
            $sshHost = trim((string) $launch->vultr_instance_ip);
            if (!$this->isUsablePublicIpv4($sshHost)) {
                throw new \RuntimeException('Vultr instance IP is unavailable or invalid for SSH env upload.');
            }
            $ssh->runScript(
                host: $sshHost,
                username: $configService->bootstrapSshUsername(),
                privateKey: $configService->bootstrapSshPrivateKey(),
                script: $command,
                timeoutSeconds: 600,
            );

            $launchService->putState($launch, 'runtime.env_uploaded', true);

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'ensure_php_cli_runtime', 90, 'Ensuring compatible PHP CLI on node.', function () use (
            $launch,
            $configService,
            $launchService,
            $ssh
        ) {
            $already = data_get($launch->state_payload, 'runtime.php_cli_ready');
            if ((bool) $already) {
                return $launch;
            }

            $sshHost = trim((string) $launch->vultr_instance_ip);
            if (!$this->isUsablePublicIpv4($sshHost)) {
                throw new \RuntimeException('Vultr instance IP is unavailable or invalid for PHP CLI bootstrap.');
            }

            // NodePanel installs PHP-FPM for the site at creation time; this
            // SSH bootstrap only guarantees the CLI + extensions the deploy
            // commands and queue workers need (apt via Sury, PATH binaries).
            $requestedPhpVersion = trim((string) data_get($launch->state_payload, 'runtime.webapp.php_version', ''));
            if ($requestedPhpVersion === '') {
                $defaults = $configService->nodePanelDefaults();
                $requestedPhpVersion = $configService->normalizeNodePanelPhpVersion((string) ($defaults['phpVersion'] ?? ''));
            }

            $bootstrapCommand = $this->buildEnsureRemotePhpCliCommand($requestedPhpVersion);
            $launch = $launchService->appendDiagnostic(
                $launch,
                'Running remote PHP CLI bootstrap over SSH (extension checks/install). This can take several minutes on fresh nodes.',
                'info'
            );
            $ssh->runScript(
                host: $sshHost,
                username: $configService->bootstrapSshUsername(),
                privateKey: $configService->bootstrapSshPrivateKey(),
                script: $bootstrapCommand,
                timeoutSeconds: 900,
            );

            $launchService->putState($launch, 'runtime.php_cli_ready', true);

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'trigger_initial_deploy', 92, 'Triggering initial NodePanel deployment.', function () use (
            $launch,
            $configService,
            $nodePanel,
            $launchService
        ) {
            if ((bool) data_get($launch->state_payload, 'runtime.initial_deploy_succeeded')) {
                return $launch;
            }

            if ($launch->nodepanel_site_id === null) {
                throw new \RuntimeException('NodePanel site ID is unavailable.');
            }

            $baseUrl = $configService->nodePanelBaseUrl();
            $apiToken = $configService->nodePanelApiToken();
            $siteId = (string) $launch->nodepanel_site_id;

            // Re-assert the deploy commands here rather than trusting the
            // earlier step. A retry skips completed steps, so a launch that
            // failed at this point would otherwise keep deploying with whatever
            // command list was written on the first attempt — including after
            // the list itself has been fixed in code. The PATCH is idempotent.
            $nodePanel->updateGitBinding($baseUrl, $apiToken, $siteId, [
                'deployCommands' => self::nodeDeployCommands(),
            ]);

            $deployment = $nodePanel->triggerDeployment(
                $baseUrl,
                $apiToken,
                $siteId,
                $this->idempotencyKey($launch, 'initial-deploy'),
            );
            $deploymentId = trim((string) ($deployment['id'] ?? ''));
            if ($deploymentId === '') {
                throw new \RuntimeException('NodePanel deployment ID was not returned by the deploy trigger.');
            }

            $launchService->putState($launch, 'runtime.initial_deploy_triggered', true);
            $launchService->putState($launch, 'runtime.deployment_id', $deploymentId);

            $status = strtolower(trim((string) ($deployment['status'] ?? '')));
            for ($attempt = 1; $attempt <= 180; $attempt++) {
                if (in_array($status, ['succeeded', 'failed'], true)) {
                    break;
                }

                if ($attempt === 1 || $attempt % 6 === 0) {
                    $launch = $launchService->appendDiagnostic($launch, 'Polling NodePanel deployment status.', 'info', [
                        'attempt' => $attempt,
                        'deployment_id' => $deploymentId,
                        'status' => $status !== '' ? $status : null,
                    ]);
                }

                sleep(10);
                $deployment = $nodePanel->getDeployment($baseUrl, $apiToken, $deploymentId);
                $status = strtolower(trim((string) ($deployment['status'] ?? '')));
            }

            if ($status !== 'succeeded') {
                // A deployment that is over would be replayed to the next
                // attempt; one still running keeps its key so a retry goes on
                // watching it instead of starting a second.
                if (in_array($status, ['failed', 'cancelled'], true)) {
                    $this->retireIdempotencyKey($launchService, $launch, 'initial-deploy');
                }

                $failureStage = trim((string) ($deployment['failureStage'] ?? ''));
                $failureMessage = trim((string) ($deployment['failureMessage'] ?? ''));
                throw new \RuntimeException(sprintf(
                    "NodePanel initial deployment '%s' did not succeed (status: %s%s). %s",
                    $deploymentId,
                    $status !== '' ? $status : 'unknown',
                    $failureStage !== '' ? ', stage: ' . $failureStage : '',
                    $failureMessage !== '' ? $failureMessage : 'No failure details were returned.'
                ));
            }

            $launchService->putState($launch, 'runtime.initial_deploy_succeeded', true);

            // Auto-deploy readiness needs the provider's first signed delivery
            // (GitHub sends a signed ping when the hook is created) and a
            // verified deploy key; both may still be settling — never fail the
            // launch over this switch.
            try {
                $nodePanel->updateGitBinding($baseUrl, $apiToken, $siteId, ['autoDeployEnabled' => true]);
                $launchService->putState($launch, 'runtime.git_binding.auto_deploy_enabled', true);
                $launch = $launchService->appendDiagnostic($launch, 'NodePanel auto-deploy enabled for pushes to the configured branch.', 'info');
            } catch (\Throwable $autoDeployException) {
                $launch = $launchService->appendDiagnostic(
                    $launch,
                    'NodePanel auto-deploy could not be enabled yet: ' . $autoDeployException->getMessage()
                    . ' Enable it from the NodePanel site once the webhook and deploy key are verified.',
                    'warning',
                    ['exception' => get_class($autoDeployException)]
                );
            }

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'wait_for_initial_deploy_artifacts', 93, 'Waiting for initial node deployment artifacts.', function () use (
            $launch,
            $request,
            $launchService,
            $configService,
            $ssh,
            $cloudflare
        ) {
            $already = data_get($launch->state_payload, 'runtime.initial_deploy_artifacts_ready');
            if ((bool) $already) {
                return $launch;
            }

            $sshHost = trim((string) $launch->vultr_instance_ip);
            if (!$this->isUsablePublicIpv4($sshHost)) {
                throw new \RuntimeException('Vultr instance IP is unavailable or invalid while waiting for deployment artifacts.');
            }

            $webappPathCandidates = $this->resolveWebAppPathCandidatesForLaunch($launch, $request, $cloudflare);
            $waitCommand = $this->buildWaitForRemoteDeployArtifactsCommand(
                $webappPathCandidates,
                $this->resolveSystemUsernameForLaunch($launch, $request),
            );

            $ssh->runScript(
                host: $sshHost,
                username: $configService->bootstrapSshUsername(),
                privateKey: $configService->bootstrapSshPrivateKey(),
                script: $waitCommand,
                timeoutSeconds: 1800,
            );

            $launchService->putState($launch, 'runtime.initial_deploy_artifacts_ready', true);

            return $launch->refresh();
        });

        // A client node authenticates the admin node's signed calls against its
        // own server_nodes rows, so those rows have to exist before the first
        // ping. The deploy only migrates the schema — nothing seeds them — so
        // without this step /api/internal/ping answers 503 forever.
        $launch = $this->runStep($launchService, $launch, 'sync_node_cluster_registry', 94, 'Seeding node cluster runtime registry.', function () use (
            $launch,
            $request,
            $launchService,
            $configService,
            $ssh,
            $clusterContext,
            $cloudflare
        ) {
            $launch = $this->refreshRemoteClusterSignatureRuntime(
                launch: $launch,
                request: $request,
                launchService: $launchService,
                configService: $configService,
                ssh: $ssh,
                clusterContext: $clusterContext,
                cloudflare: $cloudflare,
            );

            return $launch->refresh();
        });

        $launch = $this->resetLegacyCloudflareStepsIfNeeded($launch, $launchService, $cloudflare);

        $launch = $this->runStep($launchService, $launch, 'create_cloudflare_hostname', 95, 'Creating Cloudflare node hostname.', function () use (
            $launch,
            $request,
            $cloudflare,
            $launchService
        ) {
            $subdomain = (string) $request['node_subdomain'];
            $origin = trim((string) $launch->vultr_instance_ip);
            if (!$this->isUsablePublicIpv4($origin)) {
                throw new \RuntimeException('Cloudflare node DNS routing requires a valid launch IPv4 address.');
            }

            $nodeHostname = $cloudflare->hostnameForSubdomain($subdomain);
            $dns = $cloudflare->upsertPublicDnsARecord($nodeHostname, $origin, false);
            if (!(bool) ($dns['success'] ?? false)) {
                $message = (string) ($dns['message'] ?? 'Cloudflare node DNS routing update failed.');
                throw new \RuntimeException($message);
            }

            $originHostname = $cloudflare->hostnameForSubdomain('origin-' . $subdomain);
            $originDns = $cloudflare->upsertPublicDnsARecord($originHostname, $origin, true);
            if (!(bool) ($originDns['success'] ?? false)) {
                $message = (string) ($originDns['message'] ?? 'Cloudflare managed origin DNS routing update failed.');
                throw new \RuntimeException($message);
            }

            $existingHostnameId = trim((string) $launch->cloudflare_hostname_id);

            if ($existingHostnameId !== '') {
                $delete = $cloudflare->deleteCustomHostname($existingHostnameId);
                if (!(bool) ($delete['success'] ?? false)) {
                    $message = (string) ($delete['message'] ?? 'Cloudflare custom hostname cleanup failed.');
                    $lower = mb_strtolower($message);
                    $notFound = str_contains($lower, 'not found') || str_contains($lower, 'invalid hostname id');
                    if (!$notFound) {
                        throw new \RuntimeException($message);
                    }
                }

                $launchService->setExternalId($launch, 'cloudflare_hostname_id', null);
                $launch = $launch->refresh();
            } else {
                $cleanup = $cloudflare->deleteCustomHostnameBySubdomain($subdomain);
                if (!(bool) ($cleanup['success'] ?? false)) {
                    $message = (string) ($cleanup['message'] ?? 'Cloudflare node custom hostname cleanup by subdomain failed.');
                    throw new \RuntimeException($message);
                }
            }

            $launch = $launchService->appendDiagnostic(
                $launch,
                'Cloudflare node routing enforced via direct DNS-only host plus proxied managed origin host.',
                'info',
                ['node_hostname' => $nodeHostname, 'origin_hostname' => $originHostname, 'origin_ip' => $origin]
            );

            $launchService->putState($launch, 'runtime.cloudflare.dns', [
                'node_hostname' => $nodeHostname,
                'origin_hostname' => $originHostname,
                'origin_ip' => $origin,
                'node_proxied' => false,
                'origin_proxied' => true,
            ]);

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'wait_for_cloudflare_hostname', 97, 'Waiting for Cloudflare hostname to become active.', function () use (
            $launch,
            $cloudflare,
            $launchService
        ) {
            $already = data_get($launch->state_payload, 'runtime.cloudflare_ready');
            if ((bool) $already) {
                return $launch;
            }

            $hostnameId = trim((string) $launch->cloudflare_hostname_id);
            if ($hostnameId === '') {
                $launchService->putState($launch, 'runtime.cloudflare_ready', true);
                $launch = $launchService->appendDiagnostic(
                    $launch,
                    'Skipping Cloudflare hostname activation wait (node custom hostname not configured).',
                    'info'
                );

                return $launch->refresh();
            }

            $sslStatus = '';
            for ($attempt = 1; $attempt <= 90; $attempt++) {
                $result = $cloudflare->getCustomHostname($hostnameId);
                if (!(bool) ($result['success'] ?? false)) {
                    if ($attempt === 1 || $attempt % 10 === 0) {
                        $launch = $launchService->appendDiagnostic($launch, 'Polling Cloudflare hostname status (API pending).', 'info', [
                            'attempt' => $attempt,
                        ]);
                    }
                    sleep(10);
                    continue;
                }

                $sslStatus = strtolower((string) data_get($result, 'hostname.ssl.status', ''));
                if ($attempt === 1 || $attempt % 10 === 0) {
                    $launch = $launchService->appendDiagnostic($launch, 'Polling Cloudflare hostname SSL status.', 'info', [
                        'attempt' => $attempt,
                        'ssl_status' => $sslStatus,
                    ]);
                }
                if (in_array($sslStatus, ['active', 'active_renewal'], true)) {
                    break;
                }

                sleep(10);
            }

            if (!in_array($sslStatus, ['active', 'active_renewal'], true)) {
                throw new \RuntimeException('Timed out waiting for Cloudflare hostname SSL activation.');
            }

            $launchService->putState($launch, 'runtime.cloudflare_ready', true);

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'configure_nodepanel_ingress_post_deploy', 98, 'Configuring NodePanel ingress hostnames and SSL.', function () use (
            $launch,
            $request,
            $cloudflare,
            $configService,
            $launchService,
            $ssh
        ) {
            if ($launch->nodepanel_site_id === null) {
                throw new \RuntimeException('NodePanel site ID is unavailable.');
            }

            $subdomain = strtolower(trim((string) ($request['node_subdomain'] ?? '')));
            $baseDomain = strtolower(trim($cloudflare->baseDomain(), '.'));
            if ($subdomain === '' || $baseDomain === '') {
                throw new \RuntimeException('Cannot configure NodePanel ingress because node subdomain/base domain is missing.');
            }

            $nodeHostname = $cloudflare->hostnameForSubdomain($subdomain);
            $originHostname = $cloudflare->hostnameForSubdomain('origin-' . $subdomain);
            $wildcardHostname = '*.' . $baseDomain;

            $sshHost = trim((string) $launch->vultr_instance_ip);
            if (!$this->isUsablePublicIpv4($sshHost)) {
                throw new \RuntimeException('Vultr instance IP is unavailable while verifying ingress listeners.');
            }

            $ingress = app(NodePanelIngressService::class);
            try {
                $result = $ingress->ensureIngress(
                    baseUrl: $configService->nodePanelBaseUrl(),
                    apiToken: $configService->nodePanelApiToken(),
                    siteId: (string) $launch->nodepanel_site_id,
                    nodeHostname: $nodeHostname,
                    originHostname: $originHostname,
                    wildcardHostname: $wildcardHostname,
                    idempotencyKeyPrefix: $this->idempotencyKey($launch, 'ingress'),
                    diagnostic: function (string $message, string $level, array $context) use (&$launch, $launchService): void {
                        $launch = $launchService->appendDiagnostic($launch, $message, $level, $context);
                    },
                    tlsCoverageProbe: fn (array $hosts): array => app(NodeTlsCoverageService::class)->uncoveredHosts(
                        hosts: $hosts,
                        sshHost: $sshHost,
                        sshUsername: $configService->bootstrapSshUsername(),
                        sshPrivateKey: $configService->bootstrapSshPrivateKey(),
                    ),
                );
            } catch (\Throwable $e) {
                // The keys under this prefix are spent once the call fails: a
                // failed attach or certificate request would only be replayed
                // to the next attempt, and so would a certificate that was
                // issued but is not the one being served. Domains already on
                // the site are skipped by name, so a new prefix cannot attach
                // one twice.
                $this->retireIdempotencyKey($launchService, $launch, 'ingress');

                throw $e;
            }

            $ingressHosts = [$nodeHostname, $originHostname];

            // The wildcard tenant probe only applies when NodePanel accepted
            // the wildcard alias; without it, arbitrary tenant Host headers
            // cannot bind to the site's vhost.
            if ($result['wildcard_attached']) {
                $ingressHosts[] = 'ingress-probe-' . $subdomain . '.' . $baseDomain;
            }

            $ingressCheckLines = $this->buildIngressHostBindingCheckLines($ingressHosts);

            $ssh->runScript(
                host: $sshHost,
                username: $configService->bootstrapSshUsername(),
                privateKey: $configService->bootstrapSshPrivateKey(),
                script: implode("\n", $ingressCheckLines),
                timeoutSeconds: 1200,
            );

            $launchService->putState($launch, 'runtime.webapp.ingress', [
                'node_hostname' => $nodeHostname,
                'origin_hostname' => $originHostname,
                'wildcard_hostname' => $result['wildcard_attached'] ? $wildcardHostname : null,
                'wildcard_error' => $result['wildcard_error'],
                'ssl_domains' => $result['ssl_hosts'],
                'ssl_action' => $result['ssl_action'],
                'status' => $result['wildcard_attached'] ? 'verified' : 'verified_without_wildcard',
            ]);

            return $launch->refresh();
        });

        $launch = $this->runStep($launchService, $launch, 'verify_cluster_connectivity', 99, 'Verifying cluster ping connectivity.', function () use (
            $launch,
            $request,
            $cloudflare,
            $connector,
            $launchService,
            $configService,
            $ssh,
            $clusterContext
        ) {
            if ($launch->server_node_id === null) {
                throw new \RuntimeException('Server node reference is missing from launch.');
            }

            $node = ServerNode::query()->find($launch->server_node_id);
            if (!$node) {
                throw new \RuntimeException('Server node not found.');
            }

            $node->url = 'https://' . $cloudflare->hostnameForSubdomain((string) $request['node_subdomain']);
            $node->save();

            $pingVerified = false;
            $autoRemediationApplied = false;
            $tlsMismatchReported = false;
            for ($attempt = 1; $attempt <= 30; $attempt++) {
                $httpStatus = null;
                $reportedNodeId = null;
                $successFlag = null;
                $bodyExcerpt = null;
                $requestError = null;

                try {
                    $response = $connector->getFromNode($node, '/api/internal/ping');
                    $httpStatus = $response->status();
                    if ($response->successful()) {
                        $reportedNodeId = trim((string) ($response->json('node_id') ?? ''));
                        $successFlag = (bool) $response->json('success', false);
                        $bodyExcerpt = $this->makeDiagnosticBodyExcerpt($response->body());
                        if ($reportedNodeId === (string) $node->uuid) {
                            $pingVerified = true;
                            break;
                        }
                    } else {
                        $bodyExcerpt = $this->makeDiagnosticBodyExcerpt($response->body());
                    }
                } catch (\Throwable $e) {
                    $requestError = mb_substr($e->getMessage(), 0, 250);
                }

                if ($attempt === 1 || $attempt % 5 === 0) {
                    $launch = $launchService->appendDiagnostic($launch, 'Polling /api/internal/ping on launched node.', 'info', [
                        'attempt' => $attempt,
                        'node_url' => $node->url,
                        'http_status' => $httpStatus,
                        'success_flag' => $successFlag,
                        'reported_node_id' => $reportedNodeId,
                        'expected_node_id' => (string) $node->uuid,
                        'body_excerpt' => $bodyExcerpt,
                        'request_error' => $requestError,
                    ]);
                }

                // cURL's certificate errors name the hostname but not the cause,
                // so say plainly what a launch operator has to go fix.
                $normalizedRequestError = is_string($requestError) ? mb_strtolower($requestError) : '';
                if (!$tlsMismatchReported && (
                    str_contains($normalizedRequestError, 'certificate subject name')
                    || str_contains($normalizedRequestError, 'certificate verify failed')
                )) {
                    $tlsMismatchReported = true;
                    $launch = $launchService->appendDiagnostic(
                        $launch,
                        'The node serves a TLS certificate that does not cover its own hostname, so signed cluster calls cannot reach it. '
                        . 'Re-run ingress SSL for this node (cluster:repair-nodepanel-ingress) and confirm the vhost points at the site-level certificate.',
                        'warning',
                        ['node_url' => $node->url, 'request_error' => $requestError]
                    );
                }

                $normalizedBodyExcerpt = is_string($bodyExcerpt) ? mb_strtolower($bodyExcerpt) : '';
                $invalidSignatureDetected = $httpStatus === 403
                    && $normalizedBodyExcerpt !== ''
                    && str_contains($normalizedBodyExcerpt, 'invalid cluster signature');
                $registryBootstrapRequired = $httpStatus === 500
                    && $normalizedBodyExcerpt !== ''
                    && (
                        str_contains($normalizedBodyExcerpt, 'current node is not registered in server_nodes')
                        || str_contains($normalizedBodyExcerpt, 'admin node is not configured in server_nodes')
                    );
                // 503 is what the node answers when it cannot resolve its own
                // or the admin node's server_nodes row, or cannot decrypt the
                // stored token — all of which the runtime registry sync fixes.
                $registryUnavailableDetected = $httpStatus === 503
                    && $normalizedBodyExcerpt !== ''
                    && str_contains($normalizedBodyExcerpt, 'cluster authentication unavailable');

                if (($invalidSignatureDetected || $registryBootstrapRequired || $registryUnavailableDetected) && !$autoRemediationApplied) {
                    $repairReason = $invalidSignatureDetected
                        ? 'invalid cluster signature'
                        : 'missing local node/admin registry metadata';
                    $launch = $launchService->appendDiagnostic(
                        $launch,
                        'Detected ' . $repairReason . '; refreshing node cluster runtime registry/env and clearing Laravel caches before retry.',
                        'warning'
                    );

                    try {
                        $launch = $this->refreshRemoteClusterSignatureRuntime(
                            launch: $launch,
                            request: $request,
                            launchService: $launchService,
                            configService: $configService,
                            ssh: $ssh,
                            clusterContext: $clusterContext,
                            cloudflare: $cloudflare,
                        );
                        $launch = $launchService->appendDiagnostic(
                            $launch,
                            'Node runtime env refresh completed; retrying signed ping verification.',
                            'info'
                        );
                    } catch (\Throwable $repairException) {
                        $launch = $launchService->appendDiagnostic(
                            $launch,
                            'Automatic cluster runtime env refresh failed: ' . $repairException->getMessage(),
                            'warning',
                            ['exception' => get_class($repairException)]
                        );
                    }

                    $autoRemediationApplied = true;
                }

                sleep(10);
            }

            if (!$pingVerified) {
                throw new \RuntimeException('Node ping verification failed or returned mismatched NODE_ID.');
            }

            return $launch;
        });

        return $launch;
    }

    /**
     * @param array<string, mixed> $request
     */
    private function refreshRemoteClusterSignatureRuntime(
        ServerNodeLaunch $launch,
        array $request,
        ServerNodeLaunchService $launchService,
        ServerNodeLaunchConfigService $configService,
        NodeBootstrapSshService $ssh,
        ClusterContext $clusterContext,
        CloudflareSaasService $cloudflare
    ): ServerNodeLaunch {
        if ($launch->server_node_id === null) {
            throw new \RuntimeException('Server node reference is missing from launch.');
        }

        $node = ServerNode::query()->find($launch->server_node_id);
        if (!$node) {
            throw new \RuntimeException('Server node not found.');
        }

        $clusterApiToken = '';
        if (is_string($node->api_token_encrypted) && trim($node->api_token_encrypted) !== '') {
            try {
                $clusterApiToken = (string) decrypt($node->api_token_encrypted);
            } catch (\Throwable) {
                $clusterApiToken = '';
            }
        }
        if ($clusterApiToken === '') {
            throw new \RuntimeException('Unable to decrypt node CLUSTER_API_TOKEN for runtime repair.');
        }

        $hostname = $cloudflare->hostnameForSubdomain((string) ($request['node_subdomain'] ?? ''));
        $appUrl = 'https://' . $hostname;
        $adminUrl = rtrim($clusterContext->adminUrl(), '/');
        if ($adminUrl === '') {
            $adminUrl = rtrim((string) config('app.url', ''), '/');
        }
        $adminNode = $this->resolveAdminNodeForRuntimeRepair();
        $adminNodeUuid = (string) $adminNode->uuid;
        $adminNodeUrl = rtrim(trim((string) $adminNode->url), '/');
        if ($adminNodeUrl === '') {
            $adminNodeUrl = $adminUrl;
        }
        $phpVersion = trim((string) data_get($launch->state_payload, 'runtime.webapp.php_version', ''));
        if ($phpVersion === '') {
            $defaults = $configService->nodePanelDefaults();
            $phpVersion = $configService->normalizeNodePanelPhpVersion((string) ($defaults['phpVersion'] ?? ''));
        }
        $mailFromAddress = trim((string) config('mail.from.address', ''));
        $mailFromName = trim((string) config('mail.from.name', ''));

        $webappPathCandidates = $this->resolveWebAppPathCandidatesForLaunch($launch, $request, $cloudflare);
        $patchValues = [
            'APP_URL' => $appUrl,
            'NODE_ROLE' => 'client',
            'NODE_ID' => (string) $node->uuid,
            'CLUSTER_ADMIN_URL' => $adminUrl,
            'CLUSTER_ADMIN_NODE_UUID' => $adminNodeUuid,
            'CLUSTER_API_TOKEN' => $clusterApiToken,
            'CLUSTER_REPLAY_CACHE_STORE' => $this->nodeReplayCacheStore(),
            'PHP_VERSION' => $phpVersion,
        ];
        if ($mailFromAddress !== '') {
            $patchValues['MAIL_FROM_ADDRESS'] = $mailFromAddress;
        }
        if ($mailFromName !== '') {
            $patchValues['MAIL_FROM_NAME'] = $mailFromName;
        }
        $command = $this->buildRemoteEnvPatchCommand(
            $webappPathCandidates,
            $patchValues,
            $this->resolveSystemUsernameForLaunch($launch, $request),
        );

        $sshHost = trim((string) $launch->vultr_instance_ip);
        if (!$this->isUsablePublicIpv4($sshHost)) {
            throw new \RuntimeException('Vultr instance IP is unavailable or invalid for SSH runtime repair.');
        }

        $ssh->runScript(
            host: $sshHost,
            username: $configService->bootstrapSshUsername(),
            privateKey: $configService->bootstrapSshPrivateKey(),
            script: $command,
            timeoutSeconds: 900,
        );

        try {
            $runtimeSyncCommand = $this->buildRemoteClusterRuntimeSyncCommand(
                webappPathCandidates: $webappPathCandidates,
                nodeId: (string) $node->uuid,
                nodeUrl: $appUrl,
                nodeToken: $clusterApiToken,
                adminNodeUuid: $adminNodeUuid,
                adminUrl: $adminNodeUrl,
            );
            $ssh->runScript(
                host: $sshHost,
                username: $configService->bootstrapSshUsername(),
                privateKey: $configService->bootstrapSshPrivateKey(),
                script: $runtimeSyncCommand,
                timeoutSeconds: 900,
            );
        } catch (\Throwable $runtimeSyncException) {
            $launch = $launchService->appendDiagnostic(
                $launch,
                'Cluster runtime settings sync skipped: ' . $runtimeSyncException->getMessage(),
                'warning',
                ['exception' => get_class($runtimeSyncException)]
            );
        }

        $launchService->putState($launch, 'runtime.cluster_env_repaired_at', now()->toIso8601String());

        return $launch->refresh();
    }

    private function resetLegacyCloudflareStepsIfNeeded(
        ServerNodeLaunch $launch,
        ServerNodeLaunchService $launchService,
        CloudflareSaasService $cloudflare
    ): ServerNodeLaunch {
        $hostnameId = trim((string) $launch->cloudflare_hostname_id);
        if ($hostnameId === '') {
            return $launch;
        }

        $cloudflareStepDone = $launch->isStepCompleted('create_cloudflare_hostname')
            || $launch->isStepCompleted('wait_for_cloudflare_hostname');
        if (!$cloudflareStepDone) {
            return $launch;
        }

        $result = $cloudflare->getCustomHostname($hostnameId);
        if (!(bool) ($result['success'] ?? false)) {
            return $launch;
        }

        $originServer = trim((string) data_get($result, 'hostname.custom_origin_server', ''));
        if ($originServer === '') {
            $originServer = trim((string) data_get($result, 'hostname.custom_origin_sni', ''));
        }

        $expectedOriginIp = trim((string) $launch->vultr_instance_ip);
        $legacyOriginDetected = $this->isLegacyCloudflareOrigin($originServer);
        $originMismatchDetected = $this->isUsablePublicIpv4($expectedOriginIp)
            && !$this->isCloudflareOriginAlignedToIp($originServer, $expectedOriginIp);

        if (!$legacyOriginDetected && !$originMismatchDetected) {
            return $launch;
        }

        $state = is_array($launch->state_payload) ? $launch->state_payload : [];
        if (!is_array($state['steps'] ?? null)) {
            $state['steps'] = [];
        }

        unset(
            $state['steps']['create_cloudflare_hostname'],
            $state['steps']['wait_for_cloudflare_hostname'],
            $state['steps']['configure_nodepanel_ingress_post_deploy'],
            $state['steps']['configure_runcloud_ingress_post_deploy'],
            $state['steps']['verify_cluster_connectivity']
        );
        data_set($state, 'runtime.cloudflare_ready', false);
        $launch->state_payload = $state;
        $launch->save();
        $launch = $launch->refresh();
        $message = $legacyOriginDetected
            ? 'Detected legacy Cloudflare origin; forcing Cloudflare + ingress + verify steps to rerun.'
            : 'Detected Cloudflare origin mismatch; forcing Cloudflare + ingress + verify steps to rerun.';
        $context = ['origin_server' => $originServer];
        if ($originMismatchDetected) {
            $context['expected_origin_ip'] = $expectedOriginIp;
            $context['origin_resolved_ips'] = $this->resolveOriginIpv4Addresses($originServer);
        }
        $launch = $launchService->appendDiagnostic($launch, $message, 'info', $context);

        return $launch;
    }

    private function resolveAdminNodeForRuntimeRepair(): ServerNode
    {
        $adminUuid = trim((string) config('cluster.admin_node_uuid', ''));
        if ($adminUuid === '') {
            throw new \RuntimeException('Cluster runtime repair failed: cluster.admin_node_uuid is missing.');
        }

        $adminNode = ServerNode::query()
            ->where('uuid', $adminUuid)
            ->where('is_admin_node', true)
            ->first(['id', 'uuid', 'url', 'is_admin_node']);
        if ($adminNode instanceof ServerNode) {
            return $adminNode;
        }

        throw new \RuntimeException(
            "Cluster runtime repair failed: cluster.admin_node_uuid '{$adminUuid}' is not registered as an admin node."
        );
    }

    private function runStep(
        ServerNodeLaunchService $launchService,
        ServerNodeLaunch $launch,
        string $step,
        int $progressPercent,
        string $message,
        \Closure $callback
    ): ServerNodeLaunch {
        $launch = $launch->refresh();
        if ($launch->isStepCompleted($step)) {
            $launchService->appendDiagnostic($launch, "Skipping step '{$step}' because it is already completed.", 'debug');
            return $launch;
        }

        $launch = $launchService->markRunning($launch, $step, $progressPercent, $message);
        $launch = $launchService->appendDiagnostic($launch, "Starting step '{$step}'.", 'info', [
            'step_message' => $message,
            'progress_percent' => $progressPercent,
        ]);

        try {
            $result = $callback();
        } catch (\Throwable $e) {
            $launchService->appendDiagnostic($launch->refresh(), "Step '{$step}' failed: " . $e->getMessage(), 'error', [
                'exception' => get_class($e),
            ]);
            throw $e;
        }

        if ($result instanceof ServerNodeLaunch) {
            $launch = $result;
        } else {
            $launch = $launch->refresh();
        }

        $launch = $launchService->markStepCompleted($launch, $step, $progressPercent, $message);
        $launchService->appendDiagnostic($launch, "Completed step '{$step}'.", 'info');

        return $launch;
    }

    /**
     * @param array<string, mixed> $request
     * @return array<int, string>
     */
    private function resolveWebAppPathCandidatesForLaunch(
        ServerNodeLaunch $launch,
        array $request,
        CloudflareSaasService $cloudflare
    ): array {
        $candidates = [];

        $statePath = trim((string) data_get($launch->state_payload, 'runtime.webapp.path', ''));
        if ($statePath !== '') {
            $candidates[] = $statePath;

            $normalizedStatePath = rtrim($statePath, '/');
            if ($normalizedStatePath !== '' && preg_match('#/public$#', $normalizedStatePath) === 1) {
                $candidates[] = dirname($normalizedStatePath);
            }
        }

        $systemUsername = trim((string) data_get($launch->state_payload, 'runtime.system_username', ''));
        $webAppName = trim((string) data_get($launch->state_payload, 'runtime.webapp.name', ''));
        if ($systemUsername !== '' && $webAppName !== '') {
            $candidates[] = '/home/' . $systemUsername . '/webapps/' . $webAppName;
        }

        $subdomain = trim((string) ($request['node_subdomain'] ?? ''));
        if ($systemUsername !== '' && $subdomain !== '') {
            $candidates[] = '/home/' . $systemUsername . '/webapps/gym-node-' . strtolower(trim($subdomain));
            $candidates[] = '/home/' . $systemUsername . '/webapps/' . $subdomain;
            $candidates[] = '/home/' . $systemUsername . '/webapps/' . $cloudflare->hostnameForSubdomain($subdomain);
        }

        $resolved = array_values(array_unique(array_filter(array_map(
            static fn ($path): string => trim((string) $path),
            $candidates
        ))));

        if ($resolved === []) {
            throw new \RuntimeException('NodePanel site path candidates cannot be resolved.');
        }

        return $resolved;
    }

    /**
     * @return array<string, mixed>
     */
    private function createOrResolveNodePanelServer(
        NodePanelApiClient $nodePanel,
        string $baseUrl,
        string $apiToken,
        ServerNodeLaunch $launch,
        string $requestedName,
        string $ipAddress,
    ): array {
        // Reuse a server already registered for this IP (partial earlier attempt).
        $existingByIp = $nodePanel->findServerByPublicIp($baseUrl, $apiToken, $ipAddress);
        if (is_array($existingByIp) && trim((string) ($existingByIp['id'] ?? '')) !== '') {
            return $existingByIp;
        }

        $baseName = $this->sanitizeNodePanelServerName($requestedName);
        // Candidates must stay deterministic: the idempotency key is derived
        // from the candidate index, and a time-varying name would collide with
        // a replayed key from an earlier attempt.
        $nameCandidates = array_values(array_unique([
            $baseName,
            $this->sanitizeNodePanelServerName($baseName . ' Node ' . $this->launchId),
            $this->sanitizeNodePanelServerName('Node ' . $this->launchId . ' ' . mb_substr((string) $launch->uuid, 0, 8)),
        ]));

        $lastConflictMessage = null;
        foreach ($nameCandidates as $index => $candidateName) {
            try {
                $server = $nodePanel->createServer(
                    baseUrl: $baseUrl,
                    apiToken: $apiToken,
                    name: $candidateName,
                    publicIp: $ipAddress,
                    idempotencyKey: $this->idempotencyKey($launch, 'server-' . $index),
                );

                if (trim((string) ($server['name'] ?? '')) === '') {
                    $server['name'] = $candidateName;
                }

                return $server;
            } catch (\RuntimeException $e) {
                if (!$this->isNodePanelCreateConflict($e->getMessage())) {
                    throw $e;
                }

                $lastConflictMessage = $e->getMessage();

                $existingByIp = $nodePanel->findServerByPublicIp($baseUrl, $apiToken, $ipAddress);
                if (is_array($existingByIp) && trim((string) ($existingByIp['id'] ?? '')) !== '') {
                    return $existingByIp;
                }
            }
        }

        throw new \RuntimeException(
            'Failed to create NodePanel server after conflict recovery: '
            . ($lastConflictMessage ?: 'name/ip conflict persisted')
        );
    }

    private function sanitizeNodePanelServerName(string $value): string
    {
        $cleaned = preg_replace('/[^A-Za-z0-9 .\-]+/', ' ', $value) ?? '';
        $cleaned = preg_replace('/\s+/', ' ', $cleaned) ?? '';
        $cleaned = trim($cleaned);

        if ($cleaned === '') {
            $cleaned = 'Node ' . $this->launchId;
        }

        return mb_substr($cleaned, 0, 100);
    }

    /**
     * Whether a NodePanel agent status means the agent can accept work.
     *
     * "poll_only" is a fully functional connected state, not a degraded one:
     * the agent leases tasks over its heartbeat instead of being pushed to.
     * NodePanel enrolls before the agent daemon's listener is up, so the first
     * push verification fails by design and a healthy node settles here until
     * a later verification promotes it to "online". The API gates for site,
     * database and SSL work check connection_mode, never agent_status — so
     * requiring "online" would block launches on a check nothing else makes.
     */
    private function nodePanelAgentIsReady(string $agentStatus): bool
    {
        return in_array(strtolower(trim($agentStatus)), ['online', 'poll_only'], true);
    }

    /**
     * Deploy commands NodePanel runs on the node after each checkout.
     *
     * These mirror deploy.sh v2.0's post-checkout sequence, step for step.
     * deploy.sh itself cannot be the deploy command: it runs its own
     * `git pull`, and NodePanel's deploy-command environment carries no deploy
     * key (it exports only NODEPANEL_DEPLOY_SHA, NODEPANEL_PHP_BINARY and a
     * PATH prefix), so it fails at "Fetching latest code" with a publickey
     * error. NodePanel owns the checkout; these commands own everything after.
     * The missing key is also why these always build the assets: deploy.sh's
     * fetch of CI's prebuilt assets from the build-assets branch needs it too.
     *
     * Keep this list in step with deploy.sh — it is the reference for how a
     * node is built, and the admin node still deploys with it directly.
     *
     * The V8 heap ceiling is not optional: Node sizes its default old-space
     * limit from system RAM, which on a 1 GB node lands near 512 MB, and the
     * build aborts below the OS OOM killer so nothing appears in dmesg. 1536
     * was not enough either — measured on a live node, V8 died with
     * "Ineffective mark-compacts near heap limit" partway through the
     * transform. 3072 completes in about two and a half minutes.
     *
     * @return array<int, string>
     */
    public static function nodeDeployCommands(): array
    {
        return [
            'composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev --no-progress',
            // Migrate before the build, as deploy.sh does. NodePanel checks the
            // new code out in place, so it serves requests for the whole build.
            // Migrating afterwards ran it on the old schema for those minutes,
            // and for good whenever the build died.
            'php artisan migrate --force --no-interaction',
            // Only the node's own database was migrated above. Gyms running
            // their own database migrate from database/migrations/tenant, and
            // without this they keep the schema they were provisioned with
            // while the code moves on without them.
            'php artisan tenant:migrate --no-interaction',
            'rm -rf node_modules && npm ci --no-audit --no-fund --prefer-offline --progress=false',
            // Build alongside the live assets, never on top of them. Deleting
            // public/build first took the node's sites down for the length of
            // every build, and left them down for good whenever one failed —
            // three outages came from exactly this.
            'rm -rf public/build.new && NODE_OPTIONS=--max-old-space-size=3072 npm run build -- --outDir public/build.new --emptyOutDir',
            // No manifest means the build did not finish; leave the running
            // site alone and stop here.
            'test -f public/build.new/manifest.json || { echo "CRITICAL: Vite build did not produce a manifest. Live assets untouched." >&2; rm -rf public/build.new; exit 1; }',
            // Two renames, so there is no moment where public/build is absent.
            'rm -rf public/build.old; if [ -d public/build ]; then mv public/build public/build.old; fi; mv public/build.new public/build; rm -rf public/build.old',
            'php artisan storage:link || true',
            'php artisan optimize:clear',
            'php artisan view:clear',
            // Compile the blades now rather than making the first visitor to
            // each page wait for it.
            'php artisan view:cache',
            'php artisan queue:restart',
            // Laravel's scheduler needs a per-minute cron or nothing scheduled
            // ever runs. Installed for the site user, replacing any previous
            // entry so repeated deploys cannot stack duplicates.
            'APP_DIR="$PWD"; PHP_BIN="${NODEPANEL_PHP_BINARY:-$(command -v php)}";'
                . ' ENTRY="* * * * * cd $APP_DIR && $PHP_BIN artisan schedule:run >> /dev/null 2>&1";'
                . ' (crontab -l 2>/dev/null | grep -Fv "artisan schedule:run"; echo "$ENTRY") | crontab -',
        ];
    }

    /**
     * The site's Linux user, which must own .env.
     *
     * Taken from launch state, falling back to the deterministic derivation
     * used when the site was created. Never infer this from the app
     * directory's current owner: NodePanel chowns the release tree after we
     * write .env, so sampling it races and can leave the file root-owned.
     *
     * @param array<string, mixed> $request
     */
    private function resolveSystemUsernameForLaunch(ServerNodeLaunch $launch, array $request): string
    {
        $stored = trim((string) data_get($launch->state_payload, 'runtime.system_username', ''));
        if ($stored !== '') {
            return $stored;
        }

        $subdomain = trim((string) ($request['node_subdomain'] ?? ''));
        if ($subdomain === '') {
            throw new \RuntimeException('Cannot resolve the node system username: launch state and node subdomain are both empty.');
        }

        return $this->buildSystemUsername($subdomain);
    }

    /**
     * Shell lines that hand a file to the site's system user, failing loudly.
     *
     * .env is a NodePanel "shared path", so its release-tree normalization
     * deliberately skips it — if we leave it root-owned, every deploy fails at
     * `npm run build` (vite reads .env before anything else) with an EACCES
     * the agent surfaces only as a bare stack trace.
     *
     * @return array<int, string>
     */
    private function buildChownToSiteUserLines(string $systemUsername, string $fileVar): array
    {
        return [
            'SITE_USER=' . escapeshellarg($systemUsername),
            'if ! id "$SITE_USER" >/dev/null 2>&1; then',
            '  echo "System user $SITE_USER does not exist on this node; cannot hand over ' . $fileVar . ' ownership." >&2',
            '  exit 1',
            'fi',
            'SITE_GROUP="$(id -gn "$SITE_USER")"',
            'if ! chown "$SITE_USER:$SITE_GROUP" "' . $fileVar . '"; then',
            '  echo "Failed to chown ' . $fileVar . ' to $SITE_USER:$SITE_GROUP." >&2',
            '  exit 1',
            'fi',
            'if ! chmod 640 "' . $fileVar . '"; then',
            '  echo "Failed to chmod 640 ' . $fileVar . '." >&2',
            '  exit 1',
            'fi',
        ];
    }

    private function isNodePanelCreateConflict(string $message): bool
    {
        $lower = mb_strtolower($message);

        return str_contains($lower, 'already')
            || str_contains($lower, 'conflict')
            || str_contains($lower, 'http 409')
            || str_contains($lower, 'http 422');
    }

    /**
     * Deterministic Idempotency-Key so NodePanel replays completed creates on
     * job retries instead of provisioning duplicates.
     *
     * NodePanel replays a key for 24 hours whatever became of the work behind
     * it, so a key whose work ended in failure is retired (see
     * retireIdempotencyKey) and the next attempt sends a new one.
     */
    private function idempotencyKey(ServerNodeLaunch $launch, string $action): string
    {
        $retired = (int) data_get($launch->state_payload, 'runtime.idempotency_keys_retired.' . $action, 0);

        return $launch->idempotencyKeyPrefix() . '-' . $action . ($retired > 0 ? '-r' . ($retired + 1) : '');
    }

    private function retireIdempotencyKey(ServerNodeLaunchService $launchService, ServerNodeLaunch $launch, string $action): void
    {
        $launch = $launch->refresh();
        $retired = (int) data_get($launch->state_payload, 'runtime.idempotency_keys_retired.' . $action, 0);

        $launchService->putState($launch, 'runtime.idempotency_keys_retired.' . $action, $retired + 1);
    }

    /**
     * Wait for an operation started with idempotencyKey($launch, $action). If
     * it ends as failed or cancelled the key is retired before the error goes
     * up; a timeout or a network error leaves the key alone, because the
     * operation may still finish and a retry should pick it up again.
     *
     * @param array<string, mixed> $operation
     */
    private function waitForKeyedOperation(
        NodePanelApiClient $nodePanel,
        ServerNodeLaunchService $launchService,
        ServerNodeLaunch $launch,
        string $action,
        string $baseUrl,
        string $apiToken,
        array $operation,
        int $timeoutSeconds,
    ): void {
        try {
            $nodePanel->waitForOperation($baseUrl, $apiToken, $operation, $timeoutSeconds);
        } catch (NodePanelOperationFailedException $e) {
            $this->retireIdempotencyKey($launchService, $launch, $action);

            throw $e;
        }
    }

    /**
     * Persist the reusable parts of a NodePanel git binding response: the
     * deploy key public half and the (write-scope-only) webhook credentials.
     */
    private function storeGitBindingRuntime(
        ServerNodeLaunch $launch,
        ServerNodeLaunchService $launchService,
        array $binding,
    ): ServerNodeLaunch {
        $deployKeyPublic = trim((string) ($binding['deployKeyPublic'] ?? ''));
        if ($deployKeyPublic !== '') {
            $launchService->putState($launch, 'runtime.git_binding.deploy_key_public', $deployKeyPublic);
        }

        $webhook = is_array($binding['webhook'] ?? null) ? $binding['webhook'] : [];
        $webhookUrl = trim((string) ($webhook['url'] ?? ''));
        if ($webhookUrl !== '') {
            $launchService->putState($launch, 'runtime.git_binding.webhook_url', $webhookUrl);
        }

        $webhookSecret = trim((string) ($webhook['secret'] ?? ''));
        if ($webhookSecret !== '') {
            $launchService->putState($launch, 'runtime.git_binding.webhook_secret_encrypted', encrypt($webhookSecret));
        }

        return $launch->refresh();
    }

    private function decryptedGitBindingWebhookSecret(ServerNodeLaunch $launch): string
    {
        $encrypted = trim((string) data_get($launch->state_payload, 'runtime.git_binding.webhook_secret_encrypted', ''));
        if ($encrypted === '') {
            return '';
        }

        try {
            return (string) decrypt($encrypted);
        } catch (\Throwable) {
            return '';
        }
    }

    private function isUsablePublicIpv4(string $ip): bool
    {
        $candidate = trim($ip);
        if ($candidate === '') {
            return false;
        }

        if (!filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }

        return !in_array($candidate, ['0.0.0.0', '127.0.0.1'], true);
    }

    private function isLegacyCloudflareOrigin(string $originServer): bool
    {
        $candidate = strtolower(trim($originServer));
        if ($candidate === '') {
            return false;
        }

        if (str_contains($candidate, 'sslip.io')) {
            return true;
        }

        if (str_contains($candidate, '://')) {
            $host = parse_url($candidate, PHP_URL_HOST);
            if (is_string($host) && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return true;
            }

            return false;
        }

        $hostCandidate = $candidate;
        if (preg_match('/^([0-9.]+):([0-9]{1,5})$/', $candidate, $matches) === 1) {
            $hostCandidate = (string) ($matches[1] ?? $candidate);
        }

        return filter_var($hostCandidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    /**
     * Resolve whether a Cloudflare custom-origin host currently points to the expected node IP.
     */
    private function isCloudflareOriginAlignedToIp(string $originServer, string $expectedIp): bool
    {
        $expected = trim($expectedIp);
        if (!$this->isUsablePublicIpv4($expected)) {
            return false;
        }

        $host = $this->extractHostFromOrigin($originServer);
        if ($host === '') {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $host === $expected;
        }

        $resolved = $this->resolveOriginIpv4Addresses($originServer);
        if ($resolved === []) {
            // Do not treat DNS lookup failures as hard mismatch to avoid noisy reruns.
            return true;
        }

        return in_array($expected, $resolved, true);
    }

    /**
     * @return array<int, string>
     */
    private function resolveOriginIpv4Addresses(string $originServer): array
    {
        $host = $this->extractHostFromOrigin($originServer);
        if ($host === '') {
            return [];
        }

        $resolved = gethostbynamel($host);
        if (!is_array($resolved)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn ($ip): string => trim((string) $ip),
            $resolved
        ))));
    }

    private function extractHostFromOrigin(string $originServer): string
    {
        $candidate = trim($originServer);
        if ($candidate === '') {
            return '';
        }

        if (str_contains($candidate, '://')) {
            $host = parse_url($candidate, PHP_URL_HOST);
            return is_string($host) ? strtolower(trim($host)) : '';
        }

        $parsedHost = parse_url('http://' . $candidate, PHP_URL_HOST);
        if (is_string($parsedHost) && trim($parsedHost) !== '') {
            return strtolower(trim($parsedHost));
        }

        $segments = explode(':', $candidate, 2);
        return strtolower(trim((string) ($segments[0] ?? '')));
    }

    private function makeDiagnosticBodyExcerpt(string $body, int $limit = 220): string
    {
        $clean = preg_replace('/\s+/', ' ', trim($body)) ?? '';
        if ($clean === '') {
            return '';
        }

        return mb_substr($clean, 0, $limit);
    }

    /**
     * @param array<string, mixed> $request
     */
    private function assertLaunchConfiguration(
        array $request,
        ServerNodeLaunchConfigService $configService,
        CloudflareSaasService $cloudflare
    ): void {
        $requestedNodeName = trim((string) ($request['name'] ?? ''));
        if ($requestedNodeName === '' || preg_match('/^[A-Za-z0-9 ]+$/', $requestedNodeName) !== 1) {
            throw new \RuntimeException('Node name must contain only letters, numbers, and spaces.');
        }
        if (mb_strlen($requestedNodeName) > 24) {
            throw new \RuntimeException('Node name must not exceed 24 characters.');
        }

        $subdomainConflict = PlatformSubdomains::nodeLaunchConflict((string) ($request['node_subdomain'] ?? ''));
        if ($subdomainConflict !== null) {
            throw new \RuntimeException($subdomainConflict);
        }

        if ($configService->nodePanelBaseUrl() === '') {
            throw new \RuntimeException('NodePanel base URL is not configured.');
        }

        if ($configService->nodePanelApiToken() === '') {
            throw new \RuntimeException('NodePanel API token is not configured.');
        }

        if ($configService->githubApiToken() === '') {
            throw new \RuntimeException('GitHub API token is not configured.');
        }

        if ($configService->bootstrapSshPrivateKey() === '') {
            throw new \RuntimeException('Bootstrap SSH private key is not configured.');
        }

        $account = $configService->vultrAccountById((string) ($request['vultr_account_id'] ?? ''));
        if (!$account) {
            throw new \RuntimeException('Selected Vultr account is missing from launch settings.');
        }

        if (trim((string) ($account['token'] ?? '')) === '') {
            throw new \RuntimeException('Selected Vultr account token is empty.');
        }

        if (trim((string) ($account['ssh_key_id'] ?? '')) === '') {
            throw new \RuntimeException('Selected Vultr account is missing ssh_key_id for bootstrap access.');
        }

        if (!$cloudflare->isEnabled()) {
            throw new \RuntimeException('Cloudflare SaaS is not configured. Node subdomain launch requires an active Cloudflare SaaS configuration.');
        }

        // Without a nonce store the admin node rejects every signed call the new
        // node makes back to it — heartbeats included. Say so now rather than at
        // 99% with a bare "invalid cluster authentication".
        if (trim((string) config('cluster.replay.cache_store', '')) === '') {
            throw new \RuntimeException(
                'CLUSTER_REPLAY_CACHE_STORE is not set on this admin node, so signed cluster requests cannot be '
                . 'authenticated. Set it to an atomic cache store (database, redis, memcached, dynamodb) and retry.'
            );
        }

        $repo = $this->resolveRepositoryFromInput($request, $configService);
        if ($repo['owner'] === '' || $repo['name'] === '') {
            throw new \RuntimeException('GitHub default repository is not configured (owner/repo).');
        }
    }

    /**
     * @param array<string, mixed> $request
     * @return array{owner: string, name: string, branch: string}
     */
    private function resolveRepositoryFromInput(array $request, ServerNodeLaunchConfigService $configService): array
    {
        $default = $configService->githubDefaultRepo();

        $owner = trim((string) ($request['repo_owner'] ?? ''));
        $name = trim((string) ($request['repo_name'] ?? ''));
        $branch = trim((string) ($request['repo_branch'] ?? ''));

        return [
            'owner' => $owner !== '' ? $owner : $default['owner'],
            'name' => $name !== '' ? $name : $default['name'],
            'branch' => $branch !== '' ? $branch : $default['branch'],
        ];
    }

    /**
     * @return array{owner: string, name: string, branch: string}
     */
    private function resolveRepository(ServerNodeLaunch $launch, ServerNodeLaunchConfigService $configService): array
    {
        $request = is_array($launch->request_payload) ? $launch->request_payload : [];
        return $this->resolveRepositoryFromInput($request, $configService);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, string> $keys
     */
    private function extractId(array $payload, array $keys): int|string|null
    {
        $normalizedTargets = [];
        foreach ($keys as $targetKey) {
            $normalizedTargets[] = strtolower(preg_replace('/[^a-z0-9]/', '', $targetKey) ?? '');
        }

        foreach ($keys as $key) {
            $value = $payload[$key] ?? null;
            if (is_int($value)) {
                return $value;
            }

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        foreach ($payload as $payloadKey => $value) {
            $normalizedKey = strtolower(preg_replace('/[^a-z0-9]/', '', (string) $payloadKey) ?? '');
            if (!in_array($normalizedKey, $normalizedTargets, true)) {
                continue;
            }

            if (is_int($value)) {
                return $value;
            }

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    private function buildVultrLabel(string $name, string $subdomain): string
    {
        $candidate = trim($name);
        if ($candidate === '') {
            $candidate = 'gym-node-' . trim($subdomain);
        }

        return mb_substr($candidate, 0, 64);
    }

    /**
     * NodePanel's site usernames must match /^[a-z][a-z0-9]{0,31}$/ and avoid
     * its reserved system accounts, so hyphens are stripped and the result is
     * capped at 32 characters.
     *
     * The bare slug is used where it is already legal — "uk-lon" becomes
     * "uklon" — and a "gym" prefix is applied only when the subdomain would
     * otherwise produce an invalid or reserved name.
     */
    private function buildSystemUsername(string $subdomain): string
    {
        $normalized = strtolower(trim($subdomain));
        $slug = preg_replace('/[^a-z0-9]/', '', $normalized) ?? '';

        if ($slug === '') {
            $slug = 'node';
        }

        // useradd rejects digit-leading names, and NodePanel refuses to mint a
        // site user that shadows a distro or platform account.
        if (preg_match('/^[a-z]/', $slug) !== 1 || $this->isReservedSystemUsername($slug)) {
            $slug = 'gym' . $slug;
        }

        // Truncation is the one case that genuinely loses information, so keep
        // a digest of the full subdomain to hold long names apart.
        if (mb_strlen($slug) > self::SYSTEM_USERNAME_MAX_LENGTH) {
            $digest = mb_substr(hash('sha256', $normalized), 0, 6);
            $slug = mb_substr($slug, 0, self::SYSTEM_USERNAME_MAX_LENGTH - mb_strlen($digest)) . $digest;
        }

        return $slug;
    }

    private function isReservedSystemUsername(string $candidate): bool
    {
        return in_array(strtolower(trim($candidate)), self::RESERVED_SYSTEM_USERNAMES, true);
    }

    private function buildDatabaseName(string $subdomain): string
    {
        $slug = strtolower(preg_replace('/[^a-z0-9_]/', '_', $subdomain) ?? 'node');
        $slug = trim($slug, '_');
        $slug = $slug !== '' ? $slug : 'node';

        return mb_substr('gym_' . $slug . '_' . strtolower(Str::random(6)), 0, 63);
    }

    private function buildDatabaseUsername(string $subdomain): string
    {
        $slug = strtolower(preg_replace('/[^a-z0-9_]/', '_', $subdomain) ?? 'node');
        $slug = trim($slug, '_');
        $slug = $slug !== '' ? $slug : 'node';

        return mb_substr('u_' . $slug . '_' . strtolower(Str::random(4)), 0, 32);
    }

    private function buildWebAppName(string $subdomain): string
    {
        $slug = strtolower(preg_replace('/[^a-z0-9]/', '-', $subdomain) ?? 'node');
        $slug = trim($slug, '-');
        $slug = $slug !== '' ? $slug : 'node';

        return mb_substr('gym-node-' . $slug, 0, 80);
    }

    /**
     * @param array{
     *   app_url: string,
     *   node_id: string,
     *   cluster_admin_url: string,
     *   cluster_admin_node_uuid?: string,
     *   cluster_api_token: string,
     *   db_database: string,
     *   db_username: string,
     *   db_password: string,
     *   tenancy_mode: string,
     *   php_version?: string,
     *   mail_from_address?: string,
     *   mail_from_name?: string
     * } $values
     */
    private function renderNodeEnv(array $values): string
    {
        $templatePath = base_path('.env.slave.example');
        if (!is_file($templatePath)) {
            throw new \RuntimeException('.env.slave.example was not found.');
        }

        $env = (string) file_get_contents($templatePath);
        if (trim($env) === '') {
            throw new \RuntimeException('.env.slave.example is empty.');
        }

        $appKey = 'base64:' . base64_encode(random_bytes(32));

        $replacements = [
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_KEY' => $appKey,
            'APP_URL' => $values['app_url'],
            'NODE_ROLE' => 'client',
            'NODE_ID' => $values['node_id'],
            'CLUSTER_ADMIN_URL' => $values['cluster_admin_url'],
            'CLUSTER_ADMIN_NODE_UUID' => (string) ($values['cluster_admin_node_uuid'] ?? ''),
            'CLUSTER_API_TOKEN' => $values['cluster_api_token'],
            // Signature verification records each nonce before it accepts the
            // request, so an unset store rejects every signed cluster call.
            'CLUSTER_REPLAY_CACHE_STORE' => $this->nodeReplayCacheStore(),
            'DB_DATABASE' => $values['db_database'],
            'DB_USERNAME' => $values['db_username'],
            'DB_PASSWORD' => $values['db_password'],
            'TENANCY_MODE' => $values['tenancy_mode'],
            'TENANT_DB_DATABASE' => $values['db_database'],
            // deploy.sh reads PHP_VERSION (RUN_CLOUD_PHP_VERSION is only its legacy fallback).
            'PHP_VERSION' => (string) ($values['php_version'] ?? ''),
        ];
        $mailFromAddress = trim((string) ($values['mail_from_address'] ?? ''));
        if ($mailFromAddress !== '') {
            $replacements['MAIL_FROM_ADDRESS'] = $mailFromAddress;
        }
        $mailFromName = trim((string) ($values['mail_from_name'] ?? ''));
        if ($mailFromName !== '') {
            $replacements['MAIL_FROM_NAME'] = $mailFromName;
        }
        // Gym-dedicated nodes run in the gym's own time zone.
        $timezone = trim((string) ($values['timezone'] ?? ''));
        if ($timezone !== '' && in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            $replacements['APP_TIMEZONE'] = $timezone;
        }

        foreach ($replacements as $key => $value) {
            $env = $this->setEnvValue($env, $key, (string) $value);
        }

        return $env;
    }

    /**
     * Asserts each ingress hostname terminates TLS on the node and reaches the
     * application.
     *
     * The probe is /up over https, not a login page over http. Port 80 only
     * ever 301s to https, so an http probe passes for any Host header and
     * proves nothing; and the application legitimately answers 404 on a host
     * that is neither the admin host nor an active tenant — which every node
     * hostname is — so "not a 404" was never the right assertion either.
     *
     * @param array<int, string> $hosts
     * @return array<int, string>
     */
    private function buildIngressHostBindingCheckLines(array $hosts): array
    {
        $lines = [
            'set -euo pipefail',
            'for ATTEMPT in $(seq 1 60); do',
            '  if ss -lnt 2>/dev/null | grep -q ":443"; then',
            '    break',
            '  fi',
            '  sleep 10',
            'done',
            'if ! ss -lnt 2>/dev/null | grep -q ":443"; then',
            '  echo "Port 443 is not listening on the node after SSL provisioning." >&2',
            '  exit 1',
            'fi',
        ];

        foreach ($hosts as $host) {
            $normalized = strtolower(trim($host, '. '));
            if ($normalized === '') {
                continue;
            }

            $lines = array_merge($lines, [
                // -k on purpose: SAN coverage is asserted by the TLS coverage
                // probe, and the wildcard tenant host is never in a SAN. This
                // check is about the vhost reaching the application.
                'STATUS="$(curl -sSk -o /dev/null -w "%{http_code}" '
                    . escapeshellarg('https://' . $normalized . '/up')
                    . ' --resolve ' . escapeshellarg($normalized . ':443:127.0.0.1') . ' || true)"',
                'if [ "$STATUS" != "200" ]; then',
                '  echo ' . escapeshellarg('Ingress host ' . $normalized . ' does not reach the web app over https (status=')
                    . '"${STATUS})." >&2',
                '  exit 1',
                'fi',
            ]);
        }

        return $lines;
    }

    /**
     * A launched node keeps its own MySQL database and already runs sessions and
     * queues on it, so the database store is the atomic one we know is present.
     * The file store is not atomic and must never be used here, and the admin
     * node's own choice is not portable — it may point at a Redis this node has
     * no reason to run.
     */
    private function nodeReplayCacheStore(): string
    {
        return 'database';
    }

    private function setEnvValue(string $envContent, string $key, string $value): string
    {
        $escapedKey = preg_quote($key, '/');
        $lineValue = $this->encodeEnvValue($value);
        $replacement = $key . '=' . $lineValue;
        $pattern = "/^{$escapedKey}=.*$/m";

        if (preg_match($pattern, $envContent) === 1) {
            $updated = preg_replace($pattern, $replacement, $envContent);
            return is_string($updated) ? $updated : $envContent;
        }

        return rtrim($envContent) . PHP_EOL . $replacement . PHP_EOL;
    }

    private function encodeEnvValue(string $value): string
    {
        if ($value === '' || preg_match('/[\\s#\'"`]/', $value) === 1) {
            // Charlist must contain the actual control characters, not
            // backslash + letter — addcslashes escapes every listed character
            // literally, so a charlist containing the letters n/r/t would
            // corrupt values like "Gyms Software" into "Gym Sof\twa\re".
            return '"' . addcslashes($value, "\\\"\n\r\t\$") . '"';
        }

        return $value;
    }

    private function buildEnsureRemotePhpCliCommand(string $configuredPhpVersion): string
    {
        $preferredPackageVersion = $this->normalizePhpPackageVersion($configuredPhpVersion);

        return implode("\n", [
            'set -euo pipefail',
            'MIN_REQUIRED="8.2"',
            'PREFERRED_PACKAGE=' . escapeshellarg($preferredPackageVersion),
            'APT_PREFIX=""',
            'if [ "$(id -u)" -ne 0 ]; then',
            '  if command -v sudo >/dev/null 2>&1; then',
            '    APT_PREFIX="sudo -n"',
            '  else',
            '    echo "Current SSH user cannot install required PHP packages (root or passwordless sudo is required)." >&2',
            '    exit 1',
            '  fi',
            'fi',
            'run_apt() {',
            '  if [ -n "$APT_PREFIX" ]; then',
            '    $APT_PREFIX apt-get "$@"',
            '  else',
            '    apt-get "$@"',
            '  fi',
            '}',
            'wait_for_apt_locks() {',
            '  if ! command -v fuser >/dev/null 2>&1; then',
            '    return 0',
            '  fi',
            '  for ATTEMPT in $(seq 1 30); do',
            '    if fuser /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock /var/cache/apt/archives/lock >/dev/null 2>&1; then',
            '      sleep 2',
            '      continue',
            '    fi',
            '    return 0',
            '  done',
            '  echo "Timed out waiting for apt/dpkg locks to clear." >&2',
            '  return 1',
            '}',
            'apt_update() {',
            '  for ATTEMPT in $(seq 1 3); do',
            '    wait_for_apt_locks || return 1',
            '    if run_apt update -y >/dev/null 2>&1; then',
            '      return 0',
            '    fi',
            '    sleep 2',
            '  done',
            '  return 1',
            '}',
            'apt_install() {',
            '  [ "$#" -gt 0 ] || return 0',
            '  wait_for_apt_locks || return 1',
            '  if run_apt install -y --no-install-recommends "$@" >/dev/null 2>&1; then',
            '    return 0',
            '  fi',
            '  apt_update >/dev/null 2>&1 || true',
            '  wait_for_apt_locks || return 1',
            '  run_apt -f install -y >/dev/null 2>&1 || true',
            '  wait_for_apt_locks || return 1',
            '  run_apt install -y --no-install-recommends "$@" >/dev/null 2>&1',
            '}',
            'iterate_php_bins() {',
            '  for BIN in php php8.5 php85 php8.4 php84 php8.3 php83 php8.2 php82; do',
            '    printf "%s\n" "$BIN"',
            '  done',
            '}',
            'resolve_php_bin() {',
            '  CANDIDATE="$1"',
            '  if [ -x "$CANDIDATE" ]; then',
            '    printf "%s\n" "$CANDIDATE"',
            '    return 0',
            '  fi',
            '  if command -v "$CANDIDATE" >/dev/null 2>&1; then',
            '    command -v "$CANDIDATE"',
            '    return 0',
            '  fi',
            '  return 1',
            '}',
            'has_compatible_php() {',
            '  while IFS= read -r CANDIDATE; do',
            '    BIN="$(resolve_php_bin "$CANDIDATE" || true)"',
            '    [ -n "$BIN" ] || continue',
            '    VER="$($BIN -r \'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;\' 2>/dev/null || true)"',
            '    [ -n "$VER" ] || continue',
            '    if [ "$(printf \'%s\n%s\n\' "$MIN_REQUIRED" "$VER" | sort -V | head -n1)" = "$MIN_REQUIRED" ]; then',
            '      return 0',
            '    fi',
            '  done < <(iterate_php_bins)',
            '  return 1',
            '}',
            'pick_php_bin() {',
            '  FIRST_COMPATIBLE=""',
            '  while IFS= read -r CANDIDATE; do',
            '    BIN="$(resolve_php_bin "$CANDIDATE" || true)"',
            '    [ -n "$BIN" ] || continue',
            '    VER="$($BIN -r \'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;\' 2>/dev/null || true)"',
            '    [ -n "$VER" ] || continue',
            '    if [ "$(printf \'%s\n%s\n\' "$MIN_REQUIRED" "$VER" | sort -V | head -n1)" != "$MIN_REQUIRED" ]; then',
            '      continue',
            '    fi',
            '    if [ -z "$FIRST_COMPATIBLE" ]; then',
            '      FIRST_COMPATIBLE="$BIN"',
            '    fi',
            '    if has_required_php_extensions "$BIN"; then',
            '      echo "$BIN"',
            '      return 0',
            '    fi',
            '  done < <(iterate_php_bins)',
            '  if [ -n "$FIRST_COMPATIBLE" ]; then',
            '    echo "$FIRST_COMPATIBLE"',
            '    return 0',
            '  fi',
            '  return 1',
            '}',
            'has_required_php_extensions() {',
            '  BIN="$1"',
            '  "$BIN" -r \'exit((extension_loaded("curl") && (extension_loaded("dom") || extension_loaded("xml"))) ? 0 : 1);\' >/dev/null 2>&1',
            '}',
            'if ! command -v apt-get >/dev/null 2>&1; then',
            '  echo "apt-get is unavailable; cannot ensure PHP runtime prerequisites." >&2',
            '  exit 1',
            'fi',
            'PHP_BIN="$(pick_php_bin || true)"',
            'if [ -n "$PHP_BIN" ] && has_required_php_extensions "$PHP_BIN"; then',
            '  exit 0',
            'fi',
            'export DEBIAN_FRONTEND=noninteractive',
            'if ! apt_update; then',
            '  echo "apt-get update failed while preparing PHP runtime bootstrap." >&2',
            '  exit 1',
            'fi',
            'apt_install ca-certificates curl >/dev/null 2>&1 || true',
            'if ! has_compatible_php; then',
            '  for PKG in "php${PREFERRED_PACKAGE}-cli" php8.5-cli php8.4-cli php8.3-cli php8.2-cli; do',
            '    apt_install "$PKG" >/dev/null 2>&1 || true',
            '  done',
            'fi',
            'if ! has_compatible_php; then',
            '  echo "No compatible PHP CLI found after package installation attempts." >&2',
            '  exit 1',
            'fi',
            'PHP_BIN="$(pick_php_bin || true)"',
            'if [ -z "$PHP_BIN" ]; then',
            '  echo "Unable to resolve a compatible PHP binary after bootstrap." >&2',
            '  exit 1',
            'fi',
            'if has_required_php_extensions "$PHP_BIN"; then',
            '  exit 0',
            'fi',
            'PHP_SERIES="$($PHP_BIN -r \'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;\' 2>/dev/null || true)"',
            'if [ -z "$PHP_SERIES" ]; then',
            '  echo "Unable to determine PHP series for $PHP_BIN." >&2',
            '  exit 1',
            'fi',
            'series_to_prefixes() {',
            '  SERIES="$1"',
            '  [ -n "$SERIES" ] || return 0',
            '  COMPACT="${SERIES//./}"',
            '  printf "%s\n" "php${SERIES}"',
            '  if [ -n "$COMPACT" ]; then',
            '    printf "%s\n" "php${COMPACT}"',
            '    printf "%s\n" "php${COMPACT}rc"',
            '  fi',
            '}',
            'install_php_extension_family() {',
            '  EXT="$1"',
            '  shift || true',
            '  for SERIES in "$@"; do',
            '    [ -n "$SERIES" ] || continue',
            '    while IFS= read -r PREFIX; do',
            '      [ -n "$PREFIX" ] || continue',
            '      apt_install "${PREFIX}-${EXT}" >/dev/null 2>&1 || true',
            '    done < <(series_to_prefixes "$SERIES")',
            '  done',
            '}',
            'install_php_extension_family "curl" "$PHP_SERIES" 8.5 8.4 8.3 8.2',
            'install_php_extension_family "xml" "$PHP_SERIES" 8.5 8.4 8.3 8.2',
            'install_php_extension_family "mbstring" "$PHP_SERIES" 8.5 8.4 8.3 8.2',
            'install_php_extension_family "zip" "$PHP_SERIES" 8.5 8.4 8.3 8.2',
            'install_php_extension_family "mysql" "$PHP_SERIES" 8.5 8.4 8.3 8.2',
            'install_php_extension_family "bcmath" "$PHP_SERIES" 8.5 8.4 8.3 8.2',
            'install_php_extension_family "intl" "$PHP_SERIES" 8.5 8.4 8.3 8.2',
            'if command -v apt-cache >/dev/null 2>&1; then',
            '  for EXT in curl xml mbstring zip mysql bcmath intl; do',
            '    while IFS= read -r PKG; do',
              '      [ -n "$PKG" ] || continue',
              '      apt_install "$PKG" >/dev/null 2>&1 || true',
            '    done < <(apt-cache --names-only search "^php[0-9]{2}rc-${EXT}$" 2>/dev/null | awk \'{print $1}\')',
            '    while IFS= read -r PKG; do',
            '      [ -n "$PKG" ] || continue',
            '      apt_install "$PKG" >/dev/null 2>&1 || true',
            '    done < <(apt-cache --names-only search "^php[0-9]+\\.[0-9]+-${EXT}$" 2>/dev/null | awk \'{print $1}\')',
            '  done',
            'fi',
            'for PKG in "php${PHP_SERIES}-curl" "php${PHP_SERIES}-xml" "php${PHP_SERIES}-mbstring" "php${PHP_SERIES}-zip" "php${PHP_SERIES}-mysql" "php${PHP_SERIES}-bcmath" "php${PHP_SERIES}-intl"; do',
            '  apt_install "$PKG" >/dev/null 2>&1 || true',
            'done',
            'if command -v phpenmod >/dev/null 2>&1; then',
            '  for SERIES in "$PHP_SERIES" 8.5 8.4 8.3 8.2; do',
            '    [ -n "$SERIES" ] || continue',
            '    phpenmod -v "$SERIES" curl dom xml >/dev/null 2>&1 || true',
            '  done',
            '  phpenmod curl dom xml >/dev/null 2>&1 || true',
            'fi',
            'if ! has_required_php_extensions "$PHP_BIN"; then',
            '  for PKG in php-curl php-xml; do',
            '    apt_install "$PKG" >/dev/null 2>&1 || true',
            '  done',
            'fi',
            'if ! has_required_php_extensions "$PHP_BIN"; then',
            '  ALT_BIN=""',
            '  while IFS= read -r CANDIDATE; do',
            '    BIN="$(resolve_php_bin "$CANDIDATE" || true)"',
            '    [ -n "$BIN" ] || continue',
            '    VER="$($BIN -r \'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;\' 2>/dev/null || true)"',
            '    [ -n "$VER" ] || continue',
            '    if [ "$(printf \'%s\n%s\n\' "$MIN_REQUIRED" "$VER" | sort -V | head -n1)" != "$MIN_REQUIRED" ]; then',
            '      continue',
            '    fi',
            '    if has_required_php_extensions "$BIN"; then',
            '      ALT_BIN="$BIN"',
            '      break',
            '    fi',
            '  done < <(iterate_php_bins)',
            '  if [ -n "$ALT_BIN" ]; then',
            '    PHP_BIN="$ALT_BIN"',
            '  fi',
            'fi',
            'if ! has_required_php_extensions "$PHP_BIN"; then',
            '  echo "Required PHP extensions (curl, dom/xml) are missing for ${PHP_BIN}." >&2',
            '  echo "PHP version for ${PHP_BIN}:" >&2',
            '  "$PHP_BIN" -v >&2 || true',
            '  echo "PHP ini for ${PHP_BIN}:" >&2',
            '  "$PHP_BIN" --ini >&2 || true',
            '  echo "Loaded modules for ${PHP_BIN}:" >&2',
            '  "$PHP_BIN" -m >&2 || true',
            '  exit 1',
            'fi',
        ]);
    }

    /**
     * Coerce "8.4", "php84", or "84" to the dotted apt package series.
     */
    private function normalizePhpPackageVersion(string $phpVersion): string
    {
        $compact = preg_replace('/[^0-9]/', '', strtolower(trim($phpVersion))) ?? '';
        if (preg_match('/^(\d)(\d)$/', $compact, $matches) === 1) {
            return $matches[1] . '.' . $matches[2];
        }

        return '8.4';
    }

    /**
     * @param array<int, string> $webappPathCandidates
     */
    private function buildWaitForRemoteDeployArtifactsCommand(array $webappPathCandidates, string $systemUsername): string
    {
        if ($webappPathCandidates === []) {
            throw new \RuntimeException('No web app path candidates were provided while waiting for deployment artifacts.');
        }

        $candidateList = implode(' ', array_map(
            static fn (string $path): string => escapeshellarg($path),
            $webappPathCandidates
        ));

        return implode("\n", [
            'set -euo pipefail',
            'APP_PATH=""',
            'for CANDIDATE in ' . $candidateList . '; do',
            '  if [ -d "$CANDIDATE" ] && [ -f "$CANDIDATE/artisan" ]; then APP_PATH="$CANDIDATE"; break; fi',
            'done',
            'if [ -z "$APP_PATH" ]; then',
            '  for CANDIDATE in /home/*/webapps/*; do',
            '    if [ -d "$CANDIDATE" ] && [ -f "$CANDIDATE/artisan" ]; then APP_PATH="$CANDIDATE"; break; fi',
            '  done',
            'fi',
            'if [ -z "$APP_PATH" ]; then echo "Unable to locate NodePanel site path with artisan while waiting for deployment artifacts." >&2; exit 1; fi',
            'SITE_USER=' . escapeshellarg($systemUsername),
            'for ATTEMPT in $(seq 1 180); do',
            '  if [ -f "$APP_PATH/vendor/autoload.php" ] && [ -f "$APP_PATH/.env" ]; then',
            // Re-assert ownership: a release can restore .env from its shared
            // copy, and the deploy's own build steps must be able to read it.
            '    if id "$SITE_USER" >/dev/null 2>&1; then',
            '      chown "$SITE_USER:$(id -gn "$SITE_USER")" "$APP_PATH/.env" 2>/dev/null || true',
            '    fi',
            '    chmod 640 "$APP_PATH/.env" 2>/dev/null || true',
            '    exit 0',
            '  fi',
            '  sleep 5',
            'done',
            'echo "Timed out waiting for deployment artifacts at $APP_PATH (vendor/autoload.php and .env)." >&2',
            'exit 1',
        ]);
    }

    /**
     * @param array<int, string> $webappPathCandidates
     */
    private function buildRemoteEnvWriteCommand(array $webappPathCandidates, string $envContents, string $systemUsername): string
    {
        if ($webappPathCandidates === []) {
            throw new \RuntimeException('No web app path candidates were provided for env upload.');
        }

        $encoded = base64_encode($envContents);
        $candidateList = implode(' ', array_map(
            static fn (string $path): string => escapeshellarg($path),
            $webappPathCandidates
        ));

        // NodePanel creates the site directories during site.provision, so the
        // app root exists before the first deploy — match on the directory
        // (artisan only appears after the initial git deployment).
        return implode("\n", array_merge([
            'set -euo pipefail',
            'APP_PATH=""',
            'for CANDIDATE in ' . $candidateList . '; do',
            '  if [ -d "$CANDIDATE" ]; then APP_PATH="$CANDIDATE"; break; fi',
            'done',
            'if [ -z "$APP_PATH" ]; then echo "Unable to locate NodePanel site path for env upload." >&2; exit 1; fi',
            'printf %s ' . escapeshellarg($encoded) . ' | base64 -d > "$APP_PATH/.env"',
        ], $this->buildChownToSiteUserLines($systemUsername, '$APP_PATH/.env')));
    }

    /**
     * @param array<int, string> $webappPathCandidates
     * @param array<string, string> $patchValues
     */
    private function buildRemoteEnvPatchCommand(array $webappPathCandidates, array $patchValues, string $systemUsername): string
    {
        if ($webappPathCandidates === []) {
            throw new \RuntimeException('No web app path candidates were provided for env patch.');
        }

        $patchJson = json_encode($patchValues);
        if (!is_string($patchJson)) {
            throw new \RuntimeException('Unable to encode runtime env patch payload.');
        }

        $patchB64 = base64_encode($patchJson);
        $expectedAppUrl = trim((string) ($patchValues['APP_URL'] ?? ''));
        $candidateList = implode(' ', array_map(
            static fn (string $path): string => escapeshellarg($path),
            $webappPathCandidates
        ));
        $phpScript = <<<'PHP'
$envFile = $argv[1] ?? '';
$patchEncoded = $argv[2] ?? '';
$decodedPatch = base64_decode($patchEncoded, true);
$patch = is_string($decodedPatch) ? json_decode($decodedPatch, true) : [];
if (!is_array($patch)) {
    $patch = [];
}
$envContent = is_file($envFile) ? (string) file_get_contents($envFile) : '';
$encode = static function (string $value): string {
    if ($value === '' || preg_match('/[\\s#\'"`]/', $value) === 1) {
        // Charlist must contain the actual control characters, not backslash
        // + letter — addcslashes escapes every listed character literally, so
        // a charlist containing the letters n/r/t would corrupt values like
        // "Gyms Software" into "Gym Sof\twa\re".
        return '"' . addcslashes($value, "\\\"\n\r\t\$") . '"';
    }

    return $value;
};
foreach ($patch as $key => $value) {
    if (!is_string($key) || $key === '') {
        continue;
    }

    $line = $key . '=' . $encode((string) $value);
    $pattern = '/^' . preg_quote($key, '/') . '=.*$/m';
    if (preg_match($pattern, $envContent) === 1) {
        $updated = preg_replace($pattern, $line, $envContent);
        $envContent = is_string($updated) ? $updated : $envContent;
        continue;
    }

    $envContent = rtrim($envContent) . PHP_EOL . $line . PHP_EOL;
}
file_put_contents($envFile, $envContent);
PHP;

        return implode("\n", array_merge([
            'set -euo pipefail',
            'MIN_REQUIRED_PHP="8.2"',
            'PHP_BIN=""',
            'for BIN in php85 php8.5 php84 php8.4 php83 php8.3 php82 php8.2 php; do',
            '  command -v "$BIN" >/dev/null 2>&1 || continue',
            '  VER="$($BIN -r \'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;\' 2>/dev/null || true)"',
            '  [ -n "$VER" ] || continue',
            '  if [ "$(printf \'%s\n%s\n\' "$MIN_REQUIRED_PHP" "$VER" | sort -V | head -n1)" = "$MIN_REQUIRED_PHP" ]; then',
            '    PHP_BIN="$BIN"',
            '    break',
            '  fi',
            'done',
            'if [ -z "$PHP_BIN" ]; then PHP_BIN="php"; fi',
            'APP_PATH=""',
            'EXPECTED_APP_URL=' . escapeshellarg($expectedAppUrl),
            'for CANDIDATE in ' . $candidateList . '; do',
            '  if [ -d "$CANDIDATE" ] && [ -f "$CANDIDATE/.env" ]; then APP_PATH="$CANDIDATE"; break; fi',
            'done',
            'if [ -z "$APP_PATH" ]; then',
            '  for CANDIDATE in ' . $candidateList . '; do',
            '    if [ -d "$CANDIDATE" ] && [ -f "$CANDIDATE/artisan" ]; then APP_PATH="$CANDIDATE"; break; fi',
            '  done',
            'fi',
            'if [ -z "$APP_PATH" ] && [ -n "$EXPECTED_APP_URL" ]; then',
            '  for CANDIDATE in /home/*/webapps/*; do',
            '    [ -d "$CANDIDATE" ] || continue',
            '    [ -f "$CANDIDATE/.env" ] || continue',
            "    CURRENT_APP_URL=\$(sed -n 's/^APP_URL=//p' \"\$CANDIDATE/.env\" | head -n1)",
            '    CURRENT_APP_URL="${CURRENT_APP_URL%\"}"',
            '    CURRENT_APP_URL="${CURRENT_APP_URL#\"}"',
            "    CURRENT_APP_URL=\${CURRENT_APP_URL%\'}",
            "    CURRENT_APP_URL=\${CURRENT_APP_URL#\'}",
            '    if [ "$CURRENT_APP_URL" = "$EXPECTED_APP_URL" ]; then APP_PATH="$CANDIDATE"; break; fi',
            '  done',
            'fi',
            'if [ -z "$APP_PATH" ]; then',
            '  for CANDIDATE in /home/*/webapps/*; do',
            '    if [ -d "$CANDIDATE" ] && [ -f "$CANDIDATE/.env" ]; then APP_PATH="$CANDIDATE"; break; fi',
            '  done',
            'fi',
            'if [ -z "$APP_PATH" ]; then',
            '  for CANDIDATE in /home/*/webapps/*; do',
            '    if [ -d "$CANDIDATE" ] && [ -f "$CANDIDATE/artisan" ]; then APP_PATH="$CANDIDATE"; break; fi',
            '  done',
            'fi',
            'if [ -z "$APP_PATH" ]; then echo "Unable to locate NodePanel site path for env patch (checked .env/artisan)." >&2; exit 1; fi',
            'ENV_FILE="$APP_PATH/.env"',
            'touch "$ENV_FILE"',
            '"$PHP_BIN" -r ' . escapeshellarg($phpScript) . ' "$ENV_FILE" ' . escapeshellarg($patchB64),
        ], $this->buildChownToSiteUserLines($systemUsername, '$ENV_FILE'), [
            'if [ -f "$APP_PATH/artisan" ] && [ -f "$APP_PATH/vendor/autoload.php" ]; then',
            '  cd "$APP_PATH"',
            '  "$PHP_BIN" artisan optimize:clear >/dev/null 2>&1 || true',
            '  rm -f bootstrap/cache/config.php bootstrap/cache/routes-v7.php bootstrap/cache/packages.php bootstrap/cache/services.php 2>/dev/null || true',
            'else',
            '  echo "Skipping optimize:clear because vendor/autoload.php is missing at $APP_PATH." >&2',
            'fi',
        ]));
    }

    /**
     * @param array<int, string> $webappPathCandidates
     */
    private function buildRemoteClusterRuntimeSyncCommand(
        array $webappPathCandidates,
        string $nodeId,
        string $nodeUrl,
        string $nodeToken,
        string $adminNodeUuid,
        string $adminUrl,
    ): string {
        if ($webappPathCandidates === []) {
            throw new \RuntimeException('No web app path candidates were provided for runtime sync.');
        }

        $candidateList = implode(' ', array_map(
            static fn (string $path): string => escapeshellarg($path),
            $webappPathCandidates
        ));

        return implode("\n", [
            'set -euo pipefail',
            'MIN_REQUIRED_PHP="8.2"',
            'PHP_BIN=""',
            'for BIN in php85 php8.5 php84 php8.4 php83 php8.3 php82 php8.2 php; do',
            '  command -v "$BIN" >/dev/null 2>&1 || continue',
            '  VER="$($BIN -r \'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;\' 2>/dev/null || true)"',
            '  [ -n "$VER" ] || continue',
            '  if [ "$(printf \'%s\n%s\n\' "$MIN_REQUIRED_PHP" "$VER" | sort -V | head -n1)" = "$MIN_REQUIRED_PHP" ]; then',
            '    PHP_BIN="$BIN"',
            '    break',
            '  fi',
            'done',
            'if [ -z "$PHP_BIN" ]; then PHP_BIN="php"; fi',
            'APP_PATH=""',
            'EXPECTED_APP_URL=' . escapeshellarg($nodeUrl),
            'for CANDIDATE in ' . $candidateList . '; do',
            '  if [ -d "$CANDIDATE" ] && [ -f "$CANDIDATE/artisan" ]; then APP_PATH="$CANDIDATE"; break; fi',
            'done',
            'if [ -z "$APP_PATH" ] && [ -n "$EXPECTED_APP_URL" ]; then',
            '  for CANDIDATE in /home/*/webapps/*; do',
            '    [ -d "$CANDIDATE" ] || continue',
            '    [ -f "$CANDIDATE/artisan" ] || continue',
            '    [ -f "$CANDIDATE/.env" ] || continue',
            "    CURRENT_APP_URL=\$(sed -n 's/^APP_URL=//p' \"\$CANDIDATE/.env\" | head -n1)",
            '    CURRENT_APP_URL="${CURRENT_APP_URL%\"}"',
            '    CURRENT_APP_URL="${CURRENT_APP_URL#\"}"',
            "    CURRENT_APP_URL=\${CURRENT_APP_URL%\'}",
            "    CURRENT_APP_URL=\${CURRENT_APP_URL#\'}",
            '    if [ "$CURRENT_APP_URL" = "$EXPECTED_APP_URL" ]; then APP_PATH="$CANDIDATE"; break; fi',
            '  done',
            'fi',
            'if [ -z "$APP_PATH" ]; then',
            '  for CANDIDATE in /home/*/webapps/*; do',
            '    if [ -d "$CANDIDATE" ] && [ -f "$CANDIDATE/artisan" ]; then APP_PATH="$CANDIDATE"; break; fi',
            '  done',
            'fi',
            'if [ -z "$APP_PATH" ]; then echo "Unable to locate NodePanel site path with artisan for runtime sync." >&2; exit 1; fi',
            'for ATTEMPT in $(seq 1 120); do',
            '  if [ -f "$APP_PATH/vendor/autoload.php" ]; then break; fi',
            '  sleep 5',
            'done',
            'if [ ! -f "$APP_PATH/vendor/autoload.php" ]; then echo "Unable to locate NodePanel site path with artisan+vendor for runtime sync. Ensure deployment finished and vendor/autoload.php exists." >&2; exit 1; fi',
            'cd "$APP_PATH"',
            '"$PHP_BIN" artisan cluster:sync-runtime-registry'
                . ' --node-id=' . escapeshellarg($nodeId)
                . ' --node-url=' . escapeshellarg($nodeUrl)
                . ' --node-token=' . escapeshellarg($nodeToken)
                . ' --admin-node-uuid=' . escapeshellarg($adminNodeUuid)
                . ' --admin-url=' . escapeshellarg($adminUrl)
                . ' --json',
            '"$PHP_BIN" artisan optimize:clear >/dev/null 2>&1 || true',
            'rm -f bootstrap/cache/config.php bootstrap/cache/routes-v7.php bootstrap/cache/packages.php bootstrap/cache/services.php 2>/dev/null || true',
        ]);
    }
}
