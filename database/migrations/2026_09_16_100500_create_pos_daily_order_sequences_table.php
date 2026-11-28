<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The short order number a customer hears at the counter: 1, 2, 3 … restarting
 * each gym day.
 *
 * One row per gym per local date, allocated with SELECT … FOR UPDATE inside
 * the sale's own transaction. The unique index is what makes the first sale of
 * the day safe: two tills inserting the first row at the same moment, one wins
 * and the loser re-reads under the lock.
 *
 * This replaces counting today's transactions and adding one, which hands two
 * simultaneous sales the same number.
 *
 * sequence_date is stored and looked up as a bare 'Y-m-d' string. A date cast
 * on the model would write 'Y-m-d H:i:s' and never match the lookup.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_daily_order_sequences')) {
            return;
        }

        Schema::create('pos_daily_order_sequences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->date('sequence_date');
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();

            $table->unique(['gym_id', 'sequence_date'], 'pos_daily_order_sequences_gym_date_unq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_daily_order_sequences');
    }
};
