// @ts-check
import { useEffect, useRef } from 'react';
import { createWedgeBuffer } from '../util/scanner.js';

/**
 * Capture a barcode-reader burst from `window` and hand over the token.
 *
 * This is what lets the member QR scan have no text box. A wedge reader types
 * into whatever holds focus; by listening at the window instead we need
 * nothing focused at all — which on a touch till also means the on-screen
 * keyboard can never appear over the scan.
 *
 * Keys are ignored while a real field owns focus, so this never eats a
 * cashier's typing in the search or quick-add boxes elsewhere on the screen.
 *
 * @param {boolean} enabled
 * @param {(token: string) => void} onScan
 */
export function useWedgeScan(enabled, onScan) {
    const onScanRef = useRef(onScan);
    onScanRef.current = onScan;

    useEffect(() => {
        if (!enabled) return undefined;

        const buffer = createWedgeBuffer({ onScan: (token) => onScanRef.current(token) });

        const onKeyDown = (e) => {
            const t = e.target;
            const inField = t && (
                t.tagName === 'INPUT' || t.tagName === 'TEXTAREA'
                || t.tagName === 'SELECT' || t.isContentEditable
            );
            if (inField) return;
            buffer.handleKey(e);
        };

        window.addEventListener('keydown', onKeyDown);

        return () => {
            window.removeEventListener('keydown', onKeyDown);
            buffer.reset();
        };
    }, [enabled]);
}
