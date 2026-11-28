<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // NOTE: The `memberships` table exists already, but on some databases it was created
        // before newer columns were added to the original create_memberships migration.
        // Since that migration is already marked as "Ran", we add the missing columns here.

        if (!Schema::hasColumn('memberships', 'billing_day')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->unsignedTinyInteger('billing_day')->nullable();
            });
        }

        if (!Schema::hasColumn('memberships', 'price_at_signup')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->decimal('price_at_signup', 10, 2)->nullable();
            });
        }

        if (!Schema::hasColumn('memberships', 'auto_renew')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->boolean('auto_renew')->default(true);
            });
        }

        if (!Schema::hasColumn('memberships', 'renewal_count')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->integer('renewal_count')->default(0);
            });
        }

        if (!Schema::hasColumn('memberships', 'last_billing_date')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->date('last_billing_date')->nullable();
            });
        }

        if (!Schema::hasColumn('memberships', 'last_payment_date')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->timestamp('last_payment_date')->nullable();
            });
        }

        if (!Schema::hasColumn('memberships', 'mandate_setup_url')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->string('mandate_setup_url')->nullable();
            });
        }

        if (!Schema::hasColumn('memberships', 'mandate_setup_id')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->string('mandate_setup_id')->nullable();
            });
        }

        if (!Schema::hasColumn('memberships', 'cancellation_requested_at')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->timestamp('cancellation_requested_at')->nullable();
            });
        }

        if (!Schema::hasColumn('memberships', 'previous_plan_id')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->foreignId('previous_plan_id')->nullable()
                    ->constrained('membership_plans')
                    ->nullOnDelete();
            });
        }

        if (!Schema::hasColumn('memberships', 'pending_plan_id')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->foreignId('pending_plan_id')->nullable()
                    ->constrained('membership_plans')
                    ->nullOnDelete();
            });
        }

        if (!Schema::hasColumn('memberships', 'plan_change_effective_date')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->date('plan_change_effective_date')->nullable();
            });
        }

        if (!Schema::hasColumn('memberships', 'plan_changed_at')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->timestamp('plan_changed_at')->nullable();
            });
        }

        if (!Schema::hasColumn('memberships', 'renewed_at')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->timestamp('renewed_at')->nullable();
            });
        }

        if (!Schema::hasColumn('memberships', 'suspended_at')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->timestamp('suspended_at')->nullable();
            });
        }

        if (!Schema::hasColumn('memberships', 'suspended_reason')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->string('suspended_reason')->nullable();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('memberships', 'previous_plan_id')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->dropConstrainedForeignId('previous_plan_id');
            });
        }

        if (Schema::hasColumn('memberships', 'pending_plan_id')) {
            Schema::table('memberships', function (Blueprint $table) {
                $table->dropConstrainedForeignId('pending_plan_id');
            });
        }

        $cols = [
            'billing_day',
            'price_at_signup',
            'auto_renew',
            'renewal_count',
            'last_billing_date',
            'last_payment_date',
            'mandate_setup_url',
            'mandate_setup_id',
            'cancellation_requested_at',
            'plan_change_effective_date',
            'plan_changed_at',
            'renewed_at',
            'suspended_at',
            'suspended_reason',
        ];

        foreach ($cols as $col) {
            if (!Schema::hasColumn('memberships', $col)) {
                continue;
            }

            Schema::table('memberships', function (Blueprint $table) use ($col) {
                $table->dropColumn($col);
            });
        }
    }
};
