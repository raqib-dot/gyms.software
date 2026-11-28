// @ts-check
import React, { useEffect, useMemo, useRef, useState } from 'react';
import { useStore } from '../hooks/useStore.js';
import { formatMoney } from '../util/money.js';

/**
 * Recent Products tray — a small horizontal strip above the category rail
 * showing the last six DISTINCT products the cashier has rung through on
 * this register. One tap re-adds the product to the current cart, saving
 * a category drill-down + product hunt for common reorders.
 *
 * Lives entirely in localStorage (scoped per register) so it survives a
 * page reload without piling into the store. The list is updated by
 * watching the cart line count via a useEffect: when the line count
 * jumps up, the newest line's product id is moved to the top of the
 * recent list (or inserted, capped at MAX_RECENT).
 *
 * Self-mounting, so no slice or store wiring needed. Hides itself when
 * the recent list is empty.
 */

const MAX_RECENT = 6;
const STORAGE_PREFIX = 'pos.register.recentProducts.';

function storageKeyFor(registerId) {
    return `${STORAGE_PREFIX}${registerId || 'default'}`;
}

function readPersisted(registerId) {
    try {
        const raw = window.localStorage.getItem(storageKeyFor(registerId));
        if (!raw) return [];
        const parsed = JSON.parse(raw);
        return Array.isArray(parsed)
            ? parsed.map((v) => Number(v)).filter((v) => Number.isFinite(v) && v > 0)
            : [];
    } catch (_e) {
        return [];
    }
}

function writePersisted(registerId, ids) {
    try {
        window.localStorage.setItem(storageKeyFor(registerId), JSON.stringify(ids));
    } catch (_e) { /* private mode / quota — ignore */ }
}

export default function RecentProductsTray() {
    const registerId = useStore((s) => s.bootstrap?.config?.registerId ?? null);
    const productsById = useStore((s) => s.catalog?.productsById ?? {});
    const lines = useStore((s) => s.cart?.lines ?? []);
    const addProduct = useStore((s) => s.cart?.addProduct);

    const [recentIds, setRecentIds] = useState(() => readPersisted(registerId));

    // Re-read storage if the register id changes (cashier switches register
    // mid-session — rare, but possible).
    const lastRegisterIdRef = useRef(registerId);
    useEffect(() => {
        if (lastRegisterIdRef.current !== registerId) {
            lastRegisterIdRef.current = registerId;
            setRecentIds(readPersisted(registerId));
        }
    }, [registerId]);

    // Watch for new cart additions. When lines grows past the previously-seen
    // length, the last line is treated as the just-added product and bubbled
    // to the front of the recent list. Removals + quantity changes are
    // ignored — we only care about NEW product taps.
    const lastLineCountRef = useRef(lines.length);
    useEffect(() => {
        const prevCount = lastLineCountRef.current;
        lastLineCountRef.current = lines.length;
        if (lines.length <= prevCount) return;

        const newest = lines[lines.length - 1];
        const productId = Number(newest?.productId ?? newest?.product_id ?? 0);
        if (!productId) return;

        setRecentIds((current) => {
            const filtered = current.filter((id) => id !== productId);
            const next = [productId, ...filtered].slice(0, MAX_RECENT);
            writePersisted(registerId, next);
            return next;
        });
    }, [lines.length, registerId]);

    // Filter to products that still exist on this register's catalog (a
    // tenant who removed a product shouldn't see a broken tile).
    const visibleProducts = useMemo(() => {
        return recentIds
            .map((id) => productsById?.[id])
            .filter((p) => p && p.id);
    }, [recentIds, productsById]);

    if (visibleProducts.length === 0) return null;

    const handleAdd = (product) => {
        if (typeof addProduct !== 'function') return;
        addProduct(product);
    };

    return (
        <div className="pos-react-recent-tray" role="region" aria-label="Recent products">
            <span className="pos-react-recent-tray__label">Recent</span>
            <div className="pos-react-recent-tray__scroll" role="list">
                {visibleProducts.map((product) => (
                    <button
                        key={product.id}
                        type="button"
                        className="pos-react-recent-tray__chip"
                        onClick={() => handleAdd(product)}
                        title={`Add ${product.name}`}
                        aria-label={`Add ${product.name} to cart`}
                        role="listitem"
                    >
                        <span className="pos-react-recent-tray__chip-name">{product.name}</span>
                        {product.price != null ? (
                            <span className="pos-react-recent-tray__chip-price">
                                {formatMoney(product.price)}
                            </span>
                        ) : null}
                    </button>
                ))}
            </div>
        </div>
    );
}
