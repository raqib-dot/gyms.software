import React, { useEffect, useRef } from 'react';
import { X } from 'lucide-react';
import { Spinner } from './ui.jsx';

const FOCUSABLE = 'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])';

/**
 * Accessible confirmation dialog: focus is trapped while open, Escape cancels,
 * and focus returns to the triggering control on close.
 */
export default function ConfirmationModal({
    open,
    title,
    tone = 'primary',
    confirmLabel = 'Confirm',
    confirmDisabled = false,
    loading = false,
    onCancel,
    onConfirm,
    children,
}) {
    const dialogRef = useRef(null);
    const restoreFocusRef = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        restoreFocusRef.current = document.activeElement;

        const dialog = dialogRef.current;
        const firstButton = dialog?.querySelector('[data-autofocus]') || dialog?.querySelector(FOCUSABLE);
        firstButton?.focus();

        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                onCancel?.();
                return;
            }

            if (event.key !== 'Tab' || !dialog) {
                return;
            }

            const focusable = Array.from(dialog.querySelectorAll(FOCUSABLE))
                .filter((el) => !el.disabled && el.offsetParent !== null);
            if (focusable.length === 0) {
                return;
            }

            const first = focusable[0];
            const last = focusable[focusable.length - 1];

            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        };

        document.addEventListener('keydown', onKeyDown);

        return () => {
            document.removeEventListener('keydown', onKeyDown);
            if (restoreFocusRef.current instanceof HTMLElement) {
                restoreFocusRef.current.focus();
            }
        };
    }, [open, onCancel]);

    if (!open) {
        return null;
    }

    return (
        <div className="sys-dialog-backdrop" role="presentation" onMouseDown={(event) => {
            if (event.target === event.currentTarget) {
                onCancel?.();
            }
        }}>
            <section className="sys-dialog" role="dialog" aria-modal="true" aria-labelledby="sys-dialog-title" ref={dialogRef}>
                <header>
                    <h2 id="sys-dialog-title">{title}</h2>
                    <button type="button" aria-label="Close dialog" onClick={onCancel}>
                        <X size={17} aria-hidden="true" />
                    </button>
                </header>
                <div className="sys-dialog-body">{children}</div>
                <footer>
                    <button type="button" className="sys-button" onClick={onCancel} disabled={loading}>
                        Cancel
                    </button>
                    <button
                        type="button"
                        data-autofocus
                        className={tone === 'danger' ? 'sys-button-danger is-solid' : 'sys-button sys-button-primary'}
                        onClick={onConfirm}
                        disabled={loading || confirmDisabled}
                    >
                        {loading ? <Spinner size={14} /> : null}
                        {confirmLabel}
                    </button>
                </footer>
            </section>
        </div>
    );
}
