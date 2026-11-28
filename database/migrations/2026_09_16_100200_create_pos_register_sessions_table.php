<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A shift: one cashier, one till, from the float being counted in to the
 * drawer being counted out.
 *
 * Every sale, refund and cash movement carries the open session id, so this
 * row is what the end-of-day read adds up. The counted/expected/variance
 * columns and `summary` are written at close and kept, because a gym that
 * dismisses the end-of-day screen still has to be able to look the numbers up
 * the next morning.
 *
 * `notes` is text rather than a short string: the close appends a stamped line
 * each time, it is not a single sentence.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_register_sessions')) {
            return;
        }

        Schema::create('pos_register_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pos_register_id')->constrained('pos_registers')->cascadeOnDelete();

            $table->foreignId('opened_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();

            $table->decimal('opening_float', 10, 2)->default(0);
            $table->decimal('closing_float', 10, 2)->nullable();

            // What the cashier counted, what the till expected, and the gap.
            $table->decimal('counted_total', 10, 2)->nullable();
            $table->decimal('expected_total', 10, 2)->nullable();
            $table->decimal('variance', 10, 2)->nullable();

            // The end-of-day read, kept so it can be opened again later.
            $table->json('summary')->nullable();

            $table->text('notes')->nullable();

            $table->timestamps();

            $table->index(['gym_id', 'pos_register_id', 'closed_at']);
            $table->index(['gym_id', 'opened_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_register_sessions');
    }
};
