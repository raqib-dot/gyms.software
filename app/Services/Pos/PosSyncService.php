<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Exceptions\MembershipException;
use App\Exceptions\PriceMismatchException;
use App\Exceptions\TransactionException;
use App\Models\Gym;
use App\Models\PosOfflineDevice;
use App\Models\PosOfflineEvent;
use App\Models\PosPrintJob;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ProductService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Keeping a till and the server in step when the network is not reliable.
 *
 * The till never waits for us. It writes what it did into a queue on the
 * device and sends the queue up when it can, so the same thing can arrive
 * twice: once from the send that worked but whose reply was lost, once from
 * the retry. Every queued item carries an id the device made, and that id is
 * claimed in pos_offline_events before any other work happens. The second copy
 * finds the claim and is answered 'duplicate' instead of ringing the sale up
 * again.
 *
 * Three words of the answer are load-bearing, because the till acts on them:
 *   applied   — done. Drop it from the queue.
 *   duplicate — already done. Drop it from the queue.
 *   conflict  — this will never work. Drop it and tell the cashier why.
 *   error     — something went wrong here. Keep it and send it again later.
 *
 * So anything we cannot make sense of — including the event types a tablet
 * still running an old build might be holding — is accepted and dropped rather
 * than refused. One item this server has never heard of must not be able to
 * stop every sale queued behind it from ever arriving.
 */
class PosSyncService
{
    /** The only queued item that moves money. */
    public const EVENT_SALE_CHECKOUT = 'sale.checkout';

    /**
     * Things the till tells us about the cart as the cashier works. They are
     * recorded so the sync log has a history, but the cart itself lives on the
     * device until it is paid for, so there is nothing to write.
     */
    public const CART_EVENT_PREFIXES = ['cart.', 'order.'];

    public function __construct(
        private readonly PosSaleService $sales,
        private readonly PosOrderNumberService $orderNumbers,
        private readonly PosSnapshotService $snapshots,
        private readonly PosManagerApprovals $approvals,
    ) {}

    // ─────────────────────────────────────────────────────────────────────
    // The device roster
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Write down that we heard from this device, and what it is still holding.
     *
     * @param  array{client: string, device_id: string, label?: ?string, pending?: ?int, status?: ?string}  $meta
     */
    public function rememberDevice(Gym $gym, PosRegister $register, array $meta): PosOfflineDevice
    {
        $clientId = $this->shortString($meta['client'] ?? '', 64);
        $deviceId = $this->shortString($meta['device_id'] ?? '', 64) ?: $clientId;

        if ($clientId === '') {
            // Every till the register ships names itself, so this only happens
            // when something else is calling. Keep a row anyway rather than
            // losing the sale that comes with it.
            $clientId = 'unknown';
            $deviceId = $deviceId ?: 'unknown';
        }

        $device = PosOfflineDevice::query()
            ->forGym((int) $gym->id)
            ->where('client_id', $clientId)
            ->where('device_id', $deviceId)
            ->first();

        $attributes = [
            'gym_id' => (int) $gym->id,
            'pos_register_id' => (int) $register->id,
            'client_id' => $clientId,
            'device_id' => $deviceId,
            'last_seen_at' => now(),
        ];

        $label = $this->shortString($meta['label'] ?? '', 191);
        if ($label !== '') {
            $attributes['label'] = $label;
        }

        if (array_key_exists('pending', $meta) && $meta['pending'] !== null) {
            $attributes['pending_outbox_count'] = max(0, (int) $meta['pending']);
        }

        if (! empty($meta['status'])) {
            $attributes['sync_status'] = (string) $meta['status'];
        }

        if ($device instanceof PosOfflineDevice) {
            $device->forceFill($attributes)->save();

            return $device;
        }

        try {
            return PosOfflineDevice::query()->create($attributes + [
                'pending_outbox_count' => $attributes['pending_outbox_count'] ?? 0,
                'sync_status' => $attributes['sync_status'] ?? PosOfflineDevice::STATUS_IDLE,
            ]);
        } catch (QueryException $e) {
            if (! $this->isDuplicateKey($e)) {
                throw $e;
            }

            // Two tabs registered the same device at the same instant.
            $device = PosOfflineDevice::query()
                ->forGym((int) $gym->id)
                ->where('client_id', $clientId)
                ->where('device_id', $deviceId)
                ->firstOrFail();

            $device->forceFill($attributes)->save();

            return $device;
        }
    }

    /**
     * Which word describes where this device stands after a flush.
     */
    public function deviceStatusFor(int $pendingCount, bool $hadError): string
    {
        if ($hadError) {
            return PosOfflineDevice::STATUS_ERROR;
        }

        return $pendingCount > 0
            ? PosOfflineDevice::STATUS_BEHIND
            : PosOfflineDevice::STATUS_IDLE;
    }

    // ─────────────────────────────────────────────────────────────────────
    // The snapshot
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Everything the till needs to serve a customer with no network at all.
     *
     * This is always the whole catalogue, never a delta. The till replaces its
     * product list with whatever comes back, so sending only what changed
     * would empty the grid on the second visit of the day.
     *
     * @return array<string, mixed>
     */
    public function snapshot(Gym $gym, PosRegister $register): array
    {
        $session = $this->openShift($register);

        return [
            'cursor' => $this->cursor(),
            'generated_at' => now()->toIso8601String(),
            'gym' => $this->gymBlock($gym),
            'register' => $this->registerBlock($register, $session),
            'categories' => $this->categoryRows($gym),
            'products' => $this->productRows($gym, $this->snapshots->showsTaxSeparately($gym, $register)),
            // The memberships the desk can sell, and the stamp the till
            // compares against catalogVersion() to know this list has moved on.
            'membership_plans' => $this->snapshots->membershipPlans($gym),
            'catalog_version' => $this->snapshots->catalogVersion($gym),
            'receipt' => $this->receiptBranding($gym, $register),
            'operations_summary' => $this->operationsSummary($gym, $register),
        ];
    }

    /**
     * Where the till has read up to. Seconds since the epoch: it only ever
     * goes up, which is all the till asks of it.
     */
    public function cursor(?Carbon $at = null): int
    {
        return (int) ($at ?? Carbon::now())->getTimestamp();
    }

    /**
     * The stamp on what the till sells. See PosSnapshotService::catalogVersion().
     */
    public function catalogVersion(Gym $gym): string
    {
        return $this->snapshots->catalogVersion($gym);
    }

    /**
     * What has changed on the server since the till last looked.
     *
     * @return array<string, mixed>
     */
    public function changesSince(Gym $gym, PosRegister $register, int $cursor): array
    {
        // A till that has never pulled asks from zero. Answering with every
        // row the gym has ever had helps nobody, so treat that as "nothing to
        // catch up on" — the snapshot it booted with is already current.
        if ($cursor <= 0) {
            return [
                'products' => [],
                'removed_product_ids' => [],
                'categories' => [],
                'sales' => [],
            ];
        }

        $since = Carbon::createFromTimestamp($cursor);
        $showTax = $this->snapshots->showsTaxSeparately($gym, $register);

        $products = Product::query()
            ->forGym((int) $gym->id)
            ->forPos()
            ->where('updated_at', '>=', $since)
            ->orderBy('id')
            ->limit(500)
            ->get()
            ->map(fn (Product $product): array => $this->productRow($product, $showTax))
            ->all();

        // A product that was deleted, deactivated or taken off the till is one
        // the grid has to stop showing.
        $removed = Product::query()
            ->withTrashed()
            ->forGym((int) $gym->id)
            ->where('updated_at', '>=', $since)
            ->where(function ($query): void {
                $query->whereNotNull('deleted_at')
                    ->orWhere('is_active', false)
                    ->orWhere('show_on_pos', false);
            })
            ->orderBy('id')
            ->limit(500)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $categories = ProductCategory::query()
            ->forGym((int) $gym->id)
            ->where('updated_at', '>=', $since)
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->map(fn (ProductCategory $category): array => $this->categoryRow($category))
            ->all();

        // Sales on this till that somebody else has since touched — a refund
        // taken at the office, a parked bill another desk finished.
        $sales = Transaction::query()
            ->forGym((int) $gym->id)
            ->where('pos_register_id', (int) $register->id)
            ->where('updated_at', '>=', $since)
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'receipt_number', 'transaction_number', 'status', 'total_amount', 'is_held', 'updated_at'])
            ->map(static fn (Transaction $sale): array => [
                'id' => (int) $sale->id,
                'receipt_number' => $sale->receipt_number !== null ? (string) $sale->receipt_number : null,
                'transaction_number' => (string) $sale->transaction_number,
                'status' => (string) $sale->status,
                'total' => round((float) $sale->total_amount, 2),
                'is_held' => (bool) $sale->is_held,
                'updated_at' => optional($sale->updated_at)->toIso8601String(),
            ])
            ->all();

        return [
            'products' => $products,
            'removed_product_ids' => $removed,
            'categories' => $categories,
            'sales' => $sales,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────
    // The queue
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Apply one queued item and say what became of it.
     *
     * @param  array<string, mixed>  $event  the envelope the till sent
     * @param  array<string, mixed>  $options  can_discount, session
     * @return array<string, mixed>  the ack, exactly as the till reads it
     */
    public function applyEvent(
        Gym $gym,
        PosRegister $register,
        User $staff,
        ?PosOfflineDevice $device,
        array $event,
        array $options = []
    ): array {
        $eventId = $this->shortString($event['event_id'] ?? '', 64);
        $eventType = $this->shortString($event['event_type'] ?? '', 64);

        if ($eventId === '') {
            // Nothing to match a retry against, so this can never be made
            // safe. Refusing it outright would park the till's queue, so it
            // is accepted and dropped instead.
            return [
                'event_id' => '',
                'status' => PosOfflineEvent::STATUS_CONFLICT,
                'error' => 'One queued item had no id and could not be recorded.',
            ];
        }

        $payload = is_array($event['payload'] ?? null) ? $event['payload'] : [];

        [$row, $isReplay] = $this->claim($gym, $register, $device, $eventId, $eventType, $event, $payload);

        if ($isReplay) {
            $settled = $this->ackFromRow($row);
            if ($settled !== null) {
                return $settled;
            }
            // The first attempt never finished. Fall through and try again —
            // the sale itself is protected by its own client_sale_id.
        }

        if ($eventType !== self::EVENT_SALE_CHECKOUT) {
            // Everything else is a note about what the cashier was doing.
            // That includes event types this server has never heard of: a
            // tablet that has not been opened since an older build can still
            // be holding them, and one of those must not be able to stop the
            // sales queued behind it from ever arriving.
            return $this->settle($row, PosOfflineEvent::STATUS_APPLIED);
        }

        try {
            return $this->applySaleCheckout($gym, $register, $staff, $row, $payload, $options);
        } catch (QueryException $e) {
            if ($this->isDuplicateKey($e)) {
                // Two flushes raced on the same sale. The other one won.
                $existing = $this->sales->findByClientSaleId(
                    (int) $gym->id,
                    $this->clientSaleIdFrom($payload)
                );

                if ($existing instanceof Transaction) {
                    return $this->settle($row, PosOfflineEvent::STATUS_DUPLICATE, null, $existing);
                }
            }

            Log::error('POS offline sale could not be recorded.', [
                'gym_id' => (int) $gym->id,
                'pos_register_id' => (int) $register->id,
                'event_id' => $eventId,
                'exception' => $e->getMessage(),
            ]);

            return $this->settle(
                $row,
                PosOfflineEvent::STATUS_ERROR,
                'The sale could not be saved. It will be sent again.'
            );
        } catch (\Throwable $e) {
            Log::error('POS offline sale could not be recorded.', [
                'gym_id' => (int) $gym->id,
                'pos_register_id' => (int) $register->id,
                'event_id' => $eventId,
                'exception' => $e->getMessage(),
            ]);

            return $this->settle(
                $row,
                PosOfflineEvent::STATUS_ERROR,
                'The sale could not be saved. It will be sent again.'
            );
        }
    }

    /**
     * Ring up a sale that the till took while it was on its own.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function applySaleCheckout(
        Gym $gym,
        PosRegister $register,
        User $staff,
        PosOfflineEvent $row,
        array $payload,
        array $options
    ): array {
        $validator = Validator::make(
            $this->dropEmptyPaymentLegs($payload),
            PosSaleService::tillRules(),
            // The cashier reads whichever of these comes back, so the few
            // that a real queued sale could actually trip are spelled out
            // rather than left to the framework's own wording.
            PosSaleService::cartMessages() + [
                'items.required' => 'That sale came through with nothing on it.',
                'items.max' => 'That sale had too many lines on it to record.',
                'payments.*.method.in' => 'That sale used a way of paying this till does not handle.',
                'customer_id.exists' => 'The member on that sale is no longer on the system.',
            ]
        );

        if ($validator->fails()) {
            // This payload will never be accepted, however many times it is
            // sent, so say so and let the till stop trying.
            return $this->settle(
                $row,
                PosOfflineEvent::STATUS_CONFLICT,
                (string) $validator->errors()->first()
            );
        }

        /** @var array<string, mixed> $validated */
        $validated = $validator->validated();

        $normalised = $this->sales->normaliseTillPayload($validated);
        $input = $normalised['input'];
        $context = $normalised['context'];

        // A cashier who cannot give discounts needs a manager's approval, the
        // same one-use approval the card checkout reads. This path used to
        // ignore approvals, so an approved cash sale was refused as a
        // conflict and never recorded.
        $needsApproval = $this->carriesDiscount($input) && ! ($options['can_discount'] ?? false);

        if ($needsApproval) {
            // A sale already on file used its approval when it went in. A
            // second copy of it is a duplicate, not a sale to refuse.
            $existing = $this->sales->findByClientSaleId((int) $gym->id, $context['client_sale_id'] ?? null);
            if ($existing instanceof Transaction) {
                return $this->settle($row, PosOfflineEvent::STATUS_DUPLICATE, null, $existing);
            }
        }

        // A card leg that came up the offline queue carries no proof: nothing
        // here has spoken to Stripe about it. Keep the reference so the money
        // can be matched by hand, but never record it as a provider payment.
        $context['payments'] = $this->stripUnverifiedCardProof($context['payments'] ?? []);

        $context['source'] = 'pos';
        $context['terminal_id'] = $register->code !== null ? (string) $register->code : null;
        $context['pos_register_id'] = (int) $register->id;
        $context['pos_register_session_id'] = $this->resolveSessionId(
            $gym,
            $register,
            $context['pos_register_session_id'] ?? null,
            $options['session'] ?? null
        );

        // This sale has already happened: the customer left with the goods
        // and the money is in the drawer. The server's count can be short
        // because another till sold from the same shelf meanwhile, or because
        // the till rang up more than its own count, which it does not stop.
        // Refusing on it dropped the sale for good and left takings, VAT and
        // the shift's cash short, so the count is allowed to go below zero.
        $context['allow_negative_stock'] = true;

        // A sale rung up offline already told the customer a number. Keep it,
        // and push the counter past it so the next sale on the network does
        // not hand the same number to somebody else.
        $carried = $this->carriedOrderNumber($payload);
        if ($carried > 0) {
            $context['carry_order_number'] = (string) $carried;
            $context['allocate_order_number'] = false;
        }

        // The approval is used up right before the sale goes in, and handed
        // back below if the sale is not recorded, so a refused or retried
        // sale does not send the cashier back to the manager. The one asked
        // for each discount on the sale, from the minutes before it was rung
        // up, so two approved sales sent together each find their own.
        $approvals = [];
        if ($needsApproval) {
            $approvals = $this->approvals->spendOnDiscounts(
                $gym,
                $register,
                $staff,
                $input,
                'Discount on a queued till sale',
                rungUpAt: $this->rungUpAt($payload, $options),
            );

            if ($approvals === []) {
                return $this->settle(
                    $row,
                    PosOfflineEvent::STATUS_CONFLICT,
                    'You are not set up to take money off a sale on this till. Ask a manager to put it through.'
                );
            }
        }

        $recorded = false;

        try {
            $result = ProductService::recordingSaleAlreadyMade(
                fn (): array => $this->sales->ringUp($gym, $staff, $input, $context)
            );
            $recorded = ! ($result['duplicate'] ?? false);
        } catch (PriceMismatchException $e) {
            // The queued sale was rung at a figure the shop no longer charges.
            // A conflict rather than an error: sending it again will never
            // make the two agree, so the till stops trying and the cashier is
            // told what happened. Caught above TransactionException so the
            // wording survives plainSaleProblem's fallback.
            Log::warning('A queued POS sale was refused because the quote and the price disagreed.', [
                'gym_id' => (int) $gym->id,
                'pos_register_id' => (int) $register->id,
                'quoted_total' => $e->quotedTotal,
                'server_total' => $e->serverTotal,
            ]);

            return $this->settle($row, PosOfflineEvent::STATUS_CONFLICT, $e->getMessage());
        } catch (TransactionException $e) {
            return $this->settle($row, PosOfflineEvent::STATUS_CONFLICT, $this->plainSaleProblem($e));
        } catch (MembershipException $e) {
            // The gym's membership rules refused it (no date of birth, too
            // young, plan off sale). Sending it again changes nothing, so it
            // is a conflict the cashier is told about, not an error the till
            // keeps retrying. The money may already be in the drawer, so the
            // cashier is told not to take it twice.
            Log::warning('A queued POS membership sale was refused.', [
                'gym_id' => (int) $gym->id,
                'pos_register_id' => (int) $register->id,
                'event_id' => (string) $row->event_id,
                'error' => $e->getMessage(),
            ]);

            return $this->settle(
                $row,
                PosOfflineEvent::STATUS_CONFLICT,
                PosSaleService::plainMembershipProblem($e)
                    .' The sale was not saved. Fix this, then ring it up again. If the member already paid, do not take the money again.'
            );
        } catch (\RuntimeException $e) {
            // The pricing service throws these, already written in words a
            // cashier can act on ("One of the items is no longer on sale.").
            return $this->settle($row, PosOfflineEvent::STATUS_CONFLICT, $e->getMessage());
        } finally {
            // Refused, failed (the till sends it again) or already on file:
            // this send recorded nothing, so it used no approval.
            if (! $recorded) {
                $this->approvals->giveBack($approvals);
            }
        }

        /** @var Transaction $transaction */
        $transaction = $result['transaction'];

        if ($carried > 0) {
            $this->catchCounterUpTo($gym, $carried);
        }

        return $this->settle(
            $row,
            ($result['duplicate'] ?? false) ? PosOfflineEvent::STATUS_DUPLICATE : PosOfflineEvent::STATUS_APPLIED,
            null,
            $transaction
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // Claiming, answering
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Put this event id on the record before anything else happens.
     *
     * The row is written first on purpose. If it went in afterwards, a failure
     * part-way through would leave the id unclaimed and the retry would come
     * through as brand new work.
     *
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $payload
     * @return array{0: PosOfflineEvent, 1: bool}
     */
    private function claim(
        Gym $gym,
        PosRegister $register,
        ?PosOfflineDevice $device,
        string $eventId,
        string $eventType,
        array $event,
        array $payload
    ): array {
        $attributes = [
            'gym_id' => (int) $gym->id,
            'pos_register_id' => (int) $register->id,
            'pos_offline_device_id' => $device?->id,
            'event_id' => $eventId,
            'device_id' => $this->shortString($event['device_id'] ?? $device?->device_id ?? '', 64) ?: null,
            'sequence_no' => max(0, (int) ($event['sequence_no'] ?? 0)),
            'event_type' => $eventType !== '' ? $eventType : 'unknown',
            'payload' => $payload,
            'status' => PosOfflineEvent::STATUS_PENDING,
        ];

        try {
            return [PosOfflineEvent::query()->create($attributes), false];
        } catch (QueryException $e) {
            if (! $this->isDuplicateKey($e)) {
                throw $e;
            }
        }

        $existing = PosOfflineEvent::query()
            ->forGym((int) $gym->id)
            ->where('event_id', $eventId)
            ->first();

        if (! $existing instanceof PosOfflineEvent) {
            // The unique index fired but the row is not there — another
            // connection is still inside its own transaction. Ask the till to
            // send it again in a moment rather than risk ringing it up twice.
            throw new \RuntimeException('That sale is already being recorded.');
        }

        return [$existing, true];
    }

    /**
     * The answer for an event we have already finished with, or null when the
     * first attempt never got that far and it is safe to try again.
     *
     * @return array<string, mixed>|null
     */
    private function ackFromRow(PosOfflineEvent $row): ?array
    {
        $status = (string) $row->status;

        if ($status === PosOfflineEvent::STATUS_APPLIED || $status === PosOfflineEvent::STATUS_DUPLICATE) {
            $ack = [
                'event_id' => (string) $row->event_id,
                'status' => PosOfflineEvent::STATUS_DUPLICATE,
            ];

            if ($row->transaction_id) {
                $sale = Transaction::query()
                    ->forGym((int) $row->gym_id)
                    ->find((int) $row->transaction_id);

                if ($sale instanceof Transaction) {
                    $ack['sale_id'] = (int) $sale->id;
                    $ack['order_number'] = $this->orderNumberOf($sale);
                }
            }

            return $ack;
        }

        if ($status === PosOfflineEvent::STATUS_CONFLICT) {
            return [
                'event_id' => (string) $row->event_id,
                'status' => PosOfflineEvent::STATUS_CONFLICT,
                'error' => (string) ($row->error ?: 'That could not be recorded.'),
            ];
        }

        return null;
    }

    /**
     * Record the outcome on the event row and build the till's answer.
     *
     * @return array<string, mixed>
     */
    private function settle(
        PosOfflineEvent $row,
        string $status,
        ?string $error = null,
        ?Transaction $transaction = null
    ): array {
        $row->forceFill([
            'status' => $status,
            'error' => $error,
            'transaction_id' => $transaction?->id ?? $row->transaction_id,
            'processed_at' => now(),
        ])->save();

        $ack = [
            'event_id' => (string) $row->event_id,
            'status' => $status,
        ];

        if ($error !== null) {
            $ack['error'] = $error;
        }

        if ($transaction instanceof Transaction) {
            $ack['sale_id'] = (int) $transaction->id;
            $ack['order_number'] = $this->orderNumberOf($transaction);
        }

        return $ack;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Snapshot pieces
    // ─────────────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function gymBlock(Gym $gym): array
    {
        $currency = strtoupper(trim((string) ($gym->currency ?: 'GBP')));

        return [
            'id' => (int) $gym->id,
            'name' => (string) $gym->name,
            'currency' => $currency,
            'currency_symbol' => $this->currencySymbol($currency),
            'timezone' => (string) ($gym->timezone ?: config('app.timezone', 'UTC')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function registerBlock(PosRegister $register, ?PosRegisterSession $session): array
    {
        $session?->loadMissing('openedBy');

        return [
            'id' => (int) $register->id,
            'uuid' => (string) $register->uuid,
            'name' => (string) $register->name,
            'code' => $register->code !== null ? (string) $register->code : null,
            'is_active' => (bool) $register->is_active,
            'default_float' => round((float) $register->default_float, 2),
            'cash_confirm_required' => $register->cashConfirmRequired(),
            'tax_display' => $register->taxDisplay(),
            'enabled_payment_methods' => $register->enabledPaymentMethods(),
            'receipt_printer_id' => $register->receiptPrinterId(),

            // The shift gate reads these three by name.
            'active_session_id' => $session?->id !== null ? (int) $session->id : null,
            'session_user_id' => $session?->opened_by_user_id !== null ? (int) $session->opened_by_user_id : null,
            'session_user_name' => $session?->openedBy?->name !== null ? (string) $session->openedBy->name : null,
            'session_opened_at' => optional($session?->opened_at)->toIso8601String(),
            'session_opening_float' => $session ? round((float) $session->opening_float, 2) : null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function categoryRows(Gym $gym): array
    {
        return ProductCategory::query()
            ->forGym((int) $gym->id)
            ->where('is_active', true)
            ->orderBy('display_order')
            ->orderBy('name')
            ->get()
            ->map(fn (ProductCategory $category): array => $this->categoryRow($category))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function categoryRow(ProductCategory $category): array
    {
        return [
            'id' => (int) $category->id,
            'name' => (string) $category->name,
            'slug' => (string) $category->slug,
            'color' => $category->color !== null ? (string) $category->color : '',
            'display_order' => (int) $category->display_order,
            'is_active' => (bool) $category->is_active,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function productRows(Gym $gym, bool $showTax): array
    {
        return Product::query()
            ->forGym((int) $gym->id)
            ->forPos()
            ->orderBy('display_order')
            ->orderBy('name')
            ->get()
            ->map(fn (Product $product): array => $this->productRow($product, $showTax))
            ->all();
    }

    /**
     * One product, in the shape the grid and the cart read. The money keys are
     * kept identical to PosSnapshotService::products(), which builds the same
     * row for the page boot — the two drifting apart is what made a GBP 34.99
     * tub ring up on the tile at GBP 29.16. (The boot row carries a few extras
     * this one has no use for: description, currency and updated_at.)
     *
     * Three things about this are easy to get wrong and expensive to find later.
     *
     * Prices go up in the product's own money: the shelf price for a product
     * priced tax-inclusive, the net price for one priced net. `unit_price` is
     * that figure and `price_includes_tax` says which it is, so the till can
     * multiply the shelf price by the quantity and dig the VAT out of the
     * result. Sending a rounded net price instead is what charged GBP 104.98
     * for three GBP 34.99 tubs.
     *
     * The price and the tax rate are each spelled twice. The grid reads
     * `price` and `tax_rate`; the cart reads `unit_price` and
     * `tax_rate_percent`. Both come from the same number, so they cannot
     * disagree, and the till was not ours to rename.
     *
     * `member_price` goes up in the same money as `unit_price`, because it is
     * the figure the server will actually charge a member. Sent net, the till
     * would show a member price the sale never rings at.
     *
     * @return array<string, mixed>
     */
    private function productRow(Product $product, bool $showTax): array
    {
        $taxRate = round((float) $product->tax_rate, 2);
        $includesTax = (bool) $product->price_includes_tax;

        $nativeMinor = PosMoney::toMinor((float) $product->price);
        $grossMinor = $includesTax
            ? $nativeMinor
            : PosMoney::grossFromNet($nativeMinor, $taxRate);
        $netMinor = $includesTax
            ? PosMoney::netFromGross($nativeMinor, $taxRate)
            : $nativeMinor;

        $native = PosMoney::toMajor($nativeMinor);
        $net = PosMoney::toMajor($netMinor);
        $gross = PosMoney::toMajor($grossMinor);

        // The member price is published in the SAME money as unit_price — the
        // product's own, gross on a tax-inclusive product — because that is
        // the figure the server charges a member (see
        // Product::getPriceForUser). It is the raw column, null when unset:
        // the till works a percentage member discount out for itself from
        // member_discount_percentage, exactly as the server does.
        $memberPrice = $product->member_price !== null
            ? PosMoney::toMajor(PosMoney::toMinor((float) $product->member_price))
            : null;

        return [
            'id' => (int) $product->id,
            'name' => (string) $product->name,
            'sku' => $product->sku !== null ? (string) $product->sku : '',
            'barcode' => $product->barcode !== null ? (string) $product->barcode : '',
            'product_category_id' => $product->product_category_id !== null
                ? (int) $product->product_category_id
                : null,

            // What the tile prints. Net when the till shows a separate tax
            // line, gross when it is set to show tax-inclusive prices.
            'price' => $showTax ? $net : $gross,
            // What the cart multiplies by the quantity: the product's own
            // money, gross for a tax-inclusive product and net for a
            // tax-exclusive one. `price_includes_tax` says which, and the
            // till branches on it exactly as PosCartPricingService does.
            'unit_price' => $native,
            'price_includes_tax' => $includesTax,
            'gross_price' => $gross,
            'net_price' => $net,
            'tax_rate' => $taxRate,
            'tax_rate_percent' => $taxRate,

            'eligible_for_member_discount' => (bool) $product->eligible_for_member_discount,
            'member_price' => $memberPrice,
            'member_discount_percentage' => $product->member_discount_percentage !== null
                ? round((float) $product->member_discount_percentage, 2)
                : null,

            'track_inventory' => (bool) $product->track_inventory,
            'stock_quantity' => (int) $product->stock_quantity,
            'low_stock_threshold' => (int) $product->low_stock_threshold,
            'allow_backorder' => (bool) $product->allow_backorder,

            'display_order' => (int) $product->display_order,
            'is_active' => (bool) $product->is_active,
            'show_on_pos' => (bool) $product->show_on_pos,
            'image_url' => $product->image_path
                ? route('pos.products.image', ['product' => (int) $product->id])
                : null,
        ];
    }

    /**
     * What the gym wants on its receipts, with the gym's own details standing
     * in for anything the owner has not filled in.
     *
     * @return array<string, mixed>
     */
    private function receiptBranding(Gym $gym, PosRegister $register): array
    {
        $saved = $gym->getSetting('pos.receipt', []);
        $saved = is_array($saved) ? $saved : [];

        return [
            'print_logo' => (bool) ($saved['print_logo'] ?? false),
            'logo_data_url' => isset($saved['logo_data_url']) ? (string) $saved['logo_data_url'] : null,
            'print_company_details' => (bool) ($saved['print_company_details'] ?? true),
            'company_name' => (string) ($saved['company_name'] ?? $gym->name),
            'company_address' => (string) ($saved['company_address'] ?? $gym->full_address),
            'company_telephone' => (string) ($saved['company_telephone'] ?? ($gym->phone ?? '')),
            'vat_number' => (string) ($saved['vat_number'] ?? ''),
            'footer_text' => (string) ($saved['footer_text'] ?? ''),
            'paper_size' => (string) ($saved['paper_size'] ?? '80'),
            'show_tax' => (bool) ($saved['show_tax'] ?? true),
            'register_name' => (string) $register->name,
        ];
    }

    /**
     * The two badges in the top bar, so they are right on first paint instead
     * of after the first background poll.
     *
     * @return array<string, mixed>
     */
    private function operationsSummary(Gym $gym, PosRegister $register): array
    {
        $printJobs = ['failed' => 0, 'pending' => 0];

        $counts = PosPrintJob::query()
            ->forGym((int) $gym->id)
            ->whereIn('status', [PosPrintJob::STATUS_FAILED, PosPrintJob::STATUS_QUEUED, PosPrintJob::STATUS_PRINTING])
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->get()
            ->pluck('total', 'status');

        $printJobs['failed'] = (int) ($counts[PosPrintJob::STATUS_FAILED] ?? 0);
        $printJobs['pending'] = (int) ($counts[PosPrintJob::STATUS_QUEUED] ?? 0)
            + (int) ($counts[PosPrintJob::STATUS_PRINTING] ?? 0);

        $out = Product::query()
            ->forGym((int) $gym->id)
            ->forPos()
            ->where('track_inventory', true)
            ->where('allow_backorder', false)
            ->where('stock_quantity', '<=', 0)
            ->count();

        $low = Product::query()
            ->forGym((int) $gym->id)
            ->forPos()
            ->where('track_inventory', true)
            ->where('stock_quantity', '>', 0)
            ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')
            ->count();

        return [
            'print_jobs' => $printJobs,
            'stock_alerts' => ['out' => $out, 'low' => $low],
            'register_id' => (int) $register->id,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Small things
    // ─────────────────────────────────────────────────────────────────────

    private function openShift(PosRegister $register): ?PosRegisterSession
    {
        return PosRegisterSession::query()
            ->forGym((int) $register->gym_id)
            ->where('pos_register_id', (int) $register->id)
            ->whereNull('closed_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Which shift the sale belongs to.
     *
     * A sale that sat in the queue overnight belongs to the shift it was rung
     * up on, not to whoever happens to be on the till now — so the id the
     * device sent wins, as long as it really is a shift on this till. The
     * open shift is the fallback, because a sale with no shift on it makes the
     * end-of-day read zero and close anyway.
     */
    private function resolveSessionId(
        Gym $gym,
        PosRegister $register,
        mixed $requested,
        ?PosRegisterSession $openShift
    ): ?int {
        $requestedId = (int) ($requested ?? 0);

        if ($requestedId > 0) {
            $exists = PosRegisterSession::query()
                ->forGym((int) $gym->id)
                ->where('pos_register_id', (int) $register->id)
                ->whereKey($requestedId)
                ->exists();

            if ($exists) {
                return $requestedId;
            }
        }

        return $openShift?->id !== null ? (int) $openShift->id : null;
    }

    /**
     * The number the till gave the customer while it was offline, if any.
     *
     * @param  array<string, mixed>  $payload
     */
    private function carriedOrderNumber(array $payload): int
    {
        $raw = trim((string) ($payload['receipt_number'] ?? ''));

        if ($raw === '' || ! ctype_digit($raw)) {
            return 0;
        }

        $number = (int) $raw;

        return $number > 0 ? $number : 0;
    }

    /**
     * Move the day's counter past a number the till handed out on its own.
     *
     * The counter row is only created when a number is taken from it, so the
     * first sale of the day being an offline one leaves nothing to catch up.
     * Taking one number creates the row; catching up then puts it where it
     * belongs, at the cost of one skipped number on a day that started offline.
     */
    private function catchCounterUpTo(Gym $gym, int $number): void
    {
        if ($this->orderNumbers->current($gym) <= 0) {
            $this->orderNumbers->allocate($gym);
        }

        $this->orderNumbers->catchUpTo($gym, $number);
    }

    /**
     * When the till says it rang the sale up, by our clock, if it said. A sale
     * that waited in the queue while the till was offline reaches us later
     * than the manager's approval that went with it, and this is how that
     * approval is still matched to it.
     *
     * The time is read off the till's own clock. When the till also says what
     * that clock read as it sent the batch, the difference from ours is taken
     * off, so a tablet whose clock is out still finds its approval. Without
     * that, PosManagerApprovals allows a couple of minutes either way.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $options
     */
    private function rungUpAt(array $payload, array $options = []): ?Carbon
    {
        $at = $this->tillTime($payload['occurred_at'] ?? null);
        if ($at === null) {
            return null;
        }

        // Both times come off the same clock, so however far out it is (a
        // tablet that lost its time with the power reads years out), the gap
        // between them is right. The time is still the till's word: it only
        // decides which approvals can count, never whether one is needed.
        $sentAt = $this->tillTime($options['client_sent_at'] ?? null);
        if ($sentAt !== null) {
            $at = $at->copy()->addSeconds(Carbon::now()->getTimestamp() - $sentAt->getTimestamp());
        }

        return $at;
    }

    /**
     * A time the till sent, in the zone our own timestamps are written in so
     * it compares with an approval's created_at like for like.
     */
    private function tillTime(mixed $raw): ?Carbon
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return Carbon::parse($raw)->setTimezone(Carbon::now()->getTimezone());
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether anything on this sale takes money off it.
     *
     * @param  array<string, mixed>  $input
     */
    private function carriesDiscount(array $input): bool
    {
        if (round((float) ($input['discount_amount'] ?? 0), 2) > 0) {
            return true;
        }

        foreach ((array) ($input['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            if (round((float) ($item['discount_amount'] ?? 0), 2) > 0) {
                return true;
            }

            if (round((float) ($item['discount_percent'] ?? 0), 2) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Nothing that came up the offline queue has been checked with Stripe, so
     * no leg from it may claim to have been. The id is kept as a reference the
     * owner can match by hand; it is not treated as proof the money arrived.
     *
     * @param  array<int, array<string, mixed>>  $legs
     * @return array<int, array<string, mixed>>
     */
    private function stripUnverifiedCardProof(array $legs): array
    {
        foreach ($legs as $index => $leg) {
            if (! is_array($leg) || ! isset($leg['provider_payment_id'])) {
                continue;
            }

            if (empty($leg['reference'])) {
                $legs[$index]['reference'] = (string) $leg['provider_payment_id'];
            }

            unset($legs[$index]['provider_payment_id']);
        }

        return $legs;
    }

    /**
     * Throw away payment legs for nothing.
     *
     * The till offers a split-tender box, and a cashier who opens it and then
     * puts the whole amount on the first tender leaves a second leg of zero.
     * Nothing is lost by dropping it — the legs that remain still have to add
     * up to the total, and that is checked when the money is recorded. Without
     * this the sale would be refused over a line that was never a payment.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function dropEmptyPaymentLegs(array $payload): array
    {
        if (! is_array($payload['payments'] ?? null)) {
            return $payload;
        }

        $legs = array_values(array_filter(
            $payload['payments'],
            static fn ($leg): bool => is_array($leg) && round((float) ($leg['amount'] ?? 0), 2) > 0
        ));

        $payload['payments'] = $legs;

        return $payload;
    }

    /**
     * The sales layer's own words, put into a cashier's.
     *
     * These messages predate the till and were written for a developer
     * reading a log. The cashier reads this one on screen, mid-queue, so it
     * has to say what is wrong with the sale in front of them.
     */
    private function plainSaleProblem(TransactionException $e): string
    {
        $message = $e->getMessage();

        if (str_starts_with($message, 'Insufficient stock for: ')) {
            $product = trim(substr($message, strlen('Insufficient stock for: ')));

            return $product !== ''
                ? "There is not enough {$product} left to sell."
                : 'There is not enough of one of those items left to sell.';
        }

        return match ($message) {
            'Insufficient payment amount' => 'The payments on that sale do not cover the total.',
            'Transaction has already been paid' => 'That sale has already been paid for.',
            'Transaction has already been voided' => 'That sale was voided.',
            'Cannot void a paid transaction. Use refund instead.' => 'That sale was paid for, so it has to be refunded rather than voided.',
            'Transaction not found' => 'That sale is no longer here.',
            'This transaction cannot be modified' => 'That sale can no longer be changed.',
            default => 'That sale could not be recorded.',
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function clientSaleIdFrom(array $payload): ?string
    {
        $id = trim((string) ($payload['local_sale_id'] ?? $payload['cart_id'] ?? ''));

        return $id !== '' ? $id : null;
    }

    /**
     * The number the customer was given, as a number the till can count on
     * from. A sale with no counter number falls back to its row id, which is
     * what every display surface does.
     */
    private function orderNumberOf(Transaction $transaction): int
    {
        $receipt = trim((string) ($transaction->receipt_number ?? ''));

        if ($receipt !== '' && ctype_digit($receipt)) {
            return (int) $receipt;
        }

        return (int) $transaction->id;
    }

    private function shortString(mixed $value, int $max): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return mb_substr(trim((string) $value), 0, $max);
    }

    private function currencySymbol(string $currency): string
    {
        return match (strtoupper(trim($currency))) {
            'GBP', '' => '£',
            'EUR' => '€',
            'USD' => '$',
            default => strtoupper(trim($currency)).' ',
        };
    }

    private function isDuplicateKey(QueryException $e): bool
    {
        if (in_array((string) ($e->errorInfo[1] ?? ''), ['1062', '19', '23505'], true)) {
            return true;
        }

        $message = strtolower($e->getMessage());

        return str_contains($message, 'duplicate') || str_contains($message, 'unique constraint');
    }
}
