<?php

use App\Support\Billing\TillCashCurrencyRepair;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Cash taken with Payments > "Take a payment at the till" was saved as
     * GBP whatever the gym's currency. See TillCashCurrencyRepair for which
     * rows change and which are left for review. The copy in
     * database/migrations/tenant does the same for gyms on their own
     * database.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy: the rows stay as
        // they were.
        try {
            $connection = DB::getDefaultConnection();
            TillCashCurrencyRepair::run($connection, $connection);
        } catch (\Throwable $e) {
            Log::error('Could not put till cash back in the gym currency during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the old label was wrong.
     */
    public function down(): void
    {
    }
};
