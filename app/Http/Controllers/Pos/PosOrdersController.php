<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Admin\ReadsScalarQueryInput;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesPosContext;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\Payment;
use App\Models\PosPrintJob;
use App\Models\PosRegister;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Services\Pos\PosManagerApprovals;
use App\Services\Pos\PosRefundTotals;
use App\Services\Pos\PosSaleService;
use App\Services\ProductService;
use App\Services\StripeMemberBillingService;
use App\Services\StripeTerminalPaymentService;
use App\Support\ClientIp;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Sales: ringing one up, parking one, looking one up again, voiding, refunding,
 * notes and receipts.
 *
 * Everything that moves money goes through App\Services\Pos\PosSaleService, the
 * same service the tablet kiosk uses, so the two tills cannot drift apart. This
 * controller does four things and no more: work out which gym and till the
 * request is about, check the person is allowed to do it, translate the
 * register's field names into ours, and answer in the shape the register reads.
 *
 * Two rules that are easy to lose:
 *
 *   - the browser never sets a price. PosCartPricingService reloads every
 *     product from the database and ignores whatever unit_price arrived.
 *   - a card leg's payment intent id is a claim, not a fact. It is checked with
 *     Stripe for the exact amount before the sale is treated as paid.
 */
class PosOrdersController extends Controller
{
    use ReadsScalarQueryInput;
    use ResolvesPosContext;

    /** The most sales the Order Hub asks for in one go. */
    private const HUB_LIMIT = 100;

    public function __construct(
        private readonly PosSaleService $sales,
        private readonly StripeTerminalPaymentService $terminalPayments,
        private readonly StripeMemberBillingService $stripeBilling,
        private readonly PosManagerApprovals $approvals,
    ) {}

    // ─────────────────────────────────────────────────────────────────────
    // Taking money
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Ring up a card sale.
     *
     * Cash does not come through here: the register queues a sale.checkout
     * event and the offline flush carries it, so PosSyncController is the other
     * half of this path.
     */
    public function checkout(Request $request, int|string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $staff = $request->user();

        if (! $staff instanceof User || ! $this->canUseRegister($staff, $till)) {
            return $this->posFail('You are not set up to take payments on this till.', 403);
        }

        $this->tidyCartRequest($request);
        $validated = $request->validate(PosSaleService::tillRules(), PosSaleService::cartMessages());

        ['input' => $input, 'context' => $context] = $this->sales->normaliseTillPayload($validated);

        // A submit that is sent twice — the reply was lost, the queue flushed
        // again — finds the sale that is already there. This comes before the
        // discount check: the first send used up the manager's approval, and
        // the resend must still be answered "already recorded", not refused.
        $existing = $this->sales->findByClientSaleId((int) $gym->id, $context['client_sale_id'] ?? null);
        if ($existing instanceof Transaction) {
            // A resend carries the card payment the first attempt did. A card
            // payment the earlier sale never had is new money on a till that
            // reused the id, and answering "already recorded" would leave that
            // customer charged with no sale anywhere. Record it on its own.
            if (! $this->carriesNewCardPayment($existing, $context['payments'] ?? [])) {
                return $this->posOk([
                    'sale' => $this->saleStub($existing),
                    'duplicate' => true,
                    'message' => 'That sale was already recorded.',
                ]);
            }

            Log::warning('A till card sale arrived under an earlier sale\'s id; recording it as a new sale.', [
                'gym_id' => (int) $gym->id,
                'pos_register_id' => (int) $till->id,
                'client_sale_id' => $context['client_sale_id'],
                'existing_transaction_id' => (int) $existing->id,
                'card_payments' => $this->cardLegReferences($context['payments'] ?? []),
            ]);

            $context['client_sale_id'] = null;
        }

        // A cashier who cannot give discounts uses up the manager's approval
        // here: the one asked for each discount on the cart, so one PIN
        // covers one discount on one sale. Any refusal below hands it back.
        $approvals = [];
        if ($this->cartCarriesDiscount($validated) && ! $this->canDiscount($staff, $till)) {
            $approvals = $this->approvals->spendOnDiscounts($gym, $till, $staff, $input, 'Discount on a till sale');

            if ($approvals === []) {
                // A card leg was charged at the reader before this request.
                // Log it so the unrecorded card payments report finds it, and
                // say so: read as a decline, the card would be taken again.
                $this->logRefusedCardSale($gym, $till, $context['payments'] ?? [], 'The discount was not approved by a manager.');
                $cardCharged = $this->cardLegReferences($context['payments'] ?? []) !== [];

                $message = 'You cannot take money off a sale on this till. Ask a manager to approve it.';
                if ($cardCharged) {
                    $message .= ' The card has already been charged, so refund it in Stripe before you ring the sale up again.';
                }

                return $this->posFail($message, 403, [
                    'reason' => 'discount_not_approved',
                    'card_charged' => $cardCharged,
                ]);
            }
        }

        // From here the approval is handed back unless this request records
        // the sale: on every refusal below, on an error nobody expected, and
        // when another send of the same sale got there first and used its
        // own approval.
        $keepApprovals = false;

        try {
            if (($context['payments'] ?? []) === []) {
                return $this->posFail('That sale has no payment on it.');
            }

            $blocked = $this->unsupportedTender($till, $context['payments']);
            if ($blocked !== null) {
                return $this->posFail("This till is not set up to take {$blocked}.");
            }

            try {
                $context['payments'] = $this->verifiedPaymentLegs($gym, $context['payments']);
            } catch (\RuntimeException $e) {
                $this->logRefusedCardSale($gym, $till, $context['payments'], $e->getMessage());

                return $this->posFail($e->getMessage());
            }

            $context['source'] = 'pos';
            $context['terminal_id'] = (string) $till->code;
            $context['pos_register_id'] = (int) $till->id;
            $context['pos_register_session_id'] = $this->shiftIdFor($till, $context['pos_register_session_id'] ?? null);

            // Every leg is paid by now: the card was charged at the reader and
            // checked with Stripe above, cash is in the drawer. The count can be
            // short because another till sold from the same shelf, or because
            // this till rang up more than its own count: it only refuses a tap
            // at zero and never caps the quantity. Either way, refusing now
            // would leave the customer charged with no sale on record, so the
            // count may go below zero instead and shows as out of stock. The
            // only check before the money moves is the one on the till.
            $context['allow_negative_stock'] = true;

            try {
                $result = ProductService::recordingSaleAlreadyMade(
                    fn (): array => $this->sales->ringUp($gym, $staff, $input, $context)
                );
            } catch (\App\Exceptions\PriceMismatchException $e) {
                // Not a decline: the card went through fine, the two sides simply
                // do not agree what the sale costs. Nothing was written, so it is
                // answered on its own status with its own reason rather than
                // through plainError, which would make it read like every other
                // "that sale could not be recorded".
                Log::warning('A till sale was refused because the quote and the price disagreed.', [
                    'gym_id' => (int) $gym->id,
                    'pos_register_id' => (int) $till->id,
                    'quoted_total' => $e->quotedTotal,
                    'server_total' => $e->serverTotal,
                    'card_payments' => $this->cardLegReferences($context['payments']),
                ]);

                return $this->posFail($e->getMessage(), 409, [
                    'reason' => 'price_mismatch',
                    'quoted_total' => round($e->quotedTotal, 2),
                    'server_total' => round($e->serverTotal, 2),
                ]);
            } catch (\App\Exceptions\MembershipException $e) {
                // The gym's membership rules refused the sale. Nothing was saved,
                // but a card leg was charged at the reader before this request, so
                // ringing it up again as it stands would charge the member twice.
                $cardLegs = $this->cardLegReferences($context['payments']);

                Log::warning('A till membership sale was refused.', [
                    'gym_id' => (int) $gym->id,
                    'pos_register_id' => (int) $till->id,
                    'error' => $e->getMessage(),
                    'card_payments' => $cardLegs,
                ]);

                $message = PosSaleService::plainMembershipProblem($e);
                if ($cardLegs !== []) {
                    $message .= ' The card has already been charged, so refund it in Stripe before you ring the sale up again.';
                }

                return $this->posFail($message, 422, [
                    'reason' => 'membership_refused',
                    'card_charged' => $cardLegs !== [],
                ]);
            } catch (\Throwable $e) {
                $cardLegs = $this->cardLegReferences($context['payments']);

                Log::warning('A till sale could not be recorded.', [
                    'gym_id' => (int) $gym->id,
                    'pos_register_id' => (int) $till->id,
                    'error' => $e->getMessage(),
                    'card_payments' => $cardLegs,
                ]);

                // A card leg was charged at the reader before this request (for
                // example a reception bill voided while it was open on the
                // till). Nothing records it here, so the cashier must know to
                // give it back, and the unrecorded card payments report must
                // find it.
                if ($cardLegs !== []) {
                    $this->logRefusedCardSale($gym, $till, $context['payments'], $e->getMessage());

                    return $this->posFail(
                        $this->plainError($e, 'That sale could not be recorded.')
                            .' The card has already been charged, so refund it in Stripe before you ring the sale up again.',
                        422,
                        ['reason' => 'sale_not_recorded', 'card_charged' => true],
                    );
                }

                return $this->posFail($this->plainError($e, 'That sale could not be recorded. Nothing has been charged again — check the cart and try once more.'));
            }

            $keepApprovals = ! ($result['duplicate'] ?? false);
        } finally {
            if (! $keepApprovals) {
                $this->approvals->giveBack($approvals);
            }
        }

        /** @var Transaction $sale */
        $sale = $result['transaction'];

        if (! ($result['duplicate'] ?? false)) {
            $this->recordActivity($request, $gym, $staff, $sale, 'pos.order.completed', sprintf(
                'Paid %s on %s',
                number_format((float) $sale->total_amount, 2),
                $till->name
            ));

            $this->handleReceiptPrinting($request, $gym, $till, $staff, $sale, (array) $request->input('print', []));
        }

        return $this->posOk([
            'sale' => $this->saleStub($sale),
            'duplicate' => (bool) ($result['duplicate'] ?? false),
            'membership_renewed' => (bool) ($result['membership_renewed'] ?? false),
            'membership_created' => (bool) ($result['membership_created'] ?? false),
        ]);
    }

    /**
     * Park the cart so the cashier can serve somebody else.
     */
    public function hold(Request $request, int|string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $staff = $request->user();

        if (! $staff instanceof User || ! $this->canUseRegister($staff, $till)) {
            return $this->posFail('You are not set up to work on this till.', 403);
        }

        $this->tidyCartRequest($request);
        $validated = $request->validate(PosSaleService::tillRules(), PosSaleService::cartMessages());

        // Checked but not used up: parking sells nothing, and the checkout
        // that sells this bill is what the manager's approval is for.
        if ($this->cartCarriesDiscount($validated) && ! $this->mayDiscount($gym, $till, $staff)) {
            return $this->posFail('You cannot take money off a sale on this till. Ask a manager to approve it.', 403);
        }

        ['input' => $input, 'context' => $context] = $this->sales->normaliseTillPayload($validated);

        // A parked bill is not a sale yet, so it does not carry the till's
        // sale key: the cart keeps that name and uses it when it is paid for.
        $context['client_sale_id'] = null;
        $context['payments'] = [];
        $context['source'] = 'pos';
        $context['terminal_id'] = (string) $till->code;
        $context['pos_register_id'] = (int) $till->id;
        $context['pos_register_session_id'] = $this->shiftIdFor($till, $context['pos_register_session_id'] ?? null);

        try {
            $sale = $this->sales->hold($gym, $staff, $input, $context);
        } catch (\Throwable $e) {
            return $this->posFail($this->plainError($e, 'That bill could not be parked. Try again.'));
        }

        // The discounts go down as the cashier typed them, so recalling the
        // bill can say what was taken off. See heldDiscounts().
        $this->recordActivity($request, $gym, $staff, $sale, 'pos.order.held', 'Bill parked at '.$till->name, [
            'discounts' => $this->discountsAsTyped($input),
        ]);

        return $this->posOk(['sale' => $this->saleStub($sale)]);
    }

    /**
     * Throw a parked bill away without selling it.
     */
    public function clearHeld(Request $request, int|string $register, int|string $sale): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $staff = $request->user();

        if (! $staff instanceof User || ! $this->canUseRegister($staff, $till)) {
            return $this->posFail('You are not set up to work on this till.', 403);
        }

        $transaction = $this->findSale($gym, $sale);

        try {
            $this->sales->clearHold($gym, $transaction, $staff);
        } catch (\Throwable $e) {
            return $this->posFail($this->plainError($e, 'That bill could not be discarded.'));
        }

        $this->recordActivity($request, $gym, $staff, $transaction, 'pos.order.void', 'Parked bill discarded');

        return $this->posOk(['sale' => $this->saleStub($transaction->fresh() ?? $transaction)]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Looking sales up
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The Order Hub list: one tab's worth of sales.
     */
    public function hub(Request $request, int|string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $this->posRegister($request, $register, $gym);

        $tab = $this->tabName($this->scalarInput($request, 'status', 'held'));

        $query = $this->hubQuery($request, $gym);
        $this->applyTab($query, $tab);
        $this->applySort($query, $this->scalarInput($request, 'sort', 'newest'));

        $sales = $query
            ->with(['customer:id,first_name,last_name,phone,email', 'items'])
            ->withSum('items as line_quantity', 'quantity')
            ->withSum('payments as refunded_total', 'refund_amount')
            ->limit(self::HUB_LIMIT)
            ->get();

        return $this->posOk([
            'sales' => $sales->map(fn (Transaction $sale): array => $this->saleRow($sale))->all(),
            'tab' => $tab,
        ]);
    }

    /**
     * The badge numbers above the tabs, plus today against yesterday.
     */
    public function hubCounts(Request $request, int|string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $this->posRegister($request, $register, $gym);

        $filtered = [];
        $unfiltered = [];

        foreach (['held', 'unsettled', 'completed', 'voided'] as $tab) {
            $withFilters = $this->hubQuery($request, $gym);
            $this->applyTab($withFilters, $tab);
            $filtered[$tab] = (int) $withFilters->count();

            $plain = $this->baseSaleQuery($gym);
            $this->applyTab($plain, $tab);
            $unfiltered[$tab] = (int) $plain->count();
        }

        $filtered['pay_at_counter'] = (int) $this->payAtCounterQuery($this->hubQuery($request, $gym))->count();
        $unfiltered['pay_at_counter'] = (int) $this->payAtCounterQuery($this->baseSaleQuery($gym))->count();

        $today = Carbon::now()->startOfDay();

        return $this->posOk([
            'counts' => $filtered,
            'unfiltered' => $unfiltered,
            'today' => $this->takingsBetween($gym, $today, (clone $today)->endOfDay()),
            'yesterday' => $this->takingsBetween(
                $gym,
                (clone $today)->subDay(),
                (clone $today)->subDay()->endOfDay()
            ),
        ]);
    }

    /**
     * Where today's completed sales came from.
     */
    public function hubDashboard(Request $request, int|string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $this->posRegister($request, $register, $gym);

        $mix = ['pos' => 0, 'kiosk' => 0, 'web' => 0];

        $rows = $this->baseSaleQuery($gym)
            ->where('payment_status', 'paid')
            ->whereBetween('created_at', [Carbon::now()->startOfDay(), Carbon::now()->endOfDay()])
            ->get(['id', 'source']);

        foreach ($rows as $row) {
            $code = $this->sourceTypeFor($row);
            $mix[$code] = ($mix[$code] ?? 0) + 1;
        }

        return $this->posOk(['channel_mix' => $mix]);
    }

    /**
     * Sales belonging to a member, found by name, phone or email.
     */
    public function byCustomer(Request $request, int|string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $this->posRegister($request, $register, $gym);

        $term = trim($this->scalarInput($request, 'q'));
        if (mb_strlen($term) < 2) {
            return $this->posOk(['sales' => []]);
        }

        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';

        $sales = $this->baseSaleQuery($gym)
            ->whereHas('customer', function (Builder $customer) use ($like): void {
                $customer->withoutGlobalScopes()
                    ->where(function (Builder $match) use ($like): void {
                        $match->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('email', 'like', $like)
                            ->orWhere('phone', 'like', $like);
                    });
            })
            ->with(['customer:id,first_name,last_name,phone,email'])
            ->withSum('items as line_quantity', 'quantity')
            ->withSum('payments as refunded_total', 'refund_amount')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return $this->posOk([
            'sales' => $sales->map(fn (Transaction $sale): array => $this->saleRow($sale))->all(),
        ]);
    }

    /**
     * One sale in full: its lines, its payments and anything given back.
     */
    public function show(Request $request, int|string $register, int|string $sale): JsonResponse
    {
        $gym = $this->currentGym($request);
        $this->posRegister($request, $register, $gym);

        $transaction = $this->findSale($gym, $sale, ['items.product:id,name,sku', 'payments', 'customer:id,first_name,last_name,phone,email']);

        return $this->posOk(['sale' => $this->saleDetail($transaction)]);
    }

    /**
     * What has happened to one sale since it was rung up.
     */
    public function activity(Request $request, int|string $register, int|string $sale): JsonResponse
    {
        $gym = $this->currentGym($request);
        $this->posRegister($request, $register, $gym);

        $transaction = $this->findSale($gym, $sale);

        $events = AuditLog::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->where('auditable_type', Transaction::class)
            ->where('auditable_id', (int) $transaction->id)
            ->with(['user:id,first_name,last_name'])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return $this->posOk([
            'events' => $events->map(fn (AuditLog $log): array => [
                'id' => (int) $log->id,
                'event' => (string) $log->event,
                'description' => (string) ($log->notes ?? ''),
                'at' => optional($log->created_at)->toIso8601String(),
                'actor_name' => $log->user?->full_name ?? $log->user?->first_name,
            ])->all(),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Undoing and annotating
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Void a sale nobody has paid for.
     */
    public function void(Request $request, int|string $register, int|string $sale): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $staff = $request->user();

        if (! $staff instanceof User || ! $this->canUseRegister($staff, $till)) {
            return $this->posFail('You are not set up to work on this till.', 403);
        }

        if (! $this->mayRefund($gym, $till, $staff, 'void')) {
            return $this->posFail('You cannot void a sale on this till. Ask a manager to approve it.', 403);
        }

        $transaction = $this->findSale($gym, $sale, ['items']);

        $reason = $this->stringInput($request, 'reason');
        $reason = $reason !== '' ? $reason : 'Voided at the till';

        $approvals = $this->useApproval($gym, $till, $staff, 'void', 'Void of sale '.(int) $transaction->id);
        if ($approvals === null) {
            return $this->posFail('You cannot void a sale on this till. Ask a manager to approve it.', 403);
        }

        try {
            $voided = $this->sales->voidSale($gym, $transaction, $staff, $reason);
        } catch (\Throwable $e) {
            // A void moves no money and is written in one database
            // transaction, so a failure leaves nothing done: the approval
            // was not used.
            $this->approvals->giveBack($approvals);

            return $this->posFail($this->plainError($e, 'That sale could not be voided.'));
        }

        $this->recordActivity($request, $gym, $staff, $voided, 'pos.order.void', $reason);

        return $this->posOk(['sale' => $this->saleStub($voided)]);
    }

    /**
     * Add a line to the sale's staff notes without losing what was there.
     */
    public function note(Request $request, int|string $register, int|string $sale): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $staff = $request->user();

        if (! $staff instanceof User || ! $this->canUseRegister($staff, $till)) {
            return $this->posFail('You are not set up to work on this till.', 403);
        }

        $validated = $request->validate([
            'note' => ['required', 'string', 'max:1000'],
        ], [
            'note.required' => 'Type the note first.',
        ]);

        $transaction = $this->findSale($gym, $sale);

        $notes = app(\App\Services\TransactionService::class)->appendStaffNote(
            $transaction,
            trim((string) $validated['note']),
            (int) $staff->id
        );

        $transaction->update(['staff_notes' => $notes]);

        $this->recordActivity($request, $gym, $staff, $transaction, 'pos.order.note_added', trim((string) $validated['note']));

        return $this->posOk(['note' => $notes]);
    }

    /**
     * Give money back on one payment.
     *
     * Refunds are per payment, never per sale: a sale split across cash and
     * card gives the cash back out of the drawer and the card back through the
     * provider, and the two cannot be done in one move.
     */
    public function refundPayment(Request $request, int|string $register, int|string $payment): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $staff = $request->user();

        if (! $staff instanceof User || ! $this->canUseRegister($staff, $till)) {
            return $this->posFail('You are not set up to work on this till.', 403);
        }

        if (! $this->mayRefund($gym, $till, $staff)) {
            return $this->posFail('You cannot give money back on this till. Ask a manager to approve it.', 403);
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['nullable', 'string', 'max:191'],
        ], [
            'amount.required' => 'Enter how much to refund.',
            'amount.min' => 'A refund has to be for more than nothing.',
        ]);

        $leg = Payment::query()
            ->withoutGlobalScopes()
            ->where('id', (int) $payment)
            ->where('gym_id', (int) $gym->id)
            ->with(['transaction.items'])
            ->first();

        if (! $leg instanceof Payment) {
            return $this->posFail('That payment was not found.', 404);
        }

        $sale = $leg->transaction;
        if ($sale instanceof Transaction && (int) $sale->gym_id !== (int) $gym->id) {
            return $this->posFail('That payment was not found.', 404);
        }

        $amount = round((float) $validated['amount'], 2);
        $reason = trim((string) ($validated['reason'] ?? '')) ?: 'requested_by_customer';

        // Put the stock back only when this refund finishes the sale off. A
        // part refund does not say which items went back, and guessing would
        // put things on the shelf that never came back through the door.
        $restore = [];
        if ($sale instanceof Transaction && $this->refundClearsSale($sale, $amount)) {
            foreach ($sale->items as $item) {
                if ($item->product_id) {
                    $restore[(int) $item->id] = (int) $item->quantity;
                }
            }
        }

        $approvals = $this->useApproval($gym, $till, $staff, 'refund', 'Refund on payment '.(int) $leg->id);
        if ($approvals === null) {
            return $this->posFail('You cannot give money back on this till. Ask a manager to approve it.', 403);
        }

        try {
            $refunded = $this->sales->refundPaymentLeg($gym, $leg, $amount, $reason, $staff, $restore);
        } catch (\App\Exceptions\PaymentException|\App\Exceptions\RefundNotStartedException $e) {
            // Refused before any money moved (nothing left to give back, the
            // provider said no, or the refund was never started), so the
            // approval was not used.
            $this->approvals->giveBack($approvals);

            return $this->posFail($this->plainError($e, 'That refund could not be made.'));
        } catch (\Throwable $e) {
            // Anything else may have come after the provider already paid the
            // money back. The approval stays used, so it cannot cover a second
            // refund of the same money.
            return $this->posFail($this->plainError($e, 'That refund could not be made.'));
        }

        // A membership the sale paid for is not stock, but a full refund has
        // to take it back all the same, or the member keeps the time and the
        // money. The service only undoes it when that is safe, and otherwise
        // says what the cashier should check.
        $membershipOutcome = null;
        if ($sale instanceof Transaction) {
            $this->recordActivity($request, $gym, $staff, $sale, 'pos.order.refund', sprintf(
                'Refunded %s on the %s payment — %s',
                number_format($amount, 2),
                (string) $leg->payment_method,
                $reason
            ));

            $membershipOutcome = $this->sales->membershipAfterRefund($gym, $sale, $staff);

            if ($membershipOutcome !== null && $membershipOutcome['outcome'] !== 'kept') {
                $this->recordActivity($request, $gym, $staff, $sale, 'pos.order.refund_membership', $membershipOutcome['message']);
            }
        }

        return $this->posOk([
            'membership' => $membershipOutcome,
            'refund' => [
                'id' => (int) $refunded->id,
                'amount' => round((float) $amount, 2),
                'status' => (string) $refunded->status,
                'payment_id' => (int) $refunded->id,
                'refunded_total' => round((float) $refunded->refund_amount, 2),
            ],
            'sale' => $sale instanceof Transaction ? $this->saleStub($this->freshOrAsIs($sale)) : null,
        ]);
    }

    /**
     * The sale as it stands now, or as it was if it cannot be read again.
     *
     * Used after money has already gone back: a failed read here must not turn
     * a refund that worked into an error the cashier would try again.
     */
    private function freshOrAsIs(Transaction $sale): Transaction
    {
        try {
            return $sale->fresh() ?? $sale;
        } catch (\Throwable) {
            return $sale;
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Receipts and re-ringing
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Send a receipt to the printer again.
     *
     * A deliberate reprint gets a fresh reference every time: the cashier asked
     * for a second piece of paper, and a job that looked like a duplicate would
     * be swallowed.
     */
    public function reprintReceipt(Request $request, int|string $register, int|string $sale): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $staff = $request->user();

        if (! $staff instanceof User || ! $this->canUseRegister($staff, $till)) {
            return $this->posFail('You are not set up to work on this till.', 403);
        }

        $transaction = $this->findSale($gym, $sale, ['items', 'payments']);

        $printedLocally = $request->boolean('printed_locally');
        $clientRef = $this->stringInput($request, 'client_ref');

        if ($printedLocally) {
            $this->recordActivity($request, $gym, $staff, $transaction, 'pos.order.receipt_printed', 'Receipt printed on the till'.($clientRef !== '' ? ' ('.$clientRef.')' : ''));

            return $this->posOk(['message' => 'Receipt printed on the till.']);
        }

        $job = $this->queueReceipt($gym, $till, $staff, $transaction);

        $this->recordActivity($request, $gym, $staff, $transaction, 'pos.order.receipt_printed', 'Receipt sent to the printer');

        return $this->posOk([
            'message' => 'Receipt sent to the printer.',
            'job' => $job === null ? null : ['id' => (int) $job->id, 'status' => (string) $job->status],
        ]);
    }

    /**
     * Put a past sale's items back in the cart so the member can buy the same
     * again.
     *
     * Prices come from the shop as it stands today, not from what the sale
     * charged: the cart is about to be priced afresh anyway, and showing the
     * old price would only mislead the cashier.
     */
    public function reorder(Request $request, int|string $register, int|string $sale): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $staff = $request->user();

        if (! $staff instanceof User || ! $this->canUseRegister($staff, $till)) {
            return $this->posFail('You are not set up to work on this till.', 403);
        }

        $transaction = $this->findSale($gym, $sale, ['items']);

        $productIds = $transaction->items
            ->filter(fn ($item): bool => (bool) $item->product_id)
            ->pluck('product_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->all();

        $products = $productIds === [] ? collect() : Product::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->forPos()
            ->whereIn('id', $productIds)
            ->get()
            ->keyBy('id');

        $items = [];
        $dropped = 0;

        foreach ($transaction->items as $item) {
            $product = $item->product_id ? $products->get((int) $item->product_id) : null;

            if (! $product instanceof Product) {
                $dropped++;

                continue;
            }

            $items[] = [
                'product_id' => (int) $product->id,
                'product_name' => (string) $product->name,
                'sku' => $product->sku ? (string) $product->sku : '',
                // The product's own money, same as the catalogue snapshot
                // sends: the shelf price when it is priced tax-inclusive,
                // the net price when it is not.
                'unit_price' => round((float) $product->price, 2),
                'price_includes_tax' => (bool) $product->price_includes_tax,
                'tax_rate_percent' => round((float) $product->tax_rate, 2),
                'quantity' => max(1, (int) $item->quantity),
                // What this line costs a member, straight off the row the
                // sale will be priced from. See memberPricingFacts().
                ...$this->memberPricingFacts($product),
            ];
        }

        if ($items === []) {
            return $this->posFail('None of those items are on sale any more.');
        }

        return $this->posOk([
            'reorder' => [
                'source_sale_id' => (int) $transaction->id,
                'customer_id' => $transaction->user_id ? (int) $transaction->user_id : null,
                'items' => $items,
                'item_count' => count($items),
                'dropped_count' => $dropped,
            ],
        ]);
    }

    /**
     * A receipt in its own window, for a browser to print.
     */
    public function receipt(Request $request, int|string $sale): View
    {
        $gym = $this->currentGym($request);

        $transaction = $this->findSale($gym, $sale, ['items.product', 'user', 'staff', 'gym', 'payments']);

        $receiptData = app(\App\Services\TransactionService::class)->generateReceipt($transaction);

        return view('pos.receipt', [
            'transaction' => $transaction,
            'receiptData' => $receiptData,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Permission
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Make the register's cart body something the shared rules accept.
     *
     * A cart with no discount on it carries `discount: {type: 'none', value:
     * ''}` — that is how the register spells "nothing off", and it is the state
     * most sales are in. The shared rules only know 'percent', 'amount',
     * 'percentage' and 'fixed', so left alone every ordinary sale would come
     * back as a validation error. It is dropped here rather than in the rules
     * because the rules belong to both tills and only this one says 'none'.
     *
     * Nothing else about the body is touched: unknown keys stay where they are,
     * because the register puts `_token` in every JSON body and a rule set that
     * refused extras would turn every sale into a 422.
     */
    private function tidyCartRequest(Request $request): void
    {
        $discount = $request->input('discount');

        if (! is_array($discount)) {
            if ($discount !== null) {
                $request->request->remove('discount');
                $request->json()->remove('discount');
            }
        } else {
            // A type that is a list or an object is left for the rules to refuse.
            $type = $discount['type'] ?? '';
            $type = is_scalar($type) ? strtolower(trim((string) $type)) : null;
            $value = (float) ($discount['value'] ?? 0);

            if ($type === '' || $type === 'none' || $value <= 0) {
                $request->request->remove('discount');
                $request->json()->remove('discount');
            }
        }

        $cartType = strtolower($this->stringInput($request, 'cart_discount_type'));
        if ($cartType === 'none' || (float) $request->input('cart_discount_value', 0) <= 0) {
            $request->request->remove('cart_discount_type');
            $request->json()->remove('cart_discount_type');
            $request->request->remove('cart_discount_value');
            $request->json()->remove('cart_discount_value');
        }
    }

    /**
     * Whether this cart takes money off the price anywhere.
     *
     * @param  array<string, mixed>  $payload
     */
    private function cartCarriesDiscount(array $payload): bool
    {
        if ((float) (data_get($payload, 'discount.value') ?? 0) > 0) {
            return true;
        }

        if ((float) ($payload['cart_discount_value'] ?? 0) > 0) {
            return true;
        }

        foreach ((array) ($payload['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            if ((float) ($item['discount_amount'] ?? 0) > 0 || (float) ($item['discount_percent'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this cashier may give this discount: their own permission, or a
     * manager's approval that is still waiting. This only looks; see
     * useApproval() for the step that uses the approval up.
     */
    private function mayDiscount(Gym $gym, PosRegister $till, User $staff): bool
    {
        return $this->canDiscount($staff, $till)
            || $this->approvals->has($gym, $till, $staff, 'discount');
    }

    /**
     * The same for a refund or a void. Only looks.
     *
     * @param  'refund'|'void'  $action
     */
    private function mayRefund(Gym $gym, PosRegister $till, User $staff, string $action = 'refund'): bool
    {
        return $this->canRefund($staff, $till)
            || $this->approvals->has($gym, $till, $staff, $action);
    }

    /**
     * Right before a refund or void goes ahead: nothing to use when the
     * cashier may do it anyway, the manager's approvals used up when they
     * may not, or null when there is no approval left (another request used
     * it first), so the action must be refused.
     *
     * @param  'refund'|'void'  $action
     * @return array<int, int>|null
     */
    private function useApproval(Gym $gym, PosRegister $till, User $staff, string $action, string $usedFor): ?array
    {
        if ($this->canRefund($staff, $till)) {
            return [];
        }

        $spent = $this->approvals->spend($gym, $till, $staff, $action, $usedFor);

        return $spent === [] ? null : $spent;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Card verification
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Check every card leg with Stripe before the sale counts as paid.
     *
     * The register hands over a payment reference. Anyone who can type a
     * request can hand over one too, so it is read back from Stripe for the
     * exact amount, and a reference that has already paid for another sale is
     * refused. A leg that is not a card has any payment reference stripped:
     * they only confuse settlement and refunds later.
     *
     * @param  array<int, array<string, mixed>>  $legs
     * @return array<int, array<string, mixed>>
     */
    private function verifiedPaymentLegs(Gym $gym, array $legs): array
    {
        $verified = [];

        foreach ($legs as $leg) {
            $method = (string) ($leg['method'] ?? 'cash');

            if ($method !== 'card' && $method !== 'card_present') {
                unset($leg['provider_payment_id']);
                $leg['provider'] = 'manual';
                $verified[] = $leg;

                continue;
            }

            $reference = trim((string) ($leg['provider_payment_id'] ?? $leg['reference'] ?? ''));
            if ($reference === '') {
                throw new \RuntimeException('That card payment has no reference from the card machine. Take the payment again.');
            }

            $amount = round((float) ($leg['amount'] ?? 0), 2);
            $confirmed = $this->confirmCardPayment($gym, $reference, $amount);

            $this->assertPaymentNotAlreadyUsed($gym, $confirmed['provider_payment_id']);

            $leg['provider'] = 'stripe';
            $leg['provider_payment_id'] = $confirmed['provider_payment_id'];
            $leg['idempotency_key'] = 'pos-sale-'.$confirmed['provider_payment_id'];
            $leg['card_brand'] = $confirmed['card_brand'] ?: null;
            $leg['card_last_four'] = $confirmed['card_last_four'] ?: null;
            $leg['reference'] = $reference;

            $verified[] = $leg;
        }

        return $verified;
    }

    /**
     * Read a card payment back from Stripe and make sure it paid for this.
     *
     * The card machine answers with a reference of our own, the card panel in
     * the browser answers with Stripe's own payment intent id, and both arrive
     * on the same field. Both are checked, each the way it can be.
     *
     * @return array{provider_payment_id: string, card_brand: string, card_last_four: string}
     */
    private function confirmCardPayment(Gym $gym, string $reference, float $amount): array
    {
        $intent = $this->terminalPayments->findByReference($gym, $reference);

        if ($intent !== null) {
            $intent = $this->terminalPayments->refresh($intent);

            if ((string) $intent->status !== 'succeeded') {
                throw new \RuntimeException('That card payment has not gone through. Take the payment again.');
            }

            if ($this->minorUnits($gym, (float) $intent->amount) !== $this->minorUnits($gym, $amount)) {
                throw new \RuntimeException('The card machine took a different amount to the sale. Check it and try again.');
            }

            $metadata = $this->terminalPayments->providerMetadata($intent);
            $paymentIntentId = trim((string) ($metadata['stripe_payment_intent_id'] ?? ''));

            return [
                'provider_payment_id' => $paymentIntentId !== '' ? $paymentIntentId : (string) $intent->uuid,
                'card_brand' => (string) ($metadata['stripe_card_brand'] ?? ''),
                'card_last_four' => (string) ($metadata['stripe_card_last4'] ?? ''),
            ];
        }

        if (! str_starts_with($reference, 'pi_')) {
            throw new \RuntimeException('That card payment could not be found. Take the payment again.');
        }

        try {
            $paymentIntent = $this->stripeBilling->retrievePaymentIntent($gym, $reference);
        } catch (\Throwable $e) {
            Log::warning('A till card payment could not be checked with Stripe.', [
                'gym_id' => (int) $gym->id,
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);

            throw new \RuntimeException('We could not check that card payment with Stripe. Do not charge the card again — check Stripe first.');
        }

        $status = (string) ($paymentIntent->status ?? '');
        if ($status !== 'succeeded' && $status !== 'requires_capture') {
            throw new \RuntimeException('That card payment has not gone through. Take the payment again.');
        }

        $charged = (int) ($paymentIntent->amount_received ?? $paymentIntent->amount ?? 0);
        if ($charged !== $this->minorUnits($gym, $amount)) {
            throw new \RuntimeException('The card was charged a different amount to the sale. Check Stripe and try again.');
        }

        return [
            'provider_payment_id' => (string) ($paymentIntent->id ?? $reference),
            'card_brand' => '',
            'card_last_four' => '',
        ];
    }

    /**
     * A card sale refused after the card was checked. The customer has
     * usually paid by now, so the money has to be findable: the reference and
     * amount go in the log, and pos:unrecorded-card-payments lists them.
     *
     * @param  array<int, array<string, mixed>>  $legs
     */
    private function logRefusedCardSale(Gym $gym, PosRegister $till, array $legs, string $reason): void
    {
        $cardLegs = $this->cardLegReferences($legs);

        if ($cardLegs === []) {
            return;
        }

        Log::warning('A till card sale was refused after the card was taken.', [
            'gym_id' => (int) $gym->id,
            'pos_register_id' => (int) $till->id,
            'error' => $reason,
            'card_payments' => $cardLegs,
        ]);
    }

    /**
     * Whether a card leg on this request is one the earlier sale was not
     * paid with. Payments keep Stripe's id and the till's own reference, and
     * the till may send either.
     *
     * @param  array<int, array<string, mixed>>  $legs
     */
    private function carriesNewCardPayment(Transaction $existing, array $legs): bool
    {
        $known = [];
        foreach ($existing->payments as $payment) {
            $known[] = (string) $payment->provider_payment_id;
            $known[] = (string) data_get($payment->metadata, 'reference', '');
        }
        $known = array_filter($known, static fn (string $value): bool => $value !== '');

        foreach ($this->cardLegReferences($legs) as $leg) {
            if ($leg['reference'] !== '' && ! in_array($leg['reference'], $known, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $legs
     * @return array<int, array{reference: string, amount: float}>
     */
    private function cardLegReferences(array $legs): array
    {
        $references = [];

        foreach ($legs as $leg) {
            $method = (string) ($leg['method'] ?? '');

            if ($method !== 'card' && $method !== 'card_present') {
                continue;
            }

            $references[] = [
                'reference' => (string) ($leg['provider_payment_id'] ?? $leg['reference'] ?? ''),
                'amount' => round((float) ($leg['amount'] ?? 0), 2),
            ];
        }

        return $references;
    }

    /**
     * A card payment pays for one sale. A reference that is already on a
     * payment row is either a replay or somebody else's money.
     */
    private function assertPaymentNotAlreadyUsed(Gym $gym, string $providerPaymentId): void
    {
        if ($providerPaymentId === '') {
            return;
        }

        $used = Payment::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->where('provider_payment_id', $providerPaymentId)
            ->exists();

        if ($used) {
            throw new \RuntimeException('That card payment has already been put against a sale. Look it up in the Order Hub.');
        }
    }

    /**
     * The amount the way Stripe counts it.
     *
     * Most currencies are counted in hundredths; a handful — yen and the rest
     * of the zero-decimal list — are counted whole. Getting that wrong would
     * make every amount check fail and block the sale, so it is worth the few
     * lines.
     */
    private function minorUnits(Gym $gym, float $amount): int
    {
        $currency = strtoupper(trim((string) ($gym->currency ?: 'GBP')));

        $zeroDecimal = [
            'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA',
            'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
        ];

        return in_array($currency, $zeroDecimal, true)
            ? (int) round($amount)
            : (int) round($amount * 100);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Queries
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Every sale this gym has taken, whichever till took it.
     *
     * Named explicitly rather than left to the tenant scope: a software admin
     * has no tenant bound, so the scope applies nothing and this would read
     * every gym's sales.
     */
    private function baseSaleQuery(Gym $gym): Builder
    {
        return Transaction::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->where('type', 'sale')
            ->whereNull('deleted_at');
    }

    /**
     * The same, narrowed by whatever the cashier has filtered the hub to.
     */
    private function hubQuery(Request $request, Gym $gym): Builder
    {
        $query = $this->baseSaleQuery($gym);

        $channel = $this->scalarInput($request, 'channel');
        if ($channel === 'kiosk') {
            $query->where('source', 'like', 'kiosk%');
        } elseif ($channel === 'web') {
            $query->whereIn('source', ['online', 'web', 'member_portal', 'website']);
        } elseif ($channel === 'pos') {
            $query->where('source', 'not like', 'kiosk%')
                ->whereNotIn('source', ['online', 'web', 'member_portal', 'website']);
        }

        $payment = $this->scalarInput($request, 'payment');
        if ($payment === 'paid') {
            $query->where('payment_status', 'paid');
        } elseif ($payment === 'partial') {
            $query->where('payment_status', 'partial');
        } elseif ($payment === 'unpaid') {
            $query->whereIn('payment_status', ['pending', 'unpaid', 'failed']);
        }

        $window = $this->scalarInput($request, 'window');
        if ($window === '1h') {
            $query->where('created_at', '>=', Carbon::now()->subHour());
        } elseif ($window === 'today') {
            $query->whereBetween('created_at', [Carbon::now()->startOfDay(), Carbon::now()->endOfDay()]);
        }

        if ($request->query('mine') === '1') {
            $query->where('staff_id', (int) ($request->user()?->id ?? 0));
        }

        return $query;
    }

    /**
     * Narrow a query to one tab.
     *
     * Every sale lands in exactly one of these, and the rules match what
     * statusFor() reports back, so a row never shows in a tab its own label
     * contradicts.
     */
    private function applyTab(Builder $query, string $tab): void
    {
        match ($tab) {
            'voided' => $query->where('status', 'voided'),
            'held' => $query->where('status', '!=', 'voided')
                ->where(function (Builder $held): void {
                    $held->where('is_held', true)
                        ->orWhere('status', Transaction::STATUS_AWAITING_RECEPTION_PAYMENT);
                }),
            'completed' => $query->where('status', '!=', 'voided')
                ->where('is_held', false)
                ->where('status', '!=', Transaction::STATUS_AWAITING_RECEPTION_PAYMENT)
                ->where('payment_status', 'paid'),
            default => $query->where('status', '!=', 'voided')
                ->where('is_held', false)
                ->where('status', '!=', Transaction::STATUS_AWAITING_RECEPTION_PAYMENT)
                ->where('payment_status', '!=', 'paid'),
        };
    }

    /**
     * Orders a member placed somewhere else and is standing at the desk to pay
     * for.
     */
    private function payAtCounterQuery(Builder $query): Builder
    {
        return $query
            ->where('status', '!=', 'voided')
            ->where(function (Builder $waiting): void {
                $waiting->where('is_held', true)
                    ->orWhere('status', Transaction::STATUS_AWAITING_RECEPTION_PAYMENT);
            })
            ->where('payment_status', '!=', 'paid')
            ->where(function (Builder $elsewhere): void {
                $elsewhere->where('source', 'like', 'kiosk%')
                    ->orWhereIn('source', ['online', 'web', 'member_portal', 'website']);
            });
    }

    private function applySort(Builder $query, string $sort): void
    {
        match ($sort) {
            'oldest' => $query->orderBy('id'),
            'value_desc' => $query->orderByDesc('total_amount')->orderByDesc('id'),
            'value_asc' => $query->orderBy('total_amount')->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };
    }

    /**
     * A day's takings for the Order Hub.
     *
     * revenue is after refunds, on the same basis as the today chip: what was
     * sold, less the money handed back in the same window. It used to add up
     * the sales alone, so a sale refunded in full still counted at full value
     * and the hub disagreed with the chip beside it. sales_total keeps the
     * figure before refunds for the average sale.
     *
     * The sold side is the chip's own set of sales (PosRefundTotals::soldSales).
     * Counting every sale marked paid took in voided and parked sales the chip
     * leaves out, so the two figures still drifted apart.
     *
     * @return array{count: int, revenue: float, sales_total: float, refunds_total: float}
     */
    private function takingsBetween(Gym $gym, Carbon $from, Carbon $to): array
    {
        $row = PosRefundTotals::soldSales($gym)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('COUNT(*) as sale_count, COALESCE(SUM(total_amount), 0) as revenue')
            ->first();

        $sold = round((float) ($row->revenue ?? 0), 2);
        $refunds = app(PosRefundTotals::class)->between($gym, null, $from, $to);

        return [
            'count' => (int) ($row->sale_count ?? 0),
            'revenue' => round($sold - $refunds['total'], 2),
            'sales_total' => $sold,
            'refunds_total' => $refunds['total'],
        ];
    }

    private function tabName(string $tab): string
    {
        return in_array($tab, ['held', 'unsettled', 'completed', 'voided'], true) ? $tab : 'held';
    }

    /**
     * One sale of this gym's, or a 404.
     *
     * @param  array<int, string>  $with
     */
    private function findSale(Gym $gym, int|string $sale, array $with = []): Transaction
    {
        // withoutGlobalScopes() drops the soft-delete scope along with the
        // tenant one, and re-parking a bill soft-deletes the row it replaced.
        // Without this, an old parked id would still resolve.
        $query = Transaction::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->where('id', (int) $sale)
            ->whereNull('deleted_at');

        if ($with !== []) {
            $query->with($with);
        }

        $transaction = $query->first();

        if (! $transaction instanceof Transaction) {
            throw new NotFoundHttpException('That sale was not found.');
        }

        return $transaction;
    }

    // ─────────────────────────────────────────────────────────────────────
    // What a sale looks like on the wire
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The least the register needs after a sale: what to print on the receipt.
     *
     * @return array<string, mixed>
     */
    private function saleStub(Transaction $sale): array
    {
        return [
            'id' => (int) $sale->id,
            'receipt_number' => $sale->receipt_number ? (string) $sale->receipt_number : null,
            'transaction_number' => (string) $sale->transaction_number,
            'status' => $this->statusFor($sale),
            'payment_status' => $this->paymentStatusFor($sale),
            'total' => round((float) $sale->total_amount, 2),
        ];
    }

    /**
     * A row in the Order Hub list.
     *
     * @return array<string, mixed>
     */
    private function saleRow(Transaction $sale): array
    {
        $status = $this->statusFor($sale);

        return [
            'id' => (int) $sale->id,
            'receipt_number' => $sale->receipt_number ? (string) $sale->receipt_number : null,
            'external_order_reference' => $sale->receipt_number ? (string) $sale->receipt_number : null,
            'status' => $status,
            'payment_status' => $this->paymentStatusFor($sale),
            'source_type' => $this->sourceTypeFor($sale),
            'sales_channel_code' => $this->sourceTypeFor($sale),
            'pickup_label' => null,
            'subtotal' => round((float) $sale->subtotal, 2),
            'tax_total' => round((float) $sale->tax_amount, 2),
            'discount_total' => round((float) $sale->discount_amount, 2),
            'total' => round((float) $sale->total_amount, 2),
            'refunds_total' => round((float) ($sale->refunded_total ?? 0), 2),
            'item_count' => (int) ($sale->line_quantity ?? 0),
            'note' => $sale->notes ? (string) $sale->notes : null,
            'notes' => $sale->staff_notes ? (string) $sale->staff_notes : null,
            'customer' => $this->customerBlock($sale),
            'created_at' => optional($sale->created_at)->toIso8601String(),
            'held_at' => $status === 'held' ? optional($sale->created_at)->toIso8601String() : null,
            'completed_at' => optional($sale->completed_at)->toIso8601String(),
            'voided_at' => optional($sale->voided_at)->toIso8601String(),
        ];
    }

    /**
     * One sale in full, for the detail pane and for recall.
     *
     * unit_price goes out in the line's own money — the shelf price on a
     * tax-inclusive line, the net price on a tax-exclusive one — and
     * `price_includes_tax` says which, so a recalled bill is priced the way it
     * was rung up rather than taxed a second time.
     *
     * @return array<string, mixed>
     */
    private function saleDetail(Transaction $sale): array
    {
        $sale->loadMissing(['items', 'payments', 'customer']);

        // The member-pricing facts for every product on this sale, read from
        // the product table rather than left to the till to look up. See
        // memberPricingFacts().
        $products = $this->productsOnSale($sale);

        $row = $this->saleRow($sale);
        $row['item_count'] = (int) $sale->items->sum('quantity');
        $row['refunds_total'] = round((float) $sale->payments->sum('refund_amount'), 2);

        $row['items'] = $sale->items->map(fn ($item): array => [
            'id' => (int) $item->id,
            'product_id' => $item->product_id ? (int) $item->product_id : null,
            'membership_plan_id' => $item->membership_plan_id ? (int) $item->membership_plan_id : null,
            'product_name' => (string) $item->name,
            'name' => (string) $item->name,
            'sku' => $item->sku ? (string) $item->sku : null,
            'quantity' => (int) $item->quantity,
            'unit_price' => round((float) $item->unit_price, 2),
            'tax_rate_percent' => round((float) $item->tax_rate, 2),
            // Recalling a sale puts these lines back in a cart, and the cart
            // has to know whether unit_price already carries the tax. The row
            // says so itself: on a tax-inclusive line the tax is inside the
            // line total, so the line total is the discounted line and
            // nothing more.
            'price_includes_tax' => $this->lineIncludesTax($item),
            'tax_amount' => round((float) $item->tax_amount, 2),
            'discount_amount' => round((float) $item->discount_amount, 2),
            'line_total' => round((float) $item->line_total, 2),
            'catalog_item_id' => null,
            'catalog_variant_id' => null,
            // Recalling this bill or re-ordering it puts the line back in a
            // cart that has to quote a member the member price. The facts
            // travel with the line because the server knows the product row;
            // the till's catalogue is a filtered copy of it.
            ...$this->memberPricingFacts(
                $item->product_id ? ($products[(int) $item->product_id] ?? null) : null
            ),
        ])->all();

        $row['payments'] = $sale->payments->map(fn (Payment $payment): array => [
            'id' => (int) $payment->id,
            'method' => (string) $payment->payment_method,
            'payment_method' => (string) $payment->payment_method,
            'amount' => round((float) $payment->amount, 2),
            'status' => (string) $payment->status,
            'refunded_amount' => round((float) $payment->refund_amount, 2),
            'card_brand' => $payment->card_brand ? (string) $payment->card_brand : null,
            'card_last_four' => $payment->card_last_four ? (string) $payment->card_last_four : null,
            'at' => optional($payment->processed_at)->toIso8601String(),
        ])->all();

        // The refund list is built from the payments that have had money taken
        // back off them: there is no separate refund row to read.
        $row['refunds'] = $sale->payments
            ->filter(fn (Payment $payment): bool => (float) $payment->refund_amount > 0)
            ->values()
            ->map(fn (Payment $payment): array => [
                'id' => (int) $payment->id,
                'pos_payment_id' => (int) $payment->id,
                'amount' => round((float) $payment->refund_amount, 2),
                'status' => 'succeeded',
                'reason' => $payment->refund_reason ? (string) $payment->refund_reason : null,
                'at' => optional($payment->refunded_at)->toIso8601String(),
            ])->all();

        $row['customer_id'] = $sale->user_id ? (int) $sale->user_id : null;
        $row['tip_amount'] = round((float) $sale->tip_amount, 2);
        $row['change_given'] = round((float) $sale->change_given, 2);
        $row['currency'] = (string) $sale->currency;
        $row['held_discounts'] = $row['status'] === 'held' ? $this->heldDiscounts($sale) : [];
        // The membership a parked bill renews, so the till sends it again when
        // the bill is paid. Only a bill parked at a till: a kiosk order and a
        // finished sale carry a membership id for other reasons.
        $row['renew_membership_id'] = $sale->is_held && $sale->membership_id ? (int) $sale->membership_id : null;

        return $row;
    }

    /**
     * The discounts on a bill as the cashier typed them, for holding it: one
     * for the whole bill, and one for each line with money taken off.
     *
     * An amount beats a percentage on a line, the way PosCartPricingService
     * prices it. The figures on the saved lines cannot be used for this:
     * they also carry a member's own price as money off.
     *
     * @param  array<string, mixed>  $input  PosSaleService::normaliseTillPayload()'s input
     * @return array<int, array{scope: string, type: string, value: float, name: string}>
     */
    private function discountsAsTyped(array $input): array
    {
        $discounts = [];

        // Read the way PosCartPricingService reads them, so what the till
        // says was taken off is what was priced.
        $cartIsPercent = (string) ($input['discount_type'] ?? '') === 'percentage';
        $cartValue = round($this->positiveNumber($input['discount_amount'] ?? null), 2);
        if ($cartIsPercent) {
            $cartValue = min(100.0, $cartValue);
        }

        if ($cartValue > 0) {
            $discounts[] = [
                'scope' => 'cart',
                'type' => $cartIsPercent ? 'percent' : 'amount',
                'value' => $cartValue,
                'name' => '',
            ];
        }

        foreach ((array) ($input['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $amount = round($this->positiveNumber($item['discount_amount'] ?? null), 2);
            $percent = round($this->positiveNumber($item['discount_percent'] ?? null), 2);
            if ($amount <= 0 && $percent <= 0) {
                continue;
            }

            $discounts[] = [
                'scope' => 'line',
                'type' => $amount > 0 ? 'amount' : 'percent',
                'value' => $amount > 0 ? $amount : min(100.0, $percent),
                'name' => Str::limit(trim((string) ($item['name'] ?? '')), 120, ''),
            ];
        }

        return $discounts;
    }

    /**
     * A discount figure as PosCartPricingService::positiveNumber() reads it:
     * never below zero, so a minus sign cannot make it a surcharge.
     */
    private function positiveNumber(mixed $value): float
    {
        if (is_numeric($value)) {
            return max(0.0, (float) $value);
        }

        $cleaned = preg_replace('/[^0-9.]/', '', is_scalar($value) ? (string) $value : '');

        return is_numeric($cleaned) ? max(0.0, (float) $cleaned) : 0.0;
    }

    /**
     * What the cashier had taken off a held bill.
     *
     * Recalling a bill does not put its discounts back: whoever recalls it
     * may not be allowed to give them, and a manager's approval for them only
     * lasts a few minutes. The till says what they were instead, so the cashier can
     * give them again before taking payment rather than the customer paying
     * more than they were told without anybody noticing.
     *
     * A bill parked before the discounts were written down with it still has
     * its whole-bill discount on the sale row, as it was typed.
     *
     * @return array<int, array{scope: string, type: string, value: float, name: string}>
     */
    private function heldDiscounts(Transaction $sale): array
    {
        try {
            $held = AuditLog::query()
                ->withoutGlobalScopes()
                ->where('gym_id', (int) $sale->gym_id)
                ->where('auditable_type', Transaction::class)
                ->where('auditable_id', (int) $sale->id)
                ->where('event', 'pos.order.held')
                ->orderByDesc('id')
                ->first(['id', 'new_values']);
        } catch (\Throwable) {
            $held = null;
        }

        $values = $held !== null && is_array($held->new_values) ? $held->new_values : [];

        if (is_array($values['discounts'] ?? null)) {
            $discounts = [];

            foreach ($values['discounts'] as $discount) {
                if (! is_array($discount)) {
                    continue;
                }

                $type = ($discount['type'] ?? '') === 'percent' ? 'percent' : 'amount';
                $value = round($this->positiveNumber($discount['value'] ?? null), 2);
                if ($type === 'percent') {
                    $value = min(100.0, $value);
                }
                if ($value <= 0) {
                    continue;
                }

                $discounts[] = [
                    'scope' => ($discount['scope'] ?? '') === 'line' ? 'line' : 'cart',
                    'type' => $type,
                    'value' => $value,
                    'name' => is_scalar($discount['name'] ?? null) ? (string) $discount['name'] : '',
                ];
            }

            return $discounts;
        }

        $type = (string) $sale->discount_type === 'percentage' ? 'percent' : 'amount';
        $value = round($this->positiveNumber($sale->discount_value), 2);
        if ($type === 'percent') {
            $value = min(100.0, $value);
        }
        if ($value <= 0) {
            return [];
        }

        return [[
            'scope' => 'cart',
            'type' => $type,
            'value' => $value,
            'name' => '',
        ]];
    }

    /**
     * What a line costs a member, published on the line itself.
     *
     * The till used to work this out by looking the product up in its own
     * catalogue snapshot. That snapshot is Product::forPos() capped at 2,000
     * rows — a FILTERED copy — while the server prices from the table with no
     * filter at all. So a product taken off the tills since it was sold, or
     * one past the row cap, had no entry, the recalled or re-ordered line was
     * built with no member pricing, and a member's three tubs were quoted at
     * 104.97 against a server price of 95.97.
     *
     * These payloads are built here, where the product row is already in hand,
     * so the facts travel with the line and the catalogue is only the fallback
     * for a line the cashier added by tapping a tile.
     *
     * Spelled exactly as the catalogue snapshot spells them
     * (PosSyncService::productRow) so the till reads one shape either way, and
     * the raw member_price column with the percentage beside it, because
     * Product::getPriceForUser takes the product's own member price first and
     * otherwise the larger of the two percentages — which only the till can
     * work out, since the plan's share comes with the customer.
     *
     * @return array<string, mixed>
     */
    private function memberPricingFacts(?Product $product): array
    {
        return [
            'eligible_for_member_discount' => (bool) ($product?->eligible_for_member_discount),
            'member_price' => $product?->member_price !== null
                ? round((float) $product->member_price, 2)
                : null,
            'member_discount_percentage' => $product?->member_discount_percentage !== null
                ? round((float) $product->member_discount_percentage, 2)
                : null,
        ];
    }

    /**
     * Every product behind a sale's lines, keyed by id.
     *
     * Deliberately NOT forPos(): the pricer has no such filter either, and a
     * product hidden from the tills is exactly the case this exists for. The
     * gym id is explicit and the global scopes are off, the same way the
     * pricing service loads them — a software admin has no tenant bound, so
     * the scope would apply nothing.
     *
     * @return array<int, Product>
     */
    private function productsOnSale(Transaction $sale): array
    {
        $ids = $sale->items
            ->filter(fn ($item): bool => (bool) $item->product_id)
            ->pluck('product_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return [];
        }

        return Product::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $sale->gym_id)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function customerBlock(Transaction $sale): ?array
    {
        $customer = $sale->relationLoaded('customer') ? $sale->customer : null;

        if (! $customer instanceof User) {
            return $sale->user_id ? ['id' => (int) $sale->user_id, 'name' => ''] : null;
        }

        $membership = $customer->getCurrentMembership();

        return [
            'id' => (int) $customer->id,
            'name' => trim((string) $customer->first_name.' '.(string) $customer->last_name),
            'phone' => $customer->phone ? (string) $customer->phone : null,
            'email' => $customer->email ? (string) $customer->email : null,
            // Recalling a held bill puts this member back on the sale, so the
            // register needs the same two facts it gets from the member search
            // to price the basket the way the sale will be rung up.
            'member_pricing' => [
                // A day pass whose day has gone gets no member price (see
                // User::hasActiveMembership), so it must not here either.
                'active' => $membership !== null && $customer->hasActiveMembership(),
                'plan_discount_percentage' => round(
                    (float) ($membership?->membershipPlan->epos_discount_percentage ?? 0),
                    2
                ),
            ],
        ];
    }

    /**
     * The word the register uses for where a sale has got to.
     *
     * A bill parked at the till and an order a member started at the kiosk are
     * both 'held': the register recalls both the same way, and both are waiting
     * for somebody to pay at the counter.
     */
    private function statusFor(Transaction $sale): string
    {
        if ($sale->isVoided()) {
            return 'voided';
        }

        if ($sale->is_held || (string) $sale->status === Transaction::STATUS_AWAITING_RECEPTION_PAYMENT) {
            return 'held';
        }

        if ((string) $sale->payment_status === 'paid') {
            return 'completed';
        }

        return 'unsettled';
    }

    /**
     * 'pending' on our side is 'unpaid' on the register's, and the register
     * decides whether to offer "take payment" on that word.
     */
    private function paymentStatusFor(Transaction $sale): string
    {
        return match ((string) $sale->payment_status) {
            'paid' => 'paid',
            'partial' => 'partial',
            'refunded' => 'refunded',
            default => 'unpaid',
        };
    }

    private function sourceTypeFor(Transaction $sale): string
    {
        $source = (string) $sale->source;

        if (str_starts_with($source, 'kiosk')) {
            return 'kiosk';
        }

        if (in_array($source, ['online', 'web', 'member_portal', 'website'], true)) {
            return 'web';
        }

        return 'pos';
    }

    // ─────────────────────────────────────────────────────────────────────
    // Odds and ends
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The shift to put a sale on.
     *
     * Every cash figure and every end-of-day total is scoped on this, so a sale
     * that goes in without one leaves the close reading zero.
     */
    private function shiftIdFor(PosRegister $till, ?int $claimed): ?int
    {
        if ($claimed !== null && $claimed > 0) {
            $shift = $till->sessions()->withoutGlobalScopes()->whereKey($claimed)->first();
            if ($shift !== null) {
                return (int) $shift->id;
            }
        }

        return $this->openShift($till)?->id;
    }

    /**
     * Whether a till offers this tender at all.
     *
     * @param  array<int, array<string, mixed>>  $legs
     */
    private function unsupportedTender(PosRegister $till, array $legs): ?string
    {
        $allowed = $till->enabledPaymentMethods();

        // Never configured: the till takes everything, which is what it did
        // before anybody opened the settings page.
        if ($allowed === null) {
            return null;
        }

        foreach ($legs as $leg) {
            $method = (string) ($leg['method'] ?? '');
            if ($method !== '' && ! in_array($method, $allowed, true)) {
                return str_replace('_', ' ', $method);
            }
        }

        return null;
    }

    /**
     * Whether this refund finishes the sale off, so the stock can go back.
     *
     * Only the refund that crosses the line counts. amount_paid leaves the tip
     * out but the payment's amount carries it, so refunding the goods and then
     * the tip used to pass this twice, and every item went back on the shelf
     * a second time. Once earlier refunds cover the sale, the stock is back.
     */
    private function refundClearsSale(Transaction $sale, float $amount): bool
    {
        $paid = round((float) $sale->amount_paid, 2);
        if ($paid <= 0) {
            return false;
        }

        $alreadyRefunded = round((float) $sale->payments()->sum('refund_amount'), 2);

        if ($alreadyRefunded + 0.0001 >= $paid) {
            return false;
        }

        return round($alreadyRefunded + $amount, 2) + 0.0001 >= $paid;
    }

    /**
     * Put a receipt in the print queue, unless the till printed it itself.
     *
     * @param  array<string, mixed>  $print
     */
    private function handleReceiptPrinting(
        Request $request,
        Gym $gym,
        PosRegister $till,
        User $staff,
        Transaction $sale,
        array $print
    ): void {
        $printedLocally = (bool) ($print['receipt_printed_locally'] ?? false);

        if ($printedLocally) {
            $this->recordActivity($request, $gym, $staff, $sale, 'pos.order.receipt_printed', 'Receipt printed on the till');

            return;
        }

        $this->queueReceipt($gym, $till, $staff, $sale);
    }

    /**
     * A queued receipt job, with a reference of its own every time.
     */
    private function queueReceipt(Gym $gym, PosRegister $till, User $staff, Transaction $sale): ?PosPrintJob
    {
        try {
            $sale->loadMissing(['items', 'payments']);

            $job = new PosPrintJob();
            $job->forceFill([
                'gym_id' => (int) $gym->id,
                'transaction_id' => (int) $sale->id,
                'pos_printer_id' => $till->receiptPrinterId(),
                'created_by_user_id' => (int) $staff->id,
                'status' => PosPrintJob::STATUS_QUEUED,
                'attempts' => 0,
                'client_ref' => (string) Str::uuid(),
                'payload' => [
                    'type' => 'receipt',
                    'transaction_id' => (int) $sale->id,
                    'order_number' => $sale->receipt_number ? (string) $sale->receipt_number : (string) $sale->id,
                    'register' => (string) $till->name,
                    'currency' => (string) $sale->currency,
                    'totals' => [
                        'subtotal' => round((float) $sale->subtotal, 2),
                        'discount_total' => round((float) $sale->discount_amount, 2),
                        'tax_total' => round((float) $sale->tax_amount, 2),
                        'tip_amount' => round((float) $sale->tip_amount, 2),
                        'total' => round((float) $sale->total_amount, 2),
                        'change_given' => round((float) $sale->change_given, 2),
                    ],
                    'items' => $sale->items->map(fn ($item): array => [
                        'name' => (string) $item->name,
                        'quantity' => (int) $item->quantity,
                        'unit_price' => round((float) $item->unit_price, 2),
                        'discount_amount' => round((float) $item->discount_amount, 2),
                        'line_total' => round((float) $item->line_total, 2),
                    ])->all(),
                    'payments' => $sale->payments->map(fn (Payment $payment): array => [
                        'method' => (string) $payment->payment_method,
                        'amount' => round((float) $payment->amount, 2),
                    ])->all(),
                ],
            ]);
            $job->save();

            return $job;
        } catch (\Throwable $e) {
            // A receipt that will not queue must not undo a sale that has
            // already been paid for. The cashier can print it again.
            Log::warning('A till receipt could not be queued.', [
                'gym_id' => (int) $gym->id,
                'transaction_id' => (int) $sale->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Write down what somebody did to a sale.
     *
     * @param  array<string, mixed>  $extra  anything else to keep with it
     */
    private function recordActivity(
        Request $request,
        Gym $gym,
        User $staff,
        Transaction $sale,
        string $event,
        string $description,
        array $extra = []
    ): void {
        try {
            AuditLog::query()->create([
                'gym_id' => (int) $gym->id,
                'user_id' => (int) $staff->id,
                'auditable_type' => Transaction::class,
                'auditable_id' => (int) $sale->id,
                'event' => $event,
                'new_values' => [
                    'status' => (string) $sale->status,
                    'payment_status' => (string) $sale->payment_status,
                    'total' => round((float) $sale->total_amount, 2),
                ] + $extra,
                'ip_address' => ClientIp::forRequest($request)->address,
                'user_agent' => (string) $request->userAgent(),
                'url' => $request->fullUrl(),
                'notes' => $description,
            ]);
        } catch (\Throwable $e) {
            Log::warning('A till action could not be written to the audit trail.', [
                'gym_id' => (int) $gym->id,
                'transaction_id' => (int) $sale->id,
                'event' => $event,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The sentence the cashier reads.
     *
     * Service exceptions are already written for a person. Anything else is a
     * fault on our side and gets the plain fallback rather than a stack of
     * jargon on the screen.
     */
    /**
     * Whether a saved line's unit price already had the tax inside it.
     *
     * transaction_items has no column for it, but the row gives it away: a
     * tax-inclusive line's total IS the discounted line, because the tax was
     * taken out of it rather than added on. A line with no tax on it answers
     * the same either way.
     */
    private function lineIncludesTax(TransactionItem $item): bool
    {
        $tax = round((float) $item->tax_amount, 2);
        if ($tax <= 0) {
            return false;
        }

        $native = round(
            ((float) $item->unit_price * max(1, (int) $item->quantity)) - (float) $item->discount_amount,
            2
        );

        return abs(round((float) $item->line_total, 2) - $native) < 0.005;
    }

    private function plainError(\Throwable $e, string $fallback): string
    {
        if ($e instanceof \App\Exceptions\TransactionException) {
            return $this->plainTransactionError(trim($e->getMessage()), $fallback);
        }

        // A membership the gym's rules refuse (no date of birth, too young,
        // plan not on sale) will be refused however often the cashier tries,
        // so they need the reason, not "try once more".
        if ($e instanceof \App\Exceptions\MembershipException) {
            return PosSaleService::plainMembershipProblem($e);
        }

        // A refund the payment provider turned down. Stripe's reason (already
        // refunded, disputed, not connected) tells the cashier what to do, so
        // it is shown rather than "could not be made".
        if ($e instanceof \App\Exceptions\PaymentException) {
            return $this->plainPaymentError(trim($e->getMessage()), $fallback);
        }

        if ($e instanceof \RuntimeException) {
            $message = trim($e->getMessage());

            if ($message !== '') {
                return $message;
            }
        }

        return $fallback;
    }

    /**
     * PaymentException wording, as a receptionist would say it. A refusal
     * from the provider arrives as "Refund failed: <reason>", and the reason
     * is written for the till.
     */
    private function plainPaymentError(string $message, string $fallback): string
    {
        if (str_starts_with($message, 'Refund failed: ')) {
            $reason = trim(substr($message, strlen('Refund failed: ')));

            return match ($reason) {
                '', 'Provider not supported for refunds' => $fallback,
                default => $reason,
            };
        }

        return match ($message) {
            'Refund amount exceeds payment amount' => 'That is more than is left to refund on this payment.',
            'This payment cannot be refunded' => 'This payment cannot be refunded. It may not have gone through, or it has already been refunded.',
            default => $fallback,
        };
    }

    /**
     * TransactionException predates the till and its wording was written for a
     * developer reading a log. Say the same thing the way a receptionist would.
     */
    private function plainTransactionError(string $message, string $fallback): string
    {
        if (str_starts_with($message, 'Insufficient stock for: ')) {
            $product = trim(substr($message, strlen('Insufficient stock for: ')));

            return $product !== ''
                ? "There is not enough {$product} left to sell. Take it off the sale or count the shelf."
                : 'There is not enough stock left to sell one of those items.';
        }

        return match ($message) {
            'Transaction has already been paid' => 'That sale has already been paid for.',
            'Insufficient payment amount' => 'The payment does not cover the sale. Check the amounts.',
            'Transaction has already been voided' => 'That sale has already been voided.',
            'Cannot void a paid transaction. Use refund instead.' => 'That sale has been paid for. Refund it instead of voiding it.',
            'Cannot refund unpaid transaction' => 'That sale has not been paid for, so there is nothing to refund.',
            'Transaction not found' => 'That sale was not found.',
            'This transaction cannot be modified' => 'That sale can no longer be changed.',
            default => $message !== '' ? $message : $fallback,
        };
    }
}
