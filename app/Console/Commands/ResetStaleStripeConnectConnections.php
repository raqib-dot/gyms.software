<?php

namespace App\Console\Commands;

use App\Models\GymPaymentConnection;
use App\Services\StripeConnectStaleResetService;
use Illuminate\Console\Command;

class ResetStaleStripeConnectConnections extends Command
{
    protected $signature = 'billing:reset-stale-stripe-connections
        {--gym= : Limit the sweep to a single gym id}
        {--dry-run : Report what would be reset without changing anything}';

    protected $description = 'Disconnect gym Stripe Connect links that the current Stripe keys can no longer use.';

    public function handle(StripeConnectStaleResetService $staleReset): int
    {
        if (! GymPaymentConnection::storageReady()) {
            $this->error('Gym payment connection storage is not available on this node, so there is nothing to sweep.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $gymOption = trim((string) ($this->option('gym') ?? ''));
        $gymId = $gymOption !== '' ? (int) $gymOption : null;

        $result = $staleReset->sweep($gymId, $dryRun);

        if ($result['checked'] === 0) {
            $this->info('No connected Stripe links to check on this node.');

            return self::SUCCESS;
        }

        if ($result['rows'] !== []) {
            $this->table(
                ['Gym', 'Name', 'Account', 'Reason'],
                array_map(static fn (array $row): array => [
                    $row['gym_id'],
                    $row['gym_name'],
                    $row['account_id'] !== '' ? $row['account_id'] : '—',
                    $row['description'],
                ], $result['rows'])
            );
        }

        $this->info($dryRun
            ? "{$result['stale']} of {$result['checked']} connected gym(s) would have their Stripe Connect link reset."
            : "{$result['stale']} of {$result['checked']} connected gym(s) had their Stripe Connect link reset.");

        return self::SUCCESS;
    }
}
