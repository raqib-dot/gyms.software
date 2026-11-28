<?php

use App\Support\Billing\MembershipPlanCurrencySync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Plans made on the Plans page or through the API were always saved in
     * GBP, and changing the gym's currency in Settings left existing plans
     * where they were. The owner sees plan prices in the gym's currency, but
     * members are charged in the plan's, so a euro gym charged its members in
     * pounds.
     *
     * This puts each plan on its gym's currency, but only where nobody is
     * paying on it in the old currency yet. A gym with members renewing on
     * those plans, recent payments in that currency or live Direct Debit
     * mandates keeps them as they are: moving them would send a GBP mandate a
     * euro charge, which GoCardless refuses, and charge saved cards in a
     * currency the members never agreed to. Those plans are logged as needing
     * manual review. See MembershipPlanCurrencySync.
     *
     * Only rows that disagree are written, each one is logged, and running it
     * again does nothing. A gym with no usable currency code is skipped.
     * Gyms on their own database are repaired by the copy of this migration
     * in database/migrations/tenant.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy. The migration is
        // still recorded as run, so it will not try again by itself; plans
        // left behind follow the gym the next time its currency changes.
        try {
            if (! Schema::hasTable('gyms') || ! Schema::hasTable('membership_plans')
                || ! Schema::hasColumn('gyms', 'currency') || ! Schema::hasColumn('membership_plans', 'currency')) {
                return;
            }

            DB::table('gyms')
                ->select(['id', 'currency'])
                ->orderBy('id')
                ->chunkById(200, function ($gyms): void {
                    foreach ($gyms as $gym) {
                        MembershipPlanCurrencySync::align((int) $gym->id, $gym->currency, null, 'repair_migration');
                    }
                });
        } catch (\Throwable $e) {
            Log::error('Moving membership plans onto the gym currency failed during migrate.', [
                'connection' => DB::getDefaultConnection(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the old values were wrong.
     */
    public function down(): void
    {
    }
};
