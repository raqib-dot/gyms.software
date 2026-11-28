// @ts-check
import React from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { relativeTime } from '../util/time.js';
import { formatMoney } from '../util/money.js';

/**
 * RecentTransactionsModal — last 20 sales rang up on this device, with
 * one-tap view-receipt + dismiss. Pure client-side (localStorage),
 * survives reloads, and lives separate from the Order Hub on purpose:
 * Order Hub is server-state and slow to refresh; this is muscle memory
 * for the receipt the customer just walked away with.
 */
export default function RecentTransactionsModal() {
    const open = useStore((s) => s.recentTransactions.open);
    const recent = useStore(useShallow((s) => s.recentTransactions.recent));
    const close = useStore((s) => s.recentTransactions.closeModal);
    const dismiss = useStore((s) => s.recentTransactions.dismiss);
    const clear = useStore((s) => s.recentTransactions.clear);
    const viewReceipt = useStore((s) => s.recentTransactions.viewReceipt);
    const reprintReceipt = useStore((s) => s.recentTransactions.reprintReceipt);
    const openRefundFor = useStore((s) => s.recentTransactions.openRefundFor);
    const reprintingId = useStore((s) => s.recentTransactions.reprintingId);
    const reprintingKind = useStore((s) => s.recentTransactions.reprintingKind);
    const closeRecent = useStore((s) => s.recentTransactions.closeModal);

    if (!open) return null;

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Recent transactions">
            <div className="pos-react-modal__backdrop" onClick={close} />
            <div className="pos-react-modal__panel">
                <header className="pos-react-modal__header">
                    <h2>Recent transactions</h2>
                    <div style={{ display: 'flex', gap: '0.5rem', alignItems: 'center' }}>
                        {recent.length > 0 && (
                            <button
                                type="button"
                                className="pos-react-btn"
                                onClick={() => { if (window.confirm('Clear all recent transactions?')) clear(); }}
                                title="Clear the list"
                            >
                                Clear
                            </button>
                        )}
                        <button type="button" onClick={close} aria-label="Close" className="pos-react-modal__close">✕</button>
                    </div>
                </header>

                <section className="pos-react-recent-list" aria-label="Recent sales">
                    {recent.length === 0 ? (
                        <div className="pos-react-empty">
                            <strong>No recent sales yet.</strong>
                            <p>Completed sales appear here so you can quickly reprint a receipt or look up a customer who came back.</p>
                        </div>
                    ) : (
                        recent.map((r) => (
                            <article key={r.sale_id} className="pos-react-recent-row">
                                <div className="pos-react-recent-row__id">
                                    {/* A public_id still holding the local-<uuid> sync key means the
                                        sale completed offline before any order number was known —
                                        show its sync state, never the raw key. */}
                                    <strong>{String(r.public_id || '').startsWith('local-') ? 'Syncing…' : `#${r.public_id}`}</strong>
                                    {r.customer_name && <span className="pos-react-recent-row__customer">{r.customer_name}</span>}
                                </div>
                                <div className="pos-react-recent-row__meta">
                                    <span className="pos-react-recent-row__time" title={r.completed_at || ''}>
                                        {relativeTime(r.completed_at)}
                                    </span>
                                    {r.payment_method && (
                                        <span className="pos-react-recent-row__method">{r.payment_method}</span>
                                    )}
                                    {r.line_count > 0 && (
                                        <span className="pos-react-recent-row__items">{r.line_count} item{r.line_count === 1 ? '' : 's'}</span>
                                    )}
                                </div>
                                <strong className="pos-react-recent-row__total">{formatMoney(r.total)}</strong>
                                <div className="pos-react-recent-row__actions">
                                    <button
                                        type="button"
                                        className="pos-react-btn pos-react-btn--primary"
                                        onClick={() => viewReceipt(r.sale_id)}
                                        title="Open the printable receipt in a new window"
                                    >
                                        🧾 View
                                    </button>
                                    <button
                                        type="button"
                                        className="pos-react-btn"
                                        onClick={() => reprintReceipt(r.sale_id)}
                                        disabled={reprintingId === r.sale_id}
                                        title="Re-queue this receipt on the receipt printer"
                                    >
                                        {reprintingId === r.sale_id && reprintingKind === 'receipt'
                                            ? '⏳ Reprinting…'
                                            : '🖨 Reprint'}
                                    </button>
                                    <button
                                        type="button"
                                        className="pos-react-btn pos-react-btn--danger"
                                        onClick={() => {
                                            // Close Recent Transactions modal so the
                                            // refund modal isn't stacked behind it.
                                            closeRecent?.();
                                            openRefundFor?.(r.sale_id);
                                        }}
                                        disabled={reprintingId === r.sale_id}
                                        title="Refund all or part of this sale without going to the Order Hub"
                                    >
                                        {reprintingId === r.sale_id && reprintingKind === 'refund'
                                            ? '⏳ Loading…'
                                            : '↩ Refund'}
                                    </button>
                                    <button
                                        type="button"
                                        className="pos-react-btn pos-react-btn--ghost"
                                        onClick={() => dismiss(r.sale_id)}
                                        aria-label="Dismiss from this list"
                                        title="Remove from this list (does not delete the sale)"
                                    >
                                        ✕
                                    </button>
                                </div>
                            </article>
                        ))
                    )}
                </section>
            </div>
        </div>
    );
}
