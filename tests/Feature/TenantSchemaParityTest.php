<?php

namespace Tests\Feature;

use App\Models\GymReportExport;
use App\Models\GymReportSchedule;
use App\Models\OfflineHub;
use App\Models\OfflineHubEvent;
use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * A gym on its own database (TENANCY_MODE=multi_db) is built from
 * database/migrations/tenant alone. That directory fell behind the shared
 * schema: payments had no payment_provider, memberships no billing_state, and
 * the first payment recorded for such a gym failed with "Unknown column".
 *
 * These tests build a gym database the way tenant:provision does and compare
 * it with the shared schema, so a column added to one and not the other fails
 * here instead of at a gym.
 */
class TenantSchemaParityTest extends TestCase
{
    use RefreshDatabase;

    private const CONNECTION = 'tenant_parity_test';

    /** @var array<string, list<string>>|null table => columns, in a freshly provisioned gym database */
    private static ?array $tenantColumns = null;

    #[Test]
    public function a_gyms_own_database_has_every_column_the_shared_schema_has_on_the_same_table(): void
    {
        $tenant = $this->tenantColumns();
        $shared = $this->columnsOf(DB::connection(), (string) DB::connection()->getDatabaseName());

        $missing = [];
        foreach ($tenant as $table => $columns) {
            if ($table === 'migrations' || ! isset($shared[$table])) {
                continue;
            }

            $absent = array_values(array_diff($shared[$table], $columns));
            if ($absent !== []) {
                $missing[$table] = $absent;
            }
        }

        $this->assertSame(
            [],
            $missing,
            'Columns in the shared schema that database/migrations/tenant does not create. Add a tenant migration for them.'
        );
    }

    #[Test]
    public function every_model_kept_in_a_gyms_own_database_has_its_table_there(): void
    {
        $tenant = $this->tenantColumns();

        $missing = [];
        foreach ($this->gymModels() as $class => $model) {
            if ($this->routesToGymDatabase($model) && ! isset($tenant[$model->getTable()])) {
                $missing[$class] = $model->getTable();
            }
        }

        $this->assertSame(
            [],
            $missing,
            'Models sent to the gym database whose table database/migrations/tenant does not create. '
            .'Add a tenant migration, or keep the model on the node database with usesTenantConnection().'
        );
    }

    /**
     * Hubs sign in by uuid before any gym is known, and the report scheduler
     * reads every gym's schedules in one query: both have to find their rows
     * without a gym database selected.
     */
    #[Test]
    public function offline_hubs_and_report_schedules_stay_on_the_node_database(): void
    {
        foreach ([OfflineHub::class, OfflineHubEvent::class, GymReportSchedule::class, GymReportExport::class] as $class) {
            $this->assertFalse(
                $this->routesToGymDatabase(new $class),
                $class.' must read and write the node database.'
            );
        }
    }

    private function routesToGymDatabase(Model $model): bool
    {
        app()->instance('tenant_connection_name', self::CONNECTION);

        try {
            return $model->getConnectionName() === self::CONNECTION;
        } finally {
            app()->forgetInstance('tenant_connection_name');
        }
    }

    /**
     * @return array<class-string<Model>, Model> every model that uses BelongsToGym
     */
    private function gymModels(): array
    {
        $models = [];

        foreach (Finder::create()->files()->in(app_path('Models'))->name('*.php') as $file) {
            $class = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], str_replace('\\', '/', $file->getRelativePathname()));

            if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }

            if ((new \ReflectionClass($class))->isAbstract() || ! in_array(BelongsToGym::class, class_uses_recursive($class), true)) {
                continue;
            }

            $models[$class] = new $class;
        }

        ksort($models);

        return $models;
    }

    /**
     * Provision a scratch gym database from database/migrations/tenant, read
     * its tables and columns, and drop it again. Done once for the class.
     *
     * @return array<string, list<string>>
     */
    private function tenantColumns(): array
    {
        if (self::$tenantColumns !== null) {
            return self::$tenantColumns;
        }

        $central = config('database.connections.mysql');
        $database = substr((string) $central['database'], 0, 40).'_tenant_parity';
        $server = new \PDO(
            sprintf('mysql:host=%s;port=%s', $central['host'], $central['port']),
            (string) $central['username'],
            (string) $central['password'],
        );
        $server->exec("DROP DATABASE IF EXISTS `{$database}`");
        $server->exec("CREATE DATABASE `{$database}`");
        config(['database.connections.'.self::CONNECTION => array_merge($central, ['database' => $database])]);

        try {
            $exit = Artisan::call('migrate', [
                '--database' => self::CONNECTION,
                '--path' => 'database/migrations/tenant',
                '--force' => true,
            ]);
            $this->assertSame(0, $exit, Artisan::output());

            return self::$tenantColumns = $this->columnsOf(DB::connection(self::CONNECTION), $database);
        } finally {
            DB::purge(self::CONNECTION);
            $server->exec("DROP DATABASE IF EXISTS `{$database}`");
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private function columnsOf(\Illuminate\Database\Connection $connection, string $database): array
    {
        $rows = $connection->select(
            'SELECT TABLE_NAME AS table_name_value, COLUMN_NAME AS column_name_value '
            .'FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION',
            [$database]
        );

        $columns = [];
        foreach ($rows as $row) {
            $columns[(string) $row->table_name_value][] = (string) $row->column_name_value;
        }

        return $columns;
    }
}
