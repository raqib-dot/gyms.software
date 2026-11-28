<?php

namespace App\Services;

use App\Models\CheckIn;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * One-off repairs for visit rows that older code left wrong.
 *
 * Each repair only writes what disagrees with the rows it reads, and logs
 * every change, so running it twice changes nothing the second time. They
 * use the query builder on the default connection, so the same code works in
 * a migration (including a tenant database) and in check-ins:repair.
 */
class CheckInRepairService
{
    /**
     * Fill in users.last_check_in_at from the sign-ins already recorded.
     *
     * Kiosk and desk sign-ins never set this column, so Reach's "visited in
     * the last 7 days" segment matched nobody and the "no visits for 14/30
     * days" segments matched every member, including people who trained that
     * day. Sign-ins set it now; this puts right the members who signed in
     * before that.
     *
     * Only moves a date forward to the member's latest successful sign-in,
     * never back, and never touches a member with no sign-in.
     *
     * @return array<int, array{user_id: int, from: mixed, to: mixed}>
     */
    public function backfillLastCheckIn(bool $dryRun = false): array
    {
        if (! Schema::hasTable('users') || ! Schema::hasTable('check_ins')
            || ! Schema::hasColumn('users', 'last_check_in_at')) {
            return [];
        }

        $changed = [];

        DB::table('check_ins')
            ->join('users', 'users.id', '=', 'check_ins.user_id')
            ->where('check_ins.status', 'success')
            ->whereNotNull('check_ins.user_id')
            ->whereNotNull('check_ins.checked_in_at')
            ->groupBy('check_ins.user_id', 'users.last_check_in_at')
            ->havingRaw('users.last_check_in_at IS NULL OR MAX(check_ins.checked_in_at) > users.last_check_in_at')
            ->orderBy('check_ins.user_id')
            ->selectRaw('check_ins.user_id AS user_id, users.last_check_in_at AS old_value, MAX(check_ins.checked_in_at) AS new_value')
            ->get()
            ->each(function (object $row) use (&$changed, $dryRun): void {
                $change = [
                    'user_id' => (int) $row->user_id,
                    'from' => $row->old_value,
                    'to' => $row->new_value,
                ];

                if ($dryRun) {
                    $changed[] = $change;

                    return;
                }

                // The guard repeats the check, so a sign-in landing while
                // this runs is never overwritten with an older date.
                $updated = DB::table('users')
                    ->where('id', (int) $row->user_id)
                    ->where(function ($query) use ($row): void {
                        $query->whereNull('last_check_in_at')
                            ->orWhere('last_check_in_at', '<', $row->new_value);
                    })
                    ->update(['last_check_in_at' => $row->new_value]);

                if ($updated > 0) {
                    $changed[] = $change;
                }
            });

        if (! $dryRun) {
            foreach (array_chunk($changed, 500) as $chunk) {
                Log::info('Backfilled users.last_check_in_at from check-ins.', [
                    'changed' => $chunk,
                ]);
            }

            Log::info('users.last_check_in_at backfill finished.', ['members_changed' => count($changed)]);
        }

        return $changed;
    }

    /**
     * Reopen the old visits a member's sign-out closed as twelve-hour visits.
     *
     * After the 26 September 2026 update, a sign-out also closed every
     * other visit the member had left open, however old, at exactly twelve
     * hours after it began. Several visit-length figures read the two
     * timestamps, so each of those counted as a real twelve-hour visit.
     * Before that they were open, which every average skips, and nothing
     * counts an open visit that old as somebody inside.
     *
     * Only rows carrying that exact mark are touched: a member's successful
     * visit, 720 minutes long, no closing source, signed out exactly twelve
     * hours to the second after it began, and changed since that code went
     * out. A member who really signed themselves out has a time of their own.
     *
     * @return array<int, int> ids of the visits that were reopened
     */
    public function reopenVisitsClosedBySignOutSweep(bool $dryRun = false): array
    {
        if (! Schema::hasTable('check_ins')
            || ! Schema::hasColumn('check_ins', 'duration_minutes')
            || ! Schema::hasColumn('check_ins', 'checkout_source')) {
            return [];
        }

        $capSeconds = CheckIn::PRESENCE_HOURS * 3600;
        $ids = [];

        DB::table('check_ins')
            ->where('status', 'success')
            ->whereNotNull('user_id')
            ->whereNotNull('checked_out_at')
            ->where('duration_minutes', CheckIn::PRESENCE_HOURS * 60)
            ->whereNull('checkout_source')
            ->where('updated_at', '>=', '2026-09-25 00:00:00')
            ->whereRaw('UNIX_TIMESTAMP(checked_out_at) - UNIX_TIMESTAMP(checked_in_at) = ?', [$capSeconds])
            ->orderBy('id')
            ->select('id')
            ->chunk(500, function ($rows) use (&$ids): void {
                foreach ($rows as $row) {
                    $ids[] = (int) $row->id;
                }
            });

        if ($dryRun || $ids === []) {
            return $ids;
        }

        foreach (array_chunk($ids, 500) as $chunk) {
            // The mark is repeated, so a row changed since it was read is
            // left alone. Only these two columns: updated_at keeps its value.
            DB::table('check_ins')
                ->whereIn('id', $chunk)
                ->where('duration_minutes', CheckIn::PRESENCE_HOURS * 60)
                ->whereNull('checkout_source')
                ->update(['checked_out_at' => null, 'duration_minutes' => null]);

            Log::info('Reopened old visits a sign-out had closed as twelve-hour visits.', [
                'check_in_ids' => $chunk,
            ]);
        }

        return $ids;
    }
}
