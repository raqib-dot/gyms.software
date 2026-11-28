<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the till needs to write on a sale.
 *
 * tip_amount               a tip is charged to the customer, so it has to be
 *                          recorded; without a column it is money taken and
 *                          never accounted for.
 * pos_register_id          which till rang it up.
 * pos_register_session_id  which shift it belongs to. Every end-of-day and
 *                          cash figure is scoped on this; without it the
 *                          close reads zero and still closes.
 * client_sale_id           the key the till generates before it submits. A
 *                          submit that is retried — the reply was lost, the
 *                          offline queue flushed twice — matches this row
 *                          instead of ringing the sale up a second time.
 * is_held                  a parked bill: nothing paid, no stock moved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            if (! Schema::hasColumn('transactions', 'tip_amount')) {
                $table->decimal('tip_amount', 10, 2)->default(0)->after('total_amount');
            }

            if (! Schema::hasColumn('transactions', 'pos_register_id')) {
                $table->foreignId('pos_register_id')->nullable()->after('terminal_id')
                    ->constrained('pos_registers')->nullOnDelete();
            }

            if (! Schema::hasColumn('transactions', 'pos_register_session_id')) {
                $table->foreignId('pos_register_session_id')->nullable()->after('pos_register_id')
                    ->constrained('pos_register_sessions')->nullOnDelete();
            }

            if (! Schema::hasColumn('transactions', 'client_sale_id')) {
                $table->string('client_sale_id', 64)->nullable()->after('pos_register_session_id');
            }

            if (! Schema::hasColumn('transactions', 'is_held')) {
                $table->boolean('is_held')->default(false)->after('client_sale_id');
            }
        });

        Schema::table('transactions', function (Blueprint $table): void {
            $indexes = Schema::getIndexes('transactions');
            $names = array_map(static fn (array $index): string => (string) ($index['name'] ?? ''), $indexes);

            if (! in_array('transactions_gym_client_sale_unq', $names, true)) {
                $table->unique(['gym_id', 'client_sale_id'], 'transactions_gym_client_sale_unq');
            }

            if (! in_array('transactions_gym_held_idx', $names, true)) {
                $table->index(['gym_id', 'is_held'], 'transactions_gym_held_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $indexes = Schema::getIndexes('transactions');
            $names = array_map(static fn (array $index): string => (string) ($index['name'] ?? ''), $indexes);

            if (in_array('transactions_gym_client_sale_unq', $names, true)) {
                $table->dropUnique('transactions_gym_client_sale_unq');
            }

            if (in_array('transactions_gym_held_idx', $names, true)) {
                $table->dropIndex('transactions_gym_held_idx');
            }
        });

        Schema::table('transactions', function (Blueprint $table): void {
            if (Schema::hasColumn('transactions', 'pos_register_session_id')) {
                $table->dropConstrainedForeignId('pos_register_session_id');
            }

            if (Schema::hasColumn('transactions', 'pos_register_id')) {
                $table->dropConstrainedForeignId('pos_register_id');
            }

            foreach (['client_sale_id', 'is_held', 'tip_amount'] as $column) {
                if (Schema::hasColumn('transactions', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
