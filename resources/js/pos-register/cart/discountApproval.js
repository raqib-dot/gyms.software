// @ts-check
import { lineMoneyMinor, memberPricingFrom } from '../store/slices/cart.slice.js';
import { toMajor, toMinor } from '../util/money.js';

// Manager-override thresholds — anything at or above these triggers
// the manager PIN gate before the discount applies. Tuned to catch
// "comp the whole sale" outliers without paging a manager for every
// fiver off. Two scales: cart-level (bigger basket → bigger absolute
// hit) and line-level (single item, smaller absolute hit).
export const CART_OVERRIDE_PERCENT_THRESHOLD = 25;
export const CART_OVERRIDE_AMOUNT_THRESHOLD = 50;
export const LINE_OVERRIDE_PERCENT_THRESHOLD = 50;
export const LINE_OVERRIDE_AMOUNT_THRESHOLD = 20;

/**
 * Returns true when the proposed discount needs a manager PIN. Returns
 * false for "none" or values below the threshold so the normal flow
 * runs without nagging the cashier.
 *
 * A cashier whose till permissions say they cannot give discounts
 * (permissions.can_discount false) needs a PIN for every discount. The
 * server refuses any discount from them that a manager did not approve,
 * and on a card sale that refusal comes after the reader has charged the
 * card.
 *
 * An amount is also measured as its share of `base`, the money it comes
 * off, against the percent threshold. Held against the fixed figure alone,
 * 9.99 off a 10.00 basket asked nobody while 25% off the same basket asked
 * for a PIN. Leave `base` out and only the fixed figure is checked.
 *
 * @param {string} type 'none' | 'percent' | 'amount'
 * @param {unknown} value
 * @param {'cart' | 'line'} scope
 * @param {boolean} [canDiscount]
 * @param {number} [base] cartDiscountBase() or lineDiscountBase()
 */
export function discountNeedsOverride(type, value, scope, canDiscount = true, base = undefined) {
    if (type === 'none') return false;
    const n = Number(value || 0);
    if (!Number.isFinite(n) || n <= 0) return false;
    if (canDiscount === false) return true;
    if (scope === 'cart') {
        if (type === 'percent') return n >= CART_OVERRIDE_PERCENT_THRESHOLD;
        if (type === 'amount') {
            return n >= CART_OVERRIDE_AMOUNT_THRESHOLD
                || amountShareAtLeast(n, base, CART_OVERRIDE_PERCENT_THRESHOLD);
        }
    }
    if (scope === 'line') {
        if (type === 'percent') return n >= LINE_OVERRIDE_PERCENT_THRESHOLD;
        if (type === 'amount') {
            return n >= LINE_OVERRIDE_AMOUNT_THRESHOLD
                || amountShareAtLeast(n, base, LINE_OVERRIDE_PERCENT_THRESHOLD);
        }
    }
    return false;
}

/**
 * Whether `amount` is at least `percent` of `base`. Compared in whole pence,
 * so 0.70 off 2.80 is exactly a quarter. A base of nothing counts: there is
 * nothing to measure against, and an amount set on an empty cart comes off
 * whatever is rung up next.
 */
function amountShareAtLeast(amount, base, percent) {
    if (base == null) return false;
    const baseMinor = toMinor(base);
    if (baseMinor <= 0) return true;
    return Math.min(toMinor(amount), baseMinor) * 100 >= percent * baseMinor;
}

/**
 * What a cart discount comes off: every line after its member price and its
 * own discount, the same money selectCartTotals takes it from.
 *
 * @param {{lines?: Array<Object>, customerSummary?: Object|null}} cart
 */
export function cartDiscountBase(cart) {
    const memberPricing = memberPricingFrom(cart?.customerSummary);
    let minor = 0;
    for (const line of cart?.lines || []) {
        minor += lineMoneyMinor(line, memberPricing).afterLineMinor;
    }
    return toMajor(minor);
}

/**
 * What a line discount comes off: the line at the member's price, without
 * the discount it carries now, which the new one replaces.
 *
 * @param {Object} line
 * @param {Object|null} customerSummary
 */
export function lineDiscountBase(line, customerSummary) {
    const money = lineMoneyMinor({ ...line, lineDiscount: null }, memberPricingFrom(customerSummary));
    return toMajor(money.afterLineMinor);
}
