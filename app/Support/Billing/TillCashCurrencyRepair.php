<?php

namespace App\Support\Billing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Puts cash taken with Payments > "Take a payment at the till" back in the
 * gym's own currency.
 *
 * Payment::createCashPayment never set a currency, so every one of these was
 * saved as GBP. The amount was typed in the gym's currency, so for a gym that
 * does not trade in pounds only the label is wrong: its receipt and payment
 * page said £. Refunds of those payments copied the label and are put right
 * with them.
 *
 * A gym that has any other payment in GBP may have traded in pounds before
 * it changed currency, so its till cash could really be pounds. Those gyms
 * are left alone and logged for someone to look at, with a count and the
 * UPDATE to run once they know. Running it twice changes nothing: a
 * repaired payment is no longer GBP.
 */
final class TillCashCurrencyRepair
{
    /**
     * @return array<int, array<int, int>> gym id => payment ids changed
     */
    public static function run(string $paymentsConnection, string $gymsConnection): array
    {
        $payments = Schema::connection($paymentsConnection);
        if (! $payments->hasTable('payments')) {
            return [];
        }

        foreach (['gym_id', 'currency', 'payment_method', 'payment_provider', 'metadata'] as $column) {
            if (! $payments->hasColumn('payments', $column)) {
                return [];
            }
        }

        $gymIds = DB::connection($paymentsConnection)
            ->table('payments')
            ->where('currency', 'GBP')
            ->where('payment_method', 'cash')
            ->where('payment_provider', 'manual')
            ->distinct()
            ->pluck('gym_id')
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->values()
            ->all();

        if ($gymIds === []) {
            return [];
        }

        $currencies = DB::connection($gymsConnection)
            ->table('gyms')
            ->whereIn('id', $gymIds)
            ->pluck('currency', 'id');

        $changed = [];
        foreach ($currencies as $gymId => $currency) {
            $currency = MembershipPlanCurrencySync::normalise($currency);
            if ($currency === null || $currency === 'GBP') {
                continue;
            }

            $ids = self::repairGym($paymentsConnection, (int) $gymId, $currency);
            if ($ids !== []) {
                $changed[(int) $gymId] = $ids;
            }
        }

        if ($changed !== []) {
            Log::info('Put cash taken at the till back in the gym currency.', [
                'connection' => $paymentsConnection,
                'payment_ids_by_gym' => $changed,
            ]);
        }

        return $changed;
    }

    /**
     * @return array<int, int>
     */
    private static function repairGym(string $connection, int $gymId, string $currency): array
    {
        $rows = DB::connection($connection)
            ->table('payments')
            ->where('gym_id', $gymId)
            ->where('currency', 'GBP')
            ->orderBy('id')
            ->get(['id', 'payment_method', 'payment_provider', 'metadata']);

        $tillCash = [];
        foreach ($rows as $row) {
            $metadata = self::metadata($row->metadata);
            if ($row->payment_method === 'cash'
                && $row->payment_provider === 'manual'
                && ($metadata['collected_at_till'] ?? false) === true) {
                $tillCash[(int) $row->id] = true;
            }
        }

        if ($tillCash === []) {
            return [];
        }

        $ids = array_keys($tillCash);
        $other = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            if (isset($tillCash[$id])) {
                continue;
            }

            $metadata = self::metadata($row->metadata);
            $refundOf = (int) ($metadata['refund_for_payment_id'] ?? 0);
            if (($metadata['refund_entry'] ?? false) === true && isset($tillCash[$refundOf])) {
                $ids[] = $id;

                continue;
            }

            $other[] = $id;
        }

        if ($other !== []) {
            sort($ids);

            // Left alone, but with what someone needs to finish it: how many
            // rows, the other GBP rows to look at, and the statement to run
            // on this gym's database once they know the till took the gym's
            // own currency.
            Log::warning(sprintf(
                'Left %d cash payment(s) taken at the till for gym %d in GBP. The gym has %d other payment(s) in GBP, so it may have traded in pounds then. If the till took %s, run fix_by_hand on the database that holds its payments.',
                count($ids),
                $gymId,
                count($other),
                $currency,
            ), [
                'gym_id' => $gymId,
                'gym_currency' => $currency,
                'till_cash_payment_ids' => array_keys($tillCash),
                'refund_payment_ids' => array_values(array_diff($ids, array_keys($tillCash))),
                'other_gbp_payment_count' => count($other),
                'other_gbp_payment_ids' => array_slice($other, 0, 50),
                'fix_by_hand' => sprintf(
                    "UPDATE payments SET currency = '%s' WHERE gym_id = %d AND currency = 'GBP' AND id IN (%s);",
                    $currency,
                    $gymId,
                    implode(', ', $ids),
                ),
            ]);

            return [];
        }

        $updates = ['currency' => $currency];
        if (Schema::connection($connection)->hasColumn('payments', 'updated_at')) {
            $updates['updated_at'] = now();
        }

        foreach (array_chunk($ids, 200) as $chunk) {
            DB::connection($connection)
                ->table('payments')
                ->whereIn('id', $chunk)
                ->where('currency', 'GBP')
                ->update($updates);
        }

        sort($ids);

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    private static function metadata(mixed $metadata): array
    {
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }

        return is_array($metadata) ? $metadata : [];
    }
}
