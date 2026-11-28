// @ts-check
import React, { useEffect, useMemo, useRef } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { formatMoney } from '../util/money.js';

const EMPTY_LIST = Object.freeze([]);

/**
 * Sticky customer chip at the top of the cart, visible whenever a
 * customer is attached. Reads from cart.customerSummary +
 * customer.detail and surfaces the at-a-glance facts a cashier
 * actually uses:
 *
 *   • Identity — name + phone short form ("07700 …234")
 *   • Stats   — total visits + total spent + last visit ("recently"
 *               vs "3 months ago" matters for tone of voice)
 *   • Recency — "Last: 2× Protein shake, 1× Water" so the cashier
 *               can casually open with "the usual?"
 *   • Status  — "VIP" badge for regulars (10+ completed orders)
 *
 * Single tap on the chip opens the full customer modal (deeper
 * history + edit). A small ✕ on the right detaches the customer
 * without confirming — undo lives in the toast Detach triggers.
 *
 * Sits directly under the cart header so the cashier reads the
 * customer identity first and the cart lines second — the natural
 * order while ringing a sale up.
 */
export default function CustomerCartChip() {
    const summary = useStore(useShallow((s) => s.cart?.customerSummary));
    const detail = useStore(useShallow((s) => s.customer?.detail));
    const detailLoading = useStore((s) => s.customer?.detailLoading);
    const openCustomerModal = useStore((s) => s.customer?.openModal);
    const clearCustomer = useStore((s) => s.customer?.clearSelection);
    const loadDetail = useStore((s) => s.customer?.loadDetail);

    // Hydrate detail lazily when the chip mounts (or the attached
    // customer changes). Two safety belts:
    //
    //  1. lastFetchedIdRef — even if the effect somehow runs twice for
    //     the same customer (StrictMode double-mount, race with
    //     CustomerModal), we won't double-fetch and trigger the
    //     setCustomerProfile cascade.
    //  2. We DON'T include `loadDetail` in deps — function refs from
    //     zustand are nominally stable, but if the slice ever gets
    //     restructured, including it as a dep is a foot-gun that can
    //     wedge the effect into a re-fire loop. Reading it inside
    //     keeps the effect deps to two stable primitives.
    const lastFetchedIdRef = useRef(null);
    useEffect(() => {
        const cid = summary?.id;
        if (!cid) return;
        if (Number(lastFetchedIdRef.current) === Number(cid)) return;
        if (Number(detail?.id) === Number(cid)) {
            // Detail already loaded for this customer (from the
            // customer-modal path, search-result seed, etc.) — mark as
            // fetched so we don't re-fire on the next render either.
            lastFetchedIdRef.current = cid;
            return;
        }
        lastFetchedIdRef.current = cid;
        loadDetail?.(cid);
    }, [summary?.id, detail?.id]); // eslint-disable-line react-hooks/exhaustive-deps

    // Prefer detail (fresher + has popular_items / recent_orders) but
    // fall back to summary for the very-first-paint moment after
    // attach. Both share { name, phone, order_count, total_spent }.
    const id = summary?.id;
    const name = String(detail?.display_name || summary?.name || 'Customer');
    const phone = String(summary?.phone || detail?.primary_phone || detail?.mobile_phone || '');
    const orderCount = Number(detail?.order_count ?? summary?.order_count ?? 0);
    const totalSpent = Number(detail?.total_spent ?? summary?.total_spent ?? 0);
    const lastOrderAt = detail?.last_order_at || summary?.last_order_at || null;
    const popularItems = Array.isArray(detail?.popular_items) ? detail.popular_items : EMPTY_LIST;
    const recentOrders = Array.isArray(detail?.recent_orders) ? detail.recent_orders : EMPTY_LIST;

    const initial = String(name).slice(0, 1).toUpperCase() || '?';

    // VIP threshold — 10 completed orders is a deliberate, conservative
    // bar. Set high enough that the badge actually means something; not
    // so high that it never shows for a real regular. Easy to tune.
    const isVip = orderCount >= 10;

    // "Last order" preview — pulled from recent_orders[0] when the
    // detail endpoint has returned. Two items max so the chip stays
    // compact; the customer modal has the full history.
    const lastOrderPreview = useMemo(() => {
        const latest = recentOrders[0];
        if (!latest || !Array.isArray(latest.items) || latest.items.length === 0) return null;
        const items = latest.items
            .slice(0, 2)
            .map((it) => `${Math.max(1, Number(it.quantity || 1))}× ${it.product_name || it.sku || 'item'}`);
        const extra = latest.items.length > 2 ? ` +${latest.items.length - 2} more` : '';
        return `${items.join(', ')}${extra}`;
    }, [recentOrders]);

    // Most-frequent item across this customer's history (popular_items
    // is ordered by total qty). Useful "the usual?" cue distinct from
    // the literal last order.
    const usualName = popularItems[0]?.product_name || null;

    // Last-visited human label — "today" / "3 days ago" / etc. We do
    // a lightweight diff here rather than pulling a date library since
    // the customer-modal version is the authoritative one.
    const lastVisitLabel = useMemo(() => {
        if (!lastOrderAt) return null;
        const t = new Date(lastOrderAt).getTime();
        if (!t || Number.isNaN(t)) return null;
        const diff = Date.now() - t;
        if (diff < 0) return null;
        const days = Math.floor(diff / 86_400_000);
        if (days < 1) return 'today';
        if (days < 2) return 'yesterday';
        if (days < 7) return `${days} days ago`;
        if (days < 30) return `${Math.floor(days / 7)} wk ago`;
        if (days < 365) return `${Math.floor(days / 30)} mo ago`;
        return `${Math.floor(days / 365)} yr ago`;
    }, [lastOrderAt]);

    if (!id) return null;

    return (
        <div className={`pos-react-cart__customer-chip ${isVip ? 'is-vip' : ''}`}>
            <button
                type="button"
                className="pos-react-cart__customer-chip-main"
                onClick={() => openCustomerModal?.()}
                title="Open customer profile"
            >
                <span className="pos-react-cart__customer-chip-avatar" aria-hidden="true">
                    {initial}
                </span>
                <span className="pos-react-cart__customer-chip-body">
                    <span className="pos-react-cart__customer-chip-name">
                        {name}
                        {isVip && (
                            <span className="pos-react-cart__customer-chip-vip" title="10+ orders — regular customer">
                                ★ VIP
                            </span>
                        )}
                    </span>
                    {(phone || orderCount > 0) && (
                        <span className="pos-react-cart__customer-chip-meta">
                            {phone && (
                                <span className="pos-react-cart__customer-chip-phone">{phone}</span>
                            )}
                            {orderCount > 0 && (
                                <span className="pos-react-cart__customer-chip-stat">
                                    {orderCount} {orderCount === 1 ? 'visit' : 'visits'}
                                </span>
                            )}
                            {totalSpent > 0 && (
                                <span className="pos-react-cart__customer-chip-stat">
                                    {formatMoney(totalSpent)} spent
                                </span>
                            )}
                            {lastVisitLabel && (
                                <span className="pos-react-cart__customer-chip-stat">
                                    Last {lastVisitLabel}
                                </span>
                            )}
                        </span>
                    )}
                    {(lastOrderPreview || usualName) && (
                        <span className="pos-react-cart__customer-chip-history">
                            {lastOrderPreview ? (
                                <>
                                    <em>Last:</em> {lastOrderPreview}
                                </>
                            ) : (
                                <>
                                    <em>Usual:</em> {usualName}
                                </>
                            )}
                        </span>
                    )}
                    {detailLoading && !lastOrderPreview && !lastVisitLabel && (
                        <span className="pos-react-cart__customer-chip-loading">
                            Loading history…
                        </span>
                    )}
                </span>
            </button>
            <button
                type="button"
                className="pos-react-cart__customer-chip-detach"
                onClick={(e) => { e.stopPropagation(); clearCustomer?.(); }}
                aria-label={`Detach ${name} from this order`}
                title="Remove customer from this order"
            >
                ✕
            </button>
        </div>
    );
}
