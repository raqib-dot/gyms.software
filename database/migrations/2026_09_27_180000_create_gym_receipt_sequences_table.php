<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The last receipt number each gym has given out.
 *
 * Settings > Payments lets an owner set a receipt prefix and the next
 * receipt number, but receipts never used them. ReceiptNumberService now
 * takes numbers from here under a row lock, so two receipts issued at the
 * same moment get two numbers. It is its own table, not a value in the gym's
 * settings, because many screens save the whole settings blob and one saved
 * from a stale copy would wind the counter back and repeat numbers.
 *
 * numbering_started_at is when the gym's series began. Every gym here now
 * gets a row dated now, so only payments made from today take a number.
 * Older payments keep the reference their receipts always showed (the sale
 * number or R-<uuid>), and a receipt a member already has does not change.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('gym_receipt_sequences')) {
            Schema::create('gym_receipt_sequences', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('last_number')->default(0);
                $table->timestamp('numbering_started_at')->nullable();
                $table->timestamps();

                $table->unique('gym_id', 'gym_receipt_sequences_gym_unq');
            });
        }

        if (! Schema::hasTable('gyms')) {
            return;
        }

        $now = now();

        DB::table('gyms')
            ->select('id')
            ->chunkById(500, function ($gyms) use ($now): void {
                DB::table('gym_receipt_sequences')->insertOrIgnore(
                    $gyms->map(fn (object $gym): array => [
                        'gym_id' => (int) $gym->id,
                        'last_number' => 0,
                        'numbering_started_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all()
                );
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_receipt_sequences');
    }
};
