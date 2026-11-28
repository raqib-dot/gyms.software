// @ts-check
import React from 'react';
import { useStore } from '../hooks/useStore.js';

const KEYS = [
    ['1', '2', '3'],
    ['4', '5', '6'],
    ['7', '8', '9'],
    ['.', '0', '⌫'],
];

// Short tap pulse — confirms each press on a noisy counter where the click
// sound is lost. Best-effort: silently absent on browsers/devices without the
// Vibration API (most desktops, iOS Safari) and harmless where present.
function tapFeedback() {
    try {
        if (typeof window !== 'undefined' && window.matchMedia
            && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }
        if (typeof navigator !== 'undefined' && typeof navigator.vibrate === 'function') {
            navigator.vibrate(12);
        }
    } catch (_e) { /* vibration is a nicety, never let it break a tap */ }
}

export default function PaymentKeypad() {
    const appendDigit = useStore((s) => s.checkout.appendDigit);
    const appendDot = useStore((s) => s.checkout.appendDot);
    const backspace = useStore((s) => s.checkout.backspace);
    const clearAmount = useStore((s) => s.checkout.clearAmount);

    function press(key) {
        tapFeedback();
        if (key === '.') return appendDot();
        if (key === '⌫') return backspace();
        return appendDigit(key);
    }

    return (
        <div className="pos-react-keypad" role="group" aria-label="Payment keypad" data-testid="pos-checkout-keypad">
            {KEYS.flat().map((key) => (
                <button
                    key={key}
                    type="button"
                    className="pos-react-keypad__key"
                    onClick={() => press(key)}
                    aria-label={key === '⌫' ? 'Delete last digit' : key}
                >
                    {key}
                </button>
            ))}
            <button
                type="button"
                className="pos-react-keypad__key pos-react-keypad__key--wide"
                onClick={() => { tapFeedback(); clearAmount(); }}
            >
                Clear
            </button>
        </div>
    );
}
