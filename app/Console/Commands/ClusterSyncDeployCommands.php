<?php

namespace App\Console\Commands;

use App\Jobs\LaunchServerNodeJob;
use App\Models\ServerNodeLaunch;
use App\Services\NodePanelApiClient;
use App\Services\ServerNodeLaunchConfigService;
use Illuminate\Console\Command;

/**
 * LaunchServerNodeJob::nodeDeployCommands() only seeds a node when it is first
 * launched — NodePanel then keeps its own copy per site and runs that on every
 * deploy afterwards. So changing the list in code does nothing for the nodes
 * already out there, which is how three of them spent a day still running
 * `rm -rf public/build` after that had been fixed. This pushes the current list
 * to every node that has one.
 */
class ClusterSyncDeployCommands extends Command
{
    protected $signature = 'cluster:sync-deploy-commands
        {--dry-run : Show what would be sent without sending it}';

    protected $description = 'Push the current node deploy commands to every launched node';

    public function handle(NodePanelApiClient $nodePanel, ServerNodeLaunchConfigService $config): int
    {
        $commands = LaunchServerNodeJob::nodeDeployCommands();

        $this->line('Deploy commands to publish:');
        foreach ($commands as $command) {
            $this->line('  '.mb_strimwidth($command, 0, 110, '…'));
        }
        $this->newLine();

        // One launch per site; the newest launch holds the live site id.
        $launches = ServerNodeLaunch::query()
            ->whereNotNull('nodepanel_site_id')
            ->orderByDesc('id')
            ->get()
            ->unique('nodepanel_site_id');

        if ($launches->isEmpty()) {
            $this->warn('No launched nodes carry a NodePanel site id; nothing to sync.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->info('Would sync '.$launches->count().' site(s): '.$launches->pluck('nodepanel_site_id')->implode(', '));

            return self::SUCCESS;
        }

        $baseUrl = $config->nodePanelBaseUrl();
        $token = $config->nodePanelApiToken();
        $failed = 0;

        foreach ($launches as $launch) {
            $siteId = (string) $launch->nodepanel_site_id;
            $node = $launch->server_node_id ? \App\Models\ServerNode::find($launch->server_node_id) : null;
            $label = trim(((string) ($node->name ?? '')).' (site '.$siteId.')');

            try {
                $nodePanel->updateGitBinding($baseUrl, $token, $siteId, ['deployCommands' => $commands]);
                $this->info('synced  '.$label);
            } catch (\Throwable $e) {
                $failed++;
                $this->error('FAILED  '.$label.': '.$e->getMessage());
            }
        }

        if ($failed > 0) {
            $this->newLine();
            $this->error($failed.' site(s) still hold their old deploy commands.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('All '.$launches->count().' site(s) now run the current deploy commands.');
        $this->warn('These take effect on the next deploy; a deploy already running keeps the old list.');

        return self::SUCCESS;
    }
}
