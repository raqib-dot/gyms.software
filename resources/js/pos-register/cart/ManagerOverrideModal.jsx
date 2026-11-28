// @ts-check
import React, { useEffect, useRef, useState } from 'react';
import { ShieldAlert } from 'lucide-react';
import { useStore } from '../hooks/useStore.js';

/**
 * ManagerOverrideModal — PIN keypad gating sensitive cashier ops.
 *
 * Reads its open state from `state.managerOverride.open`. The slice
 * holds the pending Promise resolver, so the caller (e.g. the
 * Discount modal) can `await store.managerOverride.requireOverride()`
 * and continue / abort based on the result.
 *
 * On-screen keypad — works the same on touch screens as on desktop —
 * plus keyboard support (digits 0-9, Backspace, Enter, Esc).
 *
 * Keeps the actual PIN string in local state so it never lands in
 * the global store (defence in depth — Zustand can be inspected via
 * dev tools).
 */
export default function ManagerOverrideModal() {
    const open = useStore((s) => s.managerOverride?.open);
    const submitting = useStore((s) => s.managerOverride?.submitting);
    const error = useStore((s) => s.managerOverride?.error);
    const reason = useStore((s) => s.managerOverride?.reason);
    const cancel = useStore((s) => s.managerOverride?.cancel);
    const submitPin = useStore((s) => s.managerOverride?.submitPin);

    const [pin, setPin] = useState('');
    const containerRef = useRef(null);

    // Clear the PIN buffer every time the modal opens / closes so a
    // previous attempt's digits don't carry over.
    useEffect(() => {
        setPin('');
    }, [open]);

    // Keyboard support — digits, backspace, enter, esc.
    useEffect(() => {
        if (!open) return undefined;
        const onKey = (e) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                cancel?.();
                return;
            }
            if (e.key === 'Enter') {
                e.preventDefault();
                if (pin.length >= 4) submitPin?.(pin);
                return;
            }
            if (e.key === 'Backspace') {
                e.preventDefault();
                setPin((p) => p.slice(0, -1));
                return;
            }
            if (/^\d$/.test(e.key)) {
                e.preventDefault();
                setPin((p) => (p.length < 8 ? p + e.key : p));
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [open, pin, submitPin, cancel]);

    // Auto-focus the container so the keyboard listener has the user's
    // attention without forcing them to tap the on-screen keypad first.
    useEffect(() => {
        if (open && containerRef.current) {
            containerRef.current.focus({ preventScroll: true });
        }
    }, [open]);

    if (!open) return null;

    const append = (digit) => {
        if (submitting) return;
        setPin((p) => (p.length < 8 ? p + digit : p));
    };
    const backspace = () => {
        if (submitting) return;
        setPin((p) => p.slice(0, -1));
    };
    const submit = () => {
        if (pin.length < 4 || submitting) return;
        submitPin?.(pin);
    };

    const masked = '•'.repeat(pin.length).padEnd(4, '·');

    return (
        <div
            className="pos-react-modal pos-react-manager-override"
            role="dialog"
            aria-modal="true"
            aria-label="Manager PIN required"
            ref={containerRef}
            tabIndex={-1}
        >
            <div className="pos-react-modal__backdrop" onClick={() => cancel?.()} />
            <div className="pos-react-modal__panel pos-react-manager-override__panel">
                <header className="pos-react-modal__header">
                    <div className="pos-react-manager-override__title">
                        <ShieldAlert aria-hidden="true" size={20} strokeWidth={2.2} />
                        <h2>Manager approval needed</h2>
                    </div>
                    <button type="button" onClick={() => cancel?.()} aria-label="Close">✕</button>
                </header>

                {reason && (
                    <p className="pos-react-manager-override__reason">{reason}</p>
                )}

                <div className="pos-react-manager-override__display" aria-live="polite">
                    <span className="pos-react-manager-override__pin">{masked}</span>
                    <span className="pos-react-manager-override__hint">
                        {pin.length === 0
                            ? 'Enter a manager PIN'
                            : `${pin.length} digit${pin.length === 1 ? '' : 's'} entered`}
                    </span>
                </div>

                {error && (
                    <div className="pos-react-manager-override__error" role="alert">
                        {error}
                    </div>
                )}

                {/* 3x4 keypad — 1-9, then [back] 0 [submit]. Matches the
                    shift-open keypad's tap targets so muscle memory
                    carries across. */}
                <div className="pos-react-manager-override__keypad" role="group" aria-label="PIN keypad">
                    {['1', '2', '3', '4', '5', '6', '7', '8', '9'].map((d) => (
                        <button
                            key={d}
                            type="button"
                            className="pos-react-manager-override__key"
                            onClick={() => append(d)}
                            disabled={submitting}
                            aria-label={`Digit ${d}`}
                        >
                            {d}
                        </button>
                    ))}
                    <button
                        type="button"
                        className="pos-react-manager-override__key pos-react-manager-override__key--back"
                        onClick={backspace}
                        disabled={submitting || pin.length === 0}
                        aria-label="Delete last digit"
                    >
                        ⌫
                    </button>
                    <button
                        type="button"
                        className="pos-react-manager-override__key"
                        onClick={() => append('0')}
                        disabled={submitting}
                        aria-label="Digit 0"
                    >
                        0
                    </button>
                    <button
                        type="button"
                        className="pos-react-manager-override__key pos-react-manager-override__key--submit"
                        onClick={submit}
                        disabled={pin.length < 4 || submitting}
                        aria-label="Submit PIN"
                    >
                        {submitting ? '…' : '✓'}
                    </button>
                </div>

                <div className="pos-react-modal__actions">
                    <button type="button" className="pos-react-btn" onClick={() => cancel?.()} disabled={submitting}>
                        Cancel
                    </button>
                </div>
            </div>
        </div>
    );
}
