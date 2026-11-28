<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contract and rolling plan collection settings.
 *
 * Plans say what happens when a contract's minimum term is up and how a
 * rolling plan is paid each period. Memberships record whether their last
 * recurring payment failed (so the kiosk can stop the member and the owner
 * can be told), when the member was asked about automatic renewal, and the
 * date the contract term ends (fixed at sign-up so later plan edits do not
 * move it).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('membership_plans')) {
            Schema::table('membership_plans', function (Blueprint $table): void {
                if (! Schema::hasColumn('membership_plans', 'contract_end_behaviour')) {
                    $table->string('contract_end_behaviour', 20)->default('roll_monthly')->after('minimum_contract_months');
                }

                if (! Schema::hasColumn('membership_plans', 'renewal_collection')) {
                    $table->string('renewal_collection', 20)->default('member_choice')->after('contract_end_behaviour');
                }
            });
        }

        if (Schema::hasTable('memberships')) {
            Schema::table('memberships', function (Blueprint $table): void {
                if (! Schema::hasColumn('memberships', 'billing_state')) {
                    $table->string('billing_state', 32)->default('ok')->after('auto_renew');
                }

                if (! Schema::hasColumn('memberships', 'past_due_since')) {
                    $table->timestamp('past_due_since')->nullable()->after('billing_state');
                }

                if (! Schema::hasColumn('memberships', 'last_payment_failure_reason')) {
                    $table->string('last_payment_failure_reason', 250)->nullable()->after('past_due_since');
                }

                if (! Schema::hasColumn('memberships', 'unpaid_reminder_sent_at')) {
                    $table->timestamp('unpaid_reminder_sent_at')->nullable()->after('last_payment_failure_reason');
                }

                if (! Schema::hasColumn('memberships', 'unpaid_reminder_count')) {
                    $table->unsignedInteger('unpaid_reminder_count')->default(0)->after('unpaid_reminder_sent_at');
                }

                if (! Schema::hasColumn('memberships', 'renewal_preference_asked_at')) {
                    $table->timestamp('renewal_preference_asked_at')->nullable()->after('unpaid_reminder_count');
                }

                if (! Schema::hasColumn('memberships', 'renewal_preference_source')) {
                    $table->string('renewal_preference_source', 20)->nullable()->after('renewal_preference_asked_at');
                }

                if (! Schema::hasColumn('memberships', 'contract_ends_at')) {
                    $table->date('contract_ends_at')->nullable()->after('renewal_preference_source');
                }

                if (! Schema::hasColumn('memberships', 'unpaid_door_alert_sent_at')) {
                    $table->timestamp('unpaid_door_alert_sent_at')->nullable()->after('contract_ends_at');
                }
            });

            $this->backfillContractEndDates();

            if (! $this->indexExists('memberships', 'memberships_gym_id_billing_state_index')) {
                Schema::table('memberships', function (Blueprint $table): void {
                    $table->index(['gym_id', 'billing_state'], 'memberships_gym_id_billing_state_index');
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('memberships')) {
            if ($this->indexExists('memberships', 'memberships_gym_id_billing_state_index')) {
                Schema::table('memberships', function (Blueprint $table): void {
                    $table->dropIndex('memberships_gym_id_billing_state_index');
                });
            }

            $columns = array_values(array_filter([
                'billing_state',
                'past_due_since',
                'last_payment_failure_reason',
                'unpaid_reminder_sent_at',
                'unpaid_reminder_count',
                'renewal_preference_asked_at',
                'renewal_preference_source',
                'contract_ends_at',
                'unpaid_door_alert_sent_at',
            ], static fn (string $column): bool => Schema::hasColumn('memberships', $column)));

            if ($columns !== []) {
                Schema::table('memberships', function (Blueprint $table) use ($columns): void {
                    $table->dropColumn($columns);
                });
            }
        }

        if (Schema::hasTable('membership_plans')) {
            $columns = array_values(array_filter([
                'contract_end_behaviour',
                'renewal_collection',
            ], static fn (string $column): bool => Schema::hasColumn('membership_plans', $column)));

            if ($columns !== []) {
                Schema::table('membership_plans', function (Blueprint $table) use ($columns): void {
                    $table->dropColumn($columns);
                });
            }
        }
    }

    /**
     * Contracts signed before this column existed get their end date worked
     * out from the plan's minimum term, so the nightly job can end them.
     */
    private function backfillContractEndDates(): void
    {
        if (! Schema::hasTable('membership_plans') || ! Schema::hasColumn('membership_plans', 'minimum_contract_months')) {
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
