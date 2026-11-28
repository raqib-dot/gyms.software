<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Take removed staff off the upcoming classes they were down to teach.
     *
     * Removing a coach only soft-deleted their account, so upcoming sessions
     * kept their id as trainer (or substitute) and class types kept them as
     * the default instructor. Members and the website showed no coach, and
     * the staff page counted those classes as covered. Removing staff now
     * clears them; this clears the ones left by earlier removals.
     *
     * Only sessions still to come. Past sessions keep the name as a record of
     * who taught them. Users live on the central database, so a gym on its own
     * database (multi_db) is not covered here. Running it twice changes
     * nothing: a cleared session is not picked up again.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way.
        try {
            if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'deleted_at')) {
                return;
            }

            $removedStaff = fn ($query) => $query->select('id')->from('users')->whereNotNull('deleted_at');
            $now = now();
            $sessions = 0;
            $classTypes = 0;

            if (Schema::hasTable('class_schedules')) {
                $sessions += DB::table('class_schedules')
                    ->where('starts_at', '>', $now)
                    ->whereIn('trainer_id', $removedStaff)
                    ->update(['trainer_id' => null, 'updated_at' => $now]);

                if (Schema::hasColumn('class_schedules', 'substitute_trainer_id')) {
                    $substitute = ['substitute_trainer_id' => null, 'updated_at' => $now];
                    if (Schema::hasColumn('class_schedules', 'is_substitute')) {
                        $substitute['is_substitute'] = false;
                    }

                    $sessions += DB::table('class_schedules')
                        ->where('starts_at', '>', $now)
                        ->whereIn('substitute_trainer_id', $removedStaff)
                        ->update($substitute);
                }
            }

            if (Schema::hasTable('gym_classes') && Schema::hasColumn('gym_classes', 'default_trainer_id')) {
                $classTypes = DB::table('gym_classes')
                    ->whereIn('default_trainer_id', $removedStaff)
                    ->update(['default_trainer_id' => null, 'updated_at' => $now]);
            }

            if ($sessions > 0 || $classTypes > 0) {
                Log::info('Took removed staff off upcoming classes.', [
                    'sessions' => $sessions,
                    'class_types' => $classTypes,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Could not take removed staff off upcoming classes during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: those people were removed and cannot teach.
     */
    public function down(): void
    {
    }
};
