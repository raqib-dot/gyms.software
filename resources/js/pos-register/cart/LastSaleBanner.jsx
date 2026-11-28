// @ts-check
import React from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { formatMoney } from '../util/money.js';

/**
 * Persistent "Last sale #X" strip just under the cart header. Survives
 * between sales so the cashier can reprint the receipt for the previous
 * customer without digging into the Order Hub.
 */
export default function LastSaleBanner() {
    const lastSale = useStore(useShallow((s) => s.checkout?.lastSale));
    const reprint = useStore((s) => s.orderHub.reprintReceipt);
    const dismiss = useStore((s) => s.checkout.dismissLastSale);
    const openOrderHub = useStore((s) => s.orderHub.openDrawer);
    const registerId = useStore((s) => s.bootstrap.config?.registerId);

    if (!lastSale?.saleId) return null;

    // Local-only sales (offline-synced, server hasn't assigned a real id
    // yet) print as `local-…`. We can't reprint those — they have no real
    // sale row server-side. Receipt link is hidden in that case.
    //
    // Canonical receipt URL is /pos/sales/{sale}/receipt. An earlier
    // version of this banner built /pos/registers/{r}/receipt/{sale}
    // which doesn't exist and 404s on every click.
    const isRealSaleId = !String(lastSale.saleId).startsWith('local-');
    const receiptHref = isRealSaleId
        ? `/pos/sales/${lastSale.saleId}/receipt`
        : null;
    // Show the register-allocated order number ("2-047") when the sale has
    // one — it's the number the customer was quoted. Never the local-<uuid>
    // sync key: a still-syncing sale without an allocated number shows a
    // plain "syncing" tag instead.
    const displayNumber = lastSale.orderNumber
        || (isRealSaleId ? lastSale.saleId : null);

    return (
        <div className="pos-react-last-sale" role="status">
            <div className="pos-react-last-sale__meta">
                <span className="pos-react-last-sale__label">Last sale</span>
                <span className="pos-react-last-sale__id">{displayNumber ? `#${displayNumber}` : 'syncing…'}</span>
                {Number(lastSale.total) > 0 && (
                    <span className="pos-react-last-sale__total">{formatMoney(lastSale.total)}</span>
                )}
                {lastSale.method && (
                    <span className="pos-react-last-sale__method">{lastSale.method}</span>
                )}
            </div>
            <div className="pos-react-last-sale__actions">
                {isRealSaleId && (
                    <button
                        type="button"
                        className="pos-react-last-sale__btn"
                        onClick={() => reprint(lastSale.saleId)}
                        title="Reprint the receipt for this sale"
                    >
                        Reprint
                    </button>
                )}
                {receiptHref && (
                    <a
                        href={receiptHref}
                        target="_blank"
                        rel="noopener"
                        className="pos-react-last-sale__btn"
                    >
                        View receipt
                    </a>
                )}
                <button
                    type="button"
                    className="pos-react-last-sale__btn"
                    onClick={openOrderHub}
                >
                    Open Hub
                </button>
                <button
                    type="button"
                    className="pos-react-last-sale__close"
                    onClick={dismiss}
                    aria-label="Dismiss last sale banner"
                >
                    ✕
                </button>
            </div>
        </div>
    );
}
