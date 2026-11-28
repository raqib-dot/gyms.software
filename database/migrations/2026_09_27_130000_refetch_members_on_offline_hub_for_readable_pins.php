<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * On the PC in a gym: fetch every member again, so their PINs work.
     *
     * Until now the server sent each member's PIN still encrypted with its
     * own key, which the PC does not have, so no PIN typed at a kiosk on the
     * PC ever matched. PINs now travel in a form the PC can read, but only on
     * rows the server sends again. Moving the members cursor back to the
     * start makes the next pull send them all. Landing a member who is
     * already here is an update, so nothing is doubled.
     *
     * Does nothing on the gym's server, which has no cursors of its own.
     * Running it again only costs one more full fetch of members.
     */
    public function up(): void
    {
        if (config('offline.role') !== 'hub' || ! Schema::hasTable('offline_cursors')) {
            return;
        }

        // A repair that fails must not stop the PC updating. The PINs stay
        // as they were until a member's row next changes on the server.
        try {
            $restarted = DB::table('offline_cursors')
                ->where('table_name', 'users')
                ->update(['since_at' => null, 'since_id' => 0]);

            if ($restarted > 0) {
                Log::info('Offline hub will fetch every member again so their PINs can be read here.', [
                    'cursors' => $restarted,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Could not reset the offline hub members cursor during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: the next pull simply fetched more rows.
    }
};
