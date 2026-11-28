<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The last receipt number each gym has given out. See the migration of the
 * same name in database/migrations for why this is its own table, and why
 * each gym's series is dated from today.
 *
 * The gyms table is not in this database, so the gyms dated here are the
 * ones with payments in it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('gym_receipt_sequences')) {
            Schema::create('gym_receipt_sequences', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_id');
                $table->unsignedBigInteger('last_number')->default(0);
                $table->timestamp('numbering_started_at')->nullable();
                $table->timestamps();

                $table->unique('gym_id', 'gym_receipt_sequences_gym_unq');
            });
        }

        if (! Schema::hasTable('payments')) {
            return;
        }

        $now = now();
        $gymIds = DB::table('payments')
            ->whereNotNull('gym_id')
            ->distinct()
            ->pluck('gym_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->values();

        foreach ($gymIds->chunk(500) as $chunk) {
            DB::table('gym_receipt_sequences')->insertOrIgnore(
                $chunk->map(fn (int $gymId): array => [
                    'gym_id' => $gymId,
                    'last_number' => 0,
                    'numbering_started_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all()
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_receipt_sequences');
    }
};
