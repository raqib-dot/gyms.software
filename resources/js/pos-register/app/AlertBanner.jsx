// @ts-check
import React from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';

/**
 * Persistent banner across the top of the shell. For information the
 * cashier needs to keep seeing — e.g. "Working from cached catalog",
 * "Sync is paused", "Stripe Terminal disconnected". Auto-dismissing
 * toasts (ui.activeToast / Toast.jsx) cover ephemeral notifications;
 * this is for state the cashier should actively clear.
 */
export default function AlertBanner() {
    const alert = useStore(useShallow((s) => s.ui.alert));
    const dismiss = useStore((s) => s.ui.dismissAlert);

    if (!alert?.message) return null;

    const tone = ['success', 'warning', 'danger'].includes(alert.kind) ? alert.kind : 'warning';
    return (
        <div className={`pos-react-alert-banner pos-react-alert-banner--${tone}`} role="status">
            <span>{alert.message}</span>
            <button
                type="button"
                className="pos-react-alert-banner__dismiss"
                onClick={dismiss}
                aria-label="Dismiss alert"
            >
                ✕
            </button>
        </div>
    );
}
