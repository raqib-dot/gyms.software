<?php

namespace App\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class BillingStorageBootstrapper
{
    protected static bool $provisioning = false;

    public function ensureReady(?string $connectionName = null): bool
    {
        $connection = $this->resolveConnectionName($connectionName);

        if ($this->hasRequiredTables($connection)) {
            return true;
        }

        if (static::$provisioning) {
            return false;
        }

        static::$provisioning = true;

        try {
            $this->createMissingTables($connection);
        } catch (\Throwable $e) {
            Log::warning('Billing storage bootstrap failed.', [
                'connection' => $connection,
                'error' => $e->getMessage(),
            ]);
        } finally {
            static::$provisioning = false;
        }

        return $this->hasRequiredTables($connection);
    }

    public function hasRequiredTables(string $connectionName): bool
    {
        try {
            return Schema::connection($connectionName)->hasTable('gym_payment_connections')
                && Schema::connection($connectionName)->hasTable('member_billing_profiles')
                && Schema::connection($connectionName)->hasTable('billing_intents')
                && Schema::connection($connectionName)->hasTable('gym_package_addons');
        } catch (\Throwable) {
            return false;
        }
    }

    protected function resolveConnectionName(?string $preferredConnection = null): string
    {
        $configuredConnections = (array) config('database.connections', []);
        $candidates = [];

        $preferredConnection = is_string($preferredConnection) ? trim($preferredConnection) : '';
        if ($preferredConnection !== '' && array_key_exists($preferredConnection, $configuredConnections)) {
            $candidates[] = $preferredConnection;
        }

        $defaultConnection = trim((string) config('database.default', ''));
        if ($defaultConnection !== '' && array_key_exists($defaultConnection, $configuredConnections)) {
            $candidates[] = $defaultConnection;
        }

        if (array_key_exists('mysql', $configuredConnections)) {
            $candidates[] = 'mysql';
        }

        $tenantConnection = trim((string) config('tenancy.tenant_connection', 'tenant'));
        if ($tenantConnection !== '' && array_key_exists($tenantConnection, $configuredConnections)) {
            $candidates[] = $tenantConnection;
        }

        $candidates = array_values(array_unique($candidates));

        return $candidates[0] ?? (array_key_first($configuredConnections) ?? 'mysql');
    }

    protected function createMissingTables(string $connectionName): void
    {
        if (!Schema::connection($connectionName)->hasTable('migrations')) {
            return;
        }

        $migrationBatch = $this->nextMigrationBatchNumber($connectionName);

        if (!Schema::connection($connectionName)->hasTable('gym_payment_connections')) {
            Schema::connection($connectionName)->create('gym_payment_connections', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->unsignedBigInteger('gym_id');
                $table->string('provider');
                $table->string('connection_type', 32)->default('oauth');
                $table->string('environment')->default('sandbox');
                $table->string('status')->default('disconnected');
                $table->string('provider_account_id')->nullable();
                $table->string('provider_organisation_id')->nullable();
                $table->string('provider_creditor_id')->nullable();
                $table->text('access_token')->nullable();
                $table->text('refresh_token')->nullable();
                $table->timestamp('token_expires_at')->nullable();
                $table->timestamp('connected_at')->nullable();
                $table->timestamp('last_verified_at')->nullable();
                $table->timestamp('last_sync_at')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->unique(['gym_id', 'provider']);
                $table->index(['provider', 'status']);
                $table->index('gym_id');
            });

            $this->recordMigration(
                $connectionName,
                '2026_03_11_170000_create_gym_payment_connections_table',
                $migrationBatch
            );

            $this->recordMigration(
                $connectionName,
                '2026_09_06_150000_record_how_a_gym_stripe_account_was_connected',
                $migrationBatch
            );
        }

        // A node that bootstrapped this table before Stripe accounts could be
        // platform-created is missing the column that tells the two kinds
        // apart, and every write of a platform-created account would fail on
        // it. Tests that drop the table and let the bootstrapper rebuild it
        // land here too.
        if (
            Schema::connection($connectionName)->hasTable('gym_payment_connections')
            && !Schema::connection($connectionName)->hasColumn('gym_payment_connections', 'connection_type')
        ) {
            Schema::connection($connectionName)->table('gym_payment_connections', function (Blueprint $table): void {
                $table->string('connection_type', 32)->default('oauth')->after('provider');
            });

            $this->recordMigration(
                $connectionName,
                '2026_09_06_150000_record_how_a_gym_stripe_account_was_connected',
                $migrationBatch
            );
        }

        if (!Schema::connection($connectionName)->hasTable('gym_package_addons')) {
            Schema::connection($connectionName)->create('gym_package_addons', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_id');
                $table->string('key', 80);
                $table->string('status', 40)->default('inactive');
                $table->unsignedInteger('quantity')->default(1);
                $table->unsignedInteger('unit_amount_pence')->default(0);
                $table->char('currency', 3)->default('GBP');
                $table->string('stripe_price_id')->nullable();
                $table->string('stripe_subscription_item_id')->nullable();
                $table->text('last_error')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('activated_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->timestamps();

                $table->index('gym_id');
                $table->unique(['gym_id', 'key']);
            });

            $this->recordMigration(
                $connectionName,
                '2026_05_08_000000_create_gym_package_addons_table',
                $migrationBatch
            );
        }

        if (!Schema::connection($connectionName)->hasTable('member_billing_profiles')) {
            Schema::connection($connectionName)->create('member_billing_profiles', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->unsignedBigInteger('gym_id');
                $table->unsignedBigInteger('user_id');
                $table->string('provider');
                $table->string('payment_mode')->default('direct_debit');
                $table->string('provider_customer_id')->nullable();
                $table->string('provider_mandate_id')->nullable();
                $table->string('provider_subscription_id')->nullable();
                $table->string('mandate_status')->nullable();
                $table->string('subscription_status')->nullable();
                $table->date('next_billing_date')->nullable();
                $table->timestamp('last_successful_payment_at')->nullable();
                $table->timestamp('last_failed_payment_at')->nullable();
                $table->boolean('action_required')->default(false);
                $table->text('action_reason')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->unique(['gym_id', 'user_id', 'provider']);
                $table->index(['gym_id', 'provider']);
                $table->index(['provider', 'mandate_status']);
                $table->index(['provider', 'subscription_status']);
            });

            $this->recordMigration(
                $connectionName,
                '2026_03_11_171000_create_member_billing_profiles_table',
                $migrationBatch
            );
        }

        if (!Schema::connection($connectionName)->hasTable('billing_intents')) {
            Schema::connection($connectionName)->create('billing_intents', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->unsignedBigInteger('gym_id');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->unsignedBigInteger('membership_id')->nullable();
                $table->unsignedBigInteger('membership_plan_id')->nullable();
                $table->string('provider');
                $table->string('flow_type');
                $table->string('status')->default('pending');
                $table->decimal('amount', 10, 2)->default(0);
                $table->string('currency', 3)->default('GBP');
                $table->string('provider_billing_request_id')->nullable();
                $table->string('provider_flow_id')->nullable();
                $table->string('return_host')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamp('failed_at')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['gym_id', 'provider', 'status']);
                $table->index(['provider', 'flow_type']);
                $table->index('membership_id');
                $table->index('membership_plan_id');
            });

            $this->recordMigration(
                $connectionName,
                '2026_03_11_172000_create_billing_intents_table',
                $migrationBatch
            );
        }
    }

    protected function nextMigrationBatchNumber(string $connectionName): int
    {
        $maxBatch = DB::connection($connectionName)
            ->table('migrations')
            ->max('batch');

        return ((int) $maxBatch) + 1;
    }

    protected function recordMigration(string $connectionName, string $migration, int $batch): void
    {
        $exists = DB::connection($connectionName)
            ->table('migrations')
            ->where('migration', $migration)
            ->exists();

        if ($exists) {
            return;
        }

        DB::connection($connectionName)
            ->table('migrations')
            ->insert([
                'migration' => $migration,
                'batch' => $batch,
            ]);
    }
}
