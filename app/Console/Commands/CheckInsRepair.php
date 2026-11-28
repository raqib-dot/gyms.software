<?php

namespace App\Console\Commands;

use App\Services\CheckInRepairService;
use Illuminate\Console\Command;

/**
 * Put right visit rows that older code left wrong.
 *
 * The same repairs run once as migrations on deploy, and a migration that
 * fails is still recorded as run, so it never tries again by itself. This
 * command is for running them again by hand once the cause is fixed (or on a
 * gym's own database, or after a restore from an old backup). Safe to run
 * any number of times.
 */
class CheckInsRepair extends Command
{
    protected $signature = 'check-ins:repair
        {--dry-run : Show what would change without writing anything}';

    protected $description = "Fill in members' last visit date from their sign-ins, and reopen old visits a sign-out closed as twelve-hour visits.";

    public function handle(CheckInRepairService $repair): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $prefix = $dryRun ? '[dry run] ' : '';

        $lastVisits = $repair->backfillLastCheckIn($dryRun);
        $this->info($prefix.count($lastVisits).' member(s) given their last visit date.');

        $reopened = $repair->reopenVisitsClosedBySignOutSweep($dryRun);
        $this->info($prefix.count($reopened).' old visit(s) reopened.');

        return self::SUCCESS;
    }
}
