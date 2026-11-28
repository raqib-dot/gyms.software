<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\OfflineOutboxEntry;
use App\Services\Offline\OfflineHubClient;
use App\Services\Offline\OfflineMode;
use Illuminate\Console\Command;
use Throwable;

/**
 * Fetch what changed at the gym's cloud node, and send up what happened here.
 *
 * On the PC in the gym this is run by the kiosk service's database sync
 * (kiosk-service/src/sync), sending more often than fetching — the gym's own
 * takings sitting on a PC matter more than the member list being a minute
 * stale. The Laravel scheduler has the same two entries for a PC that runs
 * `schedule:work` instead. Both may be running at once; the locks below are
 * what keep that harmless.
 *
 * Failure is normal here and is not an error. This runs every half minute
 * whether or not there is a line, so a dead network must leave quietly rather
 * than filling the log with something nobody will read.
 */
class OfflineSync extends Command
{
    protected $signature = 'offline:sync
        {--pull : Fetch changes from the gym’s server}
        {--push : Send up what happened here}
        {--retry-failed : Queue the items that ran out of tries, so they are sent again}
        {--json : Print one line a program can read, instead of the report}';

    protected $description = 'Sync this PC with the gym’s server';

    /** @var array<string, resource> Held until the command ends. */
    private array $locks = [];

    public function handle(OfflineMode $mode, OfflineHubClient $client): int
    {
        $json = (bool) $this->option('json');

        if (! $mode->isHub()) {
            // Not a hub. Nothing to do, and saying so as a failure would make
            // the scheduler on every cloud node look broken.
            if ($json) {
                $this->emit(['ok' => true, 'skipped' => 'not_a_hub']);
            }

            return self::SUCCESS;
        }

        if (! $mode->isActivated()) {
            if ($json) {
                $this->emit(['ok' => false, 'skipped' => 'not_activated']);
            } else {
                $this->warn('This PC has not been connected to a gym yet. Run: php artisan offline:activate');
            }

            return self::FAILURE;
        }

        // Neither flag means both, so a person typing it by hand gets what
        // they meant.
        $pull = (bool) $this->option('pull');
        $push = (bool) $this->option('push');

        if (! $pull && ! $push) {
            $pull = $push = true;
        }

        // Only ever by hand. An item that ran out of tries stays put until
        // somebody asks for it to go again.
        if ($this->option('retry-failed')) {
            $requeued = $client->requeueFailed();

            if (! $json) {
                $this->line('Queued to send again: '.$requeued);
            }
        }

        try {
            $pushed = $push ? $this->runPush($client, $json) : null;
            $pulled = $pull ? $this->runPull($client, $json) : null;
        } finally {
            $this->releaseLocks();
        }

        $worked = ($pushed === null || $pushed['failed'] === null)
            && ($pulled === null || ($pulled['failed'] === null && $pulled['errors'] === []));

        $cloudStatus = $client->heartbeatStatus();
        $accepted = $cloudStatus !== null && $cloudStatus >= 200 && $cloudStatus < 300;

        if ($json) {
            $gymId = (int) $mode->gymId();

            $this->emit([
                'ok' => $worked && $accepted,
                'skipped' => null,
                'cloud_reachable' => $cloudStatus !== null,
                'cloud_status' => $cloudStatus,
                'push' => $pushed,
                'pull' => $pulled,
                'pending' => OfflineOutboxEntry::query()->where('gym_id', $gymId)->unsent()->count(),
                'stuck' => OfflineOutboxEntry::query()
                    ->where('gym_id', $gymId)
                    ->where('status', OfflineOutboxEntry::STATUS_FAILED)
                    ->count(),
            ]);
        }

        // The exit code keeps its old meaning — did the sending and fetching
        // work — so a heartbeat that got lost on its own does not turn a good
        // run into a failed one for the scheduler.
        return $worked ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array{sent: int, applied: int, duplicate: int, conflict: int, error: int, failed: ?string, busy: bool}
     */
    private function runPush(OfflineHubClient $client, bool $quiet): array
    {
        $empty = ['sent' => 0, 'applied' => 0, 'duplicate' => 0, 'conflict' => 0, 'error' => 0];

        if (! $this->lock('push')) {
            return $empty + ['failed' => null, 'busy' => true];
        }

        try {
            $tally = $client->push();
        } catch (Throwable $e) {
            if (! $quiet) {
                $this->line('Could not send: '.$e->getMessage());
            }

            return $empty + ['failed' => $e->getMessage(), 'busy' => false];
        }

        if (! $quiet && $tally['sent'] > 0) {
            $this->line(sprintf(
                'Sent %d: %d recorded, %d already had, %d refused, %d to try again.',
                $tally['sent'],
                $tally['applied'],
                $tally['duplicate'],
                $tally['conflict'],
                $tally['error'],
            ));
        }

        return $tally + ['failed' => null, 'busy' => false];
    }

    /**
     * @return array{rows: int, errors: array<string, string>, failed: ?string, busy: bool}
     */
    private function runPull(OfflineHubClient $client, bool $quiet): array
    {
        if (! $this->lock('pull')) {
            return ['rows' => 0, 'errors' => [], 'failed' => null, 'busy' => true];
        }

        try {
            $result = $client->pull();
        } catch (Throwable $e) {
            if (! $quiet) {
                $this->line('Could not fetch: '.$e->getMessage());
            }

            return ['rows' => 0, 'errors' => [], 'failed' => $e->getMessage(), 'busy' => false];
        }

        $rows = 0;

        foreach ($result['tables'] as $table => $counts) {
            $rows += $counts['inserted'] + $counts['updated'];

            if ($quiet || $counts['inserted'] + $counts['updated'] + $counts['skipped'] === 0) {
                continue;
            }

            $this->line(sprintf(
                '%-20s %d new, %d changed%s',
                $table,
                $counts['inserted'],
                $counts['updated'],
                $counts['skipped'] > 0 ? sprintf(', %d could not be stored', $counts['skipped']) : '',
            ));
        }

        if (! $quiet) {
            foreach ($result['errors'] as $table => $error) {
                $this->warn($table.': '.$error);
            }
        }

        return ['rows' => $rows, 'errors' => $result['errors'], 'failed' => null, 'busy' => false];
    }

    /**
     * One sender and one fetcher at a time, whoever started them.
     *
     * A second push overlapping the first would send the same batch twice. The
     * cloud answers the second copy `duplicate`, so nothing is rung up twice,
     * but it is a gym's upstream being spent on nothing at exactly the moment
     * — just back from an outage — there is a backlog waiting for it.
     *
     * A file lock rather than a cache lock because the operating system lets
     * go of it when the process dies. A PC that loses power mid-sync must not
     * come back up unable to sync until a timeout somebody chose runs out.
     */
    private function lock(string $direction): bool
    {
        $handle = @fopen(storage_path('framework/offline-sync-'.$direction.'.lock'), 'c');

        if ($handle === false) {
            // Cannot even open the file. Syncing twice is safe; not syncing at
            // all is not, so carry on without the lock.
            return true;
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }

        $this->locks[$direction] = $handle;

        return true;
    }

    private function releaseLocks(): void
    {
        foreach ($this->locks as $handle) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $this->locks = [];
    }

    /** @param array<string, mixed> $summary */
    private function emit(array $summary): void
    {
        // `offline_sync` is how the reader tells this line from anything PHP
        // itself might print around it.
        $this->line((string) json_encode(
            ['offline_sync' => 1, 'at' => now()->toIso8601String()] + $summary,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }
}
