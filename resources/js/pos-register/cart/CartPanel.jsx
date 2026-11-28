// @ts-check
import React, { useEffect, useRef, useState } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { useWorkspaceLabel } from '../hooks/useWorkspaceLabel.js';
import { formatMoney } from '../util/money.js';
import CartLine from './CartLine.jsx';
import CartTotals from './CartTotals.jsx';
import CartActions from './CartActions.jsx';
import LastSaleBanner from './LastSaleBanner.jsx';
import CustomerCartChip from './CustomerCartChip.jsx';

export default function CartPanel() {
    const lines = useStore((s) => s.cart.lines);
    const cartError = useStore((s) => s.cart.error);
    const holdSaleId = useStore((s) => s.cart.holdSaleId);
    const holdSourceType = useStore((s) => s.cart.holdSourceType);
    const holdExternalReference = useStore((s) => s.cart.holdExternalReference);
    const holdPaymentStatus = useStore((s) => s.cart.holdPaymentStatus);
    const heldDiscountNotice = useStore((s) => s.cart.heldDiscountNotice);
    const dismissHeldDiscountNotice = useStore((s) => s.cart.dismissHeldDiscountNotice);
    const clearCart = useStore((s) => s.cart.clearCart);
    const resetCart = useStore((s) => s.cart.reset);
    const openOrderHub = useStore((s) => s.orderHub.openDrawer);

    // Customer + discount chips, re-homed into this header. They used to
    // live in the strip above the cart; the cart header is now the only
    // place a cashier can attach a customer or discount the whole sale.
    const customerSummary = useStore(useShallow((s) => s.cart.customerSummary));
    const discount = useStore(useShallow((s) => s.cart.discount));
    const openCustomer = useStore((s) => s.customer?.openModal);
    const clearCustomer = useStore((s) => s.customer?.clearSelection);
    const openModal = useStore((s) => s.ui.openModal);

    const customerName = customerSummary?.name ? String(customerSummary.name) : '';
    const hasDiscount = !!discount?.type && discount.type !== 'none';
    const discountLabel = !hasDiscount
        ? 'Discount'
        : discount.type === 'percent'
            ? `${Number(discount.value) || 0}% off`
            : `${formatMoney(discount.value)} off`;

    const isPayAtCounter = holdSaleId
        && (holdSourceType === 'kiosk' || holdSourceType === 'web')
        && (holdPaymentStatus === 'unpaid' || !holdPaymentStatus);

    // Cart noun for the header label. Defaults to "Order" but a gym can
    // set its own word (e.g. "Basket") in the workspace labels, so the
    // header reads "Current basket" instead of "Current order".
    const cartNoun = useWorkspaceLabel('pos_cart_header', 'Order');
    const headerLabel = !holdSaleId
        ? `Current ${cartNoun.toLowerCase()}`
        : isPayAtCounter
            ? `Customer order ${holdExternalReference || `#${holdSaleId}`}`
            : `Recalled #${holdSaleId}`;

    // Total units across all lines — a glanceable "how big is this
    // order" cue in the header. Distinct from line count (a line of
    // qty 3 counts as 3) because that's what the cashier reads out.
    const itemCount = lines.reduce((sum, l) => sum + (Number(l.quantity) || 0), 0);

    return (
        <section className={`pos-react-cart ${isPayAtCounter ? 'pos-react-cart--pay-at-counter' : ''}`} aria-label="Cart">
            <header className="pos-react-cart__header">
                <div className="pos-react-cart__header-title">
                    <h2>{headerLabel}</h2>
                    {itemCount > 0 && (
                        <span
                            className="pos-react-cart__item-count"
                            aria-label={`${itemCount} ${itemCount === 1 ? 'item' : 'items'} in order`}
                        >
                            {itemCount} {itemCount === 1 ? 'item' : 'items'}
                        </span>
                    )}
                    {isPayAtCounter ? (
                        <span className="pos-react-cart__source-pill">Customer kiosk — take payment</span>
                    ) : holdSaleId ? (
                        <span className="pos-react-cart__source-pill pos-react-cart__source-pill--recall">Recalled bill</span>
                    ) : null}
                </div>
                {/* Customer + discount chips. Same markup and classes as the
                    strip that used to sit above the cart, so the existing
                    styling still applies. */}
                <div className="pos-react-service-strip__group">
                    {customerName ? (
                        <button
                            type="button"
                            className="pos-react-service-strip__chip pos-react-service-strip__chip--customer"
                            onClick={() => openCustomer?.()}
                            title="Open this customer"
                        >
                            {customerName}
                            <span
                                className="pos-react-service-strip__chip-clear"
                                aria-label="Remove customer"
                                onClick={(e) => { e.stopPropagation(); clearCustomer?.(); }}
                            >
                                ✕
                            </span>
                        </button>
                    ) : (
                        <button
                            type="button"
                            className="pos-react-service-strip__chip"
                            onClick={() => openCustomer?.()}
                            title="Attach a customer to this sale"
                        >
                            + Customer
                        </button>
                    )}
                    <button
                        type="button"
                        className={`pos-react-service-strip__chip ${hasDiscount ? 'pos-react-service-strip__chip--discount' : ''}`}
                        onClick={() => openModal('cart-discount')}
                        title="Discount the whole sale"
                    >
                        {discountLabel}
                    </button>
                </div>
                <div className="pos-react-cart__header-actions">
                    {/* "Hub" button removed — it opened the same Order Hub as the
                        TopBar "Orders" pill. The pill is now the single entry. */}
                    {holdSaleId ? (
                        <button
                            type="button"
                            className="pos-react-cart__header-btn"
                            onClick={resetCart}
                            title="Start a new sale"
                        >
                            New sale
                        </button>
                    ) : null}
                    {lines.length > 0 && (
                        <button
                            type="button"
                            className="pos-react-cart__header-btn pos-react-cart__header-btn--danger"
                            onClick={clearCart}
                            title="Clear cart"
                        >
                            Clear
                        </button>
                    )}
                </div>
            </header>

            <LastSaleBanner />
            <CustomerCartChip />

            {cartError && (
                <div className="pos-react-cart__error" role="alert">
                    {cartError}
                </div>
            )}

            <CartLines lines={lines} />

            <CartTotals />
            {/* A recalled bill comes back without its discounts. The toast
                that says so can be replaced by the next one before the
                cashier reads it, so it also stays here, above Pay. */}
            {heldDiscountNotice ? (
                <div className="pos-react-cart__held-discounts" role="status">
                    <span className="pos-react-cart__held-discounts-text">{heldDiscountNotice}</span>
                    <button
                        type="button"
                        className="pos-react-cart__held-discounts-dismiss"
                        onClick={dismissHeldDiscountNotice}
                        aria-label="Hide this note"
                        title="Hide this note"
                    >
                        ×
                    </button>
                </div>
            ) : null}
            <CartActions onOpenRecall={openOrderHub} />
        </section>
    );
}

/**
 * The scrollable cart line list, wrapped with edge-aware "more items"
 * affordances:
 *   • a soft gradient fade at the top/bottom when content is clipped,
 *     so lines look like they continue under the edge rather than
 *     getting hard-cut;
 *   • a gently-bouncing "▾ more" pill at the bottom while there are
 *     items below the fold — tap it to smooth-scroll to the end.
 *
 * Edges are measured with a rAF-throttled scroll listener + a
 * ResizeObserver (so adding/removing lines or resizing the panel
 * re-evaluates), and re-checked whenever the line count changes.
 */
function CartLines({ lines }) {
    const ref = useRef(null);
    const [edges, setEdges] = useState({ above: false, below: false });

    useEffect(() => {
        const el = ref.current;
        if (!el) return undefined;
        let raf = null;
        const measure = () => {
            raf = null;
            const above = el.scrollTop > 4;
            const below = el.scrollTop + el.clientHeight < el.scrollHeight - 4;
            setEdges((prev) => (prev.above === above && prev.below === below)
                ? prev
                : { above, below });
        };
        const onScroll = () => { if (!raf) raf = requestAnimationFrame(measure); };
        el.addEventListener('scroll', onScroll, { passive: true });
        let ro = null;
        if (typeof ResizeObserver !== 'undefined') {
            ro = new ResizeObserver(() => { if (!raf) raf = requestAnimationFrame(measure); });
            ro.observe(el);
        }
        measure();
        return () => {
            el.removeEventListener('scroll', onScroll);
            if (ro) ro.disconnect();
            if (raf) cancelAnimationFrame(raf);
        };
    }, [lines.length]);

    const scrollToBottom = () => {
        const el = ref.current;
        if (!el) return;
        try { el.scrollTo({ top: el.scrollHeight, behavior: 'smooth' }); }
        catch (_e) { el.scrollTop = el.scrollHeight; }
    };

    return (
        <div className={`pos-react-cart__lines-wrap ${edges.above ? 'has-above' : ''} ${edges.below ? 'has-below' : ''}`}>
            <ol className="pos-react-cart__lines" role="list" ref={ref}>
                {lines.length === 0 ? (
                    <li className="pos-react-cart__empty">
                        <span className="pos-react-cart__empty-icon" aria-hidden="true">🛒</span>
                        <span className="pos-react-cart__empty-title">No items yet</span>
                        <span className="pos-react-cart__empty-hint">
                            Tap a product to start the order — or press <kbd>/</kbd> to search.
                        </span>
                    </li>
                ) : (
                    lines.map((line) => <CartLine key={line.localLineId} line={line} />)
                )}
            </ol>
            {edges.below && (
                <button
                    type="button"
                    className="pos-react-cart__more-below"
                    onClick={scrollToBottom}
                    aria-label="More items below — scroll to the end of the order"
                    title="More items below"
                >
                    <span aria-hidden="true">▾</span> more
                </button>
            )}
        </div>
    );
}
