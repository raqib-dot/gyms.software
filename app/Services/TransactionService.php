<?php

namespace App\Services;

use App\Models\OfflineHubEvent;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Gym;
use App\Services\Offline\OfflineOutboxRecorder;
use App\Services\Pos\PosMoney;
use App\Events\TransactionCompleted;
use App\Exceptions\PriceMismatchException;
use App\Exceptions\TransactionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Collection;
use Carbon\Carbon;

class TransactionService
{
    public function __construct(
        protected PaymentService $paymentService,
        protected ProductService $productService
    ) {}

    /**
     * Tell the gym's cloud node about money that moved on this PC.
     *
     * Only does anything on the offline hub; the recorder returns null
     * everywhere else, so a cloud node runs this and nothing happens.
     *
     * The sale goes up whole every time something about it changes — rung up,
     * paid, voided, refunded — because all three tables are matched on their
     * uuid at the other end, so the second and third sends land as updates to
     * the same sale rather than as new ones. That is also what makes it safe
     * for the queue to send this twice after a reply goes missing.
     *
     * Stock is deliberately not here. It moves as a delta from
     * ProductService::adjustStock(), which every path that touches a shelf
     * already goes through, and a sale that carried an absolute count would
     * throw away whatever the front desk sold while this PC was offline.
     */
    private function queueSaleForCloud(Transaction $transaction, string $eventType = OfflineHubEvent::TYPE_SALE): void
    {
        $recorder = app(OfflineOutboxRecorder::class);

        $transaction->loadMissing(['items', 'payments', 'user']);

        $ops = [$recorder->upsert($transaction)];

        foreach ($transaction->items as $item) {
            $ops[] = $recorder->upsert($item);
        }

        foreach ($transaction->payments as $payment) {
            $ops[] = $recorder->upsert($payment);
        }

        $recorder->record(
            $eventType,
            $ops,
            // A walk-in has no member, so no stream: it waits on nothing and
            // nothing waits on it.
            $recorder->streamForMember($transaction->user?->uuid),
            $transaction->created_at,
        );
    }

    /**
     * Create a new EPOS transaction
     */
    public function createTransaction(
        int $gymId,
        ?int $customerId,
        array $items,
        ?int $staffId,
        array $options = []
    ): Transaction {
        return DB::transaction(function () use ($gymId, $customerId, $items, $staffId, $options) {
            $discountType = $options['discount_type'] ?? 'fixed';
            $discountValue = (float) ($options['discount_amount'] ?? 0);

            // A till prices its own cart through PosCartPricingService, which
            // has already shared the whole-cart discount out across the lines.
            // Pricing it a second time here would double the discount.
            $priced = $options['priced'] ?? null;

            if (is_array($priced) && isset($priced['lines'], $priced['totals'])) {
                $processedItems = $priced['lines'];
                $subtotal = (float) $priced['totals']['subtotal'];
                $taxTotal = (float) $priced['totals']['tax_total'];
                $discountTotal = (float) $priced['totals']['discount_total'];
                $total = max(0, (float) $priced['totals']['total']);
            } else {
                // Validate and prepare items
                $processedItems = $this->processItems($gymId, $items, $customerId ? User::find($customerId) : null);

                // Every figure below is whole pence — the same arithmetic, in
                // the same order, as PosCartPricingService — so a kiosk sale
                // and a staffed till sale of the same basket file identical
                // rows.
                //
                // Order matters and is fixed: the per-line discount is already
                // off (processItems does it), then the whole-sale discount is
                // shared across the lines, and only then is the tax worked out
                // on what is left of each line. Taking the discount off the
                // header AFTER the tax — which is what this used to do —
                // declared VAT on money the customer never paid, and left the
                // line rows adding up to more than the sale.
                //
                // Each line's "native" money is its own: the gross for a
                // tax-inclusive line, the net for a tax-exclusive one. That is
                // line_subtotal, and the discount always comes off it.
                $lineDiscounts = [];
                $capacities = [];
                $capacityTotal = 0;
                foreach ($processedItems as $index => $processed) {
                    $nativeMinor = PosMoney::toMinor($processed['line_subtotal']);
                    $lineDiscounts[$index] = PosMoney::toMinor($processed['discount_amount']);
                    $left = max(0, $nativeMinor - $lineDiscounts[$index]);
                    $capacities[$index] = $left;
                    $capacityTotal += $left;
                }

                $cartDiscountMinor = 0;
                if ($discountValue > 0 && $capacityTotal > 0) {
                    $cartDiscountMinor = $discountType === 'percentage'
                        ? PosMoney::percentOf($capacityTotal, min(100.0, $discountValue))
                        : PosMoney::toMinor($discountValue);

                    // A discount bigger than the sale comes off the sale, not
                    // out of the gym's pocket: report what actually came off.
                    $cartDiscountMinor = min($cartDiscountMinor, $capacityTotal);
                }

                // The same allocator the staffed till uses, so the per-line
                // figures add back up to the header exactly and
                // SUM(transaction_items.discount_amount) is
                // transactions.discount_amount on a kiosk row too.
                $shares = PosMoney::allocate($capacities, $cartDiscountMinor);

                $taxMinor = 0;
                $totalMinor = 0;
                $discountMinor = 0;

                foreach ($processedItems as $index => $processed) {
                    $share = $shares[$index] ?? 0;
                    $remainingMinor = max(0, $capacities[$index] - $share);
                    $rate = (float) $processed['tax_rate'];

                    if (! empty($processed['price_includes_tax'])) {
                        $lineTaxMinor = PosMoney::taxFromGross($remainingMinor, $rate);
                        $lineTotalMinor = $remainingMinor;
                    } else {
                        $lineTaxMinor = PosMoney::taxOnNet($remainingMinor, $rate);
                        $lineTotalMinor = $remainingMinor + $lineTaxMinor;
                    }

                    $lineDiscountMinor = $lineDiscounts[$index] + $share;

                    $processedItems[$index]['tax_amount'] = PosMoney::toMajor($lineTaxMinor);
                    $processedItems[$index]['discount_amount'] = PosMoney::toMajor($lineDiscountMinor);
                    $processedItems[$index]['line_total'] = PosMoney::toMajor($lineTotalMinor);

                    $taxMinor += $lineTaxMinor;
                    $totalMinor += $lineTotalMinor;
                    $discountMinor += $lineDiscountMinor;
                }

                $taxTotal = PosMoney::toMajor($taxMinor);
                $discountTotal = PosMoney::toMajor($discountMinor);
                $total = PosMoney::toMajor($totalMinor);
                // ONE definition of subtotal across both tills — the same one
                // PosCartPricingService writes: total plus every discount less
                // every tax, so subtotal - discount_amount + tax_amount is
                // total_amount on every row in the table. Summing
                // line_subtotal instead filed a tax-inclusive kiosk sale at
                // its GROSS while the staffed till filed the net, and no
                // report could add the two together.
                $subtotal = PosMoney::toMajor($totalMinor + $discountMinor - $taxMinor);
            }

            // THE TILL AND THE SERVER HAVE TO AGREE WHAT THE SALE COSTS.
            //
            // The till quotes a figure on the Pay button and the cashier
            // collects it; everything above prices the same cart again from
            // the product rows. When the two disagree the sale is refused
            // right here, before a row exists — absorbing the difference is
            // far worse than losing the sale. A member's basket quoted at
            // 104.97 and priced at 95.97 used to return HTTP 200 and book the
            // 9.00 as change given back, so the customer paid the screen and
            // the books said they were handed money that never left the
            // drawer. Every pricing divergence, including the ones nobody has
            // found yet, comes out here instead.
            //
            // Only checked when the caller quotes a total. A till that prices
            // nothing of its own — the tablet kiosk, a membership renewal
            // taken from the member's page — has no figure to disagree with,
            // and refusing those would stop them selling at all.
            $quotedTotal = $options['quoted_total'] ?? null;
            if ($quotedTotal !== null && is_numeric($quotedTotal)) {
                $quotedMinor = PosMoney::toMinor((float) $quotedTotal);
                if ($quotedMinor !== PosMoney::toMinor($total)) {
                    throw PriceMismatchException::forSale((float) $quotedTotal, (float) $total);
                }
            }

            // Generate transaction number
            $transactionNumber = $this->generateTransactionNumber($gymId);

            // The transactions table defaults currency to GBP. Without this the
            // default wins on every row, so a gym trading in dollars files
            // every sale as sterling and its reports add up two currencies as
            // if they were one.
            $currency = $this->resolveCurrency($gymId, $options['currency'] ?? null);

            $transaction = Transaction::create([
                'uuid' => (string) \Illuminate\Support\Str::uuid(),
                'gym_id' => $gymId,
                'user_id' => $customerId,
                'staff_id' => ($staffId !== null && $staffId > 0) ? $staffId : null,
                'membership_id' => $options['membership_id'] ?? null,
                'transaction_number' => $transactionNumber,
                'type' => $options['type'] ?? 'sale',
                'source' => (string) ($options['source'] ?? 'pos'),
                'status' => (string) ($options['status'] ?? 'pending'),
                'subtotal' => $subtotal,
                'tax_amount' => $taxTotal,
                'discount_amount' => $discountTotal,
                'discount_type' => $discountType,
                'discount_value' => $discountValue,
                'total_amount' => $total,
                'currency' => $currency,
                'payment_status' => 'pending',
                'amount_paid' => 0,
                'amount_due' => $total,
                'change_given' => 0,
                'notes' => $options['notes'] ?? null,
                'staff_notes' => $options['staff_notes'] ?? null,

                // Where the sale was taken and what the till called it. All
                // null for callers that do not pass them, so nothing that
                // already uses this method changes.
                'receipt_number' => $options['receipt_number'] ?? null,
                'terminal_id' => $options['terminal_id'] ?? null,
                'location' => $options['location'] ?? null,
                'pos_register_id' => $options['pos_register_id'] ?? null,
                'pos_register_session_id' => $options['pos_register_session_id'] ?? null,
                'client_sale_id' => $options['client_sale_id'] ?? null,
                'is_held' => (bool) ($options['is_held'] ?? false),
                'tip_amount' => round((float) ($options['tip_amount'] ?? 0), 2),
            ]);

            // Create transaction items
            foreach ($processedItems as $item) {
                TransactionItem::create([
                    'uuid' => \Illuminate\Support\Str::uuid(),
                    'transaction_id' => $transaction->id,
                    'product_id' => $item['product_id'] ?? null,
                    'membership_plan_id' => $item['membership_plan_id'] ?? null,
                    'class_booking_id' => $item['class_booking_id'] ?? null,
                    'name' => $item['name'],
                    'sku' => $item['sku'] ?? null,
                    'description' => $item['description'] ?? null,
                    'item_type' => $item['item_type'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'tax_rate' => $item['tax_rate'],
                    'tax_amount' => $item['tax_amount'],
                    'discount_amount' => $item['discount_amount'],
                    'line_total' => $item['line_total'],
                    'notes' => $item['notes'] ?? null,
                ]);
            }

            Log::info('Transaction created', [
                'transaction_id' => $transaction->id,
                'transaction_number' => $transactionNumber,
                'total' => $total,
            ]);

            $this->queueSaleForCloud($transaction);

            return $transaction;
        });
    }

    /**
     * Process payment for transaction
     */
    public function processTransactionPayment(
        Transaction $transaction,
        string $paymentMethod,
        ?float $amountTendered = null
    ): Transaction {
        if ($transaction->isPaid()) {
            throw TransactionException::alreadyPaid();
        }

        return DB::transaction(function () use ($transaction, $paymentMethod, $amountTendered) {
            $effectivePaymentMethod = $paymentMethod;
            $amountTenderedForCash = $amountTendered;

            // For cash payments, calculate change
            $change = 0.0;
            if ($effectivePaymentMethod === 'cash') {
                if ($amountTenderedForCash === null || $amountTenderedForCash < $transaction->total_amount) {
                    throw TransactionException::insufficientPayment();
                }
                $change = $amountTenderedForCash - $transaction->total_amount;
            }

            // Process payment
            $paymentMetadata = ['transaction_id' => $transaction->id];
            if (!empty($transaction->membership_id)) {
                $paymentMetadata['membership_id'] = $transaction->membership_id;
            }

            $payment = $this->paymentService->processPayment(
                $transaction->gym_id,
                $transaction->user_id ?? 0, // Guest if no customer
                $transaction->total_amount,
                $effectivePaymentMethod,
                $paymentMetadata
            );

            $successful = $payment->isSuccessful();
            $currentStatus = trim((string) $transaction->status);

            // Update transaction
            $transaction->update([
                'payment_status' => $successful ? 'paid' : 'pending',
                // Preserve custom open statuses (for example kiosk recalls awaiting reception payment).
                'status' => $successful ? 'completed' : ($currentStatus !== '' ? $currentStatus : 'pending'),
                'amount_paid' => $successful ? $transaction->total_amount : 0,
                'amount_due' => $successful ? 0 : $transaction->total_amount,
                'change_given' => $successful ? $change : 0,
                'completed_at' => $successful ? now() : null,
            ]);

            // Update product inventory
            if ($successful) {
                $this->updateInventory($transaction);
                try {
                    event(new TransactionCompleted($transaction));
                } catch (\Exception $eventException) {
                    Log::warning('TransactionCompleted event dispatch failed', [
                        'transaction_id' => $transaction->id,
                        'error' => $eventException->getMessage(),
                    ]);
                }
            }

            $transaction = $transaction->fresh();

            // Sent again now it is settled: the first send was a sale nobody
            // had paid for yet.
            $this->queueSaleForCloud($transaction);

            return $transaction;
        });
    }

    /**
     * Record one or more payment legs against a sale and settle it.
     *
     * processTransactionPayment() takes one payment for the whole sale and
     * runs it through PaymentService. A till needs split tender — half cash,
     * half card — so each leg is written here as its own payments row against
     * the same transaction_id, which is what that table has always been shaped
     * for.
     *
     * Every leg is assumed already taken: cash is in the drawer, a card leg
     * has been verified against the provider by the caller before it gets
     * here. Nothing in this method charges anybody.
     *
     * Each leg: method, amount (the full amount charged on that leg, tip
     * included), tip_amount, tendered, provider, provider_payment_id,
     * reference, metadata.
     *
     * @param  array<int, array<string, mixed>>  $legs
     * @param  array<string, mixed>  $context  staff_id, terminal_id, membership_id, move_stock
     */
    public function recordPaymentLegs(Transaction $transaction, array $legs, array $context = []): Transaction
    {
        $legs = array_values(array_filter($legs, static fn ($leg): bool => is_array($leg)));

        if ($legs === []) {
            throw new \RuntimeException('That sale has no payment on it.');
        }

        $total = round((float) $transaction->total_amount, 2);
        $towardGoods = 0.0;
        $tipTotal = 0.0;
        $allCash = true;
        // What the customer actually handed over in cash, and what the card
        // legs covered — both needed to work the change out below.
        $cashTendered = 0.0;
        $cashTips = 0.0;
        $cardTowardGoods = 0.0;

        foreach ($legs as $leg) {
            $amount = round((float) ($leg['amount'] ?? 0), 2);
            $tip = max(0.0, round((float) ($leg['tip_amount'] ?? 0), 2));

            if ($amount <= 0) {
                throw new \RuntimeException('One of the payments is for nothing. Check the amounts.');
            }

            $towardGoods += round($amount - $tip, 2);
            $tipTotal += $tip;

            if ((string) ($leg['method'] ?? '') !== 'cash') {
                $allCash = false;
                $cardTowardGoods += round($amount - $tip, 2);

                continue;
            }

            // A leg with no tendered figure is a cashier recording the money
            // taken rather than the note handed over, which is how the kiosk
            // and hand-built payloads have always arrived.
            $cashTendered += isset($leg['tendered'])
                ? round((float) $leg['tendered'], 2)
                : $amount;
            $cashTips += $tip;
        }

        // The epsilons matter: these are floats, and a legitimate exact
        // payment can land a hair under the total.
        if ($towardGoods + 0.0001 < $total) {
            throw TransactionException::insufficientPayment();
        }

        // Paying over the total is change owed, which only cash can give.
        if ($towardGoods > $total + 0.0001 && ! $allCash) {
            throw new \RuntimeException('A card payment cannot be more than the sale. Check the amounts.');
        }

        // CHANGE IS MONEY LEAVING THE DRAWER, so it can only ever be the cash
        // the customer handed over less what their cash had to cover: the part
        // of the sale the card legs did not pay for, plus any tip on the cash.
        // Working it off the recorded payment AMOUNTS instead meant a sale the
        // server priced below the till's quote booked the difference as change
        // — and left an honest overpayment showing 0.00 back, because the leg
        // amount always equalled the total. processTransactionPayment, the
        // single-payment path, has always taken it from the tender; now both
        // do. A split that takes cash first gets its change back too.
        $cashOwed = round(max(0.0, $total - $cardTowardGoods) + $cashTips, 2);
        $change = round(max(0.0, $cashTendered - $cashOwed), 2);

        return DB::transaction(function () use ($transaction, $legs, $context, $total, $tipTotal, $change) {
            $remaining = $total;

            foreach ($legs as $leg) {
                $method = (string) ($leg['method'] ?? 'cash');
                $amount = round((float) ($leg['amount'] ?? 0), 2);
                $tip = max(0.0, round((float) ($leg['tip_amount'] ?? 0), 2));
                $goodsPortion = round(min(max(0.0, $amount - $tip), max(0.0, $remaining)), 2);
                $remaining = round($remaining - $goodsPortion, 2);

                $isCash = $method === 'cash';
                $tendered = $isCash && isset($leg['tendered'])
                    ? round((float) $leg['tendered'], 2)
                    : ($isCash ? $amount : null);

                // Only a card can be a Stripe payment. A bank transfer or
                // "other" leg saved as Stripe had its refund sent to Stripe,
                // which has no payment to give back, so it was refused.
                $isCard = $method === 'card' || $method === 'card_present';

                $payment = new Payment();
                // Several of these columns are real but missing from
                // Payment::$fillable, so mass assignment would drop them
                // without a word.
                $payment->forceFill(array_filter([
                    'gym_id' => (int) $transaction->gym_id,
                    'transaction_id' => (int) $transaction->id,
                    'membership_id' => $context['membership_id'] ?? $transaction->membership_id,
                    'user_id' => $transaction->user_id,
                    'payment_method' => $method,
                    'payment_provider' => (string) ($leg['provider'] ?? ($isCard ? 'stripe' : 'manual')),
                    'provider_payment_id' => $leg['provider_payment_id'] ?? null,
                    'payment_type' => 'one_time',
                    'amount' => $amount,
                    'currency' => (string) ($transaction->currency ?: 'GBP'),
                    'status' => 'succeeded',
                    'processed_at' => now(),
                    'processed_by' => $context['staff_id'] ?? null,
                    'terminal_id' => $context['terminal_id'] ?? $transaction->terminal_id,
                    'cash_received' => $tendered,
                    // The leg's amount carries its tip, and the tip stays in
                    // the drawer, so it is not handed back. Leaving it out
                    // here recorded 10.00 change on a 10.00 sale with a 1.00
                    // tip paid with a 20.00 note, when 9.00 went back.
                    'cash_change' => $isCash && $tendered !== null ? max(0.0, round($tendered - $goodsPortion - $tip, 2)) : null,
                    'card_brand' => $leg['card_brand'] ?? null,
                    'card_last_four' => $leg['card_last_four'] ?? null,
                    'idempotency_key' => $leg['idempotency_key'] ?? null,
                    'metadata' => array_filter([
                        'transaction_id' => (int) $transaction->id,
                        'tip_amount' => $tip > 0 ? $tip : null,
                        'reference' => $leg['reference'] ?? null,
                    ] + (is_array($leg['metadata'] ?? null) ? $leg['metadata'] : []), static fn ($value): bool => $value !== null),
                ], static fn ($value): bool => $value !== null));
                $payment->save();
            }

            $transaction->update([
                'payment_status' => 'paid',
                'status' => 'completed',
                'amount_paid' => $total,
                'amount_due' => 0,
                'change_given' => $change,
                // The till puts the tip on the sale when it creates it AND on
                // the leg that charged it. They are the same money, so take
                // the larger rather than adding one to the other.
                'tip_amount' => round(max((float) $transaction->tip_amount, $tipTotal), 2),
                'completed_at' => now(),
                'is_held' => false,
            ]);

            $transaction->refresh();

            if ($context['move_stock'] ?? true) {
                $this->updateInventory($transaction);
            }

            try {
                event(new TransactionCompleted($transaction));
            } catch (\Exception $eventException) {
                Log::warning('TransactionCompleted event dispatch failed', [
                    'transaction_id' => $transaction->id,
                    'error' => $eventException->getMessage(),
                ]);
            }

            $transaction = $transaction->fresh();

            // Split tender: the legs are rows of their own, and they only
            // exist as of now.
            $this->queueSaleForCloud($transaction);

            return $transaction;
        });
    }

    /**
     * Void a transaction
     */
    public function voidTransaction(Transaction $transaction, string $reason, int $staffId): Transaction
    {
        if ($transaction->isVoided()) {
            throw TransactionException::alreadyVoided();
        }

        if ($transaction->isPaid()) {
            // Need to process refund
            throw TransactionException::cannotVoidPaid();
        }

        return DB::transaction(function () use ($transaction, $reason, $staffId) {
            $transaction->update([
                'status' => 'voided',
                'voided_at' => now(),
                'voided_by' => $staffId,
                'void_reason' => $reason,
            ]);

            Log::info('Transaction voided', [
                'transaction_id' => $transaction->id,
                'reason' => $reason,
                'voided_by' => $staffId,
            ]);

            $transaction = $transaction->fresh();

            $this->queueSaleForCloud($transaction);

            return $transaction;
        });
    }

    /**
     * Refund a transaction
     */
    public function refundTransaction(
        Transaction $transaction,
        array $itemsToRefund,
        string $reason,
        int $staffId
    ): Transaction {
        if (!$transaction->isPaid()) {
            throw TransactionException::notPaidCannotRefund();
        }

        return DB::transaction(function () use ($transaction, $itemsToRefund, $reason, $staffId) {
            $refundAmount = 0;
            $fullyRefunded = true;

            foreach ($transaction->items as $item) {
                $refundQty = $itemsToRefund[$item->id] ?? 0;
                
                if ($refundQty > 0) {
                    $itemRefundAmount = ($item->line_total / $item->quantity) * $refundQty;
                    $refundAmount += $itemRefundAmount;

                    if ($refundQty < $item->quantity) {
                        $fullyRefunded = false;
                    }

                    // Restore inventory
                    if ($item->product_id) {
                        $this->productService->adjustStock(
                            $item->product_id,
                            $refundQty,
                            'refund',
                            "Refund from transaction {$transaction->transaction_number}"
                        );
                    }
                } else {
                    $fullyRefunded = false;
                }
            }

            // Process refund payment
            if ($refundAmount > 0) {
                $this->paymentService->processRefund(
                    $transaction->id,
                    $refundAmount,
                    $reason,
                    User::query()->withoutGlobalScopes()->find($staffId)
                );

                // Read the sale again: the refund can write its own note on it
                // (taking back a membership a till sale paid for), and the
                // note below, added to the copy read before, would wipe it.
                $transaction->refresh();
            }

            // transactions has no refunded_at / refunded_by / refund_reason /
            // refund_amount column. Those four used to be written here and
            // Laravel discarded every one of them without complaint, so the
            // amount, the moment and the person were all lost. The refund
            // itself lives on the payments row PaymentService wrote; the
            // staff note is what a person reads on the sale.
            $transaction->update([
                'status' => $fullyRefunded ? 'refunded' : 'partially_refunded',
                'staff_notes' => $this->appendStaffNote($transaction, sprintf(
                    'Refunded %s%s',
                    number_format($refundAmount, 2),
                    trim($reason) !== '' ? ' — '.trim($reason) : ''
                ), $staffId),
            ]);

            Log::info('Transaction refunded', [
                'transaction_id' => $transaction->id,
                'refund_amount' => $refundAmount,
                'fully_refunded' => $fullyRefunded,
            ]);

            $transaction = $transaction->fresh();

            // The refund itself is a payments row, which goes up with the
            // sale it belongs to.
            $this->queueSaleForCloud($transaction);

            return $transaction;
        });
    }

    /**
     * Get transaction by ID or number
     */
    public function getTransaction(string $identifier, int $gymId): ?Transaction
    {
        return Transaction::forGym($gymId)
            ->where(function ($query) use ($identifier) {
                $query->where('id', $identifier)
                    ->orWhere('uuid', $identifier)
                    ->orWhere('transaction_number', $identifier);
            })
            ->with(['items', 'customer', 'processedBy', 'payments'])
            ->first();
    }

    /**
     * Get recent transactions
     */
    public function getRecentTransactions(
        int $gymId,
        int $limit = 50,
        ?string $status = null
    ): Collection {
        $query = Transaction::forGym($gymId)
            ->with(['customer:id,name', 'processedBy:id,name'])
            ->orderBy('created_at', 'desc')
            ->limit($limit);

        if ($status) {
            $query->where('status', $status);
        }

        return $query->get();
    }

    /**
     * Get daily summary
     */
    public function getDailySummary(int $gymId, ?Carbon $date = null): array
    {
        $date = $date ?? now();

        $transactions = Transaction::forGym($gymId)
            ->whereDate('created_at', $date)
            ->where('status', 'completed')
            ->get();

        $byPaymentMethod = $transactions->groupBy('payment_method')
            ->map(fn($group) => [
                'count' => $group->count(),
                'total' => $group->sum('total_amount'),
            ]);

        $topProducts = TransactionItem::whereIn('transaction_id', $transactions->pluck('id'))
            ->where('item_type', 'product')
            ->selectRaw('name, SUM(quantity) as total_qty, SUM(line_total) as total_revenue')
            ->groupBy('name')
            ->orderByDesc('total_revenue')
            ->limit(10)
            ->get();

        return [
            'date' => $date->toDateString(),
            'total_transactions' => $transactions->count(),
            'total_revenue' => $transactions->sum('total_amount'),
            'total_tax' => $transactions->sum('tax_amount'),
            'total_discounts' => $transactions->sum('discount_amount'),
            'average_transaction' => $transactions->count() > 0 
                ? $transactions->sum('total_amount') / $transactions->count() 
                : 0,
            'by_payment_method' => $byPaymentMethod,
            'top_products' => $topProducts,
        ];
    }

    /**
     * Search transactions
     */
    public function searchTransactions(int $gymId, array $filters): Collection
    {
        $query = Transaction::forGym($gymId)
            ->with(['customer:id,name,email', 'processedBy:id,name']);

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('transaction_number', 'like', "%{$search}%")
                  ->orWhereHas('customer', fn($cq) => 
                      $cq->where('name', 'like', "%{$search}%")
                         ->orWhere('email', 'like', "%{$search}%")
                  );
            });
        }

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['payment_method'])) {
            $query->where('payment_method', $filters['payment_method']);
        }

        if (!empty($filters['from_date'])) {
            $query->whereDate('created_at', '>=', $filters['from_date']);
        }

        if (!empty($filters['to_date'])) {
            $query->whereDate('created_at', '<=', $filters['to_date']);
        }

        if (!empty($filters['min_amount'])) {
            $query->where('total_amount', '>=', $filters['min_amount']);
        }

        if (!empty($filters['max_amount'])) {
            $query->where('total_amount', '<=', $filters['max_amount']);
        }

        if (!empty($filters['staff_id'])) {
            $query->where('processed_by', $filters['staff_id']);
        }

        return $query->orderBy('created_at', 'desc')
            ->paginate($filters['per_page'] ?? 25);
    }

    /**
     * Generate receipt data
     */
    public function generateReceipt(Transaction $transaction): array
    {
        $gym = $transaction->gym;

        return [
            'transaction_number' => $transaction->transaction_number,
            'date' => $transaction->created_at->format('d/m/Y H:i'),
            // The gyms table has no full_address or vat_number column, so
            // both always came back empty. These are the ones the gym gave
            // under POS > Receipts, falling back to its own address lines.
            'gym' => [
                'name' => $gym->name,
                'address' => \App\Support\Billing\GymReceiptSettings::address($gym) ?: null,
                'phone' => \App\Support\Billing\GymReceiptSettings::phone($gym) ?: null,
                'vat_number' => \App\Support\Billing\GymReceiptSettings::taxNumber($gym) ?: null,
                // "VAT no." unless the gym calls its tax something else.
                'tax_number_label' => \App\Support\Billing\GymReceiptSettings::taxLabel($gym).' no.',
            ],
            'customer' => $transaction->customer ? [
                'name' => $transaction->customer->name,
                'membership_number' => $transaction->customer->membership_number,
            ] : null,
            'staff' => $transaction->processedBy?->name,
            // Every amount in the sale's own currency. The lines are written
            // through the sale: their own accessors look it up once per line.
            'items' => $transaction->items->map(fn($item) => [
                'name' => $item->name,
                'quantity' => $item->quantity,
                'unit_price' => $transaction->formatMoney($item->unit_price),
                'total' => $transaction->formatMoney($item->line_total),
            ])->toArray(),
            'subtotal' => $transaction->formatted_subtotal,
            'tax' => $transaction->formatted_tax_amount,
            'discount' => $transaction->formatted_discount_amount,
            'total' => $transaction->formatted_total_amount,
            'payment_method' => $transaction->payment_method_display,
            'amount_tendered' => $transaction->amount_tendered
                ? $transaction->formatMoney($transaction->amount_tendered)
                : null,
            'change' => $transaction->change_given
                ? $transaction->formatMoney($transaction->change_given)
                : null,
        ];
    }

    // Helper methods

    protected function processItems(int $gymId, array $items, ?User $customer): array
    {
        $processed = [];

        foreach ($items as $item) {
            $quantity = (int) ($item['quantity'] ?? 0);

            if (!empty($item['product_id'])) {
                $product = Product::where('id', $item['product_id'])
                    ->where('gym_id', $gymId)
                    ->firstOrFail();

                if (!$product->hasStock($quantity)) {
                    throw TransactionException::insufficientStock($product->name);
                }

                // Whole pence, exactly as PosCartPricingService works it out,
                // so a basket rung at the kiosk and the same basket rung at
                // the desk store the same figures. In floats the VAT inside a
                // GBP 10.17 inclusive line came to 1.69 at one till and 1.70
                // at the other.
                $baseUnitMinor = PosMoney::toMinor((float) $product->price);
                $chargedUnitMinor = $customer
                    ? PosMoney::toMinor((float) $product->getPriceForUser($customer))
                    : $baseUnitMinor;

                // Keep item math compatible with TransactionItem's boot logic:
                // - unit_price is the list/base price
                // - discount_amount is the per-line discount
                $lineSubtotalMinor = $baseUnitMinor * $quantity;
                $lineDiscountMinor = max(0, ($baseUnitMinor - $chargedUnitMinor) * $quantity);

                $taxRate = (float) $product->tax_rate;
                $taxableMinor = max(0, $lineSubtotalMinor - $lineDiscountMinor);

                $taxMinor = $product->price_includes_tax
                    ? PosMoney::taxFromGross($taxableMinor, $taxRate)
                    : PosMoney::taxOnNet($taxableMinor, $taxRate);

                $lineTotalMinor = $product->price_includes_tax
                    ? $taxableMinor
                    : ($taxableMinor + $taxMinor);

                $baseUnitPrice = PosMoney::toMajor($baseUnitMinor);
                $lineSubtotal = PosMoney::toMajor($lineSubtotalMinor);
                $lineDiscount = PosMoney::toMajor($lineDiscountMinor);
                $taxAmount = PosMoney::toMajor($taxMinor);
                $lineTotal = PosMoney::toMajor($lineTotalMinor);

                $processed[] = [
                    'product_id' => $product->id,
                    'membership_plan_id' => null,
                    'class_booking_id' => null,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'description' => $product->description,
                    'item_type' => 'product',
                    'quantity' => $quantity,
                    'unit_price' => $baseUnitPrice,
                    'tax_rate' => $taxRate,
                    // Which money this line is in: the shelf price with the
                    // tax inside it, or a net price the tax goes on top of.
                    // createTransaction needs it to re-derive the tax after a
                    // whole-sale discount comes off.
                    'price_includes_tax' => (bool) $product->price_includes_tax,
                    'tax_amount' => $taxAmount,
                    'discount_amount' => $lineDiscount,
                    'line_subtotal' => $lineSubtotal,
                    'line_total' => $lineTotal,
                    'notes' => null,
                ];

                continue;
            }

            // Custom / membership / class item. The line says whether its
            // price already has the tax inside it; nothing said means a net
            // price, which is how these have always arrived.
            $unitMinor = PosMoney::toMinor($item['unit_price'] ?? 0);
            $lineSubtotalMinor = $unitMinor * $quantity;
            $lineDiscountMinor = PosMoney::toMinor($item['discount_amount'] ?? 0);

            $taxRate = (float) ($item['tax_rate'] ?? 0);
            $includesTax = filter_var($item['price_includes_tax'] ?? false, FILTER_VALIDATE_BOOL);
            $taxableMinor = max(0, $lineSubtotalMinor - $lineDiscountMinor);
            $taxMinor = $includesTax
                ? PosMoney::taxFromGross($taxableMinor, $taxRate)
                : PosMoney::taxOnNet($taxableMinor, $taxRate);
            $lineTotalMinor = $includesTax ? $taxableMinor : ($taxableMinor + $taxMinor);

            $unitPrice = PosMoney::toMajor($unitMinor);
            $lineSubtotal = PosMoney::toMajor($lineSubtotalMinor);
            $lineDiscount = PosMoney::toMajor($lineDiscountMinor);
            $taxAmount = PosMoney::toMajor($taxMinor);
            $lineTotal = PosMoney::toMajor($lineTotalMinor);

            $processed[] = [
                'product_id' => null,
                'membership_plan_id' => $item['membership_plan_id'] ?? null,
                'class_booking_id' => $item['class_booking_id'] ?? null,
                'name' => $item['name'],
                'sku' => null,
                'description' => $item['description'] ?? null,
                'item_type' => $item['item_type'] ?? 'custom',
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'tax_rate' => $taxRate,
                'price_includes_tax' => $includesTax,
                'tax_amount' => $taxAmount,
                'discount_amount' => $lineDiscount,
                'line_subtotal' => $lineSubtotal,
                'line_total' => $lineTotal,
                'notes' => $item['notes'] ?? null,
            ];
        }

        return $processed;
    }

    /**
     * Add a stamped line to a sale's staff notes without losing what is
     * already there.
     */
    public function appendStaffNote(Transaction $transaction, string $line, ?int $staffId = null): string
    {
        $line = trim($line);
        if ($line === '') {
            return (string) ($transaction->staff_notes ?? '');
        }

        $who = '';
        if ($staffId !== null && $staffId > 0) {
            $name = trim((string) (User::query()->whereKey($staffId)->value('name') ?? ''));
            $who = $name !== '' ? ' '.$name : '';
        }

        $entry = sprintf('[%s%s] %s', now()->format('Y-m-d H:i'), $who, $line);
        $existing = trim((string) ($transaction->staff_notes ?? ''));

        return $existing === '' ? $entry : $existing."\n".$entry;
    }

    /**
     * The currency a sale is recorded in.
     *
     * A caller may pass one (a refund copies the original sale's), otherwise
     * it is the gym's own trading currency.
     */
    protected function resolveCurrency(int $gymId, ?string $override = null): string
    {
        $override = strtoupper(trim((string) $override));
        if (preg_match('/^[A-Z]{3}$/', $override) === 1) {
            return $override;
        }

        $currency = strtoupper(trim((string) (Gym::query()
            ->withoutGlobalScopes()
            ->whereKey($gymId)
            ->value('currency') ?? '')));

        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'GBP';
    }

    protected function generateTransactionNumber(int $gymId): string
    {
        $date = now()->format('Ymd');
        $count = Transaction::where('gym_id', $gymId)
            ->whereDate('created_at', now())
            ->count() + 1;

        return sprintf('TXN-%d-%s-%04d', $gymId, $date, $count);
    }

    protected function updateInventory(Transaction $transaction): void
    {
        foreach ($transaction->items as $item) {
            if ($item->product_id) {
                $this->productService->adjustStock(
                    $item->product_id,
                    -$item->quantity,
                    'sale',
                    "Transaction {$transaction->transaction_number}"
                );
            }
        }
    }
}
