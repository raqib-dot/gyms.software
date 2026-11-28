// @ts-check
import React from 'react';
import { useStore } from '../hooks/useStore.js';

/**
 * Floating "×N next tap" indicator that appears when the cashier has
 * typed a digit and the bulk-add buffer is non-zero. Sits over the
 * catalog grid so the cashier sees it without looking away from the
 * product tiles they're about to tap.
 *
 * Tapping it clears the buffer — same effect as pressing Escape but
 * touch-friendly.
 */
export default function BulkQuantityIndicator() {
    const pendingQuantity = useStore((s) => s.cart?.pendingQuantity || 0);
    const clear = useStore((s) => s.cart?.clearPendingQuantity);

    if (!pendingQuantity || pendingQuantity < 1) return null;

    return (
        <button
            type="button"
            className="pos-react-bulk-qty"
            onClick={() => clear?.()}
            title="Clear bulk quantity (Esc)"
            aria-label={`Next product tap will add ${pendingQuantity} units. Tap to clear.`}
        >
            <span className="pos-react-bulk-qty__times">×</span>
            <span className="pos-react-bulk-qty__n">{pendingQuantity}</span>
            <span className="pos-react-bulk-qty__hint">next tap</span>
        </button>
    );
}
