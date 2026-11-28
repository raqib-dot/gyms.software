<?php

namespace App\Console\Commands;

use App\Models\ServerNode;
use App\Models\Setting;
use App\Services\ClusterContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ClusterPromoteAdmin extends Command
{
    protected $signature = 'cluster:promote-admin
        {--node-uuid= : UUID of the node to mark as admin (defaults to current node)}
        {--admin-url= : Admin base URL to publish in runtime settings}
        {--rotate-tokens : Rotate all client node tokens after promotion}';

    protected $description = 'Promote a node to active admin control-plane node and update cluster runtime settings.';

    public function handle(ClusterContext $clusterContext): int
    {
        $targetUuid = trim((string) ($this->option('node-uuid') ?? ''));
        if ($targetUuid === '') {
            $targetUuid = $clusterContext->nodeId();
        }

        if ($targetUuid === '') {
            $this->error('Unable to resolve target node UUID. Provide --node-uuid explicitly.');
            return self::FAILURE;
        }

        $targetNode = ServerNode::query()->where('uuid', $targetUuid)->first();
        if (!$targetNode) {
            $this->error('Server node not found for UUID: ' . $targetUuid);
            return self::FAILURE;
        }

        $adminUrlOption = trim((string) ($this->option('admin-url') ?? ''));
        $adminUrl = $adminUrlOption !== '' ? rtrim($adminUrlOption, '/') : rtrim((string) $targetNode->url, '/');

        if ($adminUrl === '') {
            $this->error('Admin URL is required. Set node URL or pass --admin-url.');
            return self::FAILURE;
        }

        $localNodeUuid = $clusterContext->nodeId();
        $newRuntimeRole = ($localNodeUuid !== '' && $localNodeUuid === $targetNode->uuid) ? 'admin' : 'client';

        DB::transaction(function () use ($targetNode, $adminUrl, $newRuntimeRole): void {
            ServerNode::query()->where('is_admin_node', true)->update(['is_admin_node' => false]);

            $targetNode->update([
                'is_admin_node' => true,
                'url' => $adminUrl,
            ]);

            Setting::set('cluster.admin_node_uuid', $targetNode->uuid);
            Setting::set('cluster.admin_base_url', $adminUrl);
            Setting::set('cluster.runtime_role', $newRuntimeRole);
            Setting::set('cluster.auth_strategy', 'local');
        });

        $this->info('Admin promotion complete.');
        $this->line('Promoted node UUID: ' . $targetNode->uuid);
        $this->line('Admin URL: ' . $adminUrl);
        $this->line('Local runtime role: ' . $newRuntimeRole);

        if ($this->option('rotate-tokens')) {
            $this->warn('Rotating all client node tokens. Capture output and redistribute securely.');
            $this->rotateClientNodeTokens();
        } else {
            $this->line('Next step: rotate node tokens with `php artisan cluster:promote-admin --rotate-tokens` or from admin UI.');
        }

        return self::SUCCESS;
    }

    private function rotateClientNodeTokens(): void
    {
        $clientNodes = ServerNode::query()
            ->where('is_admin_node', false)
            ->orderBy('id')
            ->get();

        if ($clientNodes->isEmpty()) {
            $this->line('No client nodes found.');
            return;
        }

        foreach ($clientNodes as $node) {
            $token = $node->rotateApiToken();
            $this->line(sprintf('node=%s uuid=%s token=%s', $node->name, $node->uuid, $token));
        }
    }
}
