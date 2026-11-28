<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money in and out of the drawer that is not a sale.
 *
 * drop      cash taken out of the drawer to the safe
 * pickup    cash brought back to the drawer
 * paid_in   cash put in for something other than a sale
 * paid_out  cash taken out to pay for something
 * no_sale   the drawer was opened with nothing sold
 *
 * The expected balance at close is the opening float, plus cash taken,
 * plus pickups and paid-ins, minus drops and paid-outs. That sum is a SQL
 * aggregate over this table, which is why the index leads with the session.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_cash_movements')) {
            return;
        }

        Schema::create('pos_cash_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pos_register_id')->constrained('pos_registers')->cascadeOnDelete();
            // Nullable so a drawer opened outside a shift is still recorded
            // rather than silently dropped.
            $table->foreignId('pos_register_session_id')->nullable()->constrained('pos_register_sessions')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->enum('type', ['drop', 'pickup', 'paid_in', 'paid_out', 'no_sale']);
            $table->decimal('amount', 10, 2)->default(0);
            $table->string('reason', 240)->nullable();
            $table->timestamp('occurred_at')->nullable();

            $table->timestamps();

            $table->index(['gym_id', 'pos_register_id', 'occurred_at'], 'pos_cash_movements_register_idx');
            $table->index(['gym_id', 'pos_register_session_id', 'occurred_at'], 'pos_cash_movements_session_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_cash_movements');
    }
};
