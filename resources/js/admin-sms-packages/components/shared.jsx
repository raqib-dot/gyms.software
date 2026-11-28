import React, { useEffect, useRef } from 'react';
import { X } from 'lucide-react';

export const formatNumber = (value) => Number(value ?? 0).toLocaleString('en-GB');

export const formatMoney = (value) => `£${Number(value ?? 0).toLocaleString('en-GB', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
})}`;

export const formatPence = (pence) => formatMoney(Number(pence ?? 0) / 100);

/** Sub-penny rates read better as "0.4p" than as "£0.004". */
export const formatRate = (pence) => {
    const value = Number(pence ?? 0);
    return `${value.toLocaleString('en-GB', { maximumFractionDigits: 2 })}p`;
};

export const formatDate = (iso) => {
    if (!iso) return '—';
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return '—';
    return date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
};

export const STATUS_META = {
    active: { label: 'Active', tone: 'green' },
    inactive: { label: 'Inactive', tone: 'neutral' },
};

/**
 * Right-hand slide-over with focus trap, Escape handling and focus
 * restoration — mirrors the Email Packages drawer behaviour.
 */
export function Drawer({ open, title, subtitle, onClose, children, footer, labelId }) {
    const panelRef = useRef(null);
    const restoreRef = useRef(null);

    useEffect(() => {
        if (!open) return undefined;
        restoreRef.current = document.activeElement;

        const panel = panelRef.current;
        const focusable = () => Array.from(
            panel?.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])') || [],
        ).filter((el) => !el.disabled && el.offsetParent !== null);

        const first = focusable()[0];
        if (first) first.focus();

        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                event.stopPropagation();
                onClose?.();
                return;
            }
            if (event.key !== 'Tab') return;
            const items = focusable();
            if (items.length === 0) return;
            const firstItem = items[0];
            const lastItem = items[items.length - 1];
            if (event.shiftKey && document.activeElement === firstItem) {
                event.preventDefault();
                lastItem.focus();
            } else if (!event.shiftKey && document.activeElement === lastItem) {
                event.preventDefault();
                firstItem.focus();
            }
        };

        document.addEventListener('keydown', onKeyDown, true);
        return () => {
            document.removeEventListener('keydown', onKeyDown, true);
            if (restoreRef.current instanceof HTMLElement) {
                restoreRef.current.focus();
            }
        };
    }, [open, onClose]);

    if (!open) return null;

    return (
        <div
            className="spk-drawer-backdrop"
            onMouseDown={(event) => {
                if (event.target === event.currentTarget) onClose?.();
            }}
        >
            <div className="spk-drawer" role="dialog" aria-modal="true" aria-labelledby={labelId} ref={panelRef}>
                <div className="spk-drawer-head">
                    <div>
                        <h2 id={labelId}>{title}</h2>
                        {subtitle ? <p>{subtitle}</p> : null}
                    </div>
                    <button type="button" className="spk-icon-button" onClick={onClose} aria-label="Close panel">
                        <X size={15} aria-hidden="true" />
                    </button>
                </div>
                <div className="spk-drawer-body">{children}</div>
                {footer ? <div className="spk-drawer-foot">{footer}</div> : null}
            </div>
        </div>
    );
}
