<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\Payment;
use App\Models\Transaction;
use App\Services\Offline\OfflineMode;
use App\Support\Billing\GymReceiptSettings;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Receipt numbers in the gym's own series: its receipt prefix and the next
 * number it set under Settings > Payments ("RCP-1001", "RCP-1002" ...).
 *
 * A payment is given its number the first time a receipt is issued for it
 * (emailed, or opened by staff or the member) and keeps it from then on, in
 * its metadata. A refund is its own row, so it gets its own number rather
 * than repeating the sale's.
 *
 * Only money that really moved gets a number: a payment that went through
 * (or went through and was refunded later), and a refund that was not sent
 * back. A failed, pending or cancelled payment keeps its old reference and
 * nothing is stored, because a number once given out cannot be taken back.
 *
 * Only payments made once the series started get a number. The series
 * starts when this change reaches the gym's database (the migration dates
 * a row for each gym). Older payments keep the reference their receipt
 * always showed, so a receipt a member already has does not change, and the
 * series is not handed out in the order old receipts happen to be opened.
 *
 * Numbers come from gym_receipt_sequences under a row lock, so two receipts
 * issued at once never share one. When the table is not there yet, or this
 * is the offline hub in the gym, the receipt keeps its old reference (the
 * sale number or R-<uuid>) and nothing is stored.
 *
 * The tax a receipt shows, and the gym's tax number, are fixed when the
 * number is given and stored with it (metadata.receipt_tax). A gym that
 * registers for VAT later, or changes its rate or label, does not rewrite
 * receipts it already issued. A receipt without a number from the series
 * shows no tax line and no tax number.
 */
class ReceiptNumberService
{
    public const TABLE = 'gym_receipt_sequences';

    public const TAX_KEY = 'receipt_tax';

    private ?bool $storageReady = null;

    public function forPayment(Payment $payment): string
    {
        $stored = self::storedNumber($payment);
        if ($stored !== null) {
            return $stored;
        }

        if (! self::takesNumber($payment)
            || ! $payment->exists
            || (int) $payment->gym_id <= 0
            || ! $this->canIssue()) {
            return self::legacyNumber($payment);
        }

        try {
            return DB::transaction(function () use ($payment): string {
                $locked = Payment::query()
                    ->withoutGlobalScopes()
                    ->whereKey($payment->getKey())
                    ->lockForUpdate()
                    ->first();

                if (! $locked instanceof Payment) {
                    return self::legacyNumber($payment);
                }

                $metadata = is_array($locked->metadata) ? $locked->metadata : [];
                $stored = self::storedNumber($locked);

                if ($stored === null) {
                    // Checked again under the lock: the payment may have
                    // failed since the copy the caller holds was read.
                    if (! self::takesNumber($locked)) {
                        return self::legacyNumber($payment);
                    }

                    $gym = Gym::query()->withoutGlobalScopes()->find((int) $locked->gym_id);
                    if (! $gym instanceof Gym) {
                        return self::legacyNumber($payment);
                    }

                    $number = $this->allocate($gym, $locked);
                    if ($number === null) {
                        return self::legacyNumber($payment);
                    }

                    $stored = self::format(GymReceiptSettings::receiptPrefix($gym), $number);
                    $metadata['receipt_number'] = $stored;
                    $metadata['receipt_number_issued_at'] = now()->toIso8601String();
                    $metadata[self::TAX_KEY] = $this->taxAtIssue($gym, $locked);

                    // Issuing a receipt is not a change to the payment, so
                    // its "last updated" time is left alone. Saved quietly:
                    // the payment's saved events clear the gym's report
                    // figures, and a receipt number changes none of them.
                    $locked->timestamps = false;
                    $locked->forceFill(['metadata' => $metadata])->saveQuietly();
                }

                $payment->forceFill(['metadata' => $metadata])->syncOriginalAttribute('metadata');

                return $stored;
            });
        } catch (\Throwable $e) {
            Log::warning('Could not give a payment a receipt number; the old reference was used.', [
                'payment_id' => $payment->getKey(),
                'gym_id' => $payment->gym_id,
                'error' => $e->getMessage(),
            ]);

            return self::legacyNumber($payment);
        }
    }

    /**
     * Whether a payment's status lets it take a number from the series:
     * money that was taken (it may have been refunded since), or a refund
     * that went through and was not sent back by the bank.
     */
    public static function takesNumber(Payment $payment): bool
    {
        $status = (string) $payment->status;

        if (PaymentService::isRefundEntry($payment)) {
            return $status === 'refunded' && empty(data_get($payment->metadata, 'refund_reversed'));
        }

        return in_array($status, ['succeeded', 'refunded'], true);
    }

    /**
     * The number the next receipt will get, for the settings form. It is the
     * owner's chosen next number, or one past the last number given out when
     * that is higher.
     */
    public function nextNumber(Gym $gym): int
    {
        $next = GymReceiptSettings::nextReceiptNumber($gym);

        if (! $this->storageReady()) {
            return $next;
        }

        try {
            $last = (int) (DB::table(self::TABLE)->where('gym_id', (int) $gym->id)->value('last_number') ?? 0);
        } catch (\Throwable) {
            return $next;
        }

        return max($next, $last + 1);
    }

    public static function storedNumber(Payment $payment): ?string
    {
        $number = trim((string) data_get($payment->metadata, 'receipt_number', ''));

        return $number !== '' ? $number : null;
    }

    /**
     * The tax details stored when this payment's receipt was issued. A
     * payment with no number from the series has none: no tax line and no
     * tax number, as receipts showed before gyms could set them.
     *
     * @return array{label: string, number: string, lines: list<array{label: string, rate: float|null, amount: float, included: bool}>}
     */
    public static function issuedTax(Payment $payment): array
    {
        $tax = data_get($payment->metadata, self::TAX_KEY);
        if (self::storedNumber($payment) === null || ! is_array($tax)) {
            return ['label' => '', 'number' => '', 'lines' => []];
        }

        $lines = [];
        foreach ((array) ($tax['lines'] ?? []) as $line) {
            if (! is_array($line) || ! is_numeric($line['amount'] ?? null) || (float) $line['amount'] <= 0) {
                continue;
            }

            $lines[] = [
                'label' => trim((string) ($line['label'] ?? '')),
                'rate' => is_numeric($line['rate'] ?? null) ? (float) $line['rate'] : null,
                'amount' => round((float) $line['amount'], 2),
                'included' => (bool) ($line['included'] ?? false),
            ];
        }

        return [
            'label' => trim((string) ($tax['label'] ?? '')),
            'number' => trim((string) ($tax['number'] ?? '')),
            'lines' => $lines,
        ];
    }

    /**
     * What receipts showed before gyms had their own series. A payment made
     * at the till shows the sale number, so it still matches the slip. A
     * refund shows its own reference, not the number of the sale it undid.
     */
    public static function legacyNumber(Payment $payment): string
    {
        if (PaymentService::isRefundEntry($payment)) {
            return 'R-'.$payment->uuid;
        }

        $saleNumber = trim((string) ($payment->transaction?->transaction_number ?? ''));

        return $saleNumber !== '' ? $saleNumber : 'R-'.$payment->uuid;
    }

    public static function format(string $prefix, int $number): string
    {
        $digits = str_pad((string) max(1, $number), 4, '0', STR_PAD_LEFT);
        $prefix = trim($prefix);

        if ($prefix === '') {
            return $digits;
        }

        return str_ends_with($prefix, '-') ? $prefix.$digits : $prefix.'-'.$digits;
    }

    /**
     * The next number in the gym's series, or null when the payment was made
     * before the series started and keeps its old reference.
     */
    private function allocate(Gym $gym, Payment $payment): ?int
    {
        $gymId = (int) $gym->id;
        $row = $this->lockRow($gymId);

        if ($row === null) {
            try {
                DB::table(self::TABLE)->insert([
                    'gym_id' => $gymId,
                    'last_number' => $this->highestIssuedNumber($gymId),
                    'numbering_started_at' => $this->startForNewRow($gym),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (QueryException $e) {
                // Another receipt for this gym created the row a moment ago.
                // Read it back under the lock below.
                if (! $this->isDuplicateKey($e)) {
                    throw $e;
                }
            }

            $row = $this->lockRow($gymId);
        }

        $startedAt = self::toCarbon($row->numbering_started_at ?? null);
        $paidAt = $payment->processed_at ?? $payment->created_at;
        if ($startedAt !== null && $paidAt instanceof CarbonInterface && $paidAt->lt($startedAt)) {
            return null;
        }

        $next = max((int) ($row->last_number ?? 0) + 1, GymReceiptSettings::nextReceiptNumber($gym));

        DB::table(self::TABLE)
            ->where('gym_id', $gymId)
            ->update([
                'last_number' => $next,
                'updated_at' => now(),
            ]);

        return $next;
    }

    /**
     * The highest number this gym's payments already carry. A gym moved here
     * from another server brings its payments and their receipt numbers, but
     * its counter row can be left behind. Starting that gym from 0 would hand
     * out RCP-0001 again. Deleted payments count too: their numbers were
     * given out. Runs once per gym, when its row is first created here.
     */
    private function highestIssuedNumber(int $gymId): int
    {
        $highest = 0;

        DB::table('payments')
            ->where('gym_id', $gymId)
            ->whereNotNull('metadata->receipt_number')
            ->select('metadata->receipt_number as receipt_number')
            ->pluck('receipt_number')
            ->each(function (mixed $number) use (&$highest): void {
                if (is_string($number) && preg_match('/(\d+)\s*$/', $number, $match) === 1) {
                    $highest = max($highest, (int) $match[1]);
                }
            });

        return $highest;
    }

    /**
     * The tax details this receipt shows, fixed now it is issued.
     *
     * A till sale shows the tax worked out on its lines, but only on a
     * payment for the whole sale: one part of a split payment did not carry
     * the whole sale's tax. Any other payment shows the tax inside the amount
     * at the gym's own rate (GymReceiptSettings::includedTax). Either one is
     * only shown when the owner has turned on "Show tax on member receipts",
     * has given the gym's tax number, and the payment was made after the
     * switch was turned on. A refund document shows no tax line.
     *
     * @return array{label: string, number: string, lines: list<array{label: string, rate: float|null, amount: float, included: bool}>}
     */
    private function taxAtIssue(Gym $gym, Payment $payment): array
    {
        $label = GymReceiptSettings::taxLabel($gym);
        $isRefund = PaymentService::isRefundEntry($payment);

        // A refund is judged by when the payment it gave back was made.
        $paidAt = $payment->processed_at ?? $payment->created_at;
        $refundedPaymentId = $isRefund ? (int) data_get($payment->metadata, 'refund_for_payment_id', 0) : 0;
        if ($refundedPaymentId > 0) {
            $original = Payment::query()
                ->withoutGlobalScopes()
                ->where('gym_id', (int) $payment->gym_id)
                ->whereKey($refundedPaymentId)
                ->first(['id', 'processed_at', 'created_at']);
            $paidAt = $original?->processed_at ?? $original?->created_at ?? $paidAt;
        }

        $details = [
            'label' => $label,
            'number' => GymReceiptSettings::taxNumberFor($gym, $paidAt),
            'lines' => [],
        ];

        if ($isRefund || ! GymReceiptSettings::showsTaxFor($gym, $paidAt)) {
            return $details;
        }

        $transaction = (int) $payment->transaction_id > 0
            ? Transaction::query()->withoutGlobalScopes()->find((int) $payment->transaction_id)
            : null;

        if ($transaction instanceof Transaction) {
            $saleTax = round((float) $transaction->tax_amount, 2);
            $coversSale = abs(round((float) $payment->amount, 2) - round((float) $transaction->total_amount, 2)) < 0.005;
            if ($saleTax > 0 && $coversSale) {
                $details['lines'][] = ['label' => $label, 'rate' => null, 'amount' => $saleTax, 'included' => false];
            }

            return $details;
        }

        $included = GymReceiptSettings::includedTax($gym, (float) $payment->amount);
        if ($included !== null) {
            $details['lines'][] = [
                'label' => $included['label'],
                'rate' => $included['percentage'],
                'amount' => $included['amount'],
                'included' => true,
            ];
        }

        return $details;
    }

    /**
     * When the series starts for a gym that has no row yet. Every gym that
     * was here when the series started was given a row by the migration. A
     * gym without one opened after that, so its series starts when it was
     * created. It never starts before the other gyms' series did: a gym
     * moved here from another server brings older payments with it, and
     * those keep their old references.
     */
    private function startForNewRow(Gym $gym): Carbon
    {
        $start = $gym->created_at instanceof CarbonInterface ? Carbon::instance($gym->created_at) : now();

        try {
            $seriesStart = self::toCarbon(DB::table(self::TABLE)->min('numbering_started_at'));
        } catch (\Throwable) {
            $seriesStart = null;
        }

        return $seriesStart !== null && $seriesStart->gt($start) ? $seriesStart : $start;
    }

    private static function toCarbon(mixed $value): ?Carbon
    {
        if ($value instanceof CarbonInterface) {
            return Carbon::instance($value);
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function lockRow(int $gymId): ?object
    {
        return DB::table(self::TABLE)
            ->where('gym_id', $gymId)
            ->lockForUpdate()
            ->first();
    }

    private function canIssue(): bool
    {
        // The hub in the gym has its own copy of the database. Numbers it gave
        // out would repeat the ones the gym's cloud node gives out.
        try {
            if (app(OfflineMode::class)->isHub()) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        return $this->storageReady();
    }

    private function storageReady(): bool
    {
        if ($this->storageReady !== null) {
            return $this->storageReady;
        }

        try {
            return $this->storageReady = Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return $this->storageReady = false;
        }
    }

    private function isDuplicateKey(QueryException $e): bool
    {
        $code = (string) ($e->errorInfo[1] ?? '');

        return $code === '1062' || str_contains(strtolower($e->getMessage()), 'unique');
    }
}
