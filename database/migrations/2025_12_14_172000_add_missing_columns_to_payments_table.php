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
        // The payments table exists, but older DBs may have been created before the newer
        // Payment model/service fields were introduced.

        if (!Schema::hasColumn('payments', 'provider_payment_id')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->string('provider_payment_id')->nullable();
            });
        }

        if (!Schema::hasColumn('payments', 'provider_customer_id')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->string('provider_customer_id')->nullable();
            });
        }

        if (!Schema::hasColumn('payments', 'provider_mandate_id')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->string('provider_mandate_id')->nullable();
            });
        }

        if (!Schema::hasColumn('payments', 'scheduled_date')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->date('scheduled_date')->nullable();
            });
        }

        if (!Schema::hasColumn('payments', 'processed_at')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->timestamp('processed_at')->nullable();
            });
        }

        if (!Schema::hasColumn('payments', 'refunded_at')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->timestamp('refunded_at')->nullable();
            });
        }

        if (!Schema::hasColumn('payments', 'refund_amount')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->decimal('refund_amount', 10, 2)->nullable()->default(0);
            });
        }

        if (!Schema::hasColumn('payments', 'refund_reason')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->string('refund_reason')->nullable();
            });
        }

        if (!Schema::hasColumn('payments', 'retry_count')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->unsignedInteger('retry_count')->default(0);
            });
        }

        if (!Schema::hasColumn('payments', 'next_retry_at')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->timestamp('next_retry_at')->nullable();
            });
        }

        if (!Schema::hasColumn('payments', 'is_recurring')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->boolean('is_recurring')->default(false);
            });
        }

        if (!Schema::hasColumn('payments', 'billing_period_start')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->dateTime('billing_period_start', 6)->nullable();
            });
        }

        if (!Schema::hasColumn('payments', 'billing_period_end')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->dateTime('billing_period_end', 6)->nullable();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $cols = [
            'provider_payment_id',
            'provider_customer_id',
            'provider_mandate_id',
            'scheduled_date',
            'processed_at',
            'refunded_at',
            'refund_amount',
            'refund_reason',
            'retry_count',
            'next_retry_at',
            'is_recurring',
            'billing_period_start',
            'billing_period_end',
        ];

        foreach ($cols as $col) {
            if (!Schema::hasColumn('payments', $col)) {
                continue;
            }

            Schema::table('payments', function (Blueprint $table) use ($col) {
                $table->dropColumn($col);
            });
        }
    }
};
