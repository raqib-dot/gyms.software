// @ts-check
import React from 'react';
import { useScannerStatus } from '../hooks/useScannerStatus.js';

/**
 * "Is the reader plugged in?", on the member card scan.
 *
 * The scan has no text box — the card is read by a USB barcode reader and
 * nothing else — so a cashier holding a member's phone under a dead reader
 * would otherwise get no signal at all, just a screen that never responds.
 *
 * Three honest states, and the third matters: on the web POS we cannot see USB
 * devices, so we say "hold it under the reader" rather than inventing a
 * verdict. Only the native till claims a reader is or is not there, and when
 * it is, it names it — a cashier can check that against the thing on the
 * counter.
 */
export default function ScannerStatus() {
    const { supported, connected, name } = useScannerStatus();

    const state = !supported ? 'unknown' : (connected ? 'ready' : 'missing');
    const label = {
        ready: name ? `Scanner ready — ${name}` : 'Scanner ready',
        missing: 'No barcode reader detected — check the USB cable',
        unknown: 'Hold the member’s card under the barcode reader',
    }[state];

    return (
        <div
            className={`pos-react-scanstate pos-react-scanstate--${state}`}
            role="status"
            aria-live="polite"
        >
            <span className="pos-react-scanstate__dot" aria-hidden="true" />
            <span>{label}</span>
        </div>
    );
}
