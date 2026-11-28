<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ClusterContext;
use Illuminate\Console\Command;

class ClusterCheckDataOwnership extends Command
{
    protected $signature = 'cluster:check-data-ownership {--limit=50 : Max rows to print} {--json : Output JSON report}';

    protected $description = 'Check for tenant user records on admin node that belong to remote client nodes.';

    public function handle(ClusterContext $clusterContext): int
    {
        if (!$clusterContext->isAdmin()) {
            $this->warn('Skipping: run this command on an admin-role node.');
            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));

        $violations = User::query()
            ->with(['gym.serverNode'])
            ->where('role', '!=', 'software_admin')
            ->whereNotNull('gym_id')
            ->get()
            ->filter(function (User $user): bool {
                $node = $user->gym?->serverNode;
                return $node !== null && !$node->is_admin_node;
            })
            ->values();

        $summary = [
            'total_violations' => $violations->count(),
            'sample' => $violations->take($limit)->map(function (User $user): array {
                return [
                    'user_id' => $user->id,
                    'user_uuid' => $user->uuid,
                    'email' => $user->email,
                    'role' => $user->role,
                    'gym_id' => $user->gym_id,
                    'gym_uuid' => $user->gym?->uuid,
                    'target_node_uuid' => $user->gym?->serverNode?->uuid,
                    'target_node_url' => $user->gym?->serverNode?->url,
                ];
            })->all(),
        ];

        if ($this->option('json')) {
            $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return $summary['total_violations'] > 0 ? self::FAILURE : self::SUCCESS;
        }

        if ($summary['total_violations'] === 0) {
            $this->info('No remote-tenant user records found on admin node.');
            return self::SUCCESS;
        }

        $this->warn('Data ownership violations detected: ' . $summary['total_violations']);
        foreach ($summary['sample'] as $row) {
            $this->line(sprintf(
                'user_id=%d user_uuid=%s email=%s gym_uuid=%s target_node=%s',
                (int) $row['user_id'],
                (string) $row['user_uuid'],
                (string) $row['email'],
                (string) ($row['gym_uuid'] ?? ''),
                (string) ($row['target_node_uuid'] ?? '')
            ));
        }

        return self::FAILURE;
    }
}
