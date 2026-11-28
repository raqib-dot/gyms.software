// @ts-check
import { buildLocalLineId, buildCartId } from '../../util/ids.js';
import {
    allocateCartDiscountMinor,
    percentOfMinor,
    taxFromGrossMinor,
    taxOnNetMinor,
    toMajor,
    toMinor,
} from '../../util/money.js';

/**
 * Void reason codes — kept short + machine-readable on the wire so
 * server-side reports can group/filter without parsing English. The
 * label map is what the cashier sees in the picker + toast.
 *
 * "no_reason" is the explicit "just remove" path (cashier confirmed
 * they don't want to log a reason). "mistake" is the heuristic-bypass
 * the picker exposes for any case the chip strip doesn't cover. Both
 * are valid audit values — distinct from `null` which means "fresh
 * line, no picker shown".
 */
export const VOID_REASON_LABELS = Object.freeze({
    wrong_item: 'Wrong item',
    wrong_size: 'Wrong size',
    customer_changed: 'Customer changed mind',
    burnt_spilt: 'Damaged or spilt',
    out_of_stock: 'Out of stock',
    comp: 'Comp / free',
    mistake: 'Cashier mistake',
    no_reason: 'No reason given',
});

/**
 * The member-pricing facts a cart line needs, copied off a catalogue row.
 *
 * A line keeps its own copy, and repriceProductLines brings it up to date when
 * a fresh snapshot lands mid-sale. `null` for a line with no
 * catalogue row behind it — a membership, a typed-in charge — which is what
 * the server does with those too.
 */
function memberFieldsFromProduct(product) {
    return {
        eligibleForMemberDiscount: !!(product?.eligible_for_member_discount),
        memberPrice: product?.member_price == null || product?.member_price === ''
            ? null
            : Number(product.member_price),
        memberDiscountPercentage: product?.member_discount_percentage == null
            || product?.member_discount_percentage === ''
            ? 0
            : Number(product.member_discount_percentage) || 0,
    };
}

/**
 * The member-pricing facts for a line the SERVER built — a recalled bill, a
 * past sale, a re-order.
 *
 * Prefer what the line itself says. The server has the product row in hand
 * when it builds those payloads, while `catalog.productsById` is a filtered
 * copy of the same table (Product::forPos, capped at 2,000 rows): a product
 * hidden from the tills since it was sold, or one past that cap, simply is not
 * in it, and the lookup then quoted a member the walk-in price against a
 * server that still charges the member price.
 *
 * The catalogue stays as the fallback so an older server — or a payload that
 * predates this — still prices a member's basket the way it did before.
 */
function memberFieldsForServerLine(item, catalogue) {
    if (item && 'eligible_for_member_discount' in item) {
        return memberFieldsFromProduct(item);
    }
    return memberFieldsFromProduct(catalogue[String(item?.product_id)]);
}

/** The customer payload's member-pricing block, coerced and safe to store. */
function normaliseMemberPricing(raw) {
    return {
        active: !!(raw && raw.active),
        plan_discount_percentage: Number(raw?.plan_discount_percentage) || 0,
    };
}

/**
 * What the attached member's membership entitles them to, as the customer
 * payload spells it. Null when nobody is attached or their membership is not
 * active — either way the cart charges the shelf price.
 */
export function memberPricingFrom(customerSummary) {
    const pricing = customerSummary?.member_pricing;
    if (!pricing || !pricing.active) return null;
    return {
        active: true,
        planDiscountPercent: Number(pricing.plan_discount_percentage) || 0,
    };
}

/**
 * What one unit of this line is actually charged at, in pence.
 *
 * Mirrors Product::getPriceForUser, which is what the server charges: a member
 * with an active membership pays the product's own member price when it has
 * one, otherwise the larger of the product's member discount and their plan's
 * shop discount, and only ever on a product flagged as eligible. Everyone else
 * pays the shelf price.
 */
export function chargedUnitMinor(line, memberPricing) {
    const listMinor = toMinor(line.unitPrice);
    if (!memberPricing?.active || !line.eligibleForMemberDiscount) return listMinor;

    if (line.memberPrice != null) return toMinor(line.memberPrice);

    const percent = Math.max(
        Number(line.memberDiscountPercentage) || 0,
        Number(memberPricing.planDiscountPercent) || 0,
    );
    if (!(percent > 0)) return listMinor;

    // The server works this out in pounds before it reaches pence, so this
    // does too — a different order of operations is a different penny.
    return toMinor((Number(line.unitPrice) || 0) * (1 - percent / 100));
}

/**
 * One cart line in whole pence, exactly as PosCartPricingService::buildLine
 * works it out — member price first, then the cashier's own discount on what
 * is left of the line, and never more off than the line is worth.
 *
 * `native` is the line's own money: the shelf price times the quantity for a
 * tax-inclusive product, the net price times the quantity for a tax-exclusive
 * one. The tax is derived from it only once the discounts are off.
 */
export function lineMoneyMinor(line, memberPricing) {
    const quantity = Math.max(0, Math.trunc(Number(line.quantity) || 0));
    const listMinor = toMinor(line.unitPrice);
    const chargedMinor = chargedUnitMinor(line, memberPricing);

    const nativeMinor = listMinor * quantity;
    const memberSavingMinor = Math.max(0, (listMinor - chargedMinor) * quantity);
    const remainingMinor = Math.max(0, nativeMinor - memberSavingMinor);

    // An amount beats a percentage — if both are set, the amount is what the
    // cashier last touched — and neither can take more than the line is worth.
    let cashierDiscountMinor = 0;
    if (line.lineDiscount?.type === 'amount') {
        const typed = toMinor(Math.max(0, Number(line.lineDiscount.value) || 0));
        cashierDiscountMinor = Math.min(typed, remainingMinor);
    } else if (line.lineDiscount?.type === 'percent') {
        const pct = Math.max(0, Math.min(100, Number(line.lineDiscount.value) || 0));
        cashierDiscountMinor = pct > 0
            ? Math.min(percentOfMinor(remainingMinor, pct), remainingMinor)
            : 0;
    }

    const lineDiscountMinor = Math.min(nativeMinor, memberSavingMinor + cashierDiscountMinor);

    return {
        quantity,
        chargedUnitMinor: chargedMinor,
        nativeMinor,
        memberSavingMinor,
        cashierDiscountMinor,
        lineDiscountMinor,
        afterLineMinor: nativeMinor - lineDiscountMinor,
        taxRate: Number(line.taxRatePercent) || 0,
        includesTax: !!line.priceIncludesTax,
    };
}

let pendingSync = null;

function scheduleSync(get) {
    if (pendingSync) return;
    pendingSync = setTimeout(async () => {
        pendingSync = null;
        const sync = get().offline.syncClient;
        if (!sync) return;
        try {
            await sync.flush();
            get().offline.applySyncState({
                status: sync.pendingCount() > 0 ? 'pending' : 'success',
                completedAt: Date.now(),
            });
        } catch (err) {
            get().offline.applySyncState({
                status: 'error',
                error: err?.message || 'Sync failed',
                completedAt: Date.now(),
            });
        }
    }, 400);
}

function enqueueEvent(get, eventType, payload) {
    const sync = get().offline.syncClient;
    if (!sync) return null;
    const id = sync.enqueue(eventType, payload);
    get().offline.applyRuntimeState({ pending: sync.pendingCount() });
    scheduleSync(get);
    return id;
}

/**
 * THE ONLY PLACE A CART LINE IS BUILT.
 *
 * Every way a line can reach the cart — tapping a product, re-ordering a past
 * sale, recalling a held bill, reloading a persisted cart — goes through here,
 * so all of them produce the same keys with the same defaults. That matters
 * most for the member-pricing trio: a builder that quietly skipped them quoted
 * the walk-in price on a member's basket while the server rang the member
 * price, and the cashier took the wrong money. One factory means the next
 * builder someone adds cannot forget them.
 *
 * Anything not passed falls back to the shape a fresh line has, so a caller
 * only spells out what it actually knows.
 */
function makeCartLine(fields = {}) {
    const memberPrice = fields.memberPrice;
    const addedAt = Number(fields.addedAt);

    return {
        localLineId: fields.localLineId ?? buildLocalLineId(),
        productId: fields.productId ?? null,
        // The membership plan this line sells, when it sells one. The server
        // files a line with a plan on it as membership takings and books the
        // member on to that plan; a line without one it can only ring as a
        // custom amount, which reports as neither a membership nor a shop
        // sale. Recalled kiosk orders arrive carrying it.
        membershipPlanId: fields.membershipPlanId ?? null,
        catalogItemId: fields.catalogItemId ?? null,
        catalogVariantId: fields.catalogVariantId ?? null,
        productName: String(fields.productName ?? ''),
        sku: String(fields.sku ?? ''),
        unitPrice: Number(fields.unitPrice ?? 0),
        taxRatePercent: Number(fields.taxRatePercent ?? 0),
        // Whether unitPrice is the shelf price with the tax already inside it,
        // or a net price the tax goes on top of. selectCartTotals branches on
        // this.
        priceIncludesTax: !!fields.priceIncludesTax,
        // What this line costs a member. Carried on the line so attaching a
        // member re-prices the cart to the figure the server will charge.
        eligibleForMemberDiscount: !!fields.eligibleForMemberDiscount,
        memberPrice: memberPrice == null || memberPrice === '' ? null : Number(memberPrice),
        memberDiscountPercentage: Number(fields.memberDiscountPercentage ?? 0) || 0,
        quantity: Math.max(1, Number(fields.quantity ?? 1)),
        lineDiscount: fields.lineDiscount ?? null,
        note: String(fields.note ?? ''),
        requiresSerial: !!fields.requiresSerial,
        serialNumbers: Array.isArray(fields.serialNumbers) ? fields.serialNumbers : [],
        serialNumbersText: String(fields.serialNumbersText ?? ''),
        // Timestamp the line was first added — used by the void-with-reason
        // heuristic to decide whether removing it is "probably an accident"
        // (fresh, <10s) or "an intentional void worth logging a reason for"
        // (established).
        addedAt: Number.isFinite(addedAt) ? addedAt : Date.now(),
    };
}

/** The keys every cart line carries, for tests and for anyone reading along. */
export const CART_LINE_FIELDS = Object.freeze(Object.keys(makeCartLine()).sort());

/**
 * Copy one persisted cart line into the shape this slice owns.
 * A cart blob written by an older build of the till can carry keys
 * that no longer exist here; the factory's fixed field list stops
 * those riding back out in a checkout payload after a reload.
 *
 * The member-pricing facts are read back off the catalogue, the same way every
 * other builder reads them, because the blob's copy is only as fresh as the
 * moment it was written: a cart parked across a reload — or written by a build
 * that did not carry these fields at all — restored with no member pricing
 * while the member was still attached, so the till quoted the walk-in price
 * and the server rang the member price. A product the catalogue does not have
 * (hidden from the tills since, or past the snapshot's row cap) keeps whatever
 * the blob recorded, which is a better answer than none.
 */
function restoreLine(line, catalogue = {}) {
    if (!line || typeof line !== 'object') return null;
    const fresh = line.productId != null ? catalogue[String(line.productId)] : null;
    return makeCartLine({
        ...line,
        ...(fresh ? memberFieldsFromProduct(fresh) : {}),
        // A restored line is not a fresh one: an old blob with no timestamp
        // stays at 0 so the void picker treats it as established.
        addedAt: Number(line.addedAt) || 0,
    });
}

/**
 * Whether the cart holds an order the member placed themselves, at the kiosk
 * or on the website, and is now paying for at the desk. Its prices were
 * agreed with the member when they placed it and stay as they are. A bill
 * parked at this till is not one of these.
 *
 * @param {{holdSaleId?: number|null, holdSourceType?: string|null}} cart
 * @returns {boolean}
 */
export function keepsAgreedPrices(cart) {
    return !!cart?.holdSaleId
        && (cart.holdSourceType === 'kiosk' || cart.holdSourceType === 'web');
}

/**
 * Drop the renewal once no membership line is left on the cart. Left behind,
 * the id rode the next sale's payload and a bottle of water renewed the
 * membership. Call inside a set() draft, after a line has been taken off.
 */
function dropRenewalWithoutMembershipLine(state) {
    if (!state.cart.lines.some((line) => line.membershipPlanId != null)) {
        state.cart.renewMembershipId = null;
    }
}

/**
 * Cart slice. Owns the in-progress sale's line items, customer attach,
 * discount, and the cart_id grouping all device-local events back to one
 * logical sale.
 *
 * Every product is a direct add: one tap puts the product on the sale at
 * its own price, and tapping it again bumps that line's quantity.
 */
export function createCartSlice(set, get, _store) {
    return {
        cartId: buildCartId(),
        lines: [],
        discount: { type: 'none', value: '' },
        // Remember the most recently removed line so the cashier can undo
        // a fat-finger remove via a toast button. Cleared when restored
        // or when the next remove overwrites it (single-level undo).
        lastRemovedLine: null,    // { line, index } | null

        orderNoteDraft: '',
        salesChannelCode: null,
        holdSaleId: null,
        holdId: null,
        holdSourceType: null,          // 'kiosk'|'web'|null — set when a kiosk pay-at-counter sale is recalled
        holdExternalReference: null,   // e.g. "ABCD1234" displayed instead of the raw sale id
        holdPaymentStatus: null,       // 'unpaid'|'paid'|null — drives the "Take payment" CTA
        // What a recalled kiosk order was placed as: the plan on its
        // membership line and its total. The server settles that order, not
        // this cart, so checkout holds the cart against them before any money
        // is taken. Null on every other cart.
        holdOrderPlanId: null,
        holdOrderTotal: null,
        // What a recalled bill had taken off, which recalling does not put
        // back (see heldSaleFromDetail). Shown above Pay until the sale is
        // finished, cleared or dismissed, so a toast that is replaced before
        // the cashier reads it is not the only warning.
        heldDiscountNotice: null,
        customerId: null,
        customerSummary: null,
        // The membership this sale renews, when the till was opened from
        // "renew on the till" on the memberships page. Rides every checkout
        // payload: without it the server rings the membership line up as a
        // brand new membership, so the member pays, gets a SECOND membership
        // row, and the expired one they came in about stays expired.
        renewMembershipId: null,
        // Bulk-add buffer — when the cashier types a digit anywhere
        // outside an input, it gets appended here. The next product
        // add uses this as the quantity instead of 1. Clears after
        // the next add or after a few seconds of inactivity.
        pendingQuantity: 0,
        // Void-with-reason — when set to a line id, the picker chip
        // strip renders inline under that line. Cleared on confirm,
        // cancel, or any cart mutation that invalidates the line.
        voidPickerLineId: null,
        error: null,
        lastAddedLineId: null,

        reset() {
            set((state) => {
                state.cart.cartId = buildCartId();
                state.cart.lines = [];
                state.cart.discount = { type: 'none', value: '' };
                state.cart.lastRemovedLine = null;
                state.cart.orderNoteDraft = '';
                state.cart.holdSaleId = null;
                state.cart.holdId = null;
                state.cart.holdSourceType = null;
                state.cart.holdExternalReference = null;
                state.cart.holdPaymentStatus = null;
                state.cart.holdOrderPlanId = null;
                state.cart.holdOrderTotal = null;
                state.cart.heldDiscountNotice = null;
                state.cart.customerId = null;
                state.cart.customerSummary = null;
                state.cart.renewMembershipId = null;
                state.cart.pendingQuantity = 0;
                state.cart.error = null;
                state.cart.lastAddedLineId = null;
            });
        },

        /**
         * Start the renewal the memberships page sent the cashier here for.
         *
         * Called once at boot from the deep link on /pos?renew_membership_id=
         * (see App\Services\Pos\PosTillDeepLink), which has already checked the
         * membership belongs to this gym and priced the line from its plan.
         *
         * Whatever was already in the cart is KEPT. A cashier who was halfway
         * through a sale when someone walked up to renew should not lose it,
         * and the renewal rings up perfectly well alongside a protein shake.
         * The member is attached either way, because the server refuses a sale
         * whose customer is not the membership's owner.
         *
         * Idempotent: a second call for the same membership — a re-render, the
         * back button — does nothing rather than adding the line twice.
         *
         * @param {{membership_id: number, customer: Object, line: Object}} renewal
         */
        startRenewal(renewal) {
            const membershipId = Number(renewal?.membership_id) || 0;
            const line = renewal?.line;
            if (membershipId <= 0 || !line) return;
            if (Number(get().cart.renewMembershipId) === membershipId) return;

            set((state) => {
                state.cart.renewMembershipId = membershipId;
                const localLineId = buildLocalLineId();
                state.cart.lines.push(makeCartLine({
                    localLineId,
                    // No product behind it, so no member pricing either: a
                    // renewal is priced from the plan, which the server
                    // re-reads and re-prices before it takes the money.
                    membershipPlanId: Number(line.membership_plan_id) || null,
                    productName: String(line.name || 'Membership renewal'),
                    unitPrice: Number(line.unit_price) || 0,
                    quantity: Math.max(1, Number(line.quantity) || 1),
                    addedAt: Date.now(),
                }));
                state.cart.lastAddedLineId = localLineId;
                state.cart.error = null;
            });

            if (renewal.customer) {
                get().cart.setCustomer(renewal.customer);
            }

            enqueueEvent(get, 'cart.renewal_started', {
                cart_id: get().cart.cartId,
                membership_id: membershipId,
                membership_plan_id: Number(line.membership_plan_id) || null,
            });
        },

        /**
         * Append a digit to the bulk-add buffer. Called by the global
         * keyboard listener in useShortcuts when the cashier presses
         * 0-9 outside any input. Capped at 999 — nobody rings up 1000+
         * of a single SKU and this guards against an accidental hold-
         * the-key spam.
         *
         * @param {string|number} digit
         */
        appendPendingQuantityDigit(digit) {
            const ch = String(digit);
            if (!/^[0-9]$/.test(ch)) return;
            set((s) => {
                const next = String(s.cart.pendingQuantity || '') + ch;
                const num = Math.min(999, parseInt(next, 10) || 0);
                s.cart.pendingQuantity = num;
            });
        },

        clearPendingQuantity() {
            set((s) => { s.cart.pendingQuantity = 0; });
        },

        /**
         * After a fresh add, if the cashier had pre-typed a quantity
         * the new line should reflect it. Bumps the line by
         * (pendingQty - 1) so the total ends up at pendingQty (the
         * caller already added 1). Clears the buffer + toasts so the
         * cashier sees the bulk-add confirmation.
         *
         * @param {string|number} localLineId
         */
        applyPendingQuantityToLine(localLineId) {
            const pending = Number(get().cart.pendingQuantity || 0);
            if (pending <= 1) {
                if (pending === 1) set((s) => { s.cart.pendingQuantity = 0; });
                return;
            }
            const line = (get().cart.lines || []).find((l) => l.localLineId === localLineId);
            if (!line) return;
            const extra = pending - 1;
            set((s) => {
                const l = s.cart.lines.find((x) => x.localLineId === localLineId);
                if (l) l.quantity = (Number(l.quantity) || 0) + extra;
                s.cart.pendingQuantity = 0;
            });
            try {
                get().ui?.toast?.('success', `Added ${pending}× ${line.productName}`, 2200);
            } catch (_e) { /* noop */ }
        },

        addProduct(product) {
            if (!product || product.id == null) return;
            const productId = product.id;

            set((state) => {
                // A second tap on the same product bumps that line, unless
                // the cashier has already discounted it — merging into a
                // discounted line would re-price the extra unit silently.
                const existing = state.cart.lines.find((line) => (
                    String(line.productId) === String(productId) && !line.lineDiscount
                ));
                if (existing) {
                    existing.quantity += 1;
                    state.cart.lastAddedLineId = existing.localLineId;
                } else {
                    const localLineId = buildLocalLineId();
                    state.cart.lines.push(makeCartLine({
                        localLineId,
                        productId,
                        catalogItemId: product.catalog_item_id ?? null,
                        catalogVariantId: product.catalog_variant_id ?? null,
                        productName: product.name,
                        sku: product.sku,
                        unitPrice: product.unit_price,
                        taxRatePercent: product.tax_rate_percent,
                        priceIncludesTax: product.price_includes_tax,
                        ...memberFieldsFromProduct(product),
                        quantity: 1,
                        requiresSerial: !!(product.requires_serial || product.requires_serial_number),
                        addedAt: Date.now(),
                    }));
                    state.cart.lastAddedLineId = localLineId;
                }
                state.cart.error = null;
            });
            const line = get().cart.lines.find((l) => l.localLineId === get().cart.lastAddedLineId);
            if (line) {
                // Apply any pre-typed bulk quantity before emitting the
                // sync event so the event payload carries the final qty.
                get().cart.applyPendingQuantityToLine(line.localLineId);
                const finalLine = get().cart.lines.find((l) => l.localLineId === line.localLineId) || line;
                enqueueEvent(get, 'cart.line_added', {
                    cart_id: get().cart.cartId,
                    line_id: finalLine.localLineId,
                    product_id: finalLine.productId,
                    catalog_item_id: finalLine.catalogItemId,
                    catalog_variant_id: finalLine.catalogVariantId,
                    product_name: finalLine.productName,
                    sku: finalLine.sku,
                    quantity: finalLine.quantity,
                    unit_price: finalLine.unitPrice,
                    tax_rate_percent: finalLine.taxRatePercent,
                    price_includes_tax: finalLine.priceIncludesTax,
                });
            }
        },

        /**
         * Put a membership plan on the sale, from its tile in the grid.
         *
         * One plan per sale, one of it: the server books the member on to a
         * single plan, and a brand new membership is one period however many
         * the line says, so a second tap must not double what they pay.
         *
         * @param {Object} plan  a catalog.membershipPlans row
         */
        addMembershipPlan(plan) {
            const planId = Number(plan?.id) || 0;
            if (planId <= 0) return;

            const already = (get().cart.lines || []).find((line) => line.membershipPlanId != null);
            if (already) {
                const message = Number(already.membershipPlanId) === planId
                    ? `${plan.name} is already on this sale.`
                    : `This sale already has a membership on it. Remove ${already.productName} to sell ${plan.name}.`;
                try { get().ui?.toast?.('warning', message, 4500); } catch (_e) { /* noop */ }
                return;
            }

            const localLineId = buildLocalLineId();
            set((state) => {
                state.cart.lines.push(makeCartLine({
                    localLineId,
                    // No product behind it, so no tax and no member pricing:
                    // the plan's own price is the whole line.
                    membershipPlanId: planId,
                    productName: String(plan.name || 'Membership'),
                    unitPrice: Number(plan.unit_price) || 0,
                    quantity: 1,
                    addedAt: Date.now(),
                }));
                state.cart.lastAddedLineId = localLineId;
                // A quantity typed ahead was meant for a product.
                state.cart.pendingQuantity = 0;
                state.cart.error = null;
            });

            enqueueEvent(get, 'cart.line_added', {
                cart_id: get().cart.cartId,
                line_id: localLineId,
                product_id: null,
                membership_plan_id: planId,
                product_name: String(plan.name || 'Membership'),
                quantity: 1,
                unit_price: Number(plan.unit_price) || 0,
                tax_rate_percent: 0,
                price_includes_tax: false,
            });
        },

        /**
         * Bring membership lines up to their plan's current price after a
         * fresh catalogue lands. An order the member placed at the kiosk or
         * on the website is left alone: its price was agreed with the member
         * when they placed it. A bill parked at this till is not: the server
         * rings its membership at the plan's price today, so the cart has to
         * show that price too.
         *
         * @param {Array<Object>} plans  catalog.membershipPlans
         */
        repriceMembershipLines(plans) {
            if (!Array.isArray(plans) || keepsAgreedPrices(get().cart)) return;
            const priceByPlanId = new Map(plans.map((plan) => [Number(plan.id), Number(plan.unit_price) || 0]));
            const changed = [];

            set((state) => {
                for (const line of state.cart.lines) {
                    if (line.membershipPlanId == null) continue;
                    const price = priceByPlanId.get(Number(line.membershipPlanId));
                    if (price == null || price === Number(line.unitPrice)) continue;
                    line.unitPrice = price;
                    changed.push(line.productName);
                }
            });

            if (changed.length > 0) {
                try {
                    get().ui?.toast?.('info', `The price of ${changed[0]} has changed. This sale now shows the new price.`, 6000);
                } catch (_e) { /* noop */ }
            }
        },

        /**
         * Bring product lines up to the product's current price and tax after
         * a fresh catalogue lands. The server rings a product line at the
         * product's own price and refuses the sale when the till's total is
         * different, and by then the card has been charged.
         *
         * An order the member placed at the kiosk or on the website is left
         * alone, as in repriceMembershipLines. So is a line whose product the
         * catalogue does not have (hidden from the tills, or past the
         * snapshot's row cap): there is no newer price to read.
         *
         * `keepMemberPricing` is for lines the server has just built, a
         * recalled bill or a past sale. Those carry what a member pays
         * straight off the product row, which the catalogue can be behind.
         *
         * @param {Object<string, Object>} productsById  catalog.productsById
         * @param {{keepMemberPricing?: boolean}} [options]
         */
        repriceProductLines(productsById, { keepMemberPricing = false } = {}) {
            if (!productsById || typeof productsById !== 'object' || keepsAgreedPrices(get().cart)) return;
            const totalBefore = selectCartTotals(get()).total;
            const changed = [];

            set((state) => {
                for (const line of state.cart.lines) {
                    if (line.productId == null) continue;
                    const product = productsById[String(line.productId)];
                    if (!product || product.unit_price == null || product.unit_price === '') continue;

                    const next = {
                        unitPrice: Number(product.unit_price) || 0,
                        taxRatePercent: Number(product.tax_rate_percent) || 0,
                        priceIncludesTax: !!product.price_includes_tax,
                        ...(keepMemberPricing ? {} : memberFieldsFromProduct(product)),
                    };
                    if (!Object.keys(next).some((key) => line[key] !== next[key])) continue;
                    Object.assign(line, next);
                    changed.push(line.productName);
                }
            });

            // Only worth saying when the money moved: a tax flag on a line
            // with no tax changes nothing the cashier can see.
            if (changed.length > 0 && selectCartTotals(get()).total !== totalBefore) {
                try {
                    get().ui?.toast?.('info', `The price of ${changed[0]} has changed. This sale now shows the new price.`, 6000);
                } catch (_e) { /* noop */ }
            }
        },

        applyLineDiscount(localLineId, type, value) {
            set((state) => {
                const line = state.cart.lines.find((l) => l.localLineId === localLineId);
                if (!line) return;
                if (!type || type === 'none' || !value) {
                    line.lineDiscount = null;
                } else {
                    line.lineDiscount = { type, value: Number(value) || 0 };
                }
            });
            const line = get().cart.lines.find((l) => l.localLineId === localLineId);
            enqueueEvent(get, line?.lineDiscount ? 'cart.line_discount_set' : 'cart.line_discount_cleared', {
                cart_id: get().cart.cartId,
                line_id: localLineId,
                type: line?.lineDiscount?.type ?? 'none',
                value: line?.lineDiscount?.value ?? null,
            });
        },

        adjustQuantity(localLineId, delta) {
            // A membership sold from the grid stays at one: a new membership
            // is a single period whatever the line says, so a second unit
            // would charge the member twice for it. A renewal sent here from
            // the memberships page, or an order recalled from the kiosk, keeps
            // its quantity — there it counts periods.
            if (delta > 0 && !get().cart.renewMembershipId && !get().cart.holdSaleId) {
                const target = (get().cart.lines || []).find((l) => l.localLineId === localLineId);
                if (target?.membershipPlanId != null) {
                    try { get().ui?.toast?.('warning', 'A membership is sold one at a time.', 3500); } catch (_e) { /* noop */ }
                    return;
                }
            }
            let updatedLine = null;
            let removed = false;
            set((state) => {
                const idx = state.cart.lines.findIndex((l) => l.localLineId === localLineId);
                if (idx === -1) return;
                const line = state.cart.lines[idx];
                line.quantity = Math.max(0, line.quantity + delta);
                if (line.quantity <= 0) {
                    state.cart.lines.splice(idx, 1);
                    dropRenewalWithoutMembershipLine(state);
                    removed = true;
                } else {
                    updatedLine = { ...line };
                }
            });
            if (removed) {
                enqueueEvent(get, 'cart.line_removed', {
                    cart_id: get().cart.cartId,
                    line_id: localLineId,
                });
            } else if (updatedLine) {
                enqueueEvent(get, 'cart.line_qty_changed', {
                    cart_id: get().cart.cartId,
                    line_id: localLineId,
                    quantity: updatedLine.quantity,
                });
            }
        },

        /**
         * Remove a line from the cart. Two modes:
         *
         *   • Quick remove — caller passes `reason: null` and the line
         *     is fresh (added <10s ago). Treated as a fat-finger fix,
         *     no audit trail entry, just remove and offer undo.
         *
         *   • Voided with reason — caller passes a reason string
         *     ('wrong_item' / 'customer_changed' / 'burnt_spilt' /
         *     'comp' / 'no_reason'). The reason rides along on the
         *     cart.line_removed event so the server audit log can
         *     surface "Who voided what, why" in shift reports.
         *
         * If `reason` is undefined AND the line is established (>10s
         * old), the picker opens instead of removing — the cashier
         * must explicitly choose a reason or "Just remove" before the
         * line goes.
         */
        removeLine(localLineId, reason = undefined) {
            const line = (get().cart.lines || []).find((l) => l.localLineId === localLineId);
            if (!line) return;

            // Established lines need a reason or an explicit "just
            // remove". Fresh adds (<10s) skip the picker entirely
            // because they're almost always corrections.
            const addedAt = Number(line.addedAt || 0);
            const isFresh = addedAt > 0 && (Date.now() - addedAt) < 10_000;
            if (reason === undefined && !isFresh) {
                get().cart.openVoidPicker(localLineId);
                return;
            }

            // Snapshot the line + its index so the cashier can undo a
            // fat-finger remove via the toast. Touchscreen registers
            // generate plenty of accidental taps on the small "remove"
            // chip, and without undo the cashier has to find the
            // product and ring it up again.
            let snapshot = null;
            set((state) => {
                const idx = state.cart.lines.findIndex((l) => l.localLineId === localLineId);
                if (idx === -1) return;
                snapshot = {
                    line: { ...state.cart.lines[idx] },
                    index: idx,
                    voidReason: reason ?? null,
                    // Undo puts the renewal back with its line.
                    renewMembershipId: state.cart.renewMembershipId,
                };
                state.cart.lines.splice(idx, 1);
                dropRenewalWithoutMembershipLine(state);
                state.cart.lastRemovedLine = snapshot;
                state.cart.voidPickerLineId = null;
            });
            enqueueEvent(get, 'cart.line_removed', {
                cart_id: get().cart.cartId,
                line_id: localLineId,
                void_reason: reason ?? null,
            });
            // Offer a 6s undo. The toast slot is shared with everything
            // else, so back-to-back removes always show the latest.
            if (snapshot) {
                const name = snapshot.line.productName || 'item';
                const reasonLabel = VOID_REASON_LABELS[reason] || null;
                const msg = reasonLabel
                    ? `Voided ${name} — ${reasonLabel}.`
                    : `Removed ${name}.`;
                try {
                    get().ui?.toast?.(
                        'info',
                        msg,
                        6000,
                        { label: 'Undo', onAction: () => get().cart.undoLastRemove() },
                    );
                } catch (_e) { /* noop */ }
            }
        },

        openVoidPicker(localLineId) {
            set((s) => { s.cart.voidPickerLineId = localLineId; });
        },
        closeVoidPicker() {
            set((s) => { s.cart.voidPickerLineId = null; });
        },

        /**
         * Restore the most recently removed line at its original index.
         * Re-emits a `cart.line_added` event so the offline outbox sees
         * the line come back as a fresh add (the original `line_removed`
         * event has already gone out — racing to retract it would be
         * brittle, easier to model as remove+add).
         */
        undoLastRemove() {
            const snap = get().cart.lastRemovedLine;
            if (!snap || !snap.line) return false;
            set((state) => {
                const lines = state.cart.lines;
                const safeIdx = Math.max(0, Math.min(snap.index ?? lines.length, lines.length));
                lines.splice(safeIdx, 0, snap.line);
                if (snap.line.membershipPlanId != null && snap.renewMembershipId && !state.cart.renewMembershipId) {
                    state.cart.renewMembershipId = snap.renewMembershipId;
                }
                state.cart.lastRemovedLine = null;
                state.cart.lastAddedLineId = snap.line.localLineId;
            });
            // Mirror the cart.addProduct event payload shape so downstream
            // consumers (audit log, sync replay) treat the restoration as
            // a normal line add. Includes the original line_id so cart
            // identity is preserved.
            enqueueEvent(get, 'cart.line_added', {
                cart_id: get().cart.cartId,
                line_id: snap.line.localLineId,
                product_id: snap.line.productId,
                catalog_item_id: snap.line.catalogItemId,
                catalog_variant_id: snap.line.catalogVariantId,
                quantity: snap.line.quantity,
                unit_price: snap.line.unitPrice,
                undo_of_remove: true,
            });
            try {
                get().ui?.toast?.('success', `Restored ${snap.line.productName || 'item'}.`, 2500);
            } catch (_e) { /* noop */ }
            return true;
        },

        clearCart() {
            set((state) => {
                // An order the member placed at the kiosk or on the website
                // is let go of, and stays in the Order Hub to be recalled
                // again. Left on the cart, the next customer's sale went up
                // as that order's payment: the card was charged for a drink
                // and the server refused it, because the order is for a
                // membership. The member came with the order and goes with
                // it. A bill parked at this till stays open on the cart.
                if (keepsAgreedPrices(state.cart)) {
                    state.cart.holdSaleId = null;
                    state.cart.holdId = null;
                    state.cart.holdSourceType = null;
                    state.cart.holdExternalReference = null;
                    state.cart.holdPaymentStatus = null;
                    state.cart.holdOrderPlanId = null;
                    state.cart.holdOrderTotal = null;
                    state.cart.customerId = null;
                    state.cart.customerSummary = null;
                }
                state.cart.lines = [];
                state.cart.discount = { type: 'none', value: '' };
                state.cart.lastRemovedLine = null;
                state.cart.heldDiscountNotice = null;
                state.cart.renewMembershipId = null;
                state.cart.error = null;
            });
            enqueueEvent(get, 'cart.cleared', { cart_id: get().cart.cartId });
        },

        /**
         * Re-order — clone the items from a completed sale into a fresh
         * cart. Common pattern: "the customer wants the same as last
         * time."
         *
         * NOTE: payments / discounts / customer are NOT cloned — this
         * starts a brand-new cart with the items only, so the cashier
         * has to attach customer + take payment afresh.
         */
        cloneFromSale(sale) {
            if (!sale || !Array.isArray(sale.items) || sale.items.length === 0) {
                get().ui?.toast?.('warning', 'Nothing to re-order — that sale has no items.');
                return false;
            }
            // Refuse to clobber an active in-progress cart without confirmation.
            if ((get().cart.lines || []).length > 0) {
                const ok = typeof window !== 'undefined'
                    ? window.confirm('Replace the current cart with the items from this sale?')
                    : true;
                if (!ok) return false;
            }
            // Same reason as replaceFromReorder: the past sale carries the
            // money it was rung at, the catalogue carries what a member pays.
            // Without this the re-ordered basket quotes the walk-in price and
            // the server rings the member price.
            const catalogue = get().catalog?.productsById || {};
            set((state) => {
                state.cart.lines = [];
                state.cart.discount = { type: 'none', value: '' };
                state.cart.error = null;
                for (const item of sale.items) {
                    state.cart.lines.push(makeCartLine({
                        productId: Number(item.product_id || 0) || null,
                        // Without the plan the server rings a re-ordered
                        // membership as a custom amount: the member pays the
                        // plan's price and gets no membership time for it.
                        membershipPlanId: Number(item.membership_plan_id || 0) || null,
                        catalogItemId: Number(item.catalog_item_id || 0) || null,
                        catalogVariantId: Number(item.catalog_variant_id || 0) || null,
                        productName: item.product_name,
                        sku: item.sku,
                        unitPrice: item.unit_price,
                        taxRatePercent: item.tax_rate_percent,
                        priceIncludesTax: item.price_includes_tax,
                        ...memberFieldsForServerLine(item, catalogue),
                        quantity: item.quantity,
                    }));
                }
            });
            get().ui?.toast?.('success', `Re-ordered ${sale.items.length} items.`);
            // The past sale carries the prices it was sold at. The server
            // rings a membership at the plan's price today and a product at
            // the product's, so show those.
            const catalog = get().catalog;
            if (catalog?.ready && !catalog.hydratedFromCache) {
                get().cart.repriceMembershipLines(catalog.membershipPlans);
                get().cart.repriceProductLines(catalog.productsById, { keepMemberPricing: true });
            }
            return true;
        },

        setLineSerial(localLineId, serialText) {
            set((state) => {
                const line = state.cart.lines.find((l) => l.localLineId === localLineId);
                if (!line) return;
                line.serialNumbersText = String(serialText ?? '');
                // Split on commas / whitespace / line breaks — matches the
                // Livewire serial-input parsing rule.
                line.serialNumbers = String(serialText ?? '')
                    .split(/[\n,;\s]+/)
                    .map((s) => s.trim())
                    .filter(Boolean);
            });
        },

        setLineNote(localLineId, note) {
            set((state) => {
                const line = state.cart.lines.find((l) => l.localLineId === localLineId);
                if (line) line.note = String(note ?? '');
            });
            enqueueEvent(get, 'cart.line_note_set', {
                cart_id: get().cart.cartId,
                line_id: localLineId,
                note: String(note ?? ''),
            });
        },

        setOrderNote(note) {
            set((state) => {
                state.cart.orderNoteDraft = String(note ?? '');
            });
        },

        setOrderDiscount(type, value) {
            set((state) => {
                if (type === 'none' || !type) {
                    state.cart.discount = { type: 'none', value: '' };
                } else {
                    state.cart.discount = { type, value };
                }
            });
            enqueueEvent(get, 'cart.order_discount_set', {
                cart_id: get().cart.cartId,
                type,
                value,
            });
        },

        setCustomer(customer) {
            set((state) => {
                state.cart.customerId = customer?.id ?? null;
                state.cart.customerSummary = customer
                    ? {
                        id: customer.id,
                        name: customer.name,
                        phone: customer.phone,
                        email: customer.email,
                        order_count: customer.order_count ?? null,
                        total_spent: customer.total_spent ?? null,
                        last_order_at: customer.last_order_at ?? null,
                        // Attaching a member re-prices the cart: the totals
                        // selector reads this to charge what the server will.
                        member_pricing: normaliseMemberPricing(customer.member_pricing),
                    }
                    : null;
            });
            if (customer?.id) {
                enqueueEvent(get, 'cart.customer_attached', {
                    cart_id: get().cart.cartId,
                    customer_id: customer.id,
                });
            } else {
                enqueueEvent(get, 'cart.customer_detached', {
                    cart_id: get().cart.cartId,
                });
            }
        },

        /**
         * Drop the current cart and rebuild it from a past sale's reorder
         * payload. Called by `customer.reorderFromSale()` after fetching
         * /pos/register/{r}/sales/{id}/reorder.
         *
         * Behaviour:
         *  - Resets cartId so events from the new cart don't tangle with
         *    the just-abandoned one.
         *  - Pushes each item as a separate line — preserves quantity, unit
         *    price and the catalog ids the server needs.
         *  - Keeps the currently-attached customer. The reorder payload
         *    carries the customer_id but `setCustomer` requires a richer
         *    object; the cashier reorders from a customer card so attach
         *    state is already correct.
         */
        replaceFromReorder(reorder) {
            if (!reorder || !Array.isArray(reorder.items)) return;
            // Member pricing lives on the catalogue row, not on the reorder
            // payload, so it is read back from the catalogue here — otherwise
            // a reordered basket quotes the walk-in price on a member's sale.
            const catalogue = get().catalog?.productsById || {};
            set((state) => {
                state.cart.cartId = buildCartId();
                state.cart.lines = [];
                state.cart.discount = { type: 'none', value: '' };
                state.cart.error = null;
                state.cart.lastAddedLineId = null;
                state.cart.holdSaleId = null;
                state.cart.holdId = null;

                reorder.items.forEach((item) => {
                    if (!item || item.product_id == null) return;
                    const localLineId = buildLocalLineId();
                    state.cart.lines.push(makeCartLine({
                        localLineId,
                        productId: Number(item.product_id),
                        catalogItemId: item.catalog_item_id ?? null,
                        catalogVariantId: item.catalog_variant_id ?? null,
                        productName: item.product_name,
                        sku: item.sku,
                        unitPrice: item.unit_price,
                        taxRatePercent: item.tax_rate_percent,
                        priceIncludesTax: item.price_includes_tax,
                        ...memberFieldsForServerLine(item, catalogue),
                        quantity: item.quantity,
                    }));
                    state.cart.lastAddedLineId = localLineId;
                });
            });

            // One bulk event so the server's sync mirror sees this as a
            // single intent rather than N independent line-add events.
            // The catalog-aware line replay on the server will rehydrate
            // taxes, discounts, etc.
            enqueueEvent(get, 'cart.reordered_from_sale', {
                cart_id: get().cart.cartId,
                source_sale_id: reorder.source_sale_id ?? null,
                item_count: get().cart.lines.length,
            });
        },

        /** The cashier has read the note about a recalled bill's discounts. */
        dismissHeldDiscountNotice() {
            set((state) => {
                state.cart.heldDiscountNotice = null;
            });
        },

        hydrateFromPersisted(snap) {
            if (!snap || typeof snap !== 'object') return;
            // Same reason as every other builder: the blob carries the money
            // the line was added at, the catalogue carries what a member pays
            // today.
            const catalogue = get().catalog?.productsById || {};
            set((state) => {
                if (snap.cartId) state.cart.cartId = snap.cartId;
                if (Array.isArray(snap.lines)) {
                    state.cart.lines = snap.lines
                        .map((line) => restoreLine(line, catalogue))
                        .filter(Boolean);
                }
                if (snap.discount) state.cart.discount = snap.discount;
                if ('orderNoteDraft' in snap) state.cart.orderNoteDraft = snap.orderNoteDraft ?? '';
                if ('salesChannelCode' in snap) state.cart.salesChannelCode = snap.salesChannelCode ?? null;
                if ('holdSaleId' in snap) state.cart.holdSaleId = snap.holdSaleId ?? null;
                if ('holdId' in snap) state.cart.holdId = snap.holdId ?? null;
                if ('holdSourceType' in snap) state.cart.holdSourceType = snap.holdSourceType ?? null;
                if ('holdExternalReference' in snap) state.cart.holdExternalReference = snap.holdExternalReference ?? null;
                if ('holdPaymentStatus' in snap) state.cart.holdPaymentStatus = snap.holdPaymentStatus ?? null;
                // A blob saved before these existed restores with neither, and
                // checkout then has nothing to hold the cart against.
                if ('holdOrderPlanId' in snap) state.cart.holdOrderPlanId = snap.holdOrderPlanId ?? null;
                if ('holdOrderTotal' in snap) state.cart.holdOrderTotal = snap.holdOrderTotal ?? null;
                if ('heldDiscountNotice' in snap) {
                    state.cart.heldDiscountNotice = typeof snap.heldDiscountNotice === 'string' && snap.heldDiscountNotice !== ''
                        ? snap.heldDiscountNotice
                        : null;
                }
                if ('customerId' in snap) state.cart.customerId = snap.customerId ?? null;
                if ('customerSummary' in snap) state.cart.customerSummary = snap.customerSummary ?? null;
                // A renewal parked across a reload is still a renewal. A blob
                // written before this field existed has no key here, which
                // restores as "not a renewal" — the right answer, because no
                // cart written by that build could have been one.
                if ('renewMembershipId' in snap) state.cart.renewMembershipId = snap.renewMembershipId ?? null;
                state.cart.error = null;
            });
            // The fresh snapshot can land before this restore does, in which
            // case its own re-price found an empty cart. Yesterday's cached
            // catalogue is not worth re-pricing from; the fresh one will do it.
            const catalog = get().catalog;
            if (catalog?.ready && !catalog.hydratedFromCache) {
                get().cart.repriceMembershipLines(catalog.membershipPlans);
                get().cart.repriceProductLines(catalog.productsById);
            }
        },

        loadHeldSale(sale) {
            if (!sale || !Array.isArray(sale.items)) return;
            // Same reason as replaceFromReorder: the held bill carries the
            // money it was rung at, the catalogue carries what a member pays.
            const catalogue = get().catalog?.productsById || {};
            set((state) => {
                state.cart.cartId = buildCartId();
                state.cart.holdSaleId = sale.sale_id ?? sale.id ?? null;
                state.cart.holdId = sale.hold_id ?? null;
                state.cart.holdSourceType = sale.source_type ?? null;
                state.cart.holdExternalReference = sale.external_order_reference ?? null;
                state.cart.holdPaymentStatus = sale.payment_status ?? null;
                // Always set, so a kiosk order's plan and total never stay on
                // the cart under the next bill recalled.
                const placedAtKiosk = sale.source_type === 'kiosk';
                const orderPlanId = sale.items.find((item) => item?.membership_plan_id != null)?.membership_plan_id;
                state.cart.holdOrderPlanId = placedAtKiosk && orderPlanId != null ? Number(orderPlanId) : null;
                state.cart.holdOrderTotal = placedAtKiosk && sale.total != null && Number.isFinite(Number(sale.total))
                    ? Number(sale.total)
                    : null;
                state.cart.heldDiscountNotice = typeof sale.held_discount_notice === 'string' && sale.held_discount_notice !== ''
                    ? sale.held_discount_notice
                    : null;
                // The renewal this bill was parked as, or none. Always set:
                // a renewal left over from the cart this bill replaces would
                // otherwise be sent with the recalled bill's payment.
                state.cart.renewMembershipId = Number(sale.renew_membership_id) > 0
                    ? Number(sale.renew_membership_id)
                    : null;
                // The member who placed it. The held list already carries
                // `customer: {id, name, phone}` — ignoring it here left the
                // recalled cart with a null customerId, which checkout then
                // posted and which wiped the member off the sale as it was
                // marked paid (see PosSaleService::checkout). The server now
                // keeps its own value when this is null, but restoring it is
                // still what puts the customer back in front of the cashier.
                state.cart.customerId = sale.customer?.id ?? null;
                // Their member pricing comes back with them: without it the
                // recalled bill quotes the walk-in price and the server rings
                // the member price.
                state.cart.customerSummary = sale.customer
                    ? {
                        id: sale.customer.id,
                        name: sale.customer.name ?? '',
                        phone: sale.customer.phone ?? null,
                        email: sale.customer.email ?? null,
                        order_count: null,
                        total_spent: null,
                        last_order_at: null,
                        member_pricing: normaliseMemberPricing(sale.customer.member_pricing),
                    }
                    : null;
                state.cart.discount = {
                    type: (sale.cart_discount_type && sale.cart_discount_type !== 'none')
                        ? sale.cart_discount_type
                        : 'none',
                    value: sale.cart_discount_value ?? '',
                };
                state.cart.orderNoteDraft = String(sale.note ?? '');
                state.cart.lines = sale.items.map((item) => makeCartLine({
                    productId: item.product_id,
                    membershipPlanId: item.membership_plan_id ?? null,
                    catalogItemId: item.catalog_item_id ?? null,
                    catalogVariantId: item.catalog_variant_id ?? null,
                    productName: item.name ?? item.product_name,
                    sku: item.sku,
                    unitPrice: item.unit_price,
                    taxRatePercent: item.tax_rate_percent,
                    priceIncludesTax: item.price_includes_tax,
                    ...memberFieldsForServerLine(item, catalogue),
                    quantity: item.quantity,
                }));
                state.cart.error = null;
            });
            // A membership or a product parked at this till comes back at the
            // price it was parked at. If that price has moved since, the
            // server will ring the new one, so show it before any money is
            // taken.
            const catalog = get().catalog;
            if (catalog?.ready && !catalog.hydratedFromCache) {
                get().cart.repriceMembershipLines(catalog.membershipPlans);
                get().cart.repriceProductLines(catalog.productsById, { keepMemberPricing: true });
            }
            enqueueEvent(get, 'order.recalled', { sale_id: get().cart.holdSaleId });
        },
    };
}

/**
 * Pure totals selector. The same arithmetic as PosCartPricingService, in whole
 * pence, so the running total the cashier watches is the figure the server
 * rings up.
 */
// Stable empty sentinel so selectCartTotals' taxByRate doesn't churn
// the reference (and therefore the shallow-equality of the whole
// totals object) on every call when no lines are taxed. Without this
// `useShallow(selectCartTotals)` re-paints every subscriber on every
// store update — a real perf and #185-loop hazard for downstream
// components whose useEffects re-fire on `totals` reference changes.
const EMPTY_TAX_BY_RATE = Object.freeze({});

// Output cache for selectCartTotals — returns the SAME object
// reference when called twice in a row with the same computed
// values. Without this, every store update (cart adds, customer
// attach, even unrelated slice changes) makes
// `useShallow(selectCartTotals)` see a fresh object and re-paint
// every subscriber: CartActions, StripeTerminalPanel,
// StripeWebCheckoutPanel, etc. Some of those have useEffects keyed
// on `totals` reference — that path is the React #185 hazard the
// previous "stable empty sentinel" fix only partially closed.
//
// We compare every value (and shallow-compare the taxByRate map) on
// each call; only allocate a fresh object on a real change. The
// cache is module-scoped and SHARED across all callers because
// selectCartTotals is itself a pure function of state.cart.
let _cachedTotals = null;
function shallowEqualTaxByRate(a, b) {
    if (a === b) return true;
    const aKeys = Object.keys(a);
    const bKeys = Object.keys(b);
    if (aKeys.length !== bKeys.length) return false;
    for (const k of aKeys) {
        if (a[k] !== b[k]) return false;
    }
    return true;
}

// Maps each product id → total quantity of it currently in the cart,
// so a product tile can show a "×N in cart" badge. Cached on the lines
// ARRAY REFERENCE: rebuilt only when the cart actually changes, then
// every tile's per-render lookup is a cache hit + an O(1) map read.
// Consumers should read `selectCartQtyByProductId(s)[id] || 0` so they
// subscribe to a primitive (a number) and only re-render when THEIR
// product's quantity changes — not on every unrelated cart mutation.
const EMPTY_QTY_MAP = Object.freeze({});
let _qtyCacheLines = null;
let _qtyCacheMap = EMPTY_QTY_MAP;
export function selectCartQtyByProductId(state) {
    const lines = state.cart.lines;
    if (lines === _qtyCacheLines) return _qtyCacheMap;
    if (!Array.isArray(lines) || lines.length === 0) {
        _qtyCacheLines = lines;
        _qtyCacheMap = EMPTY_QTY_MAP;
        return _qtyCacheMap;
    }
    const map = {};
    for (const l of lines) {
        const pid = l && l.productId;
        if (pid == null) continue;
        map[pid] = (map[pid] || 0) + (Number(l.quantity) || 0);
    }
    _qtyCacheLines = lines;
    _qtyCacheMap = map;
    return map;
}

export function selectCartTotals(state) {
    const lines = state.cart.lines;
    // What the attached member pays. Read once per call so every line is
    // priced against the same membership.
    const memberPricing = memberPricingFrom(state.cart.customerSummary);
    // Per-rate VAT accumulator so the cart can show an HMRC-style
    // breakdown ("VAT (20%) £4.20 · VAT (5%) £0.30") below the
    // single tax row. Keyed by rate as a string so 20 / "20" / 20.0
    // all collapse to the same bucket. Held in pence while it adds up
    // and only turned into pounds at the end; left as the frozen
    // sentinel when no line is taxed, which most 0%-VAT tenants are.
    let taxByRateMinor = null;

    // PASS 1 — each line in its own money, in whole pence.
    //
    // A tax-inclusive product's native money is its SHELF price: three £34.99
    // tubs are £104.97 and the VAT gets dug out of that. A tax-exclusive
    // product's native money is its net price and the tax goes on top. Both
    // are integers multiplied by an integer quantity, so a quantity can never
    // multiply a rounding error — which is exactly how 3 × £34.99 used to
    // ring up as £104.98.
    //
    // A member price and a line discount both come off the native amount
    // here; the cart discount is shared out in pass 2. Tax is derived only
    // once all of them are off.
    let nativeAfterLineTotal = 0;
    let lineDiscountTotal = 0;
    const perLine = lines.map((line) => {
        const money = lineMoneyMinor(line, memberPricing);
        nativeAfterLineTotal += money.afterLineMinor;
        lineDiscountTotal += money.lineDiscountMinor;

        return {
            afterLine: money.afterLineMinor,
            taxRate: money.taxRate,
            includesTax: money.includesTax,
        };
    });

    // The whole-cart discount comes off the same money the line discounts did.
    let cartDiscount = 0;
    if (nativeAfterLineTotal > 0) {
        if (state.cart.discount?.type === 'percent') {
            const pct = Math.max(0, Math.min(100, Number(state.cart.discount.value) || 0));
            cartDiscount = percentOfMinor(nativeAfterLineTotal, pct);
        } else if (state.cart.discount?.type === 'amount') {
            cartDiscount = toMinor(Math.max(0, Number(state.cart.discount.value) || 0));
        }
    }
    cartDiscount = Math.max(0, Math.min(cartDiscount, nativeAfterLineTotal));

    // PASS 2 — share the cart discount out across what is left of each line,
    // then work out the tax. allocateCartDiscountMinor counts only the pence a
    // line actually takes and hands anything a line cannot absorb to the ones
    // that can, so the shares add up to the discount exactly: a £3.33 discount
    // on a £5.20 bill leaves £1.87, never £1.86.
    const shares = allocateCartDiscountMinor(perLine.map((row) => row.afterLine), cartDiscount);
    // What actually came off the bill. Identical to `cartDiscount` — it was
    // already capped at what the cart can absorb — and read back from the
    // shares so the row the cashier sees is the money that was really given
    // away rather than the figure they typed.
    let cartDiscountApplied = 0;

    let taxTotalMinor = 0;
    let totalMinor = 0;
    perLine.forEach((row, idx) => {
        const alloc = shares[idx] || 0;
        cartDiscountApplied += alloc;

        const native = Math.max(0, row.afterLine - alloc);
        const lineTax = row.includesTax
            ? taxFromGrossMinor(native, row.taxRate)
            : taxOnNetMinor(native, row.taxRate);
        const lineTotal = row.includesTax ? native : native + lineTax;

        taxTotalMinor += lineTax;
        totalMinor += lineTotal;

        if (lineTax > 0) {
            if (!taxByRateMinor) taxByRateMinor = {};
            const key = String(row.taxRate);
            taxByRateMinor[key] = (taxByRateMinor[key] || 0) + lineTax;
        }
    });

    // Carts with no taxed line never escape the frozen sentinel, keeping
    // useShallow(totals) referentially stable.
    let taxByRate = EMPTY_TAX_BY_RATE;
    if (taxByRateMinor) {
        taxByRate = {};
        for (const key of Object.keys(taxByRateMinor)) {
            taxByRate[key] = toMajor(taxByRateMinor[key]);
        }
    }

    // Pounds from here down. The cart totals are the sum of the per-line
    // figures — nothing is re-derived by multiplying or dividing a total.
    const taxTotal = toMajor(taxTotalMinor);
    const total = toMajor(totalMinor);
    const orderDiscount = toMajor(cartDiscountApplied);
    const lineDiscounts = toMajor(lineDiscountTotal);
    const discountTotal = toMajor(lineDiscountTotal + cartDiscountApplied);

    // THE ONE DEFINITION OF SUBTOTAL, shared with PosCartPricingService and
    // both receipts:
    //
    //     subtotal = total + every discount − every tax
    //
    // so the rows a person reads always close:
    //
    //     subtotal − discountTotal + taxTotal = total
    //
    // On an undiscounted sale that is exactly the net value of the goods.
    // Discounted, it is the net value with the discounts added back at the
    // money they were taken off — gross on a tax-inclusive line, net on a
    // tax-exclusive one — which is the only figure the identity holds for when
    // a cart mixes the two. It is a figure to reconcile with, not a base to
    // charge a percentage on: a percentage tip is taken on the total, which is
    // what the customer actually pays.
    //
    // `lineDiscounts` is published alongside so the cart panel, which shows
    // only the cart-level discount as its own row, can show the pre-cart-
    // discount figure (subtotal − lineDiscounts) and still tie out.
    const subtotal = toMajor(totalMinor - taxTotalMinor + lineDiscountTotal + cartDiscountApplied);

    // Return the cached object when every value matches — this is what
    // gives `useShallow(selectCartTotals)` true referential stability,
    // not just key-by-key equality.
    if (_cachedTotals
        && _cachedTotals.subtotal === subtotal
        && _cachedTotals.orderDiscount === orderDiscount
        && _cachedTotals.taxTotal === taxTotal
        && _cachedTotals.total === total
        && _cachedTotals.lineDiscounts === lineDiscounts
        && _cachedTotals.discountTotal === discountTotal
        && shallowEqualTaxByRate(_cachedTotals.taxByRate, taxByRate)) {
        return _cachedTotals;
    }
    _cachedTotals = { subtotal, orderDiscount, taxTotal, total, taxByRate, lineDiscounts, discountTotal };
    return _cachedTotals;
}
