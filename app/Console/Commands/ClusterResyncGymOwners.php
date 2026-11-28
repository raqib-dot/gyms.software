<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ClusterUserSyncDispatchService;
use Illuminate\Console\Command;

/**
 * One-off repair, safe to run again: on a client node, send every gym owner's
 * account to the admin node again.
 *
 * Platform (admin) marketing campaigns decide who gets them from the admin
 * node's copy of each gym owner. Until the user directory sync carried the
 * marketing email choice, an owner who turned marketing off on their gym's
 * node still showed as a yes on the admin node. The next change to the
 * account fixes that copy by itself; this fixes it now for every owner.
 *
 * Run it on each client node after the admin node has the code that reads the
 * marketing choice (an older admin accepts the sync but ignores the choice).
 * A send that fails is queued and retried like any other account sync.
 */
class ClusterResyncGymOwners extends Command
{
    protected $signature = 'cluster:resync-gym-owners
        {--dry-run : Only count the gym owners, do not send anything}';

    protected $description = 'Client node: send every gym owner account to the admin node again, so it has their current marketing email choice.';

    public function handle(ClusterUserSyncDispatchService $dispatch): int
    {
        if ((string) config('cluster.node_role', 'admin') !== 'client') {
            $this->warn('Skipping: run this command on a client node.');

            return self::SUCCESS;
        }

        $owners = User::query()
            ->withoutGlobalScope('gym')
            ->where('role', User::ROLE_GYM_OWNER)
            ->whereNotNull('gym_id')
            ->whereHas('gym', fn ($query) => $query->whereNotNull('uuid')->where('uuid', '!=', ''));

        if ((bool) $this->option('dry-run')) {
            $this->info(sprintf('%d gym owner(s) would be sent to the admin node.', (clone $owners)->count()));

            return self::SUCCESS;
        }

        $counts = ['sent' => 0, 'queued' => 0, 'failed' => 0];

        $owners->orderBy('id')->chunkById(100, function ($users) use ($dispatch, &$counts): void {
            foreach ($users as $user) {
                // One owner failing must not stop the rest.
                try {
                    $result = $dispatch->dispatchClientUserUpsert($user);
                } catch (\Throwable $e) {
                    $counts['failed']++;
                    $this->warn(sprintf('User %d: %s', $user->id, mb_substr($e->getMessage(), 0, 200)));

                    continue;
                }

                if (! ($result['success'] ?? false)) {
                    $counts['failed']++;
                    $this->warn(sprintf('User %d: %s', $user->id, (string) ($result['message'] ?? 'unknown error')));
                } elseif ($result['queued'] ?? false) {
                    $counts['queued']++;
                } else {
                    $counts['sent']++;
                }
            }
        });

        $this->info(sprintf(
            'Gym owners sent: %d, queued for retry: %d, failed: %d.',
            $counts['sent'],
            $counts['queued'],
            $counts['failed'],
        ));

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
