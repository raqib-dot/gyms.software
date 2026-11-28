<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\OfflineCursor;
use App\Models\OfflineHub;
use App\Models\OfflineOutboxEntry;
use App\Services\Offline\OfflineMode;
use Illuminate\Console\Command;

/**
 * What state is this machine in?
 *
 * Answers the question somebody standing in the gym actually has — is it
 * syncing, and is anything stuck — rather than dumping the tables.
 *
 * Works in both roles. On a cloud node it lists the gym's PCs and when each
 * last called; on the PC it says what it is holding.
 */
class OfflineStatus extends Command
{
    protected $signature = 'offline:status';

    protected $description = 'Show whether offline mode is syncing, and what is waiting';

    public function handle(OfflineMode $mode): int
    {
        return $mode->isHub() ? $this->hubStatus($mode) : $this->cloudStatus();
    }

    private function hubStatus(OfflineMode $mode): int
    {
        $this->line('This machine: the PC in the gym.');

        if (! $mode->isActivated()) {
            $this->newLine();
            $this->warn('Not connected to a gym yet.');
            $this->line('Run: php artisan offline:activate');

            return self::FAILURE;
        }

        $gymId = (int) $mode->gymId();

        $this->line('Connected to:  '.($mode->gym()?->name ?? 'gym #'.$gymId));
        $this->line('Syncing with:  '.$mode->cloudUrl());
        $this->line('Kiosks reach:  '.($mode->lanUrl() ?? 'not set — tablets cannot find this PC'));

        $waiting = OfflineOutboxEntry::query()->where('gym_id', $gymId)->unsent()->count();
        $stuck = OfflineOutboxEntry::query()
            ->where('gym_id', $gymId)
            ->where('status', OfflineOutboxEntry::STATUS_FAILED)
            ->count();

        $this->newLine();
        $this->line('Waiting to go up: '.$waiting);

        if ($stuck > 0) {
            $this->warn('Stuck and needing somebody to look: '.$stuck);

            $gaveUp = OfflineOutboxEntry::query()->where('gym_id', $gymId)->gaveUp()->count();

            if ($gaveUp > 0) {
                $this->line('Ran out of tries and can be sent again: '.$gaveUp);
                $this->line('Run: php artisan offline:sync --retry-failed');
            }
        }

        $cursors = OfflineCursor::query()->where('gym_id', $gymId)->orderBy('table_name')->get();

        if ($cursors->isEmpty()) {
            $this->newLine();
            $this->warn('Nothing has been fetched yet. Run: php artisan offline:sync --pull');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->table(
            ['Holds', 'Rows', 'Last fetched', 'Problem'],
            $cursors->map(fn (OfflineCursor $c) => [
                $c->table_name,
                (int) $c->rows_pulled,
                $c->last_pulled_at?->diffForHumans() ?? 'never',
                $c->last_error === null ? '' : mb_substr($c->last_error, 0, 60),
            ])->all(),
        );

        return self::SUCCESS;
    }

    private function cloudStatus(): int
    {
        $this->line('This machine: the gym’s server.');

        $hubs = OfflineHub::query()->withoutGlobalScopes()->orderBy('gym_id')->get();

        if ($hubs->isEmpty()) {
            $this->newLine();
            $this->line('No gym has set up an offline PC yet.');

            return self::SUCCESS;
        }

        $this->newLine();
        // The id is what offline:hub-revoke takes, so it is shown even when
        // the PC has a name.
        $this->table(
            ['Gym', 'PC', 'Id', 'State', 'Last heard', 'Holding'],
            $hubs->map(fn (OfflineHub $hub) => [
                (int) $hub->gym_id,
                $hub->label ?? '',
                $hub->uuid,
                $hub->connectionState(),
                $hub->last_seen_at?->diffForHumans() ?? 'never',
                (int) $hub->pending_events,
            ])->all(),
        );

        return self::SUCCESS;
    }
}
