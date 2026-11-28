<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Bring a gym's own database up to the shared schema.
 *
 * Tenant databases are migrated from this directory alone, and it had fallen
 * behind: payments had no payment_provider, memberships no billing_state, and
 * so on down the list below. The code writes those columns on every payment
 * and every billing change, so a gym on its own database failed with
 * "Unknown column" the first time it took money.
 *
 * Each column is the same as in the shared schema and is added only where it
 * is missing. They go on the end of the table rather than in the shared
 * schema's position, so MySQL can add them in place instead of rebuilding a
 * large table. Foreign keys to users are left out, as everywhere in a gym's
 * database: the users table is not in it.
 *
 * tests/Feature/TenantSchemaParityTest.php compares the two schemas, so the
 * next column added to one and not the other fails there.
 */
return new class extends Migration
{
    private const UUID_TABLES = ['webcam_captures', 'pass_usages', 'turnstile_events'];

    public function up(): void
    {
        foreach ($this->columns() as $table => $columns) {
            $added = $this->addMissing($table, $columns);

            if ($table === 'memberships' && in_array('contract_ends_at', $added, true)) {
                $this->backfillContractEndDates();
            }
        }

        if (Schema::hasTable('memberships')
            && Schema::hasColumn('memberships', 'billing_state')
            && ! $this->indexExists('memberships', 'memberships_gym_id_billing_state_index')) {
            Schema::table('memberships', function (Blueprint $table): void {
                $table->index(['gym_id', 'billing_state'], 'memberships_gym_id_billing_state_index');
            });
        }

        foreach (self::UUID_TABLES as $table) {
            $this->addUuid($table);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('memberships') && $this->indexExists('memberships', 'memberships_gym_id_billing_state_index')) {
            Schema::table('memberships', function (Blueprint $table): void {
                $table->dropIndex('memberships_gym_id_billing_state_index');
            });
        }

        $tables = $this->columns();
        foreach (self::UUID_TABLES as $table) {
            $tables[$table]['uuid'] = null;
        }

        // Single-column indexes go with their column.
        foreach ($tables as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $present = array_values(array_filter(
                array_keys($columns),
                static fn (string $column): bool => Schema::hasColumn($table, $column)
            ));

            if ($present !== []) {
                Schema::table($table, function (Blueprint $blueprint) use ($present): void {
                    $blueprint->dropColumn($present);
                });
            }
        }
    }

    /**
     * What the shared schema has and a gym's database did not, by table.
     *
     * @return array<string, array<string, \Closure(Blueprint): mixed>>
     */
    private function columns(): array
    {
        return [
            'payments' => [
                'payment_provider' => fn (Blueprint $t) => $t->string('payment_provider')->nullable(),
                'idempotency_key' => fn (Blueprint $t) => $t->uuid('idempotency_key')->nullable()->unique(),
                'provider_payment_id' => fn (Blueprint $t) => $t->string('provider_payment_id')->nullable(),
                'provider_customer_id' => fn (Blueprint $t) => $t->string('provider_customer_id')->nullable(),
                'provider_mandate_id' => fn (Blueprint $t) => $t->string('provider_mandate_id')->nullable(),
                'scheduled_date' => fn (Blueprint $t) => $t->date('scheduled_date')->nullable(),
                'processed_at' => fn (Blueprint $t) => $t->timestamp('processed_at')->nullable(),
                'refunded_at' => fn (Blueprint $t) => $t->timestamp('refunded_at')->nullable(),
                'refund_amount' => fn (Blueprint $t) => $t->decimal('refund_amount', 10, 2)->nullable()->default(0),
                'refund_reason' => fn (Blueprint $t) => $t->string('refund_reason')->nullable(),
                'retry_count' => fn (Blueprint $t) => $t->unsignedInteger('retry_count')->default(0),
                'next_retry_at' => fn (Blueprint $t) => $t->timestamp('next_retry_at')->nullable(),
                'is_recurring' => fn (Blueprint $t) => $t->boolean('is_recurring')->default(false),
                'billing_period_start' => fn (Blueprint $t) => $t->dateTime('billing_period_start', 6)->nullable(),
                'billing_period_end' => fn (Blueprint $t) => $t->dateTime('billing_period_end', 6)->nullable(),
            ],
            'membership_plans' => [
                'contract_end_behaviour' => fn (Blueprint $t) => $t->string('contract_end_behaviour', 20)->default('roll_monthly'),
                'renewal_collection' => fn (Blueprint $t) => $t->string('renewal_collection', 20)->default('member_choice'),
            ],
            'memberships' => [
                'billing_state' => fn (Blueprint $t) => $t->string('billing_state', 32)->default('ok'),
                'past_due_since' => fn (Blueprint $t) => $t->timestamp('past_due_since')->nullable(),
                'last_payment_failure_reason' => fn (Blueprint $t) => $t->string('last_payment_failure_reason', 250)->nullable(),
                'unpaid_reminder_sent_at' => fn (Blueprint $t) => $t->timestamp('unpaid_reminder_sent_at')->nullable(),
                'unpaid_reminder_count' => fn (Blueprint $t) => $t->unsignedInteger('unpaid_reminder_count')->default(0),
                'renewal_preference_asked_at' => fn (Blueprint $t) => $t->timestamp('renewal_preference_asked_at')->nullable(),
                'renewal_preference_source' => fn (Blueprint $t) => $t->string('renewal_preference_source', 20)->nullable(),
                'contract_ends_at' => fn (Blueprint $t) => $t->date('contract_ends_at')->nullable(),
                'unpaid_door_alert_sent_at' => fn (Blueprint $t) => $t->timestamp('unpaid_door_alert_sent_at')->nullable(),
            ],
            'class_schedules' => [
                'checkin_opens_minutes' => fn (Blueprint $t) => $t->unsignedSmallInteger('checkin_opens_minutes')->nullable(),
                'booking_closes_minutes' => fn (Blueprint $t) => $t->unsignedSmallInteger('booking_closes_minutes')->nullable(),
                'allows_waitlist' => fn (Blueprint $t) => $t->boolean('allows_waitlist')->nullable(),
            ],
            'check_ins' => [
                'desk_hold_state' => fn (Blueprint $t) => $t->string('desk_hold_state', 20)->nullable(),
                'desk_hold_note' => fn (Blueprint $t) => $t->string('desk_hold_note', 500)->nullable(),
            ],
            'gym_classes' => [
                'default_trainer_id' => fn (Blueprint $t) => $t->unsignedBigInteger('default_trainer_id')->nullable()->index(),
                'location' => fn (Blueprint $t) => $t->string('location', 100)->nullable(),
                'tags' => fn (Blueprint $t) => $t->json('tags')->nullable(),
            ],
            'reach_conversations' => [
                'customer_id' => fn (Blueprint $t) => $t->unsignedBigInteger('customer_id')->nullable()->index(),
                'folder' => fn (Blueprint $t) => $t->string('folder', 40)->default('inbox')->index(),
                'deleted_from_folder' => fn (Blueprint $t) => $t->string('deleted_from_folder', 80)->nullable(),
                'status' => fn (Blueprint $t) => $t->string('status', 32)->default('open')->index(),
                'priority' => fn (Blueprint $t) => $t->string('priority', 24)->default('medium')->index(),
                'category' => fn (Blueprint $t) => $t->string('category')->nullable(),
                'assigned_to' => fn (Blueprint $t) => $t->unsignedBigInteger('assigned_to')->nullable()->index(),
                'is_read' => fn (Blueprint $t) => $t->boolean('is_read')->default(false)->index(),
                'is_starred' => fn (Blueprint $t) => $t->boolean('is_starred')->default(false)->index(),
                'is_snoozed' => fn (Blueprint $t) => $t->boolean('is_snoozed')->default(false)->index(),
                'snoozed_until' => fn (Blueprint $t) => $t->timestamp('snoozed_until')->nullable(),
                'sla_due_at' => fn (Blueprint $t) => $t->timestamp('sla_due_at')->nullable(),
                'first_response_at' => fn (Blueprint $t) => $t->timestamp('first_response_at')->nullable(),
                'deleted_at' => fn (Blueprint $t) => $t->softDeletes(),
            ],
            'reach_email_campaigns' => [
                'source_template_id' => fn (Blueprint $t) => $t->unsignedBigInteger('source_template_id')->nullable()->index(),
            ],
            'reach_email_templates' => [
                'updated_by_user_id' => fn (Blueprint $t) => $t->unsignedBigInteger('updated_by_user_id')->nullable()->index(),
            ],
            'turnstile_events' => [
                'deleted_at' => fn (Blueprint $t) => $t->softDeletes(),
            ],
        ];
    }

    /**
     * @param  array<string, \Closure(Blueprint): mixed>  $columns
     * @return list<string> the columns that were added
     */
    private function addMissing(string $table, array $columns): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }

        $missing = array_filter(
            $columns,
            static fn (string $column): bool => ! Schema::hasColumn($table, $column),
            ARRAY_FILTER_USE_KEY
        );

        if ($missing === []) {
            return [];
        }

        // One ALTER for the table's columns.
        Schema::table($table, function (Blueprint $blueprint) use ($missing): void {
            foreach ($missing as $add) {
                $add($blueprint);
            }
        });

        return array_keys($missing);
    }

    /**
     * The uuid a row is known by on a gym's PC and on its cloud node alike.
     * Rows already there get one each, then the unique index goes on.
     */
    private function addUuid(string $table): void
    {
        if (! Schema::hasTable($table) || Schema::hasColumn($table, 'uuid')) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->uuid('uuid')->nullable();
        });

        $connection = Schema::getConnection();
        $connection->table($table)
            ->select('id')
            ->whereNull('uuid')
            ->chunkById(1000, function ($rows) use ($connection, $table): void {
                foreach ($rows as $row) {
                    $connection->table($table)
                        ->where('id', $row->id)
                        ->update(['uuid' => (string) Str::uuid()]);
                }
            });

        Schema::table($table, function (Blueprint $blueprint) use ($table): void {
            $blueprint->unique('uuid', $table.'_uuid_unq');
        });
    }

    /**
     * Contracts signed before the column existed get their end date worked
     * out from the plan's minimum term, so the nightly job can end them.
     */
    private function backfillContractEndDates(): void
    {
        if (! Schema::hasTable('membership_plans')
            || ! Schema::hasColumn('membership_plans', 'minimum_contract_months')
            || ! Schema::hasColumn('membership_plans', 'commitment_type')) {
            return;
        }

        $connection = Schema::getConnection();
        if ($connection->getDriverName() !== 'mysql') {
            return;
        }

        $connection->statement(<<<'SQL'
            UPDATE memberships m
            INNER JOIN membership_plans p ON p.id = m.membership_plan_id
            SET m.contract_ends_at = DATE_ADD(m.start_date, INTERVAL COALESCE(NULLIF(p.minimum_contract_months, 0), 12) MONTH)
            WHERE m.contract_ends_at IS NULL
              AND m.start_date IS NOT NULL
              AND p.commitment_type = 'contract'
        SQL);
    }

    private function indexExists(string $table, string $index): bool
    {
        try {
            $indexes = Schema::getIndexes($table);
        } catch (\Throwable) {
            return false;
        }

        foreach ($indexes as $definition) {
            if (strcasecmp((string) ($definition['name'] ?? ''), $index) === 0) {
                return true;
            }
        }

        return false;
    }
};
