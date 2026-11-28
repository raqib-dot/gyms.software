<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * On the PC in a gym: remove the staff till PIN hashes it was sent.
     *
     * The server used to send every owner's and manager's till PIN hash to
     * the gym's PC with the rest of the user row. A till PIN is 4 to 6
     * digits, so a hash of one can be cracked in minutes by anyone who can
     * read that database, and then used at the till to approve refunds and
     * discounts. The server no longer sends them, but a pulled row only
     * changes the columns that arrive, so the ones already on the PC stay
     * until they are cleared here. The PC never checks till PINs, so nothing
     * stops working.
     *
     * Does nothing on the gym's server, where these are the real PINs.
     * Running it again changes nothing.
     */
    public function up(): void
    {
        if (config('offline.role') !== 'hub') {
            return;
        }

        // A repair that fails must not stop the PC updating.
        try {
            if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'till_pin_hash')) {
                return;
            }

            $cleared = DB::table('users')
                ->whereNotNull('till_pin_hash')
                ->update(['till_pin_hash' => null]);

            if ($cleared > 0) {
                Log::info('Offline hub removed the staff till PIN hashes it had been sent.', [
                    'users' => $cleared,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Could not clear till PIN hashes on the offline hub during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function down(): void
    {
        // Nothing to put back: the hashes belong on the server only.
    }
};
