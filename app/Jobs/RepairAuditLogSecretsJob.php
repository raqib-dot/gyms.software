<?php

namespace App\Jobs;

use App\Services\AuditLogSecretsRepair;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Finishes taking member secrets out of old audit rows on the app's own
 * database, a slice at a time.
 *
 * The migration that starts this cleans for a couple of minutes only, so a
 * node with years of audit rows does not hold up the rest of its deploy.
 * Each run cleans for a few minutes more and queues the next run from where
 * it stopped. When the last row is done, rows about users who were
 * permanently deleted lose their copied values.
 *
 * Safe to run twice: a cleaned row is left as it is.
 */
class RepairAuditLogSecretsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 900;

    public function __construct(
        public int $afterId = 0,
        public float $secondsPerRun = 240,
        public ?int $rowsPerRun = null,
    ) {}

    public function handle(): void
    {
        $repair = new AuditLogSecretsRepair;
        $result = $repair->repair($this->afterId, $this->rowsPerRun, $this->secondsPerRun);

        if (! $result['done']) {
            static::dispatch($result['last_id'], $this->secondsPerRun, $this->rowsPerRun);

            return;
        }

        $forgotten = $repair->forgetPurgedUsers();

        Log::info('Finished taking member secrets out of old audit rows.', [
            'rows_cleaned_in_last_run' => $result['cleaned'],
            'rows_about_purged_users' => $forgotten,
        ]);
    }
}
