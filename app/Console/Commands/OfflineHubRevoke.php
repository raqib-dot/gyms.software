<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\OfflineHub;
use App\Services\Offline\OfflineHubActivationService;
use App\Services\Offline\OfflineMode;
use Illuminate\Console\Command;

/**
 * Stop a gym's PC syncing: for a PC that was stolen, sold or replaced.
 *
 * Its token is refused from the next request, so it can no longer fetch the
 * gym's members or send anything up, and kiosks are no longer given its
 * address. What it already sent stays. To bring the same PC back, activate
 * it again with a new code from offline:hub-code.
 */
class OfflineHubRevoke extends Command
{
    protected $signature = 'offline:hub-revoke
        {hub : The PC’s id, as offline:status and offline:hub-code show it}
        {--force : Do not ask first}';

    protected $description = 'Stop a gym’s PC syncing for offline mode';

    public function handle(OfflineMode $mode, OfflineHubActivationService $activation): int
    {
        if ($mode->isHub()) {
            $this->error('Run this on the gym’s server, not on the PC in the gym.');

            return self::FAILURE;
        }

        $hub = OfflineHub::query()
            ->withoutGlobalScopes()
            ->where('uuid', trim((string) $this->argument('hub')))
            ->first();

        if (! $hub instanceof OfflineHub) {
            $this->error('No PC has that id. Run php artisan offline:status to see them.');

            return self::FAILURE;
        }

        $name = ($hub->label ?? 'The PC').' at '.($hub->gym?->name ?? 'gym #'.$hub->gym_id);

        if ($hub->status === OfflineHub::STATUS_REVOKED) {
            $this->info($name.' is already stopped.');

            return self::SUCCESS;
        }

        if (! $this->option('force')
            && ! $this->confirm('Stop '.$name.' syncing? It will need a new code to connect again.')) {
            $this->line('Nothing changed.');

            return self::FAILURE;
        }

        $activation->revoke($hub);

        $this->info('Stopped. '.$name.' can no longer fetch the gym’s members or send anything up.');

        return self::SUCCESS;
    }
}
