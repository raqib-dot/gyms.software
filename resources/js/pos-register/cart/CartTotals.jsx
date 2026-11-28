// @ts-check
import React, { memo } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { selectCartTotals } from '../store/slices/cart.slice.js';
import { formatMoney, round2 } from '../util/money.js';
import AnimatedMoney from './AnimatedMoney.jsx';

/**
 * Re-renders only when the four totals or the discount type/value change.
 * Each field is pulled as a primitive (or a shallow-compared discount obj)
 * so a quantity adjustment on a line only re-renders this component once,
 * not three times in a row from the cascading store writes.
 */
function CartTotals() {
    // Pulling primitives means a tax-only change doesn't re-render the
    // subtotal/total cells. Each `useStore` call has a strict-equality
    // comparator built in, so unchanged primitives short-circuit.
    const subtotal = useStore((s) => selectCartTotals(s).subtotal);
    const lineDiscounts = useStore((s) => selectCartTotals(s).lineDiscounts);
    const orderDiscount = useStore((s) => selectCartTotals(s).orderDiscount);
    const taxTotal = useStore((s) => selectCartTotals(s).taxTotal);
    const total = useStore((s) => selectCartTotals(s).total);
    const taxByRate = useStore(useShallow((s) => selectCartTotals(s).taxByRate || {}));
    const discount = useStore(useShallow((s) => s.cart.discount));
    // Inclusive ("incl. prices, no tax line") mode: roll tax into the
    // subtotal and drop the Tax / VAT-breakdown rows entirely. The Total is
    // unchanged — tax is still inside it and still recorded on the sale.
    const showTax = useStore((s) => s.bootstrap?.config?.showTax !== false);

    const hasOrderDiscount = discount?.type && discount.type !== 'none';

    // Sort rate buckets descending so 20% sits above 5%/0% in the
    // breakdown — matches how UK receipts typically display them.
    // Only show breakdown when there are 2+ rates in play; one rate
    // is already obvious from the "Tax" line.
    const rateEntries = Object.entries(taxByRate || {})
        .map(([rate, amount]) => ({ rate: Number(rate), amount: Number(amount) }))
        .filter((r) => r.amount > 0)
        .sort((a, b) => b.rate - a.rate);
    const showBreakdown = showTax && rateEntries.length >= 2;

    // The Subtotal row is read against the Discount row below it, and that row
    // is the CART discount only — a line discount is already shown on its own
    // line. So the figure here is the shared subtotal with the line discounts
    // taken back off, which leaves the rows tying out as the cashier reads
    // them: subtotal − discount + tax = total. In inclusive mode the tax is
    // folded in and the tax rows drop; the Total is the same either way.
    const rowSubtotal = round2(subtotal - lineDiscounts);
    const displaySubtotal = showTax ? rowSubtotal : round2(rowSubtotal + taxTotal);
    const showSubtotalRow = showTax || hasOrderDiscount;

    return (
        <div className="pos-react-cart__totals">
            {showSubtotalRow && (
                <div className="pos-react-cart__totals-row">
                    <span>Subtotal</span>
                    <span>{formatMoney(displaySubtotal)}</span>
                </div>
            )}
            {hasOrderDiscount && (
                <div className="pos-react-cart__totals-row pos-react-cart__totals-row--discount">
                    <span>Discount {showTax && discount.type === 'percent' ? `(${discount.value}%)` : ''}</span>
                    <span>−{formatMoney(orderDiscount)}</span>
                </div>
            )}
            {showTax && (
                <div className="pos-react-cart__totals-row">
                    <span>{showBreakdown ? 'VAT total' : 'Tax'}</span>
                    <span>{formatMoney(taxTotal)}</span>
                </div>
            )}
            {showBreakdown && rateEntries.map((r) => (
                <div
                    key={r.rate}
                    className="pos-react-cart__totals-row pos-react-cart__totals-row--vat-breakdown"
                >
                    <span>VAT ({r.rate}%)</span>
                    <span>{formatMoney(r.amount)}</span>
                </div>
            ))}
            <div className="pos-react-cart__totals-row pos-react-cart__totals-row--total">
                <span>Total</span>
                <AnimatedMoney value={total} />
            </div>
        </div>
    );
}

export default memo(CartTotals);
