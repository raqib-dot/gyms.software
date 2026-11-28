<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Exceptions\MembershipException;
use App\Exceptions\RefundNotStartedException;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\OfflineHubEvent;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\MembershipBillingStateService;
use App\Services\MembershipRenewalChargeService;
use App\Services\MembershipService;
use App\Services\Offline\OfflineOutboxRecorder;
use App\Services\PaymentService;
use App\Services\TransactionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ringing up a sale, for every till the gym has.
 *
 * There are two tills: the tablet kiosk on a token, and the staffed register
 * in a browser. They sell the same things to the same people out of the same
 * stock, so they must take money the same way — including the awkward parts,
 * which is most of this file:
 *
 *   - a plain retail sale out of the shop
 *   - selling a membership, which has to create the membership afterwards
 *   - renewing one, which must not start a new period when the member is
 *     simply late paying for the one they are already in
 *   - finishing a sale a member started at the kiosk and was sent to
 *     reception to pay for (a "pending recall")
 *
 * That last one is why the recall branch looks fussy. A member who signs up at
 * the kiosk and pays at the desk, a member whose card failed and who is paying
 * at the door, and a member who picked a different package at the desk than
 * they picked at the kiosk all end up here, and each needs the membership put
 * in a different state afterwards.
 *
 * The rules that are easy to break and expensive to get wrong:
 *
 *   - a recall submits customer_id as null; keep the customer already on the
 *     sale, or the member loses the purchase off their history
 *   - stock moves when the money is taken, never at hold, and a shortage has
 *     to roll the whole sale back rather than leave a paid sale with unmoved
 *     stock
 *   - the gym is always passed in, never read from the ambient tenant, because
 *     a software admin has no tenant bound and a queued replay has no request
 */
class PosSaleService
{
    /** The kiosk hands a sale to reception under this source. */
    public const RECALL_SOURCE = 'kiosk_pending_recall';

    public const RECALL_STATUS = 'pending_recall';

    public const RECALL_TRANSACTION_STATUS = 'awaiting_reception_payment';

    /** Price the cart the way the kiosk always has. */
    public const PRICING_LEGACY = 'legacy';

    /** Price it through PosCartPricingService: cashier discounts, net maths. */
    public const PRICING_CART = 'cart';

    /**
     * Where a sale writes down what it did to a membership, on the metadata of
     * each of its payments. A refund reads it back to undo that change.
     */
    public const MEMBERSHIP_CHANGE_KEY = 'pos_membership_change';

    public const MEMBERSHIP_RENEWED = 'renewed';

    public const MEMBERSHIP_CREATED = 'created';

    /**
     * The membership columns a till renewal changes, and so the ones a full
     * refund puts back. Read raw, so they go back exactly as they were.
     */
    private const MEMBERSHIP_SNAPSHOT_FIELDS = [
        'status',
        'end_date',
        'next_billing_date',
        'renewal_count',
        'renewed_at',
        'auto_renew',
        'payment_method',
        'last_payment_date',
        'last_billing_date',
        'expired_at',
    ];

    /**
     * The columns that must still read what the sale left them at before a
     * refund may put the old values back. If any of them has moved, something
     * else changed the membership since, and undoing the sale would undo that.
     */
    private const MEMBERSHIP_UNCHANGED_FIELDS = [
        'status',
        'end_date',
        'next_billing_date',
        'renewal_count',
    ];

    public function __construct(
        protected TransactionService $transactions,
        protected MembershipService $memberships,
        protected PaymentService $payments,
        protected PosCartPricingService $pricing,
        protected PosOrderNumberService $orderNumbers,
    ) {}

    // ─────────────────────────────────────────────────────────────────────
    // Validation both tills share
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The rules for a cart submitted to either till.
     *
     * @return array<string, mixed>
     */
    public static function cartRules(): array
    {
        return [
            'customer_id' => ['nullable', 'integer', 'exists:users,id'],
            'renew_membership_id' => ['nullable', 'integer', 'exists:memberships,id'],
            'recall_transaction_id' => ['nullable', 'integer', 'exists:transactions,id'],
            'items' => ['required_without:recall_transaction_id', 'array', 'min:1'],
            'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.membership_plan_id' => ['nullable', 'integer', 'exists:membership_plans,id'],
            'items.*.name' => ['required_without:items.*.product_id', 'string', 'max:100'],
            'items.*.item_type' => ['nullable', 'string', 'in:product,custom,membership,class'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // Whether unit_price already has the tax inside it. Only read for
            // a line with no product behind it — a product line is priced from
            // the product row's own flag — but it HAS to survive validation:
            // validated() drops anything with no rule, and a typed-in
            // tax-inclusive line with this key stripped gets taxed on top, so
            // 3 x GBP 34.99 at 20% rings GBP 125.96 instead of GBP 104.97.
            'items.*.price_includes_tax' => ['nullable', 'boolean'],
            'items.*.description' => ['nullable', 'string', 'max:500'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'discount_type' => ['nullable', 'string', 'in:fixed,percentage'],
            'notes' => ['nullable', 'string', 'max:500'],
            'payment_method' => ['nullable', 'string', 'in:cash,card'],
            'amount_tendered' => ['nullable', 'numeric', 'min:0'],
            // What the till quoted the customer, before the tip. The sale is
            // refused when the server prices the cart differently rather than
            // absorbing the gap into change — see TransactionService. It needs
            // a rule like everything else here: validated() drops what has
            // none, and a quote that never arrives is a guard that never runs.
            'total' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * The rules for what the staffed register actually posts.
     *
     * These are the register's own field names, not ours — see
     * normaliseTillPayload(). Validate with these, then normalise, then ring
     * up. Unknown keys are left alone rather than rejected: the register sends
     * `_token` in the body on every POST, and a rule set that refused extras
     * would turn every sale into a 422.
     *
     * @return array<string, mixed>
     */
    public static function tillRules(): array
    {
        return [
            'cart_id' => ['nullable', 'string', 'max:64'],
            'local_sale_id' => ['nullable', 'string', 'max:64'],
            'customer_id' => ['nullable', 'integer', 'exists:users,id'],
            // The membership this sale renews, when the till was opened from
            // "renew on the till". Same spelling and same job as in
            // cartRules(): without it ringUp() never reaches its renewal
            // branch, and a paid renewal writes a SECOND membership row while
            // the expired one stays expired.
            'renew_membership_id' => ['nullable', 'integer', 'exists:memberships,id'],
            'hold_sale_id' => ['nullable', 'integer'],
            'held_bill_id' => ['nullable', 'string', 'max:64'],
            'pos_register_session_id' => ['nullable', 'integer'],

            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['nullable', 'integer'],
            'items.*.membership_plan_id' => ['nullable', 'integer'],
            'items.*.product_name' => ['nullable', 'string', 'max:191'],
            'items.*.sku' => ['nullable', 'string', 'max:100'],
            'items.*.item_type' => ['nullable', 'string', 'in:product,custom,membership,class'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.tax_rate_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // See cartRules(): normaliseTillPayload reads this, so it needs a
            // rule or validated() throws it away and a typed-in tax-inclusive
            // line is taxed a second time.
            'items.*.price_includes_tax' => ['nullable', 'boolean'],
            // The saving the till worked out for the member on screen. Kept so
            // the posted line survives validation intact, but nothing is
            // priced from it: the server re-reads the product row and works
            // the member price out again itself.
            'items.*.member_discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.note' => ['nullable', 'string', 'max:500'],

            'discount' => ['nullable', 'array'],
            // 'none' is what the till sends when the cashier has applied no
            // cart discount at all - it is the default in cart.slice.js, not a
            // stray value. Leaving it out of this list refused every ordinary
            // cash sale, because cash checkout goes through the offline queue.
            'discount.type' => ['nullable', 'string', 'in:none,percent,amount,percentage,fixed'],
            'discount.value' => ['nullable', 'numeric', 'min:0'],
            'cart_discount_type' => ['nullable', 'string', 'in:none,percent,amount,percentage,fixed'],
            'cart_discount_value' => ['nullable', 'numeric', 'min:0'],

            'tip_total' => ['nullable', 'numeric', 'min:0'],
            // The figure on the Pay button, before the tip. See cartRules():
            // the sale is refused when the server prices the cart differently.
            // Same spelling on both rule sets on purpose — two spellings for
            // one fact is how the last one of these got lost.
            'total' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
            'order_context' => ['nullable', 'array'],
            'order_context.note' => ['nullable', 'string', 'max:500'],

            'payments' => ['nullable', 'array', 'max:4'],
            'payments.*.method' => ['required_with:payments', 'string', 'in:cash,card,card_present,bank_transfer,other'],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'min:0.01'],
            'payments.*.tendered' => ['nullable', 'numeric', 'min:0'],
            'payments.*.tip_amount' => ['nullable', 'numeric', 'min:0'],
            'payments.*.stripe_payment_intent_id' => ['nullable', 'string', 'max:191'],
            'payments.*.card_reader_reference' => ['nullable', 'string', 'max:191'],
        ];
    }

    /**
     * Why a membership could not be sold, in words the person at the desk
     * can act on.
     *
     * MembershipService words these for any caller, and some of them read
     * like a log line. Both tills show this to the cashier: the live till in
     * place of "try once more", which could never work, and the offline queue
     * as the reason it stopped sending the sale.
     */
    public static function plainMembershipProblem(MembershipException $e): string
    {
        $message = trim($e->getMessage());

        if (str_starts_with($message, 'Date of birth is required')) {
            $age = preg_match('/minimum age is (\d+)/', $message, $m) === 1 ? (int) $m[1] : null;

            return $age !== null
                ? sprintf('Add the member\'s date of birth to their profile before selling them a membership. Members must be at least %d.', $age)
                : 'Add the member\'s date of birth to their profile before selling them a membership.';
        }

        if (str_starts_with($message, 'Minimum age to use the gym is')) {
            $age = preg_match('/is (\d+)\./', $message, $m) === 1 ? (int) $m[1] : null;

            return $age !== null
                ? sprintf('This member is under %d, so they cannot have a membership.', $age)
                : 'This member is too young to have a membership.';
        }

        return match ($message) {
            'User already has an active membership' => 'This member already has a membership running. Renew that one instead.',
            'This membership plan is not currently available' => 'That plan is not on sale right now. Choose a different plan.',
            'This membership cannot be renewed' => 'That membership cannot be renewed. Sell the member a new one instead.',
            '' => 'That membership could not be sold.',
            default => $message,
        };
    }

    /**
     * Wording a receptionist can act on, keyed by the rule that failed.
     *
     * @return array<string, string>
     */
    public static function cartMessages(): array
    {
        return [
            'items.required_without' => 'Add something to the sale first.',
            'items.*.quantity.min' => 'Every line needs a quantity of at least one.',
            'payments.*.amount.min' => 'A payment has to be for more than nothing.',
            'payments.max' => 'A sale can be split across at most four payments.',
        ];
    }

    /**
     * Turn what the register actually posts into what this service takes.
     *
     * The register was ported from another product and its field names came
     * with it, so they do not match ours: a line is `product_name` and
     * `tax_rate_percent`, a cart discount is `{type: 'percent'|'amount'}`
     * rather than percentage/fixed, and the sale is named `cart_id` online and
     * `local_sale_id` in the offline queue. The register is not ours to
     * rename, so the translation lives here — in one place, used by the
     * checkout endpoint and by the offline flush alike, so the two cannot
     * drift.
     *
     * A card leg arrives carrying `stripe_payment_intent_id`. That is a claim,
     * not a fact: it is copied through untouched, and the caller must verify it
     * with the provider before the sale is treated as paid.
     *
     * @param  array<string, mixed>  $payload
     * @return array{input: array<string, mixed>, context: array<string, mixed>}
     */
    public function normaliseTillPayload(array $payload): array
    {
        $items = [];
        foreach ((array) ($payload['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $items[] = [
                'product_id' => ! empty($item['product_id']) ? (int) $item['product_id'] : null,
                'membership_plan_id' => ! empty($item['membership_plan_id']) ? (int) $item['membership_plan_id'] : null,
                'name' => (string) ($item['product_name'] ?? $item['name'] ?? 'Item'),
                'sku' => $item['sku'] ?? null,
                'item_type' => (string) ($item['item_type'] ?? (! empty($item['membership_plan_id']) ? 'membership' : (! empty($item['product_id']) ? 'product' : 'custom'))),
                // Passed through as it came: a line with nothing on it is
                // dropped by the pricing service, the same way the register
                // drops it, rather than quietly becoming one unit here.
                'quantity' => (int) ($item['quantity'] ?? 1),
                'unit_price' => (float) ($item['unit_price'] ?? 0),
                'tax_rate' => (float) ($item['tax_rate_percent'] ?? $item['tax_rate'] ?? 0),
                // Only read for a line with no product behind it; a product
                // line is priced from the product row's own flag.
                'price_includes_tax' => filter_var($item['price_includes_tax'] ?? false, FILTER_VALIDATE_BOOL),
                'discount_amount' => (float) ($item['discount_amount'] ?? 0),
                'discount_percent' => (float) ($item['discount_percent'] ?? 0),
                'notes' => $item['note'] ?? $item['notes'] ?? null,
            ];
        }

        // 'percent' and 'amount' are the register's words for what this side
        // of the wire calls 'percentage' and 'fixed'.
        $discountType = (string) (
            data_get($payload, 'discount.type')
            ?? $payload['cart_discount_type']
            ?? 'amount'
        );
        $discountValue = (float) (
            data_get($payload, 'discount.value')
            ?? $payload['cart_discount_value']
            ?? 0
        );

        // 'none' means the cashier applied no cart discount. Zero the value so a
        // stale figure left on the payload cannot come off the bill.
        if ($discountType === 'none') {
            $discountValue = 0.0;
        }

        $notes = $payload['notes'] ?? data_get($payload, 'order_context.note');

        $holdSaleId = (int) ($payload['hold_sale_id'] ?? 0);
        if ($holdSaleId <= 0) {
            // The offline queue spells it 'server-held-<id>'.
            $heldBillId = (string) ($payload['held_bill_id'] ?? '');
            if (preg_match('/^server-held-(\d+)$/', $heldBillId, $matches) === 1) {
                $holdSaleId = (int) $matches[1];
            }
        }

        $payments = [];
        foreach ((array) ($payload['payments'] ?? []) as $leg) {
            if (! is_array($leg)) {
                continue;
            }

            $payments[] = array_filter([
                'method' => (string) ($leg['method'] ?? 'cash'),
                'amount' => round((float) ($leg['amount'] ?? 0), 2),
                'tendered' => isset($leg['tendered']) ? round((float) $leg['tendered'], 2) : null,
                'tip_amount' => round((float) ($leg['tip_amount'] ?? 0), 2),
                // Unverified until the caller checks it with Stripe.
                'provider_payment_id' => $leg['stripe_payment_intent_id'] ?? null,
                'reference' => $leg['card_reader_reference'] ?? $leg['reference'] ?? null,
            ], static fn ($value): bool => $value !== null);
        }

        $input = [
            'customer_id' => ! empty($payload['customer_id']) ? (int) $payload['customer_id'] : null,
            // Carried through untouched: ringUp() checks it against this gym
            // and against the customer on the sale before it renews anything.
            'renew_membership_id' => ! empty($payload['renew_membership_id'])
                ? (int) $payload['renew_membership_id']
                : null,
            'items' => $items,
            'discount_type' => $discountType === 'percent' || $discountType === 'percentage' ? 'percentage' : 'fixed',
            'discount_amount' => max(0.0, $discountValue),
            'notes' => $notes !== null ? (string) $notes : null,
            'hold_transaction_id' => $holdSaleId > 0 ? $holdSaleId : null,
        ];

        $context = [
            'pricing' => self::PRICING_CART,
            'atomic' => true,
            'allocate_order_number' => true,
            'payments' => $payments,
            'tip_amount' => round((float) ($payload['tip_total'] ?? 0), 2),
            // Online sales name the cart; the offline queue names the sale.
            // Either way it is the same promise: send this twice and it is
            // still one sale.
            'client_sale_id' => (string) ($payload['local_sale_id'] ?? $payload['cart_id'] ?? '') ?: null,
            // What the till told the customer the sale came to, before the
            // tip. Carried through so createSale can refuse a cart the two
            // sides price differently instead of quietly ringing one figure
            // while the cashier collects another.
            'quoted_total' => isset($payload['total']) && is_numeric($payload['total'])
                ? round((float) $payload['total'], 2)
                : null,
            'pos_register_session_id' => ! empty($payload['pos_register_session_id'])
                ? (int) $payload['pos_register_session_id']
                : null,
        ];

        return ['input' => $input, 'context' => $context];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Pricing and lookups
    // ─────────────────────────────────────────────────────────────────────

    /**
     * What the cart costs, worked out on the server. Nothing is written.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, mixed>  $options
     * @return array{currency: string, lines: array<int, array<string, mixed>>, totals: array<string, float>}
     */
    public function priceCart(Gym $gym, array $items, array $options = []): array
    {
        return $this->pricing->price($gym, $items, $options);
    }

    /**
     * The sale this submit already produced, if the till is sending it again.
     *
     * The till names every sale before it submits. A reply that never arrived,
     * a tablet that flushed its queue twice — both come back with the same
     * name, and both must find the sale that is already there rather than ring
     * it up a second time.
     */
    public function findByClientSaleId(int $gymId, ?string $clientSaleId): ?Transaction
    {
        $clientSaleId = trim((string) $clientSaleId);
        if ($clientSaleId === '') {
            return null;
        }

        return Transaction::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $gymId)
            ->where('client_sale_id', $clientSaleId)
            ->with(['items.product', 'payments', 'user'])
            ->first();
    }

    // ─────────────────────────────────────────────────────────────────────
    // The sale
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Ring up a sale.
     *
     * @param  array<string, mixed>  $input  the validated request body
     * @param  array<string, mixed>  $context
     *   source                    what to stamp transactions.source with
     *   terminal_id               the till's code, onto the sale and its payments
     *   pos_register_id           which till
     *   pos_register_session_id   which shift
     *   client_sale_id            the till's name for this sale
     *   tip_amount                a tip the cashier added
     *   payments                  split tender legs; without these the single
     *                             payment_method on $input is used
     *   pricing                   'legacy' (kiosk) or 'cart' (staffed till)
     *   allocate_order_number     take the next counter number for the day
     *   atomic                    wrap the whole thing in one transaction
     *
     * @return array{transaction: Transaction, membership_renewed: bool, membership_created: bool, membership_activated: bool, created_membership_id: ?int, duplicate: bool, message: string}
     */
    public function ringUp(Gym $gym, User $staff, array $input, array $context = []): array
    {
        $existing = $this->findByClientSaleId((int) $gym->id, $context['client_sale_id'] ?? null);
        if ($existing) {
            return [
                'transaction' => $existing,
                'membership_renewed' => false,
                'membership_created' => false,
                'membership_activated' => false,
                'created_membership_id' => $existing->membership_id ? (int) $existing->membership_id : null,
                'duplicate' => true,
                'message' => 'That sale was already recorded.',
            ];
        }

        $run = fn (): array => $this->performRingUp($gym, $staff, $input, $context);

        return ($context['atomic'] ?? false) ? DB::transaction($run) : $run();
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function performRingUp(Gym $gym, User $staff, array $input, array $context): array
    {
        $paymentMethod = $this->primaryPaymentMethod($input, $context);

        // Every ring-up resolves this, not just the online one - see
        // routePendingRecall().
        $input = $this->routePendingRecall($gym, $input);

        $recallTransactionId = (int) ($input['recall_transaction_id'] ?? 0);
        if ($recallTransactionId > 0) {
            return $this->finaliseRecall($gym, $input, $context, $recallTransactionId, $paymentMethod);
        }

        // Only one membership plan can be sold at a time: the membership that
        // comes out the other side belongs to one plan, so two would leave the
        // member on whichever happened to be last.
        $membershipPlanId = null;
        $membershipQuantity = 1;
        foreach (($input['items'] ?? []) as $item) {
            if (empty($item['membership_plan_id'])) {
                continue;
            }

            $id = (int) $item['membership_plan_id'];
            if ($membershipPlanId !== null && $membershipPlanId !== $id) {
                throw new \RuntimeException('Only one membership plan can be sold per transaction');
            }

            $membershipPlanId = $id;
            $membershipQuantity = max(1, (int) ($item['quantity'] ?? 1));
        }

        $membershipToRenew = null;
        $sellsNewMembership = empty($input['renew_membership_id']);

        // Paying for a bill that was parked earlier. The parked row is
        // replaced rather than edited, and the customer it was parked with
        // stays on it — the till posts no customer id when it recalls, and
        // dropping it would take the purchase off that member's history.
        $heldSale = $this->findHeldSale($gym, (int) ($input['hold_transaction_id'] ?? 0));
        if ($heldSale) {
            if (empty($input['customer_id'])) {
                $input['customer_id'] = $heldSale->user_id;
            }

            // The customer has already been told this number.
            if ($heldSale->receipt_number) {
                $context['carry_order_number'] = $heldSale->receipt_number;
            }
        }

        $options = [
            'discount_amount' => $input['discount_amount'] ?? 0,
            'discount_type' => $input['discount_type'] ?? 'fixed',
            'notes' => $input['notes'] ?? null,
        ] + $this->saleOptions($gym, $input, $context);

        if (! empty($input['renew_membership_id'])) {
            $membershipToRenew = Membership::query()
                ->withoutGlobalScopes()
                ->where('id', (int) $input['renew_membership_id'])
                ->where('gym_id', (int) $gym->id)
                ->firstOrFail();

            // The till keeps this id on the cart after the renewal line has
            // been removed. A sale with no line for the membership's plan is
            // not a renewal: a bottle of water rung up next used to add a
            // full period and move the member to paying at the gym.
            if ($membershipPlanId !== (int) $membershipToRenew->membership_plan_id) {
                $membershipToRenew = null;
                $sellsNewMembership = true;
            }
        }

        if ($membershipToRenew !== null) {
            // Guardrail: do not allow renewals for underage members.
            $membershipToRenew->loadMissing('user');
            if ($membershipToRenew->user) {
                $this->memberships->assertUserEligibleForMembership($membershipToRenew->user);
            }

            if (! empty($input['customer_id']) && (int) $input['customer_id'] !== (int) $membershipToRenew->user_id) {
                throw new \RuntimeException('Selected customer does not match the membership owner');
            }

            if ($membershipToRenew->isCancelled() && $membershipPlanId !== null) {
                // A cancelled membership cannot be renewed, and the member has
                // paid for time: sell them a fresh one on the plan instead of
                // refusing the sale after the card has gone through.
                $input['customer_id'] = (int) $membershipToRenew->user_id;
                $membershipToRenew = null;
                $sellsNewMembership = true;
            } else {
                $options['membership_id'] = (int) $membershipToRenew->id;
            }
        }

        if ($membershipToRenew === null && $membershipPlanId !== null && ! empty($input['customer_id'])) {
            $customer = $this->gymUser($gym, (int) $input['customer_id']);

            // Guardrail: do not allow selling a membership to underage members.
            $this->memberships->assertUserEligibleForMembership($customer);

            $activeMembership = $customer->getCurrentMembership();
            if (
                $activeMembership
                && (int) $activeMembership->membership_plan_id !== (int) $membershipPlanId
                && ! $customer->hasActiveMembership()
            ) {
                // All they have is a day pass whose day has gone (see
                // User::hasActiveMembership). That is not a reason to turn
                // the sale away: they get a new membership on this plan.
                $activeMembership = null;
            }

            if ($activeMembership) {
                if ((int) $activeMembership->membership_plan_id !== (int) $membershipPlanId) {
                    throw new \RuntimeException('Customer already has an active membership on a different plan');
                }

                $membershipToRenew = $activeMembership;
                $options['membership_id'] = (int) $activeMembership->id;
            } else {
                // Signed up online or at the kiosk and never paid: this is the
                // payment for that membership, not a reason to start a second.
                $unpaidMembership = $customer->memberships()
                    ->whereIn('status', [Membership::STATUS_PENDING, Membership::STATUS_AWAITING_RECEPTION_PAYMENT])
                    ->where('membership_plan_id', (int) $membershipPlanId)
                    ->latest('id')
                    ->first();

                if ($unpaidMembership instanceof Membership) {
                    $membershipToRenew = $unpaidMembership;
                    $options['membership_id'] = (int) $unpaidMembership->id;
                }
            }
        }

        // Refused before anything is written or any cash is taken: this
        // member's Direct Debit or card takes the period anyway.
        if ($membershipToRenew !== null && ($refusal = app(MembershipRenewalChargeService::class)->inPersonPaymentRefusal($membershipToRenew))) {
            throw $refusal;
        }

        $transaction = $this->createSale($gym, $input, $context, $options, $staff);

        if ($heldSale) {
            $heldSale->items()->delete();
            $heldSale->delete();
        }

        if ($paymentMethod !== '') {
            $transaction = $this->settle($transaction, $input, $context, $paymentMethod, $staff);
        }

        $membershipRenewed = false;
        $membershipCreated = false;
        $createdMembershipId = null;

        if ($membershipToRenew && $paymentMethod !== '') {
            if ($transaction->isPaid()) {
                $isRecurringMembershipPayment = $this->isRecurringMembershipPaymentMethod($paymentMethod)
                    || $this->membershipKeepsAutomaticRenewal($membershipToRenew, $membershipToRenew->membershipPlan);
                $wasPastDueBeforePayment = $membershipToRenew->isPastDue();
                $neverPaidBeforePayment = $this->membershipNeverPaid($membershipToRenew);

                // Only a plain renewal (time on top of a membership that was
                // already paid for) can be undone by putting the old dates
                // back. Settling a missed payment or switching on a membership
                // that was never paid moves billing state too, so a refund of
                // those is left for a person to sort out.
                $membershipBefore = ($wasPastDueBeforePayment || $neverPaidBeforePayment)
                    ? null
                    : $this->membershipSnapshot($membershipToRenew);

                $membershipToRenew->update($this->paidInPersonAttributes(
                    $paymentMethod,
                    $isRecurringMembershipPayment,
                    settlesMissedPayment: $wasPastDueBeforePayment,
                ));

                if ($wasPastDueBeforePayment) {
                    // The first period paid clears the missed payment; any
                    // more on the same sale are time on top.
                    $this->settleMembershipFromTransaction($membershipToRenew->fresh(), $transaction);
                    if ($membershipQuantity > 1) {
                        $this->memberships->renewMembership($membershipToRenew->fresh(), $membershipQuantity - 1);
                    }
                } else {
                    $this->grantPaidMembershipTime($membershipToRenew->fresh(), $membershipQuantity, $neverPaidBeforePayment);
                }

                Payment::query()
                    ->where('transaction_id', $transaction->id)
                    ->update(['membership_id' => $membershipToRenew->id]);

                if ($membershipBefore !== null) {
                    $this->rememberMembershipChange($transaction, $membershipToRenew->fresh(), self::MEMBERSHIP_RENEWED, $membershipBefore);
                }

                $membershipRenewed = true;
            }
        }

        if (
            $membershipPlanId !== null
            && $membershipToRenew === null
            && $sellsNewMembership
            && $paymentMethod !== ''
        ) {
            if (empty($input['customer_id'])) {
                throw new \RuntimeException('customer_id is required when selling a membership');
            }

            if ($transaction->isPaid()) {
                $customer = $this->gymUser($gym, (int) $input['customer_id']);

                $plan = MembershipPlan::query()
                    ->withoutGlobalScopes()
                    ->where('id', $membershipPlanId)
                    ->where('gym_id', (int) $gym->id)
                    ->firstOrFail();

                $membership = $this->memberships->createMembership($customer, $plan, [
                    'start_date' => now(),
                    'payment_method' => $paymentMethod,
                    'auto_renew' => $this->isRecurringMembershipPaymentMethod($paymentMethod),
                    'paid_via_pos' => true,
                ]);

                // createMembership gives one period. Three months of a monthly
                // plan rung up as quantity 3 is three periods.
                if ($membershipQuantity > 1) {
                    $membership = $this->memberships->renewMembership($membership->fresh(), $membershipQuantity - 1);
                }

                $transaction->update(['membership_id' => $membership->id]);

                Payment::query()
                    ->where('transaction_id', $transaction->id)
                    ->update(['membership_id' => $membership->id]);

                $this->rememberMembershipChange($transaction, $membership->fresh(), self::MEMBERSHIP_CREATED, null);

                $membershipCreated = true;
                $createdMembershipId = $membership->id;
            }
        }

        return [
            'transaction' => $transaction,
            'membership_renewed' => $membershipRenewed,
            'membership_created' => $membershipCreated,
            'membership_activated' => false,
            'created_membership_id' => $createdMembershipId,
            'duplicate' => false,
            'message' => 'Transaction created successfully.',
        ];
    }

    /**
     * Send an order the member started at the kiosk down the kiosk's own path.
     *
     * The register recalls everything the same way - it puts the sale's id in
     * `hold_sale_id` and posts the cart. A bill parked at this till really is a
     * hold. An order the member started at the kiosk and was sent to reception
     * to pay for is not: finishing it has to renew or activate their
     * membership, settle what they owe and close the original sale rather than
     * ring up a second one beside it. That work already exists for the kiosk,
     * so the sale is handed to it instead of being treated as a parked bill.
     *
     * This sits on the ring-up rather than on one controller because a cash
     * sale never reaches the online endpoint: the till queues it and the
     * offline flush posts it. Routing only the online path left every recalled
     * kiosk order paid in cash ringing a second sale up beside the first,
     * which reported as `custom` takings and left the membership still waiting
     * on a payment reception had already taken.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function routePendingRecall(Gym $gym, array $input): array
    {
        if ((int) ($input['recall_transaction_id'] ?? 0) > 0) {
            return $input;
        }

        $saleId = (int) ($input['hold_transaction_id'] ?? 0);
        if ($saleId <= 0) {
            return $input;
        }

        $sale = Transaction::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->where('id', $saleId)
            ->whereNull('deleted_at')
            ->first(['id', 'source', 'payment_status', 'is_held']);

        if (! $sale instanceof Transaction) {
            return $input;
        }

        // A voided bill is still routed, so finaliseRecall refuses it rather
        // than it being rung up as an ordinary parked sale.
        if ((string) $sale->source !== self::RECALL_SOURCE || (string) $sale->payment_status === 'paid') {
            return $input;
        }

        $input['recall_transaction_id'] = $saleId;
        $input['hold_transaction_id'] = null;

        return $input;
    }

    /**
     * Take payment for a sale the member started at the kiosk.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function finaliseRecall(
        Gym $gym,
        array $input,
        array $context,
        int $recallTransactionId,
        string $paymentMethod
    ): array {
        if ($paymentMethod === '') {
            throw new \RuntimeException('payment_method is required when finalizing a recalled transaction');
        }

        $transaction = Transaction::query()
            ->withoutGlobalScopes()
            ->where('id', $recallTransactionId)
            ->where('gym_id', (int) $gym->id)
            ->with(['items', 'user'])
            ->firstOrFail();

        if ($transaction->source !== self::RECALL_SOURCE) {
            throw new \RuntimeException('Selected transaction is not a pending recall');
        }

        if ($transaction->payment_status === 'paid') {
            throw new \RuntimeException('Selected pending recall has already been paid');
        }

        // Voided because the member settled the same debt another way (a
        // Direct Debit retry, the kiosk, staff: ReceptionRenewalBills). That
        // can happen while the bill is already open on a till, and ringing
        // it up then charged them again and added a period on top.
        if ($transaction->isVoided()) {
            throw new \RuntimeException('This bill was already paid another way and has been cancelled. Do not take payment for it.');
        }

        if (! empty($input['customer_id']) && (int) $input['customer_id'] !== (int) ($transaction->user_id ?? 0)) {
            throw new \RuntimeException('Selected customer does not match the pending recall customer');
        }

        // A bill the kiosk sent over before the member's Direct Debit or card
        // was set up to take the period. Refused before anything is written
        // or the money is taken.
        $recallMembership = empty($transaction->membership_id) ? null : Membership::query()
            ->withoutGlobalScopes()
            ->where('id', (int) $transaction->membership_id)
            ->where('gym_id', (int) $gym->id)
            ->first();
        if ($recallMembership && ($refusal = app(MembershipRenewalChargeService::class)->inPersonPaymentRefusal($recallMembership))) {
            throw $refusal;
        }

        if (! empty($input['items']) && is_array($input['items'])) {
            $transaction = $this->syncPendingRecallTransactionFromPosCart($transaction, $gym, $input['items']);
        }

        // What is settled is the order, not the till's cart. A product added
        // at the till, a second period or a discount changed what the cashier
        // took but not what this pays for: the extra was written down as
        // change, or the sale was refused after the card had been charged.
        // Only checked when the till quotes a total; the tablet kiosk sends
        // none and pays the order as it stands.
        $quotedTotal = $this->quotedTotal($input, $context);
        $orderTotal = round((float) $transaction->total_amount, 2);
        if ($quotedTotal !== null && PosMoney::toMinor($quotedTotal) !== PosMoney::toMinor($orderTotal)) {
            throw new \RuntimeException(sprintf(
                'This order is for %s but the till rang up %s, so it was not saved. Take off anything added at the till, and any discount, then take payment for the order as it is. Ring anything else up as a separate sale.',
                number_format($orderTotal, 2),
                number_format($quotedTotal, 2)
            ));
        }

        $this->stampTill($transaction, $context);

        $transaction = $this->settle($transaction, $input, $context, $paymentMethod, null);

        $membershipActivated = false;
        $membershipRenewed = false;
        $createdMembershipId = null;

        if ($transaction->isPaid() && ! empty($transaction->membership_id)) {
            $membership = Membership::query()
                ->withoutGlobalScopes()
                ->where('id', (int) $transaction->membership_id)
                ->where('gym_id', (int) $gym->id)
                ->first();

            if ($membership) {
                $pendingRecallPayload = $this->decodePendingRecallPayload($transaction);

                // The plan on the order's membership line, which is what was
                // just charged; the plan written in the note only when the
                // order has no such line. A sale the gym PC took while it
                // stood in carries the PC's own plan id in that note, and
                // reading it first moved the member onto whichever plan has
                // that id here.
                $pendingRecallPlanId = $this->pendingRecallPlanId($transaction);

                // The plan it was signed up on. Paying may switch it, and the
                // period paid for is then the new plan's, not the old one's.
                $signedUpPlanId = (int) $membership->membership_plan_id;

                if (
                    $pendingRecallPlanId > 0
                    && (int) $membership->membership_plan_id !== $pendingRecallPlanId
                ) {
                    $pendingRecallPlan = MembershipPlan::query()
                        ->withoutGlobalScopes()
                        ->where('id', $pendingRecallPlanId)
                        ->where('gym_id', (int) $gym->id)
                        ->first();

                    if ($pendingRecallPlan) {
                        $this->applyRenewalPlanToMembership($membership, $pendingRecallPlan);
                        $membership->refresh();
                    }
                }

                $isRegistrationRecall = $this->isRegistrationPendingRecallPayload($pendingRecallPayload, $membership);

                $wasExpiredBeforePayment = $membership->isExpired();
                $wasOverdueBeforePayment = $membership->isOverdue();
                $requiresMembershipRenewal = $wasExpiredBeforePayment || $wasOverdueBeforePayment;

                $isRecurringMembershipPayment = $this->isRecurringMembershipPaymentMethod($paymentMethod)
                    || $this->membershipKeepsAutomaticRenewal($membership, $membership->membershipPlan);
                $wasPastDueBeforePayment = $membership->isPastDue();
                $neverPaidBeforePayment = $this->membershipNeverPaid($membership);
                // Switched on for the first time by this payment: the
                // welcome email and the staff new-member alert go out now.
                $firstActivation = $neverPaidBeforePayment && $membership->activated_at === null;

                $membership->update($this->paidInPersonAttributes(
                    $paymentMethod,
                    $isRecurringMembershipPayment,
                    settlesMissedPayment: $wasPastDueBeforePayment,
                ));

                if ($isRegistrationRecall) {
                    $this->alignDeferredRegistrationMembershipWindowToPaymentDate($membership, $signedUpPlanId);

                    if ($membership->status !== Membership::STATUS_ACTIVE) {
                        $membership->activate();
                        $membershipActivated = true;
                        $membership->refresh();

                        if ($firstActivation) {
                            $this->memberships->announceFirstActivation($membership);
                        }
                    }
                } elseif ($pendingRecallPlanId > 0 || $requiresMembershipRenewal) {
                    // A renewal paid at the desk. The kiosk parks the
                    // membership as awaiting reception payment whether it had
                    // lapsed or not, so an early renewal used to be switched
                    // back to active with no time added: the member paid for
                    // a period and never got it. Every paid renewal adds one.
                    if ($wasPastDueBeforePayment) {
                        // A missed payment made good at the desk: same period,
                        // same schedule, retries withdrawn.
                        if ($membership->status !== Membership::STATUS_ACTIVE) {
                            $membership->update(['status' => Membership::STATUS_ACTIVE, 'expired_at' => null]);
                        }
                        $this->settleMembershipFromTransaction($membership->fresh(), $transaction);
                        $membership = $membership->fresh();
                    } else {
                        $membership = $this->grantPaidMembershipTime($membership->fresh(), 1, $neverPaidBeforePayment, $signedUpPlanId);
                    }

                    if ($membership->expired_at !== null) {
                        $membership->update(['expired_at' => null]);
                        $membership->refresh();
                    }

                    // A first payment switches a membership on; any other
                    // adds time to one the member already had.
                    if ($neverPaidBeforePayment) {
                        $membershipActivated = true;
                    } else {
                        $membershipRenewed = true;
                    }
                } elseif ($membership->status !== Membership::STATUS_ACTIVE) {
                    $membership->activate();
                    $membershipActivated = true;
                    $membership->refresh();

                    if ($firstActivation) {
                        $this->memberships->announceFirstActivation($membership);
                    }
                }

                $createdMembershipId = (int) $membership->id;
            }
        }

        return [
            'transaction' => $transaction,
            'membership_renewed' => $membershipRenewed,
            'membership_created' => false,
            'membership_activated' => $membershipActivated,
            'created_membership_id' => $createdMembershipId,
            'duplicate' => false,
            'message' => 'Pending recall finalized successfully.',
        ];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Parking a bill
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Park the cart so the cashier can serve somebody else.
     *
     * Nothing is paid and no stock moves — a parked bill holds nothing back
     * from the shelf. Passing hold_transaction_id re-parks a bill that is
     * already parked, replacing its lines with the ones sent now.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $context
     */
    public function hold(Gym $gym, User $staff, array $input, array $context = []): Transaction
    {
        return DB::transaction(function () use ($gym, $staff, $input, $context): Transaction {
            $existing = $this->findHeldSale($gym, (int) ($input['hold_transaction_id'] ?? 0));
            $carriedOrderNumber = null;

            if ($existing) {
                // A bill that was already given an order number keeps it.
                // The customer has been told that number.
                $carriedOrderNumber = $existing->receipt_number;

                $existing->items()->delete();
                $existing->payments()->delete();
                $existing->delete();
            }

            $options = [
                'discount_amount' => $input['discount_amount'] ?? 0,
                'discount_type' => $input['discount_type'] ?? 'fixed',
                'notes' => $input['notes'] ?? null,
                'status' => 'pending',
                'is_held' => true,
            ] + $this->saleOptions($gym, $input, $context);

            if ($carriedOrderNumber) {
                $options['receipt_number'] = $carriedOrderNumber;
            }

            // A parked bill keeps the customer it was parked with.
            if ($existing && empty($input['customer_id'])) {
                $input['customer_id'] = $existing->user_id;
            }

            // A renewal started from "renew on the till" is still a renewal
            // when it comes back. Without this the recalled bill is paid as a
            // new membership and the expired one stays expired. Nothing is
            // renewed here: ringUp() checks the owner when the bill is paid.
            if (! empty($input['renew_membership_id'])) {
                $renews = Membership::query()
                    ->withoutGlobalScopes()
                    ->where('gym_id', (int) $gym->id)
                    ->whereKey((int) $input['renew_membership_id'])
                    ->value('id');

                if ($renews) {
                    $options['membership_id'] = (int) $renews;
                }
            }

            return $this->createSale($gym, $input, $context, $options, $staff);
        });
    }

    /**
     * Throw a parked bill away without selling it.
     */
    public function clearHold(Gym $gym, Transaction $transaction, User $staff): void
    {
        $this->assertBelongsToGym($gym, $transaction);

        // An order sent over from a kiosk or the website was never parked —
        // nobody parked it — but throwing it away is the same job, and the
        // Order Hub offers it under the same button. Requiring is_held meant a
        // member who chose to pay at the counter left a sale on the till that
        // could not be cancelled at all: the only answer was "that sale is not
        // parked, so there is nothing to clear", for ever.
        $raisedAwayFromTill = $this->wasRaisedAwayFromTill($transaction);

        if (! $transaction->is_held && ! $raisedAwayFromTill) {
            throw new \RuntimeException('That sale is not parked, so there is nothing to clear.');
        }

        // Money already taken is a refund, not a cancellation, and saying so
        // beats voiding a paid sale out from under the till's takings.
        if (! $transaction->is_held && (string) $transaction->payment_status === 'paid') {
            throw new \RuntimeException('That order has already been paid for, so it cannot be cancelled. Refund it instead.');
        }

        $reason = $transaction->is_held
            ? 'Parked sale cleared at the till'
            : 'Pay-at-counter order cancelled at the till';

        DB::transaction(function () use ($transaction, $staff, $reason): void {
            $transaction->items()->delete();
            $transaction->update([
                'status' => 'voided',
                'voided_at' => now(),
                'voided_by' => (int) $staff->id,
                'void_reason' => $reason,
                'is_held' => false,
            ]);
        });
    }

    /**
     * Whether a sale reached the till from somewhere else.
     *
     * Mirrors what the Order Hub calls a pay-at-counter order, which is how it
     * decides to offer "Cancel this order?" rather than "Discard held bill?".
     */
    private function wasRaisedAwayFromTill(Transaction $transaction): bool
    {
        $source = (string) $transaction->source;

        return str_starts_with($source, 'kiosk')
            || in_array($source, ['online', 'web', 'member_portal', 'website'], true);
    }

    public function findHeldSale(Gym $gym, int $transactionId): ?Transaction
    {
        if ($transactionId <= 0) {
            return null;
        }

        return Transaction::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->where('id', $transactionId)
            ->where('is_held', true)
            ->with(['items', 'user'])
            ->first();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Undoing a sale
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Void a sale that was never paid for, and put the stock back.
     *
     * A sale that has been paid for cannot be voided — that is a refund, and
     * the money has to go back to the customer rather than the record being
     * quietly rubbed out.
     */
    public function voidSale(Gym $gym, Transaction $transaction, User $staff, string $reason): Transaction
    {
        $this->assertBelongsToGym($gym, $transaction);

        if ($transaction->isVoided()) {
            throw new \RuntimeException('That sale has already been voided.');
        }

        if ($transaction->isPaid()) {
            throw new \RuntimeException('That sale has been paid for. Refund it instead of voiding it.');
        }

        return DB::transaction(function () use ($transaction, $staff, $reason): Transaction {
            $movedStock = ! $transaction->is_held && $transaction->status === 'completed';

            $transaction->update([
                'status' => 'voided',
                'voided_at' => now(),
                'voided_by' => (int) $staff->id,
                'void_reason' => $reason,
                'is_held' => false,
                'staff_notes' => $this->transactions->appendStaffNote(
                    $transaction,
                    'Voided'.(trim($reason) !== '' ? ' — '.trim($reason) : ''),
                    (int) $staff->id
                ),
            ]);

            if ($movedStock) {
                $this->restoreStock($transaction, 'void');
            }

            return $transaction->fresh(['items', 'payments']) ?? $transaction;
        });
    }

    /**
     * Give money back on one payment.
     *
     * Refunds are per payment, not per sale: a sale split across cash and card
     * is refunded a leg at a time, because the cash comes out of the drawer and
     * the card goes back through the provider.
     */
    public function refundPaymentLeg(
        Gym $gym,
        Payment $payment,
        float $amount,
        string $reason,
        User $staff,
        array $itemsToRestore = []
    ): Payment {
        // Refused before the provider is asked for anything, so the caller
        // knows no money moved.
        if ((int) $payment->gym_id !== (int) $gym->id) {
            throw new RefundNotStartedException('That payment belongs to another gym.');
        }

        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new RefundNotStartedException('Enter how much to refund.');
        }

        $refunded = $this->payments->refundPaymentRecord($payment, $amount, $reason, $staff);

        // The money has gone back by now. Tidying the sale up after it must
        // not turn that into an error: the cashier would read it as a refund
        // that failed and give the money back a second time.
        try {
            $transaction = $payment->transaction;
            if ($transaction instanceof Transaction) {
                // Read again first: the refund may already have written a note
                // on the sale (taking back the membership it paid for), and
                // adding this note to the copy read before would wipe it.
                $transaction->refresh();

                $this->markSaleRefunded($transaction, $amount, $reason, $staff);

                if ($itemsToRestore !== []) {
                    $this->restoreStock($transaction, 'refund', $itemsToRestore);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('A till refund went through but the sale could not be updated after it.', [
                'gym_id' => (int) $gym->id,
                'payment_id' => (int) $payment->id,
                'transaction_id' => $payment->transaction_id ? (int) $payment->transaction_id : null,
                'amount' => $amount,
                'error' => $e->getMessage(),
            ]);
        }

        return $refunded;
    }

    /**
     * Refund a whole sale, or some of its lines, and put that stock back.
     *
     * @param  array<int, int>  $itemsToRefund  transaction_item id => quantity
     */
    public function refundSale(
        Gym $gym,
        Transaction $transaction,
        User $staff,
        array $itemsToRefund,
        string $reason
    ): Transaction {
        $this->assertBelongsToGym($gym, $transaction);

        if (! $transaction->isPaid()) {
            throw new \RuntimeException('That sale has not been paid for, so there is nothing to refund.');
        }

        return $this->transactions->refundTransaction($transaction, $itemsToRefund, $reason, (int) $staff->id);
    }

    /**
     * What a refund did to the membership the sale paid for.
     *
     * Call it after the refund has gone through. A sale with no membership on
     * it gives null. When the refund has given back everything the sale took,
     * the membership change is undone: a renewal gets its old dates back and a
     * membership the sale started is cancelled. That only happens when the
     * membership still reads exactly what the sale left it at. If it has moved
     * since, or the refund is only part of the money, or the sale was older
     * than this check, nothing is changed and the cashier is told to look.
     *
     * Every refund of a till sale that changed a membership comes through
     * here: the till's refund button, and PaymentService for a refund made on
     * the payment's own page. Running it twice is safe; the second call finds
     * the change already undone and says so.
     *
     * It never throws. The money has already gone back when this runs, and an
     * error here would read as a failed refund the cashier might try again.
     *
     * @return array{outcome: string, message: string, membership_id: int|null}|null
     */
    public function membershipAfterRefund(Gym $gym, Transaction $sale, ?User $staff): ?array
    {
        try {
            return $this->undoMembershipAfterRefund($gym, $sale, $staff);
        } catch (\Throwable $e) {
            Log::warning('A till refund could not check the membership the sale paid for.', [
                'gym_id' => (int) $gym->id,
                'transaction_id' => (int) $sale->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'outcome' => 'kept',
                'message' => 'The refund went through, but the membership on this sale could not be checked. If the sale paid for a membership, check it and change its end date or cancel it if the member should not keep it.',
                'membership_id' => $sale->membership_id ? (int) $sale->membership_id : null,
            ];
        }
    }

    /**
     * @return array{outcome: string, message: string, membership_id: int|null}|null
     */
    private function undoMembershipAfterRefund(Gym $gym, Transaction $sale, ?User $staff): ?array
    {
        $this->assertBelongsToGym($gym, $sale);

        $sale->loadMissing('items');
        $sellsMembership = $sale->items->contains(fn ($item): bool => ! empty($item->membership_plan_id)
            || (string) $item->item_type === 'membership');

        if (! $sellsMembership && empty($sale->membership_id)) {
            return null;
        }

        $membershipId = $sale->membership_id ? (int) $sale->membership_id : null;
        $kept = fn (string $message): array => [
            'outcome' => 'kept',
            'message' => $message,
            'membership_id' => $membershipId,
        ];

        $sale = $sale->fresh() ?? $sale;
        $change = $this->membershipChangeFor($sale);

        // Already undone by an earlier call (the refund itself runs this
        // before the till asks again): say what was done, not what a part
        // refund would have done.
        if ($change !== null && ! empty($change['membership_id']) && ! empty($change['undone_at'])) {
            $undone = Membership::query()
                ->withoutGlobalScopes()
                ->where('gym_id', (int) $gym->id)
                ->whereKey((int) $change['membership_id'])
                ->first();

            return $undone instanceof Membership
                ? $this->undoneOutcome($change, $undone)
                : $kept('This sale paid for a membership that is no longer on the system.');
        }

        // Judged from the payments alone. The sale's status is not enough: a
        // split sale is marked refunded as soon as one of its payments is
        // given back in full, while the other payment is still kept.
        if (! $this->refundedInFull($sale)) {
            return $kept('This sale paid for a membership. A part refund does not change the membership, so check its end date and change it if you need to.');
        }

        if ($change === null || empty($change['membership_id'])) {
            return $kept('This sale paid for a membership. The refund has not changed it, so check the membership and change its end date or cancel it if the member should not keep it.');
        }

        $membershipId = (int) $change['membership_id'];

        try {
            return DB::transaction(function () use ($gym, $sale, $staff, $change, $membershipId, $kept): array {
                $membership = Membership::query()
                    ->withoutGlobalScopes()
                    ->where('gym_id', (int) $gym->id)
                    ->whereKey($membershipId)
                    ->lockForUpdate()
                    ->first();

                if (! $membership instanceof Membership) {
                    return $kept('This sale paid for a membership that is no longer on the system.');
                }

                if (! empty($change['undone_at'])) {
                    return $this->undoneOutcome($change, $membership);
                }

                if (! $this->membershipUnchangedSince($membership, (array) ($change['after'] ?? []))) {
                    return $kept('This sale paid for a membership that has changed since, so the refund has not changed it. Check the membership and change its end date or cancel it if the member should not keep it.');
                }

                if ($change['kind'] === self::MEMBERSHIP_RENEWED && is_array($change['before'] ?? null)) {
                    $before = array_intersect_key((array) $change['before'], array_flip(self::MEMBERSHIP_SNAPSHOT_FIELDS));
                    $membership->forceFill($before)->save();
                } elseif ($change['kind'] === self::MEMBERSHIP_CREATED) {
                    // Straight on the membership, not through
                    // MembershipService::cancelMembership: that also stops the
                    // member's card or Direct Debit subscription, which belongs
                    // to their billing profile and was never part of this sale.
                    $membership->cancel(
                        $staff?->id,
                        'Sale refunded in full',
                        sprintf('Sale %s was refunded in full.', (string) ($sale->receipt_number ?: $sale->transaction_number))
                    );
                } else {
                    return $kept('This sale paid for a membership. The refund has not changed it, so check the membership and change its end date or cancel it if the member should not keep it.');
                }

                $change['undone_at'] = now()->toIso8601String();
                $change['undone_by_user_id'] = $staff?->id;
                $this->storeMembershipChange($sale, $change);

                $sale->forceFill([
                    'staff_notes' => $this->transactions->appendStaffNote(
                        $sale,
                        $change['kind'] === self::MEMBERSHIP_CREATED
                            ? 'Membership cancelled because the sale was refunded in full.'
                            : 'Membership time taken back off because the sale was refunded in full.',
                        $staff?->id
                    ),
                ])->save();

                $membership = $membership->fresh() ?? $membership;
                $this->queueMembershipForCloud($membership);

                return $this->undoneOutcome($change, $membership);
            });
        } catch (\Throwable $e) {
            // The money has already gone back. Failing to undo the membership
            // must not turn that into an error, but the cashier has to know.
            Log::warning('A till refund could not undo the membership the sale paid for.', [
                'gym_id' => (int) $gym->id,
                'transaction_id' => (int) $sale->id,
                'membership_id' => $membershipId,
                'error' => $e->getMessage(),
            ]);

            return $kept('This sale paid for a membership and the refund could not change it. Check the membership and change its end date or cancel it if the member should not keep it.');
        }
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array{outcome: string, message: string, membership_id: int|null}
     */
    private function undoneOutcome(array $change, Membership $membership): array
    {
        if ($change['kind'] === self::MEMBERSHIP_CREATED) {
            return [
                'outcome' => 'cancelled',
                'message' => 'The membership this sale started has been cancelled.',
                'membership_id' => (int) $membership->id,
            ];
        }

        $endsOn = $membership->end_date ?? $membership->next_billing_date;

        $message = $endsOn !== null
            ? sprintf('The membership time this sale added has been taken off. It now runs to %s.', $endsOn->format('j M Y'))
            : 'The membership time this sale added has been taken off.';

        // The old payment date comes back with the old end date. When that
        // date has already come round on a membership that renews itself, the
        // billing run will collect straight away, and the cashier should be
        // able to tell the member before it happens.
        $nextPayment = $membership->next_billing_date;
        if ($membership->auto_renew && $nextPayment !== null && $nextPayment->copy()->startOfDay()->lte(now()->startOfDay())) {
            $message .= ' Their next payment is already due, so their card or Direct Debit may be charged straight away.';
        }

        return [
            'outcome' => 'reversed',
            'message' => $message,
            'membership_id' => (int) $membership->id,
        ];
    }

    /**
     * Whether every payment this sale took has been given back in full.
     *
     * Read from the payments, not the sale's status. Payment::processRefund
     * marks the sale refunded as soon as one payment is refunded in full, so
     * a sale paid part in cash and part by card read as refunded while the
     * card money was still kept. The till's own refund also reaches here
     * before it corrects the status.
     *
     * Each payment taken (not a refund ledger row, not failed or voided) must
     * be refunded to its full amount, and the refunds must also cover what
     * the sale says was paid. When the two disagree the sale counts as not
     * refunded in full, so the membership is left alone and the cashier is
     * told to check it.
     */
    private function refundedInFull(Transaction $sale): bool
    {
        $payments = Payment::query()
            ->withoutGlobalScopes()
            ->where('transaction_id', (int) $sale->id)
            ->whereNull('deleted_at')
            ->get(['id', 'amount', 'refund_amount', 'status', 'metadata']);

        $taken = 0.0;
        $refunded = 0.0;
        $legs = 0;

        foreach ($payments as $payment) {
            $metadata = is_array($payment->metadata) ? $payment->metadata : [];
            if (! empty($metadata['refund_entry'])) {
                continue;
            }

            $amount = round((float) $payment->amount, 2);
            if ($amount <= 0 || ! in_array((string) $payment->status, ['succeeded', 'refunded'], true)) {
                continue;
            }

            $back = round((float) $payment->refund_amount, 2);
            if ($back + 0.0001 < $amount) {
                return false;
            }

            $legs++;
            $taken += $amount;
            $refunded += min($back, $amount);
        }

        $paid = max(round((float) $sale->amount_paid, 2), round($taken, 2));

        return $legs > 0 && $paid > 0 && round($refunded, 2) + 0.0001 >= $paid;
    }

    /**
     * @return array<string, mixed>
     */
    private function membershipSnapshot(Membership $membership): array
    {
        $raw = $membership->getAttributes();
        $snapshot = [];

        foreach (self::MEMBERSHIP_SNAPSHOT_FIELDS as $field) {
            $snapshot[$field] = $raw[$field] ?? null;
        }

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function membershipUnchangedSince(Membership $membership, array $after): bool
    {
        if ($after === []) {
            return false;
        }

        $now = $this->membershipSnapshot($membership);

        foreach (self::MEMBERSHIP_UNCHANGED_FIELDS as $field) {
            if ((string) ($now[$field] ?? '') !== (string) ($after[$field] ?? '')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Write down on the sale's payments what the sale did to a membership, so
     * a full refund can undo exactly that and nothing else.
     *
     * @param  array<string, mixed>|null  $before
     */
    private function rememberMembershipChange(Transaction $transaction, ?Membership $membership, string $kind, ?array $before): void
    {
        if (! $membership instanceof Membership) {
            return;
        }

        $this->storeMembershipChange($transaction, [
            'kind' => $kind,
            'membership_id' => (int) $membership->id,
            'before' => $before,
            'after' => $this->membershipSnapshot($membership),
            'recorded_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private function storeMembershipChange(Transaction $transaction, array $change): void
    {
        $payments = Payment::query()
            ->withoutGlobalScopes()
            ->where('transaction_id', (int) $transaction->id)
            ->get();

        foreach ($payments as $payment) {
            // Refund ledger rows are not the money taken; leave them alone.
            $metadata = is_array($payment->metadata) ? $payment->metadata : [];
            if (! empty($metadata['refund_entry'])) {
                continue;
            }

            $metadata[self::MEMBERSHIP_CHANGE_KEY] = $change;
            $payment->forceFill(['metadata' => $metadata])->saveQuietly();
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function membershipChangeFor(Transaction $sale): ?array
    {
        $payments = Payment::query()
            ->withoutGlobalScopes()
            ->where('transaction_id', (int) $sale->id)
            ->orderBy('id')
            ->get();

        foreach ($payments as $payment) {
            $metadata = is_array($payment->metadata) ? $payment->metadata : [];
            $change = $metadata[self::MEMBERSHIP_CHANGE_KEY] ?? null;

            if (is_array($change) && in_array($change['kind'] ?? null, [self::MEMBERSHIP_RENEWED, self::MEMBERSHIP_CREATED], true)) {
                return $change;
            }
        }

        return null;
    }

    /**
     * The offline hub tells the cloud about membership changes the same way
     * MembershipService does. It does nothing on a cloud node.
     */
    private function queueMembershipForCloud(Membership $membership): void
    {
        $recorder = app(OfflineOutboxRecorder::class);
        $membership->loadMissing('user');

        $recorder->record(
            OfflineHubEvent::TYPE_MEMBERSHIP_STARTED,
            [$recorder->upsert($membership)],
            $recorder->streamForMember($membership->user?->uuid),
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // Membership handling shared by both tills
    // ─────────────────────────────────────────────────────────────────────

    public function applyRenewalPlanToMembership(Membership $membership, MembershipPlan $plan): void
    {
        if ((int) ($membership->membership_plan_id ?? 0) === (int) $plan->id) {
            return;
        }

        $membership->update([
            'previous_plan_id' => $membership->membership_plan_id ? (int) $membership->membership_plan_id : null,
            'membership_plan_id' => (int) $plan->id,
            'price_paid' => (float) $plan->price,
            'currency' => strtoupper((string) ($plan->currency ?? 'GBP')),
            'pending_plan_id' => null,
            'plan_change_effective_date' => null,
            'plan_changed_at' => now(),
        ]);

        $membership->unsetRelation('membershipPlan');
    }

    /**
     * Whether this handoff came from somebody signing up at the kiosk, as
     * opposed to renewing. A registration's membership window is moved to the
     * day it was paid for; a renewal's is not.
     *
     * @param  array<string, mixed>  $pendingRecallPayload
     */
    public function isRegistrationPendingRecallPayload(array $pendingRecallPayload, Membership $membership): bool
    {
        $origin = strtolower(trim((string) data_get($pendingRecallPayload, 'origin', '')));
        if ($origin === 'kiosk_member_registration') {
            return true;
        }

        if ($origin !== '') {
            return false;
        }

        $notes = strtolower((string) ($membership->notes ?? ''));

        return str_contains($notes, 'registered via kiosk');
    }

    /**
     * A member who signed up on Monday and paid on Thursday gets their month
     * from Thursday, not from Monday: one period of the plan they paid for
     * (see MembershipService::firstPaidPeriodDates). Pass the plan the
     * membership was on before this payment when the payment may have
     * switched it.
     */
    public function alignDeferredRegistrationMembershipWindowToPaymentDate(Membership $membership, ?int $signedUpPlanId = null): void
    {
        $originalStart = $membership->start_date?->copy()->startOfDay();
        $originalNextBilling = $membership->next_billing_date?->copy()->startOfDay();
        $plan = $membership->membershipPlan;

        $dates = $this->memberships->firstPaidPeriodDates($membership, $signedUpPlanId);

        // The billing day follows the new start. Left on the sign-up day it
        // no longer matches the schedule, and a short month could stretch a
        // period back to that day.
        if (($dates['next_billing_date'] ?? null) !== null && isset($dates['start_date'])) {
            $dates['billing_day'] = $dates['start_date']->day;
        }

        // A due date that was not one billing period after the start was set
        // on purpose (staff moved it, or it was sold that way). It keeps its
        // gap from the start, and the billing day follows it. Only while the
        // member pays for the plan they signed up on: the old due date says
        // nothing about a plan with another billing period, which gets its
        // own full period from today.
        $planUnchanged = $signedUpPlanId === null
            || ($plan instanceof MembershipPlan && (int) $plan->id === (int) $signedUpPlanId);

        if (
            $planUnchanged
            && $originalStart !== null
            && $originalNextBilling !== null
            && $plan instanceof MembershipPlan
            && isset($dates['start_date'])
            && ! $plan->billingPeriodWindow($originalStart)[1]->copy()->startOfDay()->addDay()->equalTo($originalNextBilling)
        ) {
            $gapDays = (int) $originalStart->diffInDays($originalNextBilling, false);
            if ($gapDays >= 0) {
                $dates['next_billing_date'] = $dates['start_date']->copy()->addDays($gapDays);
                $dates['billing_day'] = $dates['next_billing_date']->day;
            }
        }

        $membership->update($dates);
        $membership->refresh();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function pendingRecallItemsFromTransaction(Transaction $transaction): array
    {
        $items = $transaction->relationLoaded('items')
            ? $transaction->items
            : $transaction->items()->get();

        return $items->map(function ($item): array {
            $quantity = max(1, (int) ($item->quantity ?? 1));
            $unitPrice = round((float) ($item->unit_price ?? 0), 2);
            $taxRate = round((float) ($item->tax_rate ?? 0), 2);
            $lineTotal = round((float) ($item->line_total ?? ($unitPrice * $quantity)), 2);

            return [
                'name' => (string) ($item->name ?? 'Item'),
                'item_type' => (string) ($item->item_type ?? 'custom'),
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'tax_rate' => $taxRate,
                'line_total' => $lineTotal,
                'product_id' => $item->product_id ? (int) $item->product_id : null,
                'membership_plan_id' => $item->membership_plan_id ? (int) $item->membership_plan_id : null,
                'description' => $item->description ? (string) $item->description : null,
            ];
        })->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function decodePendingRecallPayload(Transaction $transaction): array
    {
        $payload = [];
        if (is_string($transaction->staff_notes) && trim($transaction->staff_notes) !== '') {
            $decoded = json_decode($transaction->staff_notes, true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }

        $user = $transaction->relationLoaded('user')
            ? $transaction->user
            : $transaction->user()->first();

        $fallbackCustomerName = trim((string) ($user?->name ?? ''));
        if ($fallbackCustomerName === '') {
            $fallbackCustomerName = trim((string) (($user?->first_name ?? '').' '.($user?->last_name ?? '')));
        }

        $items = data_get($payload, 'items');
        if (! is_array($items) || empty($items)) {
            $items = $this->pendingRecallItemsFromTransaction($transaction);
        }

        $customerId = (int) (data_get($payload, 'customer_id', (int) ($transaction->user_id ?? 0)));

        return [
            'status' => self::RECALL_STATUS,
            'customer_name' => (string) (data_get($payload, 'customer_name', $fallbackCustomerName !== '' ? $fallbackCustomerName : 'Walk-in customer')),
            'customer_email' => (string) (data_get($payload, 'customer_email', (string) ($user?->email ?? ''))),
            'customer_id' => $customerId > 0 ? $customerId : null,
            'membership_id' => data_get($payload, 'membership_id', $transaction->membership_id ? (int) $transaction->membership_id : null),
            'membership_plan_id' => data_get($payload, 'membership_plan_id'),
            'items' => $items,
            'origin' => (string) data_get($payload, 'origin', 'kiosk_member_registration'),
            'created_at' => (string) data_get($payload, 'created_at', optional($transaction->created_at)->toIso8601String()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatPendingRecallTransaction(Transaction $transaction): array
    {
        $payload = $this->decodePendingRecallPayload($transaction);
        $user = $transaction->relationLoaded('user')
            ? $transaction->user
            : $transaction->user()->first();

        return [
            'id' => (int) $transaction->id,
            'transaction_number' => (string) $transaction->transaction_number,
            'status' => self::RECALL_STATUS,
            'payment_status' => (string) $transaction->payment_status,
            'created_at' => optional($transaction->created_at)?->toIso8601String(),
            'created_at_human' => optional($transaction->created_at)?->diffForHumans(),
            'total_amount' => round((float) $transaction->total_amount, 2),
            'subtotal' => round((float) $transaction->subtotal, 2),
            'discount_amount' => round((float) $transaction->discount_amount, 2),
            'discount_type' => (string) ($transaction->discount_type ?? 'fixed'),
            'customer' => [
                'id' => $user?->id ? (int) $user->id : null,
                'first_name' => (string) ($user?->first_name ?? ''),
                'last_name' => (string) ($user?->last_name ?? ''),
                'email' => (string) ($user?->email ?? ''),
                'name' => (string) data_get($payload, 'customer_name', (string) ($user?->name ?? '')),
                // The till narrows the plan list by this. Null means show them all.
                'gender' => ($user && $user->gender) ? (string) $user->gender : null,
            ],
            'membership_id' => $transaction->membership_id ? (int) $transaction->membership_id : null,
            'payload' => $payload,
            'items' => $this->pendingRecallItemsFromTransaction($transaction),
        ];
    }

    /**
     * When staff recall a kiosk handoff, the cart stays editable — the member
     * may pick a different package at the desk. Bring the saved sale into line
     * with the cart before taking any money for it.
     *
     * @param  array<int, array<string, mixed>>  $submittedItems
     */
    public function syncPendingRecallTransactionFromPosCart(
        Transaction $transaction,
        Gym $gym,
        array $submittedItems
    ): Transaction {
        $membershipItems = collect($submittedItems)
            ->filter(fn (array $item): bool => ! empty($item['membership_plan_id']))
            ->values();

        if ($membershipItems->isEmpty()) {
            return $transaction;
        }

        $planIds = $membershipItems
            ->map(fn (array $item): int => (int) ($item['membership_plan_id'] ?? 0))
            ->filter(fn (int $planId): bool => $planId > 0)
            ->unique()
            ->values();

        if ($membershipItems->count() !== 1 || $planIds->count() !== 1) {
            throw new \RuntimeException('Only one membership plan can be used when finalizing a pending kiosk payment.');
        }

        // The till sends the line back with the plan it came with. That is not
        // staff picking a package, so the order stays exactly as the kiosk
        // agreed it. The kiosk renews a past-due member, a member under
        // contract or one renewing their own plan on that plan whether or not
        // it is still on sale, and the till charges the price on the order.
        // Looking the plan up again refused a hidden or retired plan, and
        // re-pricing it at today's figure left the payment short of the sale,
        // both after the card had been charged or the cash taken.
        if ((int) $planIds->first() === $this->pendingRecallPlanId($transaction)) {
            return $transaction;
        }

        $plan = MembershipPlan::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->where('id', (int) $planIds->first())
            ->available()
            ->first();

        if (! $plan) {
            throw new \RuntimeException('Selected membership package is unavailable for this gym.');
        }

        $payload = $this->decodePendingRecallPayload($transaction);
        $origin = strtolower(trim((string) data_get($payload, 'origin', '')));
        $isRenewal = $origin === 'kiosk_checkin_renewal' || ! empty($transaction->membership_id);
        $itemName = ($isRenewal ? 'Membership renewal - ' : 'Membership - ').(string) $plan->name;
        $unitPrice = round((float) $plan->price, 2);

        $pendingRecallItems = [[
            'product_id' => null,
            'membership_plan_id' => (int) $plan->id,
            'name' => $itemName,
            'item_type' => 'membership',
            'quantity' => 1,
            'unit_price' => $unitPrice,
            'tax_rate' => 0,
            'line_total' => $unitPrice,
            'description' => $isRenewal
                ? 'POS-selected package for kiosk sign-in renewal handoff.'
                : 'POS-selected package for kiosk registration handoff.',
        ]];

        $payload['membership_plan_id'] = (int) $plan->id;
        $payload['items'] = $pendingRecallItems;

        $transaction->items()->delete();
        $transaction->items()->create([
            'product_id' => null,
            'membership_plan_id' => (int) $plan->id,
            'name' => $itemName,
            'description' => (string) $pendingRecallItems[0]['description'],
            'item_type' => 'membership',
            'quantity' => 1,
            'unit_price' => $unitPrice,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'line_total' => $unitPrice,
        ]);

        $transaction->update([
            'subtotal' => $unitPrice,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'total_amount' => $unitPrice,
            'amount_paid' => 0,
            'amount_due' => $unitPrice,
            'payment_status' => 'pending',
            'status' => self::RECALL_TRANSACTION_STATUS,
            'staff_notes' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);

        return $transaction->fresh(['items', 'user']) ?? $transaction;
    }

    /**
     * The plan a kiosk handoff is waiting to be paid for: the plan on its
     * membership line, which is what the order charges, or the one the kiosk
     * wrote down when the order has no such line. Zero when it names none.
     */
    private function pendingRecallPlanId(Transaction $transaction): int
    {
        $items = $transaction->relationLoaded('items')
            ? $transaction->items
            : $transaction->items()->get();

        $line = $items->first(fn ($item): bool => ! empty($item->membership_plan_id));
        if ($line) {
            return (int) $line->membership_plan_id;
        }

        return (int) data_get($this->decodePendingRecallPayload($transaction), 'membership_plan_id', 0);
    }

    public function isRecurringMembershipPaymentMethod(?string $paymentMethod): bool
    {
        return strtolower(trim((string) $paymentMethod)) === 'direct_debit';
    }

    /**
     * Whether a membership stays on automatic renewal after money is taken at
     * the door or the desk. Contracts and always-automatic plans do; so does a
     * member who chose automatic themselves. Everyone else who pays in person
     * is, by that act, paying at the gym.
     *
     * Not asked when the money settles a missed payment: that changes nothing
     * about how the member pays (paidInPersonAttributes).
     */
    public function membershipKeepsAutomaticRenewal(Membership $membership, ?MembershipPlan $plan): bool
    {
        if ($plan && $plan->forcesPayAtGym()) {
            return false;
        }

        if ($plan && $plan->forcesAutomaticRenewal()) {
            return true;
        }

        return (bool) $membership->auto_renew && $membership->renewal_preference_source !== null;
    }

    /**
     * What taking money for a membership at the till writes on it.
     *
     * Settling a missed payment leaves how the member pays exactly as it
     * was. They pay for the period that failed and carry on by card or
     * Direct Debit. Switching them to pay-at-gym here stopped their billing
     * for good: an automatic membership has no end date, so they were never
     * due again, and the nightly run skips anyone not renewing
     * automatically. Nearly every Direct Debit signup has no recorded
     * renewal choice, so it caught most of them.
     *
     * @return array<string, mixed>
     */
    protected function paidInPersonAttributes(string $paymentMethod, bool $autoRenew, bool $settlesMissedPayment): array
    {
        $attributes = [
            'last_payment_date' => now(),
            'last_billing_date' => now(),
        ];

        if ($settlesMissedPayment) {
            return $attributes;
        }

        return $attributes + [
            'payment_method' => $paymentMethod,
            'auto_renew' => $autoRenew,
        ];
    }

    /**
     * Give the member the time they just paid for at the till. A membership
     * that was never paid for starts today; any other gets the periods added
     * on to what it already has.
     */
    protected function grantPaidMembershipTime(Membership $membership, int $periods, bool $neverPaid, ?int $signedUpPlanId = null): Membership
    {
        $periods = max(1, $periods);

        if ($neverPaid) {
            $firstActivation = $membership->activated_at === null;
            $this->alignDeferredRegistrationMembershipWindowToPaymentDate($membership, $signedUpPlanId);
            $membership->activate();
            $membership->refresh();

            if ($firstActivation) {
                $this->memberships->announceFirstActivation($membership);
            }

            return $periods > 1
                ? $this->memberships->renewMembership($membership, $periods - 1)
                : $membership;
        }

        if (! in_array($membership->status, [Membership::STATUS_ACTIVE, Membership::STATUS_EXPIRED], true)) {
            // A running membership parked for a renewal at the desk: back to
            // the state its dates say it is in, so the paid periods go on top.
            $membership->update([
                'status' => $membership->isExpired() ? Membership::STATUS_EXPIRED : Membership::STATUS_ACTIVE,
            ]);
            $membership->refresh();
        }

        return $this->memberships->renewMembership($membership, $periods);
    }

    /**
     * A membership nobody has paid for yet: signed up and waiting on its first
     * payment. The kiosk parks both kinds as "awaiting reception payment" (a
     * lapsed membership being renewed, and a pending one being paid for the
     * first time), so for that status it takes a membership that was never
     * switched on and never paid. Read before the sale stamps its payment
     * dates, because those are half the answer.
     */
    public function membershipNeverPaid(Membership $membership): bool
    {
        if ($membership->status === Membership::STATUS_PENDING) {
            return true;
        }

        return $membership->status === Membership::STATUS_AWAITING_RECEPTION_PAYMENT
            && $membership->activated_at === null
            && $membership->last_payment_date === null;
    }

    /**
     * The till just took a missed membership payment: settle it against the
     * period that failed rather than adding a new one on top.
     */
    public function settleMembershipFromTransaction(Membership $membership, Transaction $transaction): void
    {
        $posPayment = Payment::query()
            ->where('transaction_id', (int) $transaction->id)
            ->where('status', 'succeeded')
            ->orderByDesc('id')
            ->first();

        $billingState = app(MembershipBillingStateService::class);

        if ($posPayment) {
            $posPayment->forceFill(['membership_id' => (int) $membership->id])->saveQuietly();
            $billingState->settleOutOfBand($membership, $posPayment);
        } else {
            $billingState->clearPastDue($membership);
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Internals
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Write the sale header and its lines.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $options
     */
    protected function createSale(Gym $gym, array $input, array $context, array $options, User $staff): Transaction
    {
        if (($context['pricing'] ?? self::PRICING_LEGACY) === self::PRICING_CART) {
            $customerId = (int) ($input['customer_id'] ?? 0);

            $options['priced'] = $this->pricing->price($gym, $input['items'] ?? [], [
                'customer' => $customerId > 0 ? $this->gymUser($gym, $customerId) : null,
                'discount' => [
                    'type' => $input['discount_type'] ?? 'fixed',
                    'value' => $input['discount_amount'] ?? 0,
                ],
                'tip_amount' => $context['tip_amount'] ?? 0,
                'allow_negative_stock' => (bool) ($context['allow_negative_stock'] ?? false),
            ]);
        }

        return $this->transactions->createTransaction(
            gymId: (int) $gym->id,
            customerId: $input['customer_id'] ?? null,
            items: $input['items'] ?? [],
            staffId: (int) $staff->id,
            options: $options
        );
    }

    /**
     * Everything about where and how the sale was taken.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function saleOptions(Gym $gym, array $input, array $context): array
    {
        $options = [
            'source' => (string) ($context['source'] ?? 'pos'),
            'terminal_id' => $context['terminal_id'] ?? null,
            'location' => $context['location'] ?? null,
            'pos_register_id' => $context['pos_register_id'] ?? null,
            'pos_register_session_id' => $context['pos_register_session_id'] ?? null,
            'client_sale_id' => $context['client_sale_id'] ?? null,
            'tip_amount' => $context['tip_amount'] ?? 0,
            'currency' => $gym->currency,
            'quoted_total' => $this->quotedTotal($input, $context),
        ];

        // A bill that was parked keeps the number it was given; only a new
        // sale takes the next one off the counter.
        if (! empty($context['carry_order_number'])) {
            $options['receipt_number'] = (string) $context['carry_order_number'];
        } elseif ($context['allocate_order_number'] ?? false) {
            $options['receipt_number'] = (string) $this->orderNumbers->allocate($gym);
        }

        return $options;
    }

    /**
     * The total the till quoted the customer, wherever it came in.
     *
     * The staffed register posts through normaliseTillPayload, which puts it
     * on the context; the tablet kiosk posts the shared cart body straight
     * through, so its quote is still on the input. Null when neither said —
     * a till that prices nothing of its own has nothing to disagree with, and
     * the guard in TransactionService then leaves the sale alone.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $context
     */
    protected function quotedTotal(array $input, array $context): ?float
    {
        foreach ([$context['quoted_total'] ?? null, $input['total'] ?? null] as $value) {
            if ($value !== null && is_numeric($value)) {
                return round((float) $value, 2);
            }
        }

        return null;
    }

    /**
     * Put the till and shift on a sale that already existed — a kiosk handoff
     * being paid for at a particular desk.
     *
     * @param  array<string, mixed>  $context
     */
    protected function stampTill(Transaction $transaction, array $context): void
    {
        $updates = array_filter([
            'terminal_id' => $context['terminal_id'] ?? null,
            'pos_register_id' => $context['pos_register_id'] ?? null,
            'pos_register_session_id' => $context['pos_register_session_id'] ?? null,
            'client_sale_id' => $context['client_sale_id'] ?? null,
        ], static fn ($value): bool => $value !== null);

        if ($updates !== []) {
            $transaction->update($updates);
        }
    }

    /**
     * Take the money.
     *
     * Split tender goes through recordPaymentLegs, one payments row per leg.
     * A single payment keeps going through processTransactionPayment, which is
     * the path the kiosk has always used.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $context
     */
    protected function settle(
        Transaction $transaction,
        array $input,
        array $context,
        string $paymentMethod,
        ?User $staff
    ): Transaction {
        $legs = $context['payments'] ?? null;

        if (is_array($legs) && $legs !== []) {
            return $this->transactions->recordPaymentLegs($transaction, $legs, [
                'staff_id' => $staff?->id ?? $transaction->staff_id,
                'terminal_id' => $context['terminal_id'] ?? $transaction->terminal_id,
                'membership_id' => $transaction->membership_id,
                'move_stock' => true,
            ]);
        }

        return $this->transactions->processTransactionPayment(
            $transaction,
            $paymentMethod,
            $input['amount_tendered'] ?? null
        );
    }

    /**
     * Which tender the membership side of the sale should record. With split
     * tender it is the leg that paid for most of it.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $context
     */
    protected function primaryPaymentMethod(array $input, array $context): string
    {
        $legs = $context['payments'] ?? null;

        if (is_array($legs) && $legs !== []) {
            $largest = null;
            foreach ($legs as $leg) {
                if (! is_array($leg)) {
                    continue;
                }
                if ($largest === null || (float) ($leg['amount'] ?? 0) > (float) ($largest['amount'] ?? 0)) {
                    $largest = $leg;
                }
            }

            $method = (string) ($largest['method'] ?? '');

            // The membership side of a sale only knows cash from card.
            return match ($method) {
                '' => '',
                'cash' => 'cash',
                default => 'card',
            };
        }

        return trim((string) ($input['payment_method'] ?? ''));
    }

    /**
     * Put stock back on the shelf.
     *
     * @param  array<int, int>  $quantities  transaction_item id => quantity
     */
    protected function restoreStock(Transaction $transaction, string $reason, array $quantities = []): void
    {
        $transaction->loadMissing('items');

        foreach ($transaction->items as $item) {
            if (! $item->product_id) {
                continue;
            }

            $quantity = $quantities === []
                ? (int) $item->quantity
                : (int) ($quantities[$item->id] ?? 0);

            if ($quantity <= 0) {
                continue;
            }

            app(\App\Services\ProductService::class)->adjustStock(
                (int) $item->product_id,
                $quantity,
                $reason,
                "Transaction {$transaction->transaction_number}"
            );
        }
    }

    protected function markSaleRefunded(Transaction $transaction, float $amount, string $reason, User $staff): void
    {
        $refunded = round((float) $transaction->payments()->sum('refund_amount'), 2);
        $paid = round((float) $transaction->amount_paid, 2);

        $transaction->update([
            'status' => $refunded + 0.0001 >= $paid ? 'refunded' : 'partially_refunded',
            'staff_notes' => $this->transactions->appendStaffNote(
                $transaction,
                sprintf('Refunded %s%s', number_format($amount, 2), trim($reason) !== '' ? ' — '.trim($reason) : ''),
                (int) $staff->id
            ),
        ]);
    }

    protected function gymUser(Gym $gym, int $userId): User
    {
        return User::query()
            ->withoutGlobalScopes()
            ->where('id', $userId)
            ->where('gym_id', (int) $gym->id)
            ->firstOrFail();
    }

    protected function assertBelongsToGym(Gym $gym, Transaction $transaction): void
    {
        if ((int) $transaction->gym_id !== (int) $gym->id) {
            throw new \RuntimeException('That sale belongs to another gym.');
        }
    }
}
