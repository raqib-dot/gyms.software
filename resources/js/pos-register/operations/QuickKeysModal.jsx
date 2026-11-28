// @ts-check
import React from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { formatMoney } from '../util/money.js';

/**
 * QuickKeysModal — configure F1-F8 hotkey bindings to product IDs.
 * The cashier picks a slot, then either taps a product tile or scans
 * a barcode to capture the binding. Persisted in localStorage; per
 * device — so the same physical till keeps its bindings even with a
 * different cashier signed in.
 */
export default function QuickKeysModal() {
    const open = useStore((s) => s.quickKeys.open);
    const bindings = useStore(useShallow((s) => s.quickKeys.bindings));
    const capturingFor = useStore((s) => s.quickKeys.capturingFor);
    const products = useStore(useShallow((s) => s.catalog?.products || []));

    const close = useStore((s) => s.quickKeys.closeModal);
    const setCapturing = useStore((s) => s.quickKeys.setCapturing);
    const bind = useStore((s) => s.quickKeys.bind);
    const unbind = useStore((s) => s.quickKeys.unbind);
    const clearAll = useStore((s) => s.quickKeys.clearAll);

    if (!open) return null;

    const keys = ['F1', 'F2', 'F3', 'F4', 'F5', 'F6', 'F7', 'F8'];

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Quick keys">
            <div className="pos-react-modal__backdrop" onClick={close} />
            <div className="pos-react-modal__panel pos-react-modal__panel--wide">
                <header className="pos-react-modal__header">
                    <h2>Quick keys (F1-F8)</h2>
                    <div style={{ display: 'flex', gap: '0.5rem', alignItems: 'center' }}>
                        {Object.keys(bindings).length > 0 && (
                            <button
                                type="button"
                                className="pos-react-btn"
                                onClick={() => { if (window.confirm('Clear all quick-key bindings?')) clearAll(); }}
                            >
                                Clear all
                            </button>
                        )}
                        <button type="button" onClick={close} aria-label="Close" className="pos-react-modal__close">✕</button>
                    </div>
                </header>

                <p className="pos-react-quickkeys__hint">
                    Pick a slot, then click a product below (or scan a barcode) to bind it. Pressing the key during a sale adds the product to the cart instantly.
                </p>

                <section className="pos-react-quickkeys-grid">
                    {keys.map((k) => {
                        const productId = bindings[k];
                        const product = productId ? products.find((p) => Number(p.id) === Number(productId)) : null;
                        const capturing = capturingFor === k;
                        return (
                            <div
                                key={k}
                                className={`pos-react-quickkey-slot ${capturing ? 'is-capturing' : ''} ${product ? 'is-bound' : ''}`}
                            >
                                <kbd className="pos-react-quickkey-slot__key">{k}</kbd>
                                <div className="pos-react-quickkey-slot__body">
                                    {capturing ? (
                                        <em>Click a product below…</em>
                                    ) : product ? (
                                        <>
                                            <strong>{product.name}</strong>
                                            {product.unit_price != null && (
                                                <span>{formatMoney(product.unit_price)}</span>
                                            )}
                                        </>
                                    ) : (
                                        <em>Unbound</em>
                                    )}
                                </div>
                                <div className="pos-react-quickkey-slot__actions">
                                    <button
                                        type="button"
                                        className="pos-react-btn"
                                        onClick={() => setCapturing(capturing ? '' : k)}
                                    >
                                        {capturing ? 'Cancel' : (product ? 'Rebind' : 'Set')}
                                    </button>
                                    {product && (
                                        <button
                                            type="button"
                                            className="pos-react-btn pos-react-btn--secondary"
                                            onClick={() => unbind(k)}
                                            aria-label={`Unbind ${k}`}
                                        >
                                            ✕
                                        </button>
                                    )}
                                </div>
                            </div>
                        );
                    })}
                </section>

                {capturingFor && (
                    <section className="pos-react-quickkeys__products" aria-label="Pick a product">
                        <header>Pick a product to bind to <kbd>{capturingFor}</kbd></header>
                        <div className="pos-react-quickkeys__product-grid">
                            {products.slice(0, 48).map((p) => (
                                <button
                                    key={p.id}
                                    type="button"
                                    className="pos-react-quickkeys__product-tile"
                                    onClick={() => bind(capturingFor, p.id)}
                                >
                                    <strong>{p.name}</strong>
                                    {p.unit_price != null && <span>{formatMoney(p.unit_price)}</span>}
                                </button>
                            ))}
                        </div>
                        {products.length > 48 && (
                            <p className="pos-react-quickkeys__hint">Showing first 48 — scan a barcode for items further down the catalogue.</p>
                        )}
                    </section>
                )}
            </div>
        </div>
    );
}
