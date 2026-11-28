// @ts-check
import { useEffect, useRef } from 'react';

/**
 * useModalAutoFocus — when a modal opens, move keyboard focus into it.
 *
 * Returns a ref to attach to the modal's panel element. On the
 * transition from closed → open, focus jumps to the first interactive
 * element inside the panel (button / link / input). When the modal
 * closes, focus restores to whichever element opened it. Pairs with the
 * `role="dialog"` + `aria-modal="true"` markup already on the operations
 * modals so screen readers announce the new context.
 *
 * Pure DOM — no slice plumbing required. Each modal calls it once.
 *
 * @param {boolean} open Whether the modal is currently rendered open.
 */
export function useModalAutoFocus(open) {
    const panelRef = useRef(null);
    const lastFocusRef = useRef(null);

    useEffect(() => {
        if (!open) return undefined;
        // Remember whatever held focus before the modal opened so we
        // can restore it on close — typically the topbar overflow
        // button or a keyboard shortcut origin.
        try {
            lastFocusRef.current = typeof document !== 'undefined' ? document.activeElement : null;
        } catch (_e) {
            lastFocusRef.current = null;
        }

        // Defer the focus call by one frame — React just mounted the
        // panel and the browser may not have laid it out yet, which can
        // cause the focus to land back on the body.
        const handle = requestAnimationFrame(() => {
            const panel = panelRef.current;
            if (!panel) return;
            const focusable = panel.querySelector(
                'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
            );
            if (focusable && typeof focusable.focus === 'function') {
                focusable.focus({ preventScroll: true });
            }
        });

        return () => {
            cancelAnimationFrame(handle);
            const last = lastFocusRef.current;
            // Only restore focus if it's still safe — element might
            // have been detached while the modal was open.
            try {
                if (last && typeof last.focus === 'function' && document.body.contains(last)) {
                    last.focus({ preventScroll: true });
                }
            } catch (_e) { /* ignore */ }
        };
    }, [open]);

    return panelRef;
}
