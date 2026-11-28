import React, { useEffect, useRef } from 'react';
import { X } from 'lucide-react';

export const CURRENCY_SYMBOLS = { GBP: '£', USD: '$', EUR: '€', AUD: 'A$', CAD: 'C$' };

export const formatNumber = (value) => Number(value ?? 0).toLocaleString('en-GB');

export const formatMoney = (value, currency = 'GBP') => {
    const amount = Number(value ?? 0);
    const symbol = CURRENCY_SYMBOLS[currency];
    const formatted = amount.toLocaleString('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    return symbol ? `${symbol}${formatted}` : `${currency} ${formatted}`;
};

export const formatDate = (iso) => {
    if (!iso) return '—';
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return '—';
    return date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
};

export const formatDateTime = (iso) => {
    if (!iso) return '—';
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return '—';
    return date.toLocaleString('en-GB', {
        day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
    });
};

export const relativeTime = (iso) => {
    if (!iso) return '';
    const then = new Date(iso).getTime();
    if (Number.isNaN(then)) return '';
    const seconds = Math.max(0, Math.round((Date.now() - then) / 1000));
    if (seconds < 60) return 'just now';
    const minutes = Math.round(seconds / 60);
    if (minutes < 60) return `${minutes} min ago`;
    const hours = Math.round(minutes / 60);
    if (hours < 24) return `${hours} hour${hours === 1 ? '' : 's'} ago`;
    const days = Math.round(hours / 24);
    if (days < 30) return `${days} day${days === 1 ? '' : 's'} ago`;
    return formatDate(iso);
};

export const STATUS_META = {
    draft: { label: 'Draft', tone: 'neutral' },
    active: { label: 'Active', tone: 'green' },
    trial: { label: 'Trial', tone: 'purple' },
    inactive: { label: 'Inactive', tone: 'neutral' },
    legacy: { label: 'Legacy', tone: 'amber' },
    archived: { label: 'Archived', tone: 'neutral' },
};

export const usageTone = (percent) => {
    if (percent === null || percent === undefined) return '';
    if (percent >= 90) return 'is-red';
    if (percent >= 75) return 'is-amber';
    return '';
};

/**
 * Right-hand slide-over drawer with focus trap, Escape handling and focus
 * restoration — mirrors the behaviour of the shared ConfirmationModal.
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
            className="epk-drawer-backdrop"
            onMouseDown={(event) => {
                if (event.target === event.currentTarget) onClose?.();
            }}
        >
            <div className="epk-drawer" role="dialog" aria-modal="true" aria-labelledby={labelId} ref={panelRef}>
                <div className="epk-drawer-head">
                    <div>
                        <h2 id={labelId}>{title}</h2>
                        {subtitle ? <p>{subtitle}</p> : null}
                    </div>
                    <button type="button" className="epk-icon-button" onClick={onClose} aria-label="Close drawer">
                        <X size={15} aria-hidden="true" />
                    </button>
                </div>
                <div className="epk-drawer-body">{children}</div>
                {footer ? <div className="epk-drawer-foot">{footer}</div> : null}
            </div>
        </div>
    );
}
