// @ts-check
import React, { memo, useCallback, useEffect, useRef } from 'react';

/**
 * Fast React PIN keypad. Drop-in replacement for the classic Livewire
 * `shift-keypad.blade.php` whose digit presses are debounced for 520ms to
 * dodge double-tap and round-trip the value to Livewire. None of that is
 * needed in React:
 *
 *   - State is local, no server round-trip per digit.
 *   - No `markShiftPinActionHandled` 520ms throttle — pressing the same
 *     key twice in rapid succession just appends two digits.
 *   - Each button is `React.memo`'d so pressing one digit only re-renders
 *     that button (for the active-pulse class) and the dot pill, not all
 *     ten keys.
 *   - Auto-submits when the PIN reaches the configured length (matches
 *     the typical 4–6 digit cashier PIN). Caller can disable that by
 *     passing autoSubmit={false}.
 *
 * Props:
 *   value          — string of digits
 *   onChange       — (next: string) => void
 *   onSubmit       — () => void (fires when Enter / Sign in is tapped)
 *   length         — expected PIN length (default 4)
 *   busy           — disables interaction (e.g. while verifying)
 *   submitLabel    — text on the submit button
 *   autoSubmit     — auto-fire onSubmit when value.length === length
 */
export default function ShiftPinKeypad({
    value = '',
    onChange,
    onSubmit,
    length = 4,
    busy = false,
    submitLabel = 'Sign in',
    autoSubmit = true,
    title = '',
    subtitle = '',
    error = null,
}) {
    const valueRef = useRef(value);
    valueRef.current = value;

    const appendDigit = useCallback((digit) => {
        const cur = valueRef.current || '';
        if (cur.length >= length) return;
        const next = `${cur}${digit}`.slice(0, length);
        onChange?.(next);
    }, [length, onChange]);

    const backspace = useCallback(() => {
        const cur = valueRef.current || '';
        onChange?.(cur.slice(0, -1));
    }, [onChange]);

    const clear = useCallback(() => {
        onChange?.('');
    }, [onChange]);

    // Auto-submit when PIN is complete. Fires on the NEXT tick so React has
    // already committed the final dot before the submit handler runs.
    useEffect(() => {
        if (!autoSubmit || busy) return;
        if (value.length === length && length > 0) {
            const t = window.setTimeout(() => {
                onSubmit?.();
            }, 80);
            return () => window.clearTimeout(t);
        }
        return undefined;
    }, [value, length, autoSubmit, busy, onSubmit]);

    // Physical keyboard support — useful for desktop testing and accessibility.
    useEffect(() => {
        const handler = (e) => {
            if (busy) return;
            if (e.key >= '0' && e.key <= '9') {
                appendDigit(e.key);
                e.preventDefault();
            } else if (e.key === 'Backspace') {
                backspace();
                e.preventDefault();
            } else if (e.key === 'Enter') {
                onSubmit?.();
                e.preventDefault();
            } else if (e.key === 'Escape') {
                clear();
                e.preventDefault();
            }
        };
        window.addEventListener('keydown', handler);
        return () => window.removeEventListener('keydown', handler);
    }, [appendDigit, backspace, clear, onSubmit, busy]);

    return (
        <div className="pos-react-pin">
            {title && (
                <header className="pos-react-pin__head">
                    <h2>{title}</h2>
                    {subtitle && <p>{subtitle}</p>}
                </header>
            )}

            <PinDots length={length} filled={value.length} />

            {error && <div className="pos-react-pin__error" role="alert">{error}</div>}

            <div className="pos-react-pin__grid" aria-label="PIN keypad">
                {[1, 2, 3, 4, 5, 6, 7, 8, 9].map((n) => (
                    <PinKey key={n} digit={n} onPress={appendDigit} disabled={busy} />
                ))}
                <button
                    type="button"
                    className="pos-react-pin__key pos-react-pin__key--secondary pos-react-pin__key--clear"
                    onClick={clear}
                    disabled={busy}
                    aria-label="Clear"
                >
                    Clear
                </button>
                <PinKey digit={0} onPress={appendDigit} disabled={busy} />
                <button
                    type="button"
                    className="pos-react-pin__key pos-react-pin__key--secondary"
                    onClick={backspace}
                    disabled={busy}
                    aria-label="Backspace"
                >
                    <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                        <path d="M21 4H8l-7 8 7 8h13a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2Z" />
                        <line x1="18" y1="9" x2="12" y2="15" />
                        <line x1="12" y1="9" x2="18" y2="15" />
                    </svg>
                </button>
            </div>

            <button
                type="button"
                className="pos-react-btn pos-react-btn--primary pos-react-pin__submit"
                onClick={() => onSubmit?.()}
                disabled={busy || value.length === 0}
            >
                {busy
                    ? <><span className="pos-react-pin__spinner" aria-hidden="true" />Verifying…</>
                    : submitLabel}
            </button>
        </div>
    );
}

/**
 * One digit button. Memoized so a tap on "1" doesn't re-render "2"–"9".
 */
const PinKey = memo(function PinKey({ digit, onPress, disabled }) {
    return (
        <button
            type="button"
            className="pos-react-pin__key"
            onClick={() => onPress(digit)}
            disabled={disabled}
            aria-label={`Enter digit ${digit}`}
        >
            {digit}
        </button>
    );
});

/**
 * The filled-dot pill. Memoized so it only re-renders when filled-count or
 * length changes (it would otherwise re-render on every parent render).
 */
const PinDots = memo(function PinDots({ length, filled }) {
    return (
        <div className="pos-react-pin__dots" aria-hidden="true">
            {Array.from({ length }).map((_, i) => {
                const state = i < filled ? 'is-filled' : (i === filled ? 'is-active' : '');
                return <span key={i} className={`pos-react-pin__dot ${state}`} />;
            })}
        </div>
    );
});
