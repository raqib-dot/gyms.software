<?php

use App\Services\StalePhoneVerificationRepair;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Members could change their phone number in the member portal, the
     * staff API or profile settings and keep "phone verified". While sending
     * needed a number saved as +447700900123, a new number typed with spaces
     * or without a country code could not be texted anyway. Sending now reads
     * those numbers in the gym's country, so the first text after this deploy
     * would charge the gym for a number nobody checked. This clears those
     * marks; the rules are in StalePhoneVerificationRepair. Staff send a new
     * code to members who need one.
     *
     * Users live on this database only (a gym's own database has none), so
     * there is no copy in database/migrations/tenant. Running it again
     * changes nothing.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way.
        try {
            if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'phone_verified_at')) {
                return;
            }

            $result = (new StalePhoneVerificationRepair)->repair();

            $cleared = $result['not_e164'] + $result['code_sent_elsewhere'];
            if ($cleared > 0) {
                Log::info('Cleared phone verification on numbers changed after they were checked.', $result);
            }
        } catch (\Throwable $e) {
            Log::error('Clearing phone verification on changed numbers failed during migrate. It will not retry by itself.', [
                'database' => DB::connection()->getDatabaseName(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the cleared marks were for numbers nobody checked.
     */
    public function down(): void
    {
    }
};
