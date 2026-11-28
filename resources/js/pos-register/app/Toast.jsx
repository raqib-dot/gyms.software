// @ts-check
import React, { useEffect } from 'react';
import { useStore } from '../hooks/useStore.js';

export default function Toast() {
    const toast = useStore((s) => s.ui.activeToast);
    const dismiss = useStore((s) => s.ui.dismissToast);

    useEffect(() => {
        if (!toast) return undefined;
        const t = setTimeout(() => dismiss(), toast.ttl || 4000);
        return () => clearTimeout(t);
    }, [toast, dismiss]);

    if (!toast) return null;

    const action = toast.action;

    return (
        <div
            className={`pos-react-toast pos-react-toast--${toast.kind || 'info'}${action ? ' has-action' : ''}`}
            role="status"
            aria-live="polite"
            // Tap-anywhere-to-dismiss only when there's no inline action.
            // Otherwise the action button needs the click to itself.
            onClick={action ? undefined : dismiss}
        >
            <span className="pos-react-toast__msg">{toast.message}</span>
            {action && (
                <button
                    type="button"
                    className="pos-react-toast__action"
                    onClick={(e) => {
                        e.stopPropagation();
                        try { action.onAction(); } catch (_e) { /* noop */ }
                        dismiss();
                    }}
                >
                    {action.label}
                </button>
            )}
        </div>
    );
}
