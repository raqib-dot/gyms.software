// @ts-check
import React, { useEffect, useMemo } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';

/**
 * StockAlertsModal — opens from the topbar overflow. Shows three
 * buckets of the shop products this till sells, for products with
 * track_inventory on: out of stock (stock_quantity <= 0), low stock
 * (stock_quantity at or below low_stock_threshold), and products with
 * no low-stock level set. Refreshes every 30 seconds while open.
 */
export default function StockAlertsModal() {
    const open = useStore((s) => s.stockAlerts.open);
    const alerts = useStore(useShallow((s) => s.stockAlerts.alerts));
    const loading = useStore((s) => s.stockAlerts.loading);
    const refreshing = useStore((s) => s.stockAlerts.refreshing);
    const error = useStore((s) => s.stockAlerts.error);
    const activeBucket = useStore((s) => s.stockAlerts.activeBucket);

    const closeModal = useStore((s) => s.stockAlerts.closeModal);
    const refresh = useStore((s) => s.stockAlerts.refresh);
    const setActiveBucket = useStore((s) => s.stockAlerts.setActiveBucket);

    useEffect(() => {
        if (!open) return undefined;
        const intervalId = setInterval(refresh, 30000);
        return () => clearInterval(intervalId);
    }, [open, refresh]);

    const rows = useMemo(() => {
        if (!alerts) return [];
        return alerts[activeBucket] || [];
    }, [alerts, activeBucket]);

    if (!open) return null;

    const buckets = [
        { key: 'out', label: 'Out of stock', count: alerts?.out?.length || 0, tone: 'danger' },
        { key: 'low', label: 'Low stock', count: alerts?.low?.length || 0, tone: 'warn' },
        { key: 'unconfigured', label: 'No low-stock level', count: alerts?.unconfigured?.length || 0, tone: 'muted' },
    ];

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Stock alerts">
            <div className="pos-react-modal__backdrop" onClick={closeModal} />
            <div className="pos-react-modal__panel pos-react-modal__panel--wide">
                <header className="pos-react-modal__header">
                    <h2>Stock alerts</h2>
                    <div style={{ display: 'flex', gap: '0.5rem', alignItems: 'center' }}>
                        {refreshing && <span className="pos-react-modal__refresh-hint" aria-live="polite">Updating…</span>}
                        <button type="button" onClick={() => refresh()} className="pos-react-btn" title="Refresh">↻</button>
                        <button type="button" onClick={closeModal} aria-label="Close" className="pos-react-modal__close">✕</button>
                    </div>
                </header>

                <nav className="pos-react-stock-tabs" aria-label="Bucket">
                    {buckets.map((b) => (
                        <button
                            key={b.key}
                            type="button"
                            className={`pos-react-stock-tab pos-react-stock-tab--${b.tone} ${activeBucket === b.key ? 'is-active' : ''}`}
                            onClick={() => setActiveBucket(b.key)}
                        >
                            <strong>{b.count}</strong>
                            <span>{b.label}</span>
                        </button>
                    ))}
                </nav>

                {error && (
                    <div className="pos-react-banner pos-react-banner--error" role="alert">
                        {error}
                    </div>
                )}

                <section className="pos-react-stock-list" aria-label="Products">
                    {loading && rows.length === 0 ? (
                        <div className="pos-react-empty">Loading products…</div>
                    ) : rows.length === 0 ? (
                        <div className="pos-react-empty">
                            <strong>Nothing here.</strong>
                            <p>
                                {activeBucket === 'out' && 'No products on the till are out of stock.'}
                                {activeBucket === 'low' && 'No products are at or below their low-stock level.'}
                                {activeBucket === 'unconfigured' && 'Every product with stock tracking has a low-stock level.'}
                            </p>
                        </div>
                    ) : (
                        rows.map((p) => (
                            <article key={p.id} className={`pos-react-stock-row pos-react-stock-row--${activeBucket}`}>
                                <div className="pos-react-stock-row__id">
                                    <strong>{p.name}</strong>
                                    {p.sku && <span className="pos-react-stock-row__sku">{p.sku}</span>}
                                </div>
                                <div className="pos-react-stock-row__numbers">
                                    <span title="Units in stock">
                                        <em>In stock</em>
                                        <strong className={p.stock_quantity <= 0 ? 'is-zero' : ''}>{formatQty(p.stock_quantity)}</strong>
                                    </span>
                                    {p.low_stock_threshold != null && (
                                        <span title="Low-stock level">
                                            <em>Low at</em>
                                            <strong>{formatQty(p.low_stock_threshold)}</strong>
                                        </span>
                                    )}
                                </div>
                            </article>
                        ))
                    )}
                </section>
            </div>
        </div>
    );
}

function formatQty(value) {
    const n = Number(value || 0);
    if (Number.isInteger(n)) return String(n);
    return n.toFixed(2);
}
