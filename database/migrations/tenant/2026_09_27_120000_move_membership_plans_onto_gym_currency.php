<?php

use App\Support\Billing\MembershipPlanCurrencySync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The same repair as database/migrations/2026_09_27_120000, for a gym on
     * its own database: tenant:migrate runs this against the gym's schema,
     * where its plans, memberships and payments live. The gyms table is not
     * in that schema, so each gym's currency is read from the node's own
     * database. Plans that members still pay on in their old currency are
     * left alone and logged for manual review, as there.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way through the
        // tenant databases.
        try {
            if (! Schema::hasTable('membership_plans') || ! Schema::hasColumn('membership_plans', 'currency')) {
                return;
            }

            $tenantConnection = DB::getDefaultConnection();

            $gymIds = DB::table('membership_plans')
                ->distinct()
                ->pluck('gym_id')
                ->map(fn ($id): int => (int) $id)
                ->filter(fn (int $id): bool => $id > 0)
                ->values()
                ->all();

            if ($gymIds === []) {
                return;
            }

            $central = $this->connectionWithGyms($tenantConnection);
            if ($central === null) {
                Log::warning('Could not find the gyms table while moving tenant membership plans onto the gym currency. They move the next time the gym\'s currency changes.', [
                    'connection' => $tenantConnection,
                    'database' => DB::connection()->getDatabaseName(),
                    'gym_ids' => $gymIds,
                ]);

                return;
            }

            $currencies = DB::connection($central)
                ->table('gyms')
                ->whereIn('id', $gymIds)
                ->pluck('currency', 'id');

            foreach ($currencies as $gymId => $currency) {
                MembershipPlanCurrencySync::align((int) $gymId, $currency, $tenantConnection, 'repair_migration_tenant');
            }
        } catch (\Throwable $e) {
            Log::error('Moving tenant membership plans onto the gym currency failed during migrate.', [
                'connection' => DB::getDefaultConnection(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The connection holding the gyms table: this one when it has it (a node
     * that keeps every gym in one database), otherwise the node's own
     * database, which tenant:migrate has already opened to list the gyms.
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
     * Nothing to undo: the old values were wrong.
     */
    public function down(): void
    {
    }
};
