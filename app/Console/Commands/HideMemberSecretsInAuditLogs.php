<?php

namespace App\Console\Commands;

use App\Services\AuditLogSecretsRepair;
use Illuminate\Console\Command;

/**
 * Take member secrets out of old audit rows by hand.
 *
 * The deploy does this itself: its migration cleans for a couple of minutes
 * and queues RepairAuditLogSecretsJob for the rest. Use this when the queue
 * is not running, or to finish from where the log says it stopped. Safe to
 * run again: a cleaned row is left as it is.
 */
class HideMemberSecretsInAuditLogs extends Command
{
    protected $signature = 'audit:hide-member-secrets
        {--after-id=0 : start after this audit row id}';

    protected $description = 'Take fingerprint templates, password hashes and unchanged personal details out of old audit rows';

    public function handle(): int
    {
        $repair = new AuditLogSecretsRepair;
        $afterId = max(0, (int) $this->option('after-id'));
        $cleaned = 0;
        $scanned = 0;

        do {
            // A minute at a time, so progress shows on a large table.
            $result = $repair->repair($afterId, null, 60);
            $afterId = $result['last_id'];
            $cleaned += $result['cleaned'];
            $scanned += $result['scanned'];

            $this->line("Looked at {$scanned} rows, cleaned {$cleaned}, up to id {$afterId}.");
        } while (! $result['done']);

        $forgotten = $repair->forgetPurgedUsers();
        $this->info("Done. Cleared the copied details from {$forgotten} rows about users who were permanently deleted.");

        return self::SUCCESS;
    }
}
