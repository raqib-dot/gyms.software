<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Put right the last-visit dates that visits from a gym's PC never set.
     *
     * A visit the PC in the gym sent up landed as a plain check_ins row, so
     * neither users.last_check_in_at nor the membership's last_check_in_at
     * moved. Reach's visit segments and the churn score then treated people
     * who trained at that gym as if they never came. OfflineSyncService sets
     * both now; this fixes the visits that arrived before.
     *
     * Only gyms that have a PC registered, since no other gym has such
     * visits. Only moves a date forward to the latest successful sign-in,
     * never back. Running it again changes nothing. Every change is logged.
     */
    public function up(): void
    {
        if (! Schema::hasTable('offline_hubs') || ! Schema::hasTable('check_ins')) {
            return;
        }

        // A repair that fails must not stop the deploy. The rows stay as they
        // were, and the migration can be run again once fixed.
        try {
            $gymIds = DB::table('offline_hubs')->distinct()->pluck('gym_id')->filter()->map(fn ($id) => (int) $id)->all();

            if ($gymIds === []) {
                return;
            }

            foreach (['users' => 'user_id', 'memberships' => 'membership_id'] as $table => $column) {
                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'last_check_in_at')) {
                    continue;
                }

                $this->moveForward($table, $column, $gymIds);
            }
        } catch (\Throwable $e) {
            Log::error('Last-visit backfill for offline hub gyms failed during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<int, int>  $gymIds
     */
    private function moveForward(string $table, string $column, array $gymIds): void
    {
        $changed = [];

        DB::table('check_ins')
            ->join($table, "{$table}.id", '=', "check_ins.{$column}")
            ->whereIn('check_ins.gym_id', $gymIds)
            ->where('check_ins.status', 'success')
            ->whereNotNull("check_ins.{$column}")
            ->whereNotNull('check_ins.checked_in_at')
            ->groupBy("check_ins.{$column}", "{$table}.last_check_in_at")
            ->havingRaw("{$table}.last_check_in_at IS NULL OR MAX(check_ins.checked_in_at) > {$table}.last_check_in_at")
            ->orderBy("check_ins.{$column}")
            ->selectRaw("check_ins.{$column} AS row_id, {$table}.last_check_in_at AS old_value, MAX(check_ins.checked_in_at) AS new_value")
            ->get()
            ->each(function (object $row) use ($table, &$changed): void {
                // The guard repeats the check, so a sign-in landing while this
                // runs is never overwritten with an older date.
                $updated = DB::table($table)
                    ->where('id', (int) $row->row_id)
                    ->where(function ($query) use ($row): void {
                        $query->whereNull('last_check_in_at')
                            ->orWhere('last_check_in_at', '<', $row->new_value);
                    })
                    ->update(['last_check_in_at' => $row->new_value]);

                if ($updated > 0) {
                    $changed[] = [
                        'id' => (int) $row->row_id,
                        'from' => $row->old_value,
                        'to' => $row->new_value,
                    ];
                }
            });

        foreach (array_chunk($changed, 500) as $chunk) {
            Log::info("Backfilled {$table}.last_check_in_at from offline hub check-ins.", [
                'changed' => $chunk,
            ]);
        }

        Log::info("{$table}.last_check_in_at backfill for offline hub gyms finished.", [
            'rows_changed' => count($changed),
        ]);
    }

    /**
     * Nothing to undo: the old values were missing or older, not different.
     */
    public function down(): void
    {
    }
};
