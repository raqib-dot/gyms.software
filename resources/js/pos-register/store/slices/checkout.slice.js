// @ts-check
import { newUuid } from '../../util/ids.js';
import { formatMoney, round2, parseAmount, toMinor } from '../../util/money.js';
import { nudgePrintNow, hasLocalPrint, nativePrintLocalJob } from '../../util/nativeBridge.js';
import { composeReceiptJob } from '../../services/receiptComposer.js';
import { lineMoneyMinor, memberPricingFrom, selectCartTotals } from './cart.slice.js';
import { toMajor } from '../../util/money.js';

/**
 * Receipt branding for device-local composition: the bootstrap snapshot's
 * `receipt` block (carries the logo data: URL, survives offline via the IDB
 * snapshot cache) wins; the register page's data-attribute copy (no logo) is
 * the first-paint fallback. Null on tenants that predate the branding block —
 * the composer then prints an unbranded (items + totals) receipt.
 */
export function resolveReceiptBranding(state) {
    const snap = state.catalog?.snapshot?.receipt;
    if (snap && typeof snap === 'object') return snap;
    const attr = state.bootstrap?.config?.receiptBranding;
    return (attr && typeof attr === 'object') ? attr : null;
}

/**
 * Compose + hand a receipt to the native till's persistent LOCAL print queue.
 * Returns `{printed, clientRef}` — printed=false on the web POS, old APKs,
 * a native enqueue refusal (e.g. no receipt printer configured) or any
 * composition error, so every caller can fall back to the server queue.
 */
function tryLocalReceiptPrint(state, { saleId, orderNumber, items, cartDiscount = null, totals, notes = null, reprint = false, dedupKey = null, clientRef = null }) {
    if (!hasLocalPrint()) return { printed: false, clientRef: null };
    try {
        const job = composeReceiptJob({
            branding: resolveReceiptBranding(state),
            saleId,
            orderNumber,
            items,
            cartDiscount,
            totals: {
                subtotal: totals.subtotal ?? 0,
                discountTotal: totals.discountTotal ?? 0,
                taxTotal: totals.taxTotal ?? 0,
                total: totals.total ?? 0,
            },
            notes,
            reprint,
            dedupKey,
        });
        if (clientRef) job.client_ref = clientRef;
        const ok = nativePrintLocalJob(job);
        return { printed: ok, clientRef: ok ? job.client_ref : null };
    } catch (_e) {
        return { printed: false, clientRef: null };
    }
}

import { postJson } from '../../services/api.js';
import { clearPersistedCart } from '../../services/persistCart.js';
import { nextOfflineOrderNumber, recordObservedOrderNumber } from '../../services/orderNumber.js';

/**
 * The cart lines as the checkout endpoint takes them.
 *
 * A line with nothing on it is dropped, the same way the running total skips
 * it and the same way the server drops it — otherwise a replayed payload sells
 * one of something the cashier removed.
 *
 * `member_discount` is what the member price takes off the whole line. The
 * server works it out again from the product row, so this is here for the
 * device-local receipt, which has no product rows to ask.
 */
function checkoutItems(state) {
    const memberPricing = memberPricingFrom(state.cart.customerSummary);

    return state.cart.lines
        .filter((line) => Math.trunc(Number(line.quantity) || 0) >= 1)
        .map((line) => {
            const money = lineMoneyMinor(line, memberPricing);
            return {
                product_id: line.productId,
                // Sent so the server rings a membership line as a membership
                // rather than falling back to a custom amount. It derives
                // item_type from this, so the till does not send one.
                membership_plan_id: line.membershipPlanId ?? null,
                catalog_item_id: line.catalogItemId,
                catalog_variant_id: line.catalogVariantId,
                product_name: line.productName,
                sku: line.sku,
                quantity: line.quantity,
                unit_price: line.unitPrice,
                tax_rate_percent: line.taxRatePercent,
                // Says whether unit_price already has the tax inside it, so the
                // receipt takes the tax out of the line rather than adding it
                // on. A product line is re-priced from the product row itself.
                price_includes_tax: !!line.priceIncludesTax,
                member_discount: toMajor(money.memberSavingMinor),
                discount_percent: line.lineDiscount?.type === 'percent'
                    ? Number(line.lineDiscount.value) || 0
                    : 0,
                discount_amount: line.lineDiscount?.type === 'amount'
                    ? Number(line.lineDiscount.value) || 0
                    : 0,
            };
        });
}

/**
 * Why the membership on the cart cannot be paid for at the till, or null when
 * it can. The member's detail call (PosCustomersController::detail,
 * `till_payment_refusal`) names the plan their Direct Debit or saved card
 * already pays for, and customer.loadDetail files it under the member's id.
 * It is read from there, not from `customer.detail`, which is emptied when the
 * member card closes and reseeded without it when their details are saved.
 */
function automaticPaymentRefusal(state) {
    const cart = state.cart;
    if (!cart.customerId) {
        return null;
    }
    const refusal = state.customer?.tillPaymentRefusals?.[String(cart.customerId)];
    if (!refusal?.message) {
        return null;
    }

    const planId = Number(refusal.membership_plan_id);
    const onCart = (cart.lines || []).some((line) => (
        line.membershipPlanId != null && Number(line.membershipPlanId) === planId
    ));

    return onCart ? String(refusal.message) : null;
}

/**
 * Whether a recalled kiosk order is still the single line, single period and
 * undiscounted price the kiosk wrote it as, and still sells a membership if
 * it did when it was placed. A product put on in place of the membership is
 * one line too, and the server settles the order, not the product.
 */
function paysOrderAsPlaced(cart) {
    const lines = (cart.lines || []).filter((line) => Math.trunc(Number(line.quantity) || 0) >= 1);
    const discounted = !!cart.discount?.type && cart.discount.type !== 'none';

    return lines.length === 1
        && Math.trunc(Number(lines[0].quantity)) === 1
        && !lines[0].lineDiscount
        && !discounted
        && (cart.holdOrderPlanId == null || lines[0].membershipPlanId != null);
}

/**
 * The total a recalled kiosk order was placed at, when the cart rings up a
 * different one for the same plan. Null when the two agree.
 *
 * The server keeps the order at its own total for as long as the plan on the
 * cart is the plan on the order, and refuses a sale rung at any other figure
 * (PosSaleService::finaliseRecall). A plan taken off and put back from its
 * tile comes back at today's price, which is not the order's once the plan's
 * price has changed. Another plan is priced by the server at today's price,
 * so there is nothing to compare.
 */
function orderTotalNotRungUp(cart, total) {
    const line = (cart.lines || []).find((row) => Math.trunc(Number(row.quantity) || 0) >= 1);
    if (!line || cart.holdOrderTotal == null) {
        return null;
    }
    if (Number(line.membershipPlanId ?? 0) !== Number(cart.holdOrderPlanId ?? 0)) {
        return null;
    }

    return toMinor(total) === toMinor(cart.holdOrderTotal) ? null : Number(cart.holdOrderTotal);
}

/**
 * Where the Sale complete screen can send the receipt. Kept on the receipt
 * because the cart, and the customer on it, is gone by the time it shows.
 */
function receiptContact(cart) {
    const customer = cart.customerSummary;
    return customer
        ? { email: customer.email ?? null, phone: customer.phone ?? null }
        : null;
}

/**
 * Empty the till once a sale is recorded or queued, without waiting for
 * "New sale". The cart and its saved copy used to stay until that button was
 * pressed, so a till closed or reloaded on the Sale complete screen opened
 * with the paid basket back in the cart, and taking payment for it again
 * recorded a second sale. The new cart also has a new id: a sale recorded
 * under the old one must never go up under it again.
 *
 * Not called when the server refuses the sale. The cashier fixes that cart
 * and takes payment again.
 */
function dropPaidCart(get) {
    get().cart.reset();
    const registerId = get().bootstrap?.config?.registerId;
    if (registerId) {
        clearPersistedCart(registerId).catch(() => {});
    }
}

/**
 * Keep the split-payment second leg in lockstep with the first. When split is
 * on, the second method always covers whatever the first method didn't, against
 * the grand total (sale + tip). Called from every amount mutation so the live
 * remainder the cashier sees — and the value the completion guard reads — never
 * goes stale. No-op when split is off. Mutates the immer draft in place; reads
 * the (unchanging) cart totals via get().
 */
function syncSecondLeg(state, get) {
    if (!state.checkout.splitPayment) return;
    const totals = selectCartTotals(get());
    const grand = round2((Number(totals.total) || 0) + (Number(state.checkout.tipAmount) || 0));
    const first = parseAmount(state.checkout.paymentAmount);
    state.checkout.secondPaymentAmount = round2(Math.max(0, grand - first)).toFixed(2);
}

/**
 * Canonical payment-method codes the checkout understands, in the fallback
 * order used when a register has no explicit method ordering saved.
 */
export const PAYMENT_METHOD_CODES = ['cash', 'card', 'bank_transfer', 'other'];

/**
 * Which tender to pre-select when opening checkout. The owner's saved order
 * (POS Settings → Registers → POS / Cashier) is authoritative — the FIRST
 * enabled method is the default — so a till that mostly takes card can lead
 * with card. Falls back to cash when no order is saved (legacy registers) or
 * the saved list is empty/unknown. A leading 'card' resolves to the Stripe
 * Terminal sub-mode when a reader is assigned, matching the F10 "Card" hotkey.
 */
export function defaultPaymentMethod(state) {
    const config = state?.bootstrap?.config || {};
    const enabled = config.enabledPaymentMethods;
    let id = (Array.isArray(enabled) && enabled.length > 0) ? enabled[0] : 'cash';
    if (!PAYMENT_METHOD_CODES.includes(id)) id = 'cash';
    if (id === 'card') {
        const terminalAssigned = !!(
            config.stripe?.terminal?.assigned
            || state?.terminal?.assigned
            || (state?.terminal?.availableTerminals || []).length > 0
        );
        return terminalAssigned ? 'card_terminal' : 'card';
    }
    return id;
}

/**
 * Checkout slice — takes the money and records the sale.
 *
 * Cash, bank transfer and "other" tenders go through the offline engine: the
 * sale is queued as a `sale.checkout` event in the outbox, so a till with no
 * network still completes the sale and prints, and the event replays on
 * reconnect against the same idempotency keys. Card sales (Stripe Terminal or
 * the hosted card form) POST straight to the checkout endpoint, because the
 * card has to be authorised online anyway.
 */
export function createCheckoutSlice(set, get, _store) {
    return {
        open: false,
        paymentMethod: 'cash',
        paymentAmount: '',
        paymentKeyTarget: 'paymentAmount',
        // Has the cashier started entering a tender yet? On open we pre-fill
        // paymentAmount with the exact total as a *suggestion*; while
        // untouched, the first keypad digit / first denomination tap starts
        // fresh (replaces the suggestion) instead of appending to it — and
        // accumulating denominations build up from zero. Flips to true on the
        // first edit; reset on open + whenever the owed amount is re-derived.
        tenderTouched: false,
        splitPayment: false,
        secondPaymentMethod: 'cash',
        secondPaymentAmount: '',
        stripeIntentId: null,
        stripeClientSecret: null,
        stripeStatus: null,
        busy: false,
        error: null,
        completedSaleId: null,
        completedReceipt: null,
        // Cash-guard confirmation. Null = no pending confirm. When a cash sale
        // passes validation and the register has the guard on, this holds the
        // { grand, tendered, change } summary the CashConfirmModal renders, and
        // the actual commit waits for the cashier to confirm.
        cashConfirm: null,

        // Tipping — adds an extra amount on top of the cart total before
        // payment is collected. `tipMode = none|percent|custom` drives
        // which input owns the value; a percentage tip is a percentage of
        // the TOTAL — what the customer is actually paying — so "10%" means
        // what a customer would expect it to mean and a discount lowers the
        // tip instead of raising it. The computed amount lives in
        // `tipAmount`; the payable total is totals.total + tipAmount.
        tipMode: 'none',           // none | percent | custom
        tipPercent: 0,
        tipAmount: 0,
        // `lastSale` survives finalizeSale() so the cart shows a small
        // banner above the lines for ~60s with reprint / hub-open links —
        // matches the Livewire register's "Last sale #X" strip at
        // resources/views/livewire/pos/screen.blade.php lines 1225-1260.
        lastSale: null,
        terminalRetryNonce: 0,
        // Set by the terminal panel while the card reader holds an amount:
        // 'reader' while it waits for the card, 'charged' once the card has
        // paid, null otherwise. The reader is sent its amount once, when it is
        // started, so a tip changed after that left the customer paying the
        // old figure while the sale went up at the new one — and the server
        // refused it with the card already charged. The tip actions do
        // nothing while this is set.
        terminalTipLock: null,

        openForMethod(method) {
            // A membership has to belong to someone, and the server only says
            // so after the money is taken — for a cash sale, after the member
            // has left. Stop here and ask for the member instead. An order
            // recalled from the kiosk already knows whose it is. Any other
            // recalled bill does not: a membership added to it after recall
            // still needs a member.
            const cart = get().cart;
            const sellsMembership = (cart.lines || []).some((line) => line.membershipPlanId != null);
            const kioskKnowsMember = !!cart.holdSaleId && cart.holdSourceType === 'kiosk';
            if (sellsMembership && !cart.customerId && !kioskKnowsMember) {
                try {
                    get().ui?.toast?.('warning', 'Choose the member this membership is for, then take payment.', 5000);
                    get().customer?.openModal?.();
                } catch (_e) { /* noop */ }
                return;
            }

            // The member's Direct Debit or saved card takes the next period of
            // this plan by itself. The server refuses the sale, but only once
            // the card has been charged or an offline till has taken the
            // cash, so it is said here, before any money moves.
            const refusal = automaticPaymentRefusal(get());
            if (refusal) {
                try {
                    get().ui?.toast?.(
                        'warning',
                        `${refusal} Their next payment is taken automatically, so take the membership off this sale.`,
                        8000,
                    );
                } catch (_e) { /* noop */ }
                // Ask again in the background, so if the Direct Debit or card
                // has been cancelled since, the next press goes through.
                try { get().customer?.loadDetail?.(get().cart.customerId); } catch (_e) { /* noop */ }
                return;
            }

            // An order from the kiosk is paid as it was placed. The server
            // settles the order it holds, not this cart, so a product added
            // here, a second period or a discount is only refused once the
            // money has been taken. Swapping the plan still passes: that is
            // one line, one period.
            if (kioskKnowsMember && !paysOrderAsPlaced(cart)) {
                try {
                    get().ui?.toast?.(
                        'warning',
                        'This order is paid as it was placed. Take off anything added to it, and any discount, then take payment. Ring anything else up as a separate sale.',
                        8000,
                    );
                } catch (_e) { /* noop */ }
                return;
            }

            // The order's own plan, back on the cart at a price the order
            // was not placed at. Recalling the order again puts its price back.
            const rungUp = selectCartTotals(get()).total;
            const orderTotal = kioskKnowsMember ? orderTotalNotRungUp(cart, rungUp) : null;
            if (orderTotal !== null) {
                try {
                    get().ui?.toast?.(
                        'warning',
                        `This order is for ${formatMoney(orderTotal)} but the till shows ${formatMoney(rungUp)}. Open the order again from the Order Hub, then take payment.`,
                        8000,
                    );
                } catch (_e) { /* noop */ }
                return;
            }

            // No explicit method → use the register's default (first enabled
            // method in the owner's saved order, else cash).
            const resolved = method || defaultPaymentMethod(get());
            // Checkout is already open on the card reader and the reader holds
            // an amount (F10 pressed again, or held down). Leave everything as
            // it is: the same panel stays up, so nothing would publish the tip
            // lock again, and a reset tip would no longer match the reader.
            const current = get().checkout;
            if (current.open && current.terminalTipLock
                && current.paymentMethod === 'card_terminal' && resolved === 'card_terminal') {
                return;
            }
            const totals = selectCartTotals(get());
            set((state) => {
                state.checkout.open = true;
                state.checkout.paymentMethod = resolved;
                state.checkout.cashConfirm = null;
                state.checkout.paymentAmount = totals.total > 0 ? totals.total.toFixed(2) : '';
                state.checkout.paymentKeyTarget = 'paymentAmount';
                state.checkout.tenderTouched = false;
                state.checkout.splitPayment = false;
                state.checkout.error = null;
                state.checkout.completedSaleId = null;
                state.checkout.completedReceipt = null;
                state.checkout.terminalRetryNonce = 0;
                // terminalTipLock is not reset here: the terminal panel owns
                // it and gives it back when it goes away.
                // Reset tip on every fresh checkout open. Each sale
                // re-prompts; tips don't carry across.
                state.checkout.tipMode = 'none';
                state.checkout.tipPercent = 0;
                state.checkout.tipAmount = 0;
                if (!state.ui.openModals.includes('checkout')) state.ui.openModals.push('checkout');
            });
        },

        /**
         * Tip selection — three modes:
         *   none → no tip, total stays as-is.
         *   percent → tipAmount = round2(total * pct/100).
         *   custom → cashier types a £ amount directly via setTipCustom.
         * After any tip change, paymentAmount is reset to total+tip so
         * the keypad starts pre-filled with the new owed amount.
         * None of them change anything while the card reader holds an
         * amount (terminalTipLock): the cashier cancels the reader first.
         */
        setTipPercent(pct) {
            if (get().checkout.terminalTipLock) return;
            const totals = selectCartTotals(get());
            // A percentage of what the customer pays. Taken on the subtotal
            // it moved with the VAT sitting inside a discount, so a discount
            // made the tip go UP.
            const amount = pct > 0 ? round2(Number(totals.total || 0) * (pct / 100)) : 0;
            set((state) => {
                state.checkout.tipMode = pct > 0 ? 'percent' : 'none';
                state.checkout.tipPercent = Number(pct) || 0;
                state.checkout.tipAmount = amount;
                state.checkout.paymentAmount = (totals.total + amount).toFixed(2);
                // Owed amount just changed — re-suggest it as the (untouched)
                // tender so the next keypad digit starts fresh on the new total.
                state.checkout.tenderTouched = false;
                syncSecondLeg(state, get);
            });
        },

        setTipCustom(amount) {
            if (get().checkout.terminalTipLock) return;
            const totals = selectCartTotals(get());
            const clean = Math.max(0, round2(Number(amount) || 0));
            set((state) => {
                state.checkout.tipMode = clean > 0 ? 'custom' : 'none';
                state.checkout.tipPercent = 0;
                state.checkout.tipAmount = clean;
                state.checkout.paymentAmount = (totals.total + clean).toFixed(2);
                state.checkout.tenderTouched = false;
                syncSecondLeg(state, get);
            });
        },

        clearTip() {
            if (get().checkout.terminalTipLock) return;
            const totals = selectCartTotals(get());
            set((state) => {
                state.checkout.tipMode = 'none';
                state.checkout.tipPercent = 0;
                state.checkout.tipAmount = 0;
                state.checkout.paymentAmount = totals.total.toFixed(2);
                state.checkout.tenderTouched = false;
                syncSecondLeg(state, get);
            });
        },

        /**
         * Switch payment method while keeping the modal open and any cash amount
         * the cashier already typed. Used by the method selector chips.
         */
        setPaymentMethod(method) {
            set((state) => {
                state.checkout.paymentMethod = method || 'cash';
                state.checkout.error = null;
                // Only reset terminal nonce when switching to/from terminal so a fresh
                // controller boots on entry.
                if (method === 'card_terminal') {
                    state.checkout.terminalRetryNonce = (state.checkout.terminalRetryNonce || 0) + 1;
                }
            });
        },

        retryTerminal() {
            set((state) => {
                state.checkout.terminalRetryNonce = (state.checkout.terminalRetryNonce || 0) + 1;
                state.checkout.error = null;
            });
        },

        // Called by the terminal panel as the reader moves between phases,
        // and with null when the panel goes away.
        setTerminalTipLock(lock) {
            set((state) => {
                state.checkout.terminalTipLock = lock || null;
            });
        },

        close() {
            set((state) => {
                state.checkout.open = false;
                state.checkout.error = null;
                state.checkout.cashConfirm = null;
                state.ui.openModals = state.ui.openModals.filter((m) => m !== 'checkout');
            });
        },

        appendDigit(digit) {
            const safe = String(digit).replace(/[^0-9]/g, '').slice(0, 1);
            if (!safe) return;
            set((state) => {
                const target = state.checkout.paymentKeyTarget;
                // Untouched suggestion → the first digit replaces it so the
                // keypad is usable immediately (typing 5 yields "5", not
                // "23.785" appended onto the pre-filled exact total).
                let current = state.checkout.tenderTouched ? (state.checkout[target] ?? '') : '';
                state.checkout.tenderTouched = true;
                if (/\./.test(current)) {
                    const [whole, frac = ''] = current.split('.');
                    if (frac.length >= 2) { syncSecondLeg(state, get); return; }
                    state.checkout[target] = `${whole}.${frac}${safe}`;
                } else if (current === '' || current === '0') {
                    state.checkout[target] = safe;
                } else {
                    state.checkout[target] = `${current}${safe}`;
                }
                syncSecondLeg(state, get);
            });
        },

        appendDot() {
            set((state) => {
                const target = state.checkout.paymentKeyTarget;
                let current = state.checkout.tenderTouched ? (state.checkout[target] ?? '') : '';
                state.checkout.tenderTouched = true;
                if (current.includes('.')) { syncSecondLeg(state, get); return; }
                state.checkout[target] = current === '' ? '0.' : `${current}.`;
                syncSecondLeg(state, get);
            });
        },

        backspace() {
            set((state) => {
                const target = state.checkout.paymentKeyTarget;
                const current = state.checkout[target] ?? '';
                state.checkout.tenderTouched = true;
                state.checkout[target] = current.slice(0, -1);
                syncSecondLeg(state, get);
            });
        },

        clearAmount() {
            set((state) => {
                const target = state.checkout.paymentKeyTarget;
                state.checkout[target] = '';
                state.checkout.tenderTouched = true;
                syncSecondLeg(state, get);
            });
        },

        setPreset(amount) {
            set((state) => {
                const target = state.checkout.paymentKeyTarget;
                state.checkout[target] = amount === '' ? '' : Number(amount).toFixed(2);
                state.checkout.tenderTouched = true;
                syncSecondLeg(state, get);
            });
        },

        /**
         * Accumulate a denomination onto the tender — models a cashier taking
         * cash note-by-note ("here's a twenty… and a five" → tap £20, tap £5 →
         * £25.00). The first tap after open (still untouched) starts the count
         * from zero rather than the suggested exact total; subsequent taps add.
         */
        addToTender(amount) {
            const add = Number(amount) || 0;
            if (add <= 0) return;
            set((state) => {
                const target = state.checkout.paymentKeyTarget;
                const base = state.checkout.tenderTouched ? parseAmount(state.checkout[target]) : 0;
                state.checkout[target] = round2(base + add).toFixed(2);
                state.checkout.tenderTouched = true;
                syncSecondLeg(state, get);
            });
        },

        setKeyTarget(target) {
            set((state) => {
                state.checkout.paymentKeyTarget = target;
            });
        },

        toggleSplit() {
            set((state) => {
                state.checkout.splitPayment = !state.checkout.splitPayment;
                if (!state.checkout.splitPayment) {
                    state.checkout.secondPaymentAmount = '';
                } else {
                    const totals = selectCartTotals(get());
                    const grand = round2((Number(totals.total) || 0) + (Number(state.checkout.tipAmount) || 0));
                    const first = parseAmount(state.checkout.paymentAmount);
                    const remainder = Math.max(0, round2(grand - first));
                    state.checkout.secondPaymentAmount = remainder.toFixed(2);
                }
            });
        },

        setSecondMethod(method) {
            set((state) => {
                state.checkout.secondPaymentMethod = method || 'cash';
            });
        },

        /**
         * Completes a card sale by POSTing to /orders/checkout with the
         * stripe_payment_intent_id (web flow already confirmed via Elements,
         * or terminal flow already reached `succeeded`).
         */
        async completeCardSale(paymentIntentId) {
            // Re-entry guard: a second trigger (double-tap, key-repeat on a
            // wired numpad) while the first call is mid-flight must not record
            // a second sale. `busy` is set synchronously by the first call.
            if (get().checkout.busy) return null;
            const state = get();
            const totals = selectCartTotals(state);
            // Grand total = sale total + cashier-entered tip. Card flow
            // must charge the grand total, not just the pre-tip total —
            // otherwise the tip the cashier collected on screen never
            // makes it onto the customer's card receipt.
            const tipAmount = round2(Number(state.checkout.tipAmount || 0));
            const grand = round2(totals.total + tipAmount);
            const lines = state.cart.lines;
            if (lines.length === 0) {
                set((s) => { s.checkout.error = 'Cart is empty.'; });
                return null;
            }
            const registerId = state.bootstrap.config?.registerId;
            if (!registerId) {
                set((s) => { s.checkout.error = 'Register id not available.'; });
                return null;
            }

            set((s) => { s.checkout.busy = true; s.checkout.error = null; });

            const items = checkoutItems(state);

            // LOCAL-FIRST printing: a till with a local print queue claims the
            // receipt on the checkout POST (the server records an AUDIT row
            // instead of queueing a job — no double print), then composes +
            // prints locally once the sale is confirmed. Card receipts must
            // never print on a decline, so the local print happens AFTER the
            // server response, using the server-assigned number.
            const localPrintCapable = hasLocalPrint();
            const printClientRef = localPrintCapable ? `lp-${newUuid()}` : null;

            try {
                const res = await postJson(`/pos/register/${registerId}/orders/checkout`, {
                    cart_id: state.cart.cartId,
                    items,
                    discount: state.cart.discount,
                    customer_id: state.cart.customerId,
                    // The membership this sale renews, when the cashier came
                    // here from "renew on the till". Without it the server
                    // rings the membership line up as a brand new membership:
                    // the member pays, gets a second membership row, and the
                    // one they came in to renew stays expired.
                    renew_membership_id: state.cart.renewMembershipId,
                    hold_sale_id: state.cart.holdSaleId,
                    order_context: {
                        note: state.cart.orderNoteDraft,
                    },
                    tip_total: tipAmount,
                    // The figure on the Pay button, before the tip, in the
                    // same spelling the queued cash payload uses. The server
                    // prices the cart again and REFUSES the sale if it lands
                    // somewhere else, rather than charging its figure while
                    // the cashier collects this one.
                    total: totals.total,
                    payments: [{
                        method: 'card',
                        amount: grand,
                        tip_amount: tipAmount,
                        stripe_payment_intent_id: paymentIntentId,
                    }],
                    ...(localPrintCapable ? {
                        print: { receipt_printed_locally: true, client_ref: printClientRef },
                    } : {}),
                });
                // Server-numbered like every online sale — feed the observed
                // number into the tracker so an offline spell continues from
                // here. Prefer the daily receipt_number when the business uses
                // daily-resetting numbers (else the tracker would jump to the
                // raw sale id and the next offline sale would break the #100
                // sequence); fall back to the row id otherwise.
                recordObservedOrderNumber(registerId, res?.sale?.receipt_number || res?.sale?.id);
                set((s) => {
                    s.checkout.busy = false;
                    s.checkout.completedSaleId = res?.sale?.id ?? null;
                    s.checkout.completedReceipt = {
                        saleId: res?.sale?.id ?? null,
                        orderNumber: res?.sale?.receipt_number || null,
                        total: grand,
                        tendered: grand,
                        tipAmount,
                        change: 0,
                        items,
                        method: 'card',
                        totalsSnapshot: {
                            subtotal: totals.subtotal,
                            discountTotal: totals.discountTotal,
                            taxTotal: totals.taxTotal,
                            total: totals.total,
                        },
                        cartDiscount: state.cart.discount,
                        notes: state.cart.orderNoteDraft || null,
                        customer: receiptContact(state.cart),
                    };
                });
                // The cart id is the sale's name on the server. A till that
                // restarted on the receipt screen restored the old cart, kept
                // its id, and the next card sale was answered "already
                // recorded": charged, and never saved. So the cart goes now,
                // id and all, not only on "New sale".
                dropPaidCart(get);
                try {
                    get().recentTransactions?.record?.({
                        sale_id: res?.sale?.id ?? null,
                        public_id: res?.sale?.receipt_number || (res?.sale?.id ?? ''),
                        total: totals.total,
                        payment_method: 'card',
                        completed_at: new Date().toISOString(),
                        line_count: items.length,
                        customer_id: state.cart.customerId,
                        customer_name: get().customer?.detail?.name || '',
                    });
                } catch (_e) {}
                // Print the receipt. Local-first: compose + print from the
                // native queue (the checkout POST above already claimed it, so
                // the server holds only the audit row); if the native enqueue
                // refuses (no printer configured), fall back to a classic
                // queued reprint so paper still comes out. Web POS / old APKs:
                // the checkout queued a server job — just nudge the poller.
                // (Card sales don't open the drawer.)
                if (localPrintCapable) {
                    const localPrint = tryLocalReceiptPrint(state, {
                        saleId: res?.sale?.id ?? null,
                        orderNumber: res?.sale?.receipt_number || null,
                        items,
                        cartDiscount: state.cart.discount,
                        totals,
                        notes: state.cart.orderNoteDraft || null,
                        clientRef: printClientRef,
                    });
                    if (!localPrint.printed && res?.sale?.id) {
                        try {
                            await postJson(`/pos/register/${registerId}/orders/${res.sale.id}/reprint-receipt`, {});
                        } catch (_e) { /* manual Print button remains */ }
                        nudgePrintNow();
                    }
                } else {
                    nudgePrintNow();
                }
                return res?.sale?.id ?? null;
            } catch (err) {
                set((s) => {
                    s.checkout.busy = false;
                    // A refused sale is not a declined card, and the cashier
                    // has to be able to tell them apart: the card was already
                    // charged before this POST, so on a refusal the money is
                    // taken and the sale does not exist. Left reading like a
                    // decline, they would simply take the card again. Any
                    // refusal that says card_charged gets the same warning; the
                    // server already writes it into some of those messages.
                    const message = err?.message || 'Card sale could not be recorded.';
                    const cardCharged = err?.payload?.reason === 'price_mismatch' || err?.payload?.card_charged === true;
                    s.checkout.error = cardCharged && !message.includes('already been charged')
                        ? `${message} The card has already been charged, so refund it in Stripe before you ring the sale up again.`
                        : message;
                });
                throw err;
            }
        },

        async completeCashSale(options = {}) {
            // `cashConfirmed` is set true by confirmCashSale() so the re-entry
            // skips the cash-guard dialog and proceeds straight to the commit.
            const cashConfirmed = options.cashConfirmed === true;
            // Re-entry guard — see completeCardSale. Without this, a double
            // Enter on a hardware keypad during the online flush window
            // enqueues two sale.checkout events with different local ids →
            // a duplicate sale (the on-screen button is already disabled by
            // busy, but the keyboard handler bypasses it).
            if (get().checkout.busy) return null;
            const state = get();
            const totals = selectCartTotals(state);
            const lines = state.cart.lines;
            if (lines.length === 0) {
                set((s) => { s.checkout.error = 'Cart is empty.'; });
                return null;
            }
            const tendered = parseAmount(state.checkout.paymentAmount);
            const second = state.checkout.splitPayment ? parseAmount(state.checkout.secondPaymentAmount) : 0;
            // Grand total = sale + cashier-entered tip. Tendered has to
            // cover the grand total (otherwise the cashier is short on
            // the tip portion). Without this the cash path silently
            // recorded the sale at the pre-tip total and the tip
            // entered on screen never reached the till.
            const tipAmount = round2(Number(state.checkout.tipAmount || 0));
            const grand = round2(totals.total + tipAmount);
            if (round2(tendered + second) < grand) {
                set((s) => { s.checkout.error = `Tendered amount is below the total (${grand.toFixed(2)}).`; });
                return null;
            }

            // Cash-sale guard: a final confirmation so a stray tap on "Complete
            // sale" can't ring up a CASH payment by accident. Only for cash
            // (card/bank/other have their own friction), only when the register
            // has the guard switched on, and only on the first pass —
            // confirmCashSale() re-enters with cashConfirmed=true.
            const cashGuardOn = state.bootstrap?.config?.cashConfirmRequired !== false;
            if (state.checkout.paymentMethod === 'cash' && cashGuardOn && !cashConfirmed) {
                set((s) => {
                    s.checkout.error = null;
                    s.checkout.cashConfirm = {
                        grand,
                        tendered: round2(tendered + second),
                        change: round2(Math.max(0, tendered + second - grand)),
                    };
                });
                return null;
            }

            const sync = state.offline.syncClient;
            if (!sync) {
                set((s) => { s.checkout.error = 'Sync client not ready.'; });
                return null;
            }

            set((s) => {
                s.checkout.busy = true;
                s.checkout.error = null;
            });

            const localSaleId = `local-${newUuid()}`;
            // ONLINE sales are numbered by the server (the sale id, exactly
            // as numbering has always worked) — no client number is sent.
            // Only when the till is OFFLINE at the moment of sale does it
            // continue the sequence itself (last seen number + 1); that
            // number rides the payload as receipt_number and every later
            // surface (receipts, Order Hub) prefers it over the row id, so
            // the number quoted to the customer right now survives the
            // offline→synced boundary.
            const orderNumber = !state.offline.online
                ? nextOfflineOrderNumber(state.bootstrap.config?.registerId)
                : null;
            const items = checkoutItems(state);

            // Tip lands on the FIRST payment line by convention — single-
            // payment sales record the tip there, split payments record
            // it against whichever method the cashier tendered first
            // (typically card with cash change). The grand total = sale
            // total + tip drives both legs' allocation.
            const payments = [
                {
                    method: state.checkout.paymentMethod,
                    // Split: the first leg is capped at its share of the grand
                    // total (the rest is the second leg below). `tendered` can
                    // exceed grand for a cash first leg — that surplus is change,
                    // not extra recorded takings — so the two legs always sum to
                    // exactly grand. Non-split records the full grand.
                    amount: state.checkout.splitPayment ? round2(Math.min(tendered, grand)) : round2(grand),
                    tendered: round2(tendered),
                    tip_amount: state.checkout.splitPayment ? 0 : tipAmount,
                },
            ];
            if (state.checkout.splitPayment) {
                // Second leg covers whatever the first leg didn't, against
                // the grand total (tip already factored in).
                payments.push({
                    method: state.checkout.secondPaymentMethod,
                    amount: round2(Math.max(0, grand - tendered)),
                    tendered: round2(second),
                    tip_amount: tipAmount, // tip captured on the second leg if first was an exact split
                });
            }

            // The offline sale payload is FLAT: totals and notes sit at the top
            // level, not nested under `totals`/`order_context`. Nesting makes the
            // server reject the sale as invalid_total → conflict → no sale.
            // `held_bill_id` is the offline sync key (`server-held-<id>`) the
            // flush uses to flip a held sale to completed.
            // Sending both keys keeps online and offline EventProcessor paths
            // in sync — online uses hold_sale_id, outbox flush uses held_bill_id.
            const heldBillId = state.cart.holdSaleId
                ? `server-held-${state.cart.holdSaleId}`
                : null;
            const payload = {
                cart_id: state.cart.cartId,
                local_sale_id: localSaleId,
                receipt_number: orderNumber,
                pos_register_id: state.bootstrap.config?.registerId ?? null,
                cashier_user_id: state.bootstrap.config?.cashierUserId ?? null,
                // Link the sale to the active shift session so the cash-
                // drawer ledger + end-of-day summary can attribute it
                // correctly. Without this every cash sale floats free of
                // the session and the cashier sees "£0.00 CASH SALES" in
                // the drawer modal regardless of the day's takings.
                pos_register_session_id: state.shift?.sessionId ?? null,
                customer_id: state.cart.customerId,
                // Same as the card path above: a renewal taken in cash — or
                // taken while the till was offline and flushed later — has to
                // carry the membership it renews, or the server writes a
                // second membership row instead of extending this one.
                renew_membership_id: state.cart.renewMembershipId,
                hold_sale_id: state.cart.holdSaleId,
                held_bill_id: heldBillId,
                source_type: state.cart.holdSourceType || null,
                external_order_reference: state.cart.holdExternalReference || null,
                items,
                payments,
                cart_discount_type: state.cart.discount.type,
                cart_discount_value: state.cart.discount.value,
                // What the cashier was shown. The sale is re-priced from the
                // product rows when this reaches PosSaleService, and `total`
                // is the figure that re-pricing has to land on: if it does
                // not, the sale is REFUSED and comes back as a sync conflict,
                // because a queued sale rung at a price the shop no longer
                // charges is money taken over the counter that the row does
                // not account for. The three alongside it are for the receipt
                // and use the shared definition — subtotal − discount_total +
                // tax_total = total — so a queued sale reconciles against the
                // row it becomes.
                subtotal: totals.subtotal,
                discount_total: totals.discountTotal,
                tax_total: totals.taxTotal,
                total: totals.total,
                tip_total: tipAmount,
                notes: state.cart.orderNoteDraft || null,
                occurred_at: new Date().toISOString(),
            };

            // LOCAL-FIRST printing (native till with a local print queue):
            // an OFFLINE sale composes + prints its receipt right now from
            // local data — the entire reason the local queue exists — and the
            // outbox payload carries printed_locally + the client_ref so the
            // reconnect replay records an AUDIT row server-side instead of
            // queueing a second print. Online sales print after the flush
            // (below) so the receipt shows the server-assigned number.
            const offline = !state.offline.online;
            if (offline) {
                const localPrint = tryLocalReceiptPrint(state, {
                    saleId: localSaleId,
                    orderNumber,
                    items,
                    cartDiscount: state.cart.discount,
                    totals,
                    notes: state.cart.orderNoteDraft || null,
                    dedupKey: `local:${localSaleId}:receipt`,
                });
                if (localPrint.printed) {
                    payload.printed_locally = true;
                    payload.print_client_ref = localPrint.clientRef;
                }
            }

            const eventId = sync.enqueue('sale.checkout', payload);
            get().offline.applyRuntimeState({ pending: sync.pendingCount() });

            // Cash sales pop the drawer. The till's WebView can't reach the
            // printer, so hand off to the native bridge for an instant local
            // kick (works offline too); on the web POS (no bridge) fall back to
            // the server endpoint, which queues an open_drawer job. Only fires
            // when a leg is actually cash — a card-only sale never opens it.
            const hasCashLeg = payments.some((p) => p && p.method === 'cash');
            const openDrawerForCash = () => {
                if (!hasCashLeg) return;
                // Centralised in the deviceHub slice (native instant kick, else
                // the server endpoint). Silent — don't toast on every cash sale.
                try { get().deviceHub?.openCashDrawer?.({ source: 'cash_sale', silent: true }); } catch (_e) { /* noop */ }
            };

            // Optimistic completion: the receipt is built from local data so
            // the cashier can print + hand back change immediately. The event
            // is persisted to IDB before this line; even if the page is
            // refreshed mid-flush the next boot will replay it on reconnect.
            const optimisticReceipt = {
                saleId: localSaleId,
                orderNumber,
                total: grand,
                tendered: round2(tendered + second),
                change: round2(Math.max(0, tendered + second - grand)),
                tipAmount,
                items,
                method: state.checkout.paymentMethod,
                // Everything the completed-panel Print button needs to
                // re-compose this receipt LOCALLY (no server round-trip).
                totalsSnapshot: {
                    subtotal: totals.subtotal,
                    discountTotal: totals.discountTotal,
                    taxTotal: totals.taxTotal,
                    total: totals.total,
                },
                cartDiscount: state.cart.discount,
                notes: state.cart.orderNoteDraft || null,
                customer: receiptContact(state.cart),
            };

            // Recent-transactions record helper — pushes the freshly
            // completed sale to the localStorage-backed slice so the
            // RecentSalesModal in the topbar can re-print / refund / email
            // it without going through the Order Hub. public_id is the
            // DISPLAY number — the continued offline number when one was
            // allocated, else the server id; the modal renders rows whose
            // public_id is still a local-<uuid> sync key as "Syncing…".
            const recordRecent = (saleId, publicId) => {
                try {
                    get().recentTransactions?.record?.({
                        sale_id: saleId,
                        public_id: orderNumber || publicId || saleId,
                        total: totals.total,
                        payment_method: state.checkout.paymentMethod,
                        completed_at: new Date().toISOString(),
                        line_count: items.length,
                        customer_id: state.cart.customerId,
                        customer_name: get().customer?.detail?.name || '',
                    });
                } catch (_e) {}
            };

            if (offline) {
                set((s) => {
                    s.checkout.busy = false;
                    s.checkout.completedSaleId = localSaleId;
                    s.checkout.completedReceipt = optimisticReceipt;
                });
                dropPaidCart(get);
                get().offline.applySyncState({
                    status: 'pending',
                    completedAt: Date.now(),
                });
                openDrawerForCash();
                recordRecent(localSaleId, localSaleId);
                return localSaleId;
            }

            try {
                const res = await sync.flush();
                const ack = sync.getAckByEventId(res?.acks, eventId);
                if (ack && ack.status === 'conflict') {
                    // The server now sends the real reason (e.g. "Day pass is
                    // no longer on sale."). Show it and reassure the cashier the
                    // cart survives — they can fix the offending line (close
                    // checkout to edit) and take payment again, rather than
                    // abandoning the whole sale.
                    const reason = (ack.error && String(ack.error).trim())
                        ? String(ack.error).trim()
                        : 'The server could not record this sale.';
                    const message = `${reason} Your cart is kept — fix the issue and take payment again.`;
                    set((s) => {
                        s.checkout.busy = false;
                        s.checkout.error = message;
                    });
                    get().offline.applySyncState({ status: 'error', error: reason, completedAt: Date.now() });
                    return null;
                }
                // The flush ended with this sale still queued (the server
                // could not save it just now, or the connection dropped part
                // way through the queue). It has not synced, so finish it the
                // same way as a failed flush: from the till's own copy.
                if (sync.isQueued?.(eventId)) {
                    throw new Error(ack?.error ? String(ack.error) : '');
                }
                const saleId = ack?.sale_id ?? localSaleId;
                // The ack now carries the customer-facing order number the server
                // assigned — the daily "#100" when the business uses daily-resetting
                // numbers, else the row id. An ONLINE cash sale sends no client
                // number (orderNumber is null above), so without this the till would
                // show the raw sale id while the receipt and the Order Hub
                // show "#100".
                const serverOrderNumber = ack?.order_number ? String(ack.order_number) : null;
                // Track the server number so a later offline spell continues the
                // sequence from the right place (the daily counter, not the row id).
                recordObservedOrderNumber(state.bootstrap.config?.registerId, ack?.order_number || ack?.sale_id);
                set((s) => {
                    s.checkout.busy = false;
                    s.checkout.completedSaleId = saleId;
                    s.checkout.completedReceipt = {
                        ...optimisticReceipt,
                        saleId,
                        orderNumber: serverOrderNumber || optimisticReceipt.orderNumber || null,
                    };
                });
                dropPaidCart(get);
                get().offline.applySyncState({
                    status: sync.pendingCount() > 0 ? 'pending' : 'success',
                    completedAt: Date.now(),
                });
                // Drawer pops on cash.
                openDrawerForCash();
                // Auto-print the receipt. Cash/bank/other tenders record via
                // the offline-sync flush, which — unlike the online card
                // checkout — does NOT enqueue a receipt print job server-side,
                // so without this the receipt never auto-prints.
                //
                // LOCAL-FIRST: a till with a local print queue composes + prints
                // the receipt itself (instant, works even if the WAN drops right
                // now) and the reprint endpoint only records the printed_locally
                // AUDIT row. Web POS / old APKs keep the classic server queue +
                // poll nudge. Scoped to this online-success branch, so a
                // reconnect backlog never reprints old sales. Best-effort — the
                // Sale-complete panel keeps a manual Print button as a backstop.
                const printRegisterId = state.bootstrap.config?.registerId;
                if (printRegisterId && ack?.sale_id) {
                    const localPrint = tryLocalReceiptPrint(state, {
                        saleId: ack.sale_id,
                        orderNumber: serverOrderNumber || optimisticReceipt.orderNumber || null,
                        items,
                        cartDiscount: state.cart.discount,
                        totals,
                        notes: state.cart.orderNoteDraft || null,
                    });
                    if (localPrint.printed) {
                        try {
                            await postJson(`/pos/register/${printRegisterId}/orders/${ack.sale_id}/reprint-receipt`, {
                                printed_locally: true,
                                client_ref: localPrint.clientRef,
                            });
                        } catch (_e) { /* audit only — the paper already printed */ }
                    } else {
                        try {
                            await postJson(`/pos/register/${printRegisterId}/orders/${ack.sale_id}/reprint-receipt`, {});
                        } catch (_e) { /* manual Print button remains */ }
                        // Nudge the native till to print the just-queued receipt
                        // now instead of waiting for its background poll tick.
                        nudgePrintNow();
                    }
                }
                recordRecent(saleId, serverOrderNumber || ack?.public_id || saleId);
                return saleId;
            } catch (err) {
                // Network error mid-flush — the event is still in the IDB
                // outbox and will retry on reconnect. Complete the sale
                // optimistically so the cashier isn't blocked — and print the
                // receipt from the LOCAL queue (the WAN just proved itself
                // unreliable; the printer is on the LAN). The replayed event
                // can't double-print: the offline sync path never queues
                // receipt jobs.
                set((s) => {
                    s.checkout.busy = false;
                    s.checkout.completedSaleId = localSaleId;
                    s.checkout.completedReceipt = optimisticReceipt;
                });
                dropPaidCart(get);
                get().offline.applySyncState({
                    status: 'pending',
                    error: err?.message || 'Sync pending — will retry when back online',
                    completedAt: Date.now(),
                });
                tryLocalReceiptPrint(state, {
                    saleId: localSaleId,
                    orderNumber,
                    items,
                    cartDiscount: state.cart.discount,
                    totals,
                    notes: state.cart.orderNoteDraft || null,
                    dedupKey: `local:${localSaleId}:receipt`,
                });
                openDrawerForCash();
                recordRecent(localSaleId, localSaleId);
                return localSaleId;
            }
        },

        // Cashier confirmed the cash-guard dialog → clear it and commit for
        // real (re-entering completeCashSale past the guard).
        confirmCashSale() {
            if (get().checkout.busy) return null;
            set((s) => { s.checkout.cashConfirm = null; });
            return get().checkout.completeCashSale({ cashConfirmed: true });
        },

        // Cashier backed out of the cash-guard dialog → drop the pending
        // confirm and return to the tender screen with the cart intact.
        cancelCashConfirm() {
            set((s) => { s.checkout.cashConfirm = null; });
        },

        dismissLastSale() {
            set((s) => { s.checkout.lastSale = null; });
        },

        /**
         * The Sale-complete panel's Print button. Local-first: re-compose the
         * receipt from the completedReceipt snapshot and print it from the
         * native queue (works offline — crucial for a just-taken offline cash
         * sale whose id is still local-<uuid>), recording the audit row when
         * the server sale id is known. Falls back to the classic Order-Hub
         * reprint (server queue + poll) on the web POS / old APKs.
         */
        async printCompletedReceipt() {
            const state = get();
            const r = state.checkout.completedReceipt;
            if (!r) return false;

            const canComposeLocally = hasLocalPrint()
                && Array.isArray(r.items)
                && r.totalsSnapshot
                && typeof r.totalsSnapshot === 'object';

            if (canComposeLocally) {
                const localPrint = tryLocalReceiptPrint(state, {
                    saleId: r.saleId,
                    orderNumber: r.orderNumber || null,
                    items: r.items,
                    cartDiscount: r.cartDiscount || null,
                    totals: r.totalsSnapshot,
                    notes: r.notes || null,
                    reprint: true,
                    // A manual reprint is INTENTIONAL duplicate paper — a
                    // unique key so the device's printed-ring can't dedup it.
                    dedupKey: `reprint:${r.saleId}:${newUuid()}`,
                });
                if (localPrint.printed) {
                    const registerId = state.bootstrap.config?.registerId;
                    const serverSaleId = typeof r.saleId === 'number' ? r.saleId : null;
                    if (registerId && serverSaleId) {
                        try {
                            await postJson(`/pos/register/${registerId}/orders/${serverSaleId}/reprint-receipt`, {
                                printed_locally: true,
                                client_ref: localPrint.clientRef,
                            });
                        } catch (_e) { /* audit only */ }
                    }
                    return true;
                }
            }

            // Classic path: server-queued reprint (only possible for synced
            // sales with a numeric server id).
            if (typeof r.saleId === 'number') {
                try {
                    await get().orderHub?.reprintReceipt?.(r.saleId);
                    return true;
                } catch (_e) { /* surfaced by the orderHub slice */ }
            }
            return false;
        },

        finalizeSale() {
            const registerId = get().bootstrap?.config?.registerId;
            const receipt = get().checkout?.completedReceipt;
            const saleId = get().checkout?.completedSaleId;
            set((s) => {
                s.checkout.open = false;
                s.checkout.paymentAmount = '';
                s.checkout.secondPaymentAmount = '';
                s.checkout.splitPayment = false;
                s.checkout.completedSaleId = null;
                s.checkout.completedReceipt = null;
                if (saleId && receipt) {
                    s.checkout.lastSale = {
                        saleId,
                        orderNumber: receipt.orderNumber || null,
                        total: receipt.total,
                        method: receipt.method,
                        at: Date.now(),
                    };
                }
                s.ui.openModals = s.ui.openModals.filter((m) => m !== 'checkout');
            });
            get().cart.reset();
            // Drop the IDB blob — next sale should start blank, not hydrate
            // back to the just-completed cart on a tab reopen.
            if (registerId) {
                clearPersistedCart(registerId).catch(() => {});
            }
        },
    };
}
