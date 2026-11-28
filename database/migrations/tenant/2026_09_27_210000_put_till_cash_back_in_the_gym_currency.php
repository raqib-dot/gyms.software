<?php

use App\Support\Billing\TillCashCurrencyRepair;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The same repair as database/migrations/2026_09_27_210000, for a gym on
     * its own database: its payments live in this schema, but the gyms
     * table does not, so each gym's currency is read from the node's own
     * database.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way through the
        // tenant databases.
        try {
            $tenantConnection = DB::getDefaultConnection();
            $central = $this->connectionWithGyms($tenantConnection);
            if ($central === null) {
                Log::warning('Could not find the gyms table while putting tenant till cash back in the gym currency.', [
                    'connection' => $tenantConnection,
                    'database' => DB::connection()->getDatabaseName(),
                ]);

                return;
            }

            TillCashCurrencyRepair::run($tenantConnection, $central);
        } catch (\Throwable $e) {
            Log::error('Could not put tenant till cash back in the gym currency during migrate.', [
                'connection' => DB::getDefaultConnection(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The connection holding the gyms table: this one when it has it,
     * otherwise the node's own database.
     */
    private function connectionWithGyms(string $tenantConnection): ?string
    {
        $candidates = array_values(array_unique(array_filter([
            $tenantConnection,
            ...array_keys(DB::getConnections()),
            'mysql',
            'mariadb',
        ], fn ($name): bool => is_string($name) && $name !== '')));

        foreach ($candidates as $name) {
            if (! is_array(config("database.connections.{$name}"))) {
                continue;
            }

            try {
                $schema = Schema::connection($name);
                if ($schema->hasTable('gyms') && $schema->hasColumn('gyms', 'currency')) {
                    return $name;
                }
            } catch (\Throwable) {
                // Not reachable from here; try the next one.
            }
        }

        return null;
    }

    /**
     * Nothing to undo: the old label was wrong.
     */
    public function down(): void
    {
    }
};
