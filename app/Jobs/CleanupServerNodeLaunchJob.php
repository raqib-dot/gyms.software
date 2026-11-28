<?php

namespace App\Jobs;

use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Services\CloudflareSaasService;
use App\Services\GitHubDeployKeyService;
use App\Services\NodePanelApiClient;
use App\Services\ServerNodeLaunchConfigService;
use App\Services\ServerNodeLaunchService;
use App\Services\VultrApiClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class CleanupServerNodeLaunchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly int $launchId)
    {
        $this->onQueue('launches');
    }

    /**
     * Why this launch must be left alone, or null when cleanup may run.
     *
     * Cleanup deletes the server, its site and its database, so this is
     * checked before anything is removed, here and by the controllers.
     */
    public static function refusalReason(ServerNodeLaunch $launch): ?string
    {
        $node = $launch->server_node_id !== null
            ? ServerNode::query()->find($launch->server_node_id)
            : null;

        if ($node && $node->is_admin_node) {
            return 'This launch belongs to the admin node, so nothing was removed.';
        }

        if ($node && $node->gyms()->exists()) {
            return '"' . $node->name . '" has gyms on it, so nothing was removed. Move the gyms to another node first.';
        }

        $gymMovingIn = $node && $node->incomingMigrations()
            ->whereNotIn('status', ['completed', 'failed', 'cleanup_failed'])
            ->exists();
        if ($gymMovingIn) {
            return 'A gym is being moved to "' . $node->name . '", so nothing was removed. Try again when the move has finished.';
        }

        // Without the account's token the instance cannot be deleted. Going
        // ahead would remove the node record and leave the server running.
        // The same goes for a create request that was sent and never answered:
        // the server may exist, and only the account can be asked for it.
        $instanceId = trim((string) $launch->vultr_instance_id);
        $accountId = trim((string) $launch->vultr_account_id);
        $createRequested = (bool) data_get($launch->state_payload, 'runtime.vultr_create_requested');
        if (($instanceId !== '' || $createRequested) && !app(ServerNodeLaunchConfigService::class)->vultrAccountById($accountId)) {
            return ($accountId !== ''
                ? 'Vultr account "' . $accountId . '" is not set up under Settings → Integrations → Launch automation'
                : 'This launch has no Vultr account recorded')
                . ($instanceId !== ''
                    ? ', so instance ' . $instanceId . ' cannot be deleted.'
                    : ', so Vultr cannot be checked for a server this launch may have created.')
                . ' Nothing was removed.'
                . ($accountId !== '' ? ' Add the account back, then try again.' : '');
        }

        return null;
    }

    public function handle(
        ServerNodeLaunchConfigService $configService,
        ServerNodeLaunchService $launchService,
        VultrApiClient $vultr,
        NodePanelApiClient $nodePanel,
        GitHubDeployKeyService $github,
        CloudflareSaasService $cloudflare,
    ): void {
        $launch = ServerNodeLaunch::query()->find($this->launchId);
        if (!$launch) {
            return;
        }

        $refusal = self::refusalReason($launch);
        if ($refusal !== null) {
            $launchService->appendDiagnostic($launch, 'Cleanup refused: ' . $refusal, 'warning');

            throw new \RuntimeException($refusal);
        }

        $errors = [];
        $launch = $launchService->appendDiagnostic($launch, 'Cleanup started.', 'info');

        try {
            $repo = data_get($launch->state_payload, 'runtime.repo');
            $webhookId = trim((string) data_get($launch->state_payload, 'runtime.github_webhook.id', ''));
            if (
                is_array($repo)
                && $webhookId !== ''
                && trim((string) ($repo['owner'] ?? '')) !== ''
                && trim((string) ($repo['name'] ?? '')) !== ''
            ) {
                $github->deleteRepositoryWebhook(
                    apiToken: $configService->githubApiToken(),
                    owner: (string) $repo['owner'],
                    repo: (string) $repo['name'],
                    hookId: $webhookId,
                );

                $launch = $launchService->putState($launch, 'runtime.github_webhook.id', null);
                $launch = $launchService->appendDiagnostic($launch, 'Deleted GitHub auto-deploy webhook.', 'info');
            }
        } catch (\Throwable $e) {
            $errors[] = 'GitHub webhook cleanup failed: ' . $e->getMessage();
        }

        try {
            $repo = data_get($launch->state_payload, 'runtime.repo');
            if (
                is_array($repo)
                && $launch->github_deploy_key_id !== null
                && trim((string) ($repo['owner'] ?? '')) !== ''
                && trim((string) ($repo['name'] ?? '')) !== ''
            ) {
                $github->deleteDeployKey(
                    apiToken: $configService->githubApiToken(),
                    owner: (string) $repo['owner'],
                    repo: (string) $repo['name'],
                    keyId: (int) $launch->github_deploy_key_id,
                );

                $launch->github_deploy_key_id = null;
                $launch->save();
                $launch = $launch->refresh();
                $launch = $launchService->appendDiagnostic($launch, 'Deleted GitHub deploy key.', 'info');
            }
        } catch (\Throwable $e) {
            $errors[] = 'GitHub deploy key cleanup failed: ' . $e->getMessage();
        }

        try {
            if ($launch->cloudflare_hostname_id !== null && trim((string) $launch->cloudflare_hostname_id) !== '') {
                $cloudflare->deleteCustomHostname((string) $launch->cloudflare_hostname_id);
                $launch->cloudflare_hostname_id = null;
                $launch->save();
                $launch = $launch->refresh();
                $launch = $launchService->appendDiagnostic($launch, 'Deleted Cloudflare custom hostname.', 'info');
            }
        } catch (\Throwable $e) {
            $errors[] = 'Cloudflare hostname cleanup failed: ' . $e->getMessage();
        }

        $nodePanelBaseUrl = $configService->nodePanelBaseUrl();
        $nodePanelToken = $configService->nodePanelApiToken();

        try {
            if ($launch->nodepanel_site_id !== null && trim((string) $launch->nodepanel_site_id) !== '') {
                $siteId = (string) $launch->nodepanel_site_id;
                $plan = $nodePanel->createSiteDeletionPlan($nodePanelBaseUrl, $nodePanelToken, $siteId);
                $nodePanel->deleteSite(
                    baseUrl: $nodePanelBaseUrl,
                    apiToken: $nodePanelToken,
                    siteId: $siteId,
                    confirmationToken: $plan['confirmationToken'],
                    idempotencyKey: $launch->idempotencyKeyPrefix() . '-cleanup-site',
                );

                // Site teardown also removes the linked database and domains;
                // the Vultr instance is destroyed below anyway, so we don't
                // wait for the agent operation to finish.
                $launch->nodepanel_site_id = null;
                $launch->nodepanel_database_id = null;
                $launch->save();
                $launch = $launch->refresh();
                $launch = $launchService->appendDiagnostic($launch, 'Requested NodePanel site deletion.', 'info');
            }
        } catch (\Throwable $e) {
            $errors[] = 'NodePanel site cleanup failed: ' . $e->getMessage();
        }

        try {
            if ($launch->nodepanel_server_id !== null && trim((string) $launch->nodepanel_server_id) !== '') {
                $serverId = (string) $launch->nodepanel_server_id;
                $plan = $nodePanel->createServerDecommissionPlan($nodePanelBaseUrl, $nodePanelToken, $serverId);
                // panel_remove is enough: the underlying Vultr instance is
                // deleted right after, so an agent uninstall would be wasted work.
                $mode = in_array('panel_remove', $plan['modes'], true) || $plan['modes'] === []
                    ? 'panel_remove'
                    : $plan['modes'][0];
                $nodePanel->decommissionServer(
                    baseUrl: $nodePanelBaseUrl,
                    apiToken: $nodePanelToken,
                    serverId: $serverId,
                    mode: $mode,
                    confirmationToken: $plan['confirmationToken'],
                    idempotencyKey: $launch->idempotencyKeyPrefix() . '-cleanup-server',
                );

                $launch->nodepanel_server_id = null;
                $launch->save();
                $launch = $launch->refresh();
                $launch = $launchService->appendDiagnostic($launch, 'Decommissioned NodePanel server.', 'info');
            }
        } catch (\Throwable $e) {
            $errors[] = 'NodePanel server cleanup failed: ' . $e->getMessage();
        }

        // Read before the Vultr step clears the address from the launch.
        $dnsState = data_get($launch->state_payload, 'runtime.cloudflare.dns');
        $releasedIp = trim((string) ($launch->vultr_instance_ip ?: data_get($dnsState, 'origin_ip', '')));
        $nodeSubdomain = trim((string) data_get($launch->request_payload, 'node_subdomain', ''));
        $dnsHostnames = array_values(array_filter([
            trim((string) data_get($dnsState, 'node_hostname', '')) ?: ($nodeSubdomain !== '' ? $cloudflare->hostnameForSubdomain($nodeSubdomain) : ''),
            trim((string) data_get($dnsState, 'origin_hostname', '')) ?: ($nodeSubdomain !== '' ? $cloudflare->hostnameForSubdomain('origin-' . $nodeSubdomain) : ''),
        ]));

        try {
            $account = $configService->vultrAccountById((string) $launch->vultr_account_id);
            $recordedInstanceId = trim((string) $launch->vultr_instance_id);
            if ($account && $recordedInstanceId !== '') {
                $vultr->deleteInstance((string) $account['token'], $recordedInstanceId);

                $launch->vultr_instance_id = null;
                $launch->vultr_instance_ip = null;
                $launch->save();
                $launch = $launch->refresh();
                $launch = $launchService->appendDiagnostic($launch, 'Deleted Vultr instance.', 'info');
            }

            // A create request whose answer was lost may have made a server
            // the launch never recorded. It carries the launch's tag, so Vultr
            // is asked for it. A failure here is a cleanup error, which keeps
            // the marker the retry needs to find that server.
            if ((bool) data_get($launch->state_payload, 'runtime.vultr_create_requested')) {
                if (!$account) {
                    throw new \RuntimeException('The Vultr account for this launch is not set up, so Vultr could not be checked for a server the launch may have created.');
                }

                foreach ($vultr->listInstancesByTag((string) $account['token'], 'gsl-' . $launch->uuid) as $instance) {
                    $unrecordedId = trim((string) ($instance['id'] ?? ''));
                    if ($unrecordedId === '' || $unrecordedId === $recordedInstanceId) {
                        continue;
                    }

                    $vultr->deleteInstance((string) $account['token'], $unrecordedId);
                    $launch = $launchService->appendDiagnostic(
                        $launch,
                        'Deleted a Vultr instance this launch created but never recorded.',
                        'info',
                        ['instance_id' => $unrecordedId]
                    );
                }
            }
        } catch (\Throwable $e) {
            $errors[] = 'Vultr instance cleanup failed: ' . $e->getMessage();
        }

        // Once the instance is gone its address goes back to Vultr, so the
        // node's two DNS records must not keep pointing at it. A record that
        // now holds another address belongs to something newer and stays.
        try {
            $instanceGone = trim((string) $launch->vultr_instance_id) === '';
            if ($instanceGone && $releasedIp !== '' && $cloudflare->isEnabled()) {
                foreach ($dnsHostnames as $dnsHostname) {
                    $dns = $cloudflare->deleteDnsARecordsPointingAt($dnsHostname, $releasedIp);
                    if (!(bool) ($dns['success'] ?? false)) {
                        $errors[] = 'Cloudflare DNS cleanup failed for ' . $dnsHostname . ': ' . (string) ($dns['message'] ?? 'unknown error');
                    } elseif ((int) ($dns['deleted'] ?? 0) > 0) {
                        $launch = $launchService->appendDiagnostic($launch, 'Deleted Cloudflare DNS record for ' . $dnsHostname . '.', 'info');
                    }
                }
            }
        } catch (\Throwable $e) {
            $errors[] = 'Cloudflare DNS cleanup failed: ' . $e->getMessage();
        }

        // Remove stale server-node row from list when safe (no tenants and not admin node).
        try {
            if ($launch->server_node_id !== null) {
                $node = ServerNode::query()->find($launch->server_node_id);
                if ($node && !$node->is_admin_node) {
                    if (!$node->gyms()->exists()) {
                        $node->delete();
                        $launch = $launch->refresh();
                        $launch = $launchService->appendDiagnostic($launch, 'Deleted stale server node row from cluster list.', 'info');
                    } else {
                        $errors[] = 'Server node was not removed because it has assigned gyms.';
                    }
                }
            }
        } catch (\Throwable $e) {
            $errors[] = 'Server node cleanup failed: ' . $e->getMessage();
        }

        $launch = $launch->refresh();
        $launchService->putState($launch, 'cleanup.completed_at', now()->toIso8601String());
        $launchService->putState($launch, 'cleanup.errors', $errors);

        // Nothing the launch built is left, so a retry has to run every step
        // again. Left in place, the completed markers make it skip the steps
        // that would recreate the node record and the server.
        if (empty($errors)) {
            $state = is_array($launch->state_payload) ? $launch->state_payload : [];
            unset($state['steps'], $state['runtime']);
            data_set($state, 'cleanup.rebuilds', (int) data_get($state, 'cleanup.rebuilds', 0) + 1);
            $launch->state_payload = $state;
            // A launch that failed before its site was stored still holds the
            // database id. That database went with the server, and a kept id
            // makes the retry skip creating one on the new server.
            $launch->nodepanel_database_id = null;
            $launch->save();
        }

        if (!empty($errors)) {
            foreach ($errors as $cleanupError) {
                $launch = $launch->refresh();
                $launchService->appendDiagnostic($launch, $cleanupError, 'warning');
            }
        }

        $launch = $launch->refresh();
        $launchService->putState($launch, 'cleanup.original_error_message', $launch->error_message);
        $launchService->putState($launch, 'cleanup.original_error_context', $launch->error_context);
        $launch = $launch->refresh();
        $launch->error_message = null;
        $launch->error_context = null;
        $launch->current_step = null;
        $launch->message = empty($errors)
            ? 'Cleanup completed.'
            : 'Cleanup completed with errors. See diagnostic log.';
        $launch->save();
        $launchService->appendDiagnostic($launch->refresh(), $launch->message, empty($errors) ? 'info' : 'warning', [
            'errors_count' => count($errors),
        ]);
    }
}
