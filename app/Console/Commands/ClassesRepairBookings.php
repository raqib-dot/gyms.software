<?php

namespace App\Console\Commands;

use App\Services\ClassBookingRepairService;
use Illuminate\Console\Command;

/**
 * Put right class booking rows that older code left wrong.
 *
 * The same repairs run once as a migration on deploy. This command is for
 * running them again by hand (for example on a gym's own database, or after
 * a restore from an old backup). Safe to run any number of times.
 */
class ClassesRepairBookings extends Command
{
    protected $signature = 'classes:repair-bookings
        {--dry-run : Show what would change without writing anything}';

    protected $description = 'Give back class credits for cancellations wrongly marked late, and recount places on upcoming sessions.';

    public function handle(ClassBookingRepairService $repair): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $late = $repair->repairLateCancellations($dryRun);
        $this->info(($dryRun ? '[dry run] ' : '').count($late).' cancellation(s) no longer marked late.');

        $waitlist = $repair->repairWaitlistLateCancellations($dryRun);
        $this->info(($dryRun ? '[dry run] ' : '').count($waitlist).' waitlist cancellation(s) no longer marked late.');

        $sessions = $repair->recountUpcomingSessions($dryRun);
        $this->info(($dryRun ? '[dry run] ' : '').count($sessions).' upcoming session(s) recounted.');

        foreach ($sessions as $session) {
            $this->line(sprintf(
                '  session %d: booked %d -> %d, waiting %d -> %d',
                $session['id'],
                $session['booked_from'],
                $session['booked_to'],
                $session['waitlist_from'],
                $session['waitlist_to'],
            ));
        }

        return self::SUCCESS;
    }
}
