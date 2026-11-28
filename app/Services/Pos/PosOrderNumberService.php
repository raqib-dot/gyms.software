<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Models\Gym;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The short order number a customer is given at the counter: 1, 2, 3 …
 * starting again each gym day.
 *
 * This is not transaction_number. That one is unique forever and is what the
 * books are kept by; this one is what a person says out loud, so it has to be
 * small and it has to restart.
 *
 * Allocation takes a row lock inside whatever database transaction the sale is
 * already in, so two tills ringing up at the same instant get 41 and 42 rather
 * than both getting 41. The first sale of the day is the awkward one: both
 * tills try to create today's row, one wins on the unique index and the loser
 * re-reads it under the lock.
 */
class PosOrderNumberService
{
    /**
     * Take the next number for this gym's current local day.
     *
     * Call this INSIDE the sale's transaction. Called on its own it still
     * works, but the number is then burnt whether or not the sale is written.
     */
    public function allocate(Gym $gym, ?Carbon $now = null): int
    {
        $gymId = (int) $gym->id;
        $date = $this->localDate($gym, $now);

        $row = $this->lockRow($gymId, $date);

        if ($row === null) {
            try {
                DB::table('pos_daily_order_sequences')->insert([
                    'gym_id' => $gymId,
                    'sequence_date' => $date,
                    'last_number' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (QueryException $e) {
                // Another till created today's row a moment ago. Fine — read
                // it back under the lock below.
                if (! $this->isDuplicateKey($e)) {
                    throw $e;
                }
            }

            $row = $this->lockRow($gymId, $date);
        }

        $next = (int) ($row->last_number ?? 0) + 1;

        DB::table('pos_daily_order_sequences')
            ->where('gym_id', $gymId)
            ->where('sequence_date', $date)
            ->update([
                'last_number' => $next,
                'updated_at' => now(),
            ]);

        return $next;
    }

    /**
     * What the counter is on right now, without taking a number.
     */
    public function current(Gym $gym, ?Carbon $now = null): int
    {
        $value = DB::table('pos_daily_order_sequences')
            ->where('gym_id', (int) $gym->id)
            ->where('sequence_date', $this->localDate($gym, $now))
            ->value('last_number');

        return (int) ($value ?? 0);
    }

    /**
     * Nudge the counter forward after a sale that was rung up offline and
     * carried its own number, so the next online sale does not repeat it.
     */
    public function catchUpTo(Gym $gym, int $number, ?Carbon $now = null): void
    {
        if ($number <= 0) {
            return;
        }

        DB::table('pos_daily_order_sequences')
            ->where('gym_id', (int) $gym->id)
            ->where('sequence_date', $this->localDate($gym, $now))
            ->where('last_number', '<', $number)
            ->update([
                'last_number' => $number,
                'updated_at' => now(),
            ]);
    }

    /**
     * The gym's own day, not the server's. A gym in Dubai closes its day at a
     * different moment to the machine the code runs on.
     */
    public function localDate(Gym $gym, ?Carbon $now = null): string
    {
        $timezone = trim((string) $gym->timezone) ?: (string) config('app.timezone', 'UTC');

        return ($now ? $now->copy() : Carbon::now())->setTimezone($timezone)->format('Y-m-d');
    }

    private function lockRow(int $gymId, string $date): ?object
    {
        return DB::table('pos_daily_order_sequences')
            ->where('gym_id', $gymId)
            ->where('sequence_date', $date)
            ->lockForUpdate()
            ->first();
    }

    private function isDuplicateKey(QueryException $e): bool
    {
        return in_array((string) ($e->errorInfo[1] ?? ''), ['1062', '19', '23505'], true)
            || str_contains(strtolower($e->getMessage()), 'duplicate')
            || str_contains(strtolower($e->getMessage()), 'unique constraint');
    }
}
