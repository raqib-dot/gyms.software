// @ts-check
//
// The till's barcode reader.
//
// A member card is read by a USB HID scanner and NOTHING else — there is no
// text box for it on the register. Two jobs live here:
//
//  1. CAPTURE. A wedge scanner is a keyboard: it types the token very fast and
//     usually presses Enter. Capturing that from `window` rather than from a
//     focused <input> is what lets the text box go away — nothing has to hold
//     focus, and on a touch till nothing can raise the on-screen keyboard.
//  2. PRESENCE. Without a text box, a reader that is unplugged or asleep looks
//     identical to one that is working, so the screen has to be able to say
//     which. Only the native till knows (Android enumerates its input devices);
//     a plain browser honestly cannot, and says so rather than guessing.


/** @typedef {{supported: boolean, connected: boolean, name: string|null}} ScannerStatus */

/** The native till's bridge, or null in a plain browser. */
function bridge() {
    try {
        const b = (typeof window !== 'undefined') ? window.AndroidPosBridgeNative : null;
        return (b && typeof b === 'object') ? b : null;
    } catch (_e) {
        return null;
    }
}

/**
 * What the till knows about its reader right now.
 *
 * `supported:false` means "we cannot see USB from here" (web POS) — NOT "no
 * scanner". The caller must not render that as a fault; a wedge scanner still
 * works perfectly, we just cannot enumerate it.
 *
 * @returns {ScannerStatus}
 */
export function readScannerStatus() {
    const b = bridge();
    if (!b || typeof b.getScannerStatus !== 'function') {
        return { supported: false, connected: false, name: null };
    }
    try {
        const parsed = JSON.parse(b.getScannerStatus());
        return {
            supported: true,
            connected: !!parsed?.connected,
            name: parsed?.name ? String(parsed.name) : null,
        };
    } catch (_e) {
        return { supported: false, connected: false, name: null };
    }
}

/**
 * Subscribe to plug/unplug. The native shell pushes `ordello-pos-scanner`
 * whenever an input device is added, removed or changed.
 *
 * @param {(status: ScannerStatus) => void} onChange
 * @returns {() => void} unsubscribe
 */
export function subscribeScannerStatus(onChange) {
    if (typeof window === 'undefined') return () => {};
    const handler = (event) => {
        const detail = event?.detail;
        if (!detail || typeof detail !== 'object') return;
        onChange({
            supported: true,
            connected: !!detail.connected,
            name: detail.name ? String(detail.name) : null,
        });
    };
    window.addEventListener('ordello-pos-scanner', handler);
    return () => window.removeEventListener('ordello-pos-scanner', handler);
}

/**
 * A keystroke buffer that recognises a wedge scan and keeps it away from
 * everything else on the screen.
 *
 * A card token is `cqr1.…` / `bcq1.…`, so the FIRST character of a scan is
 * always a letter. `isKeypadKey` lets a caller that owns a numeric keypad (the
 * checkout tender screen) declare which keys are legitimately its own: the
 * buffer only wakes on a printable character that is NOT one of those, and
 * from then until Enter (or a short idle) it consumes the whole burst. So a
 * scan can never leak digits into an amount field, and Enter finishes the scan
 * instead of the sale.
 *
 * A human pressing one stray letter buffers a character or two; the idle timer
 * fires and `minLength` throws it away.
 *
 * The idle wait is a FALLBACK, not the normal path. A card token ends in a
 * fixed 43-character signature, so the moment the buffer is a whole one nothing
 * more can belong to it and the scan is submitted on sight — waiting for Enter
 * or a pause is dead time a customer feels at the counter.
 *
 * @param {{
 *   onScan: (token: string) => void,
 *   isKeypadKey?: (key: string) => boolean,
 *   minLength?: number,
 *   idleMs?: number,
 *   onStart?: () => void,
 * }} options
 */
export function createWedgeBuffer({ onScan, isKeypadKey, minLength = 8, idleMs = 140, onStart }) {
    let chars = '';
    let timer = null;
    // When a submit fired on the last CHARACTER of a complete token, the
    // reader's trailing Enter still has to arrive somewhere. Left unclaimed at
    // the tender screen it reaches the keypad handler and completes the sale —
    // the exact fault the capture exists to prevent. So a submit briefly owns
    // the Enter that follows it.
    let submittedAt = 0;
    const TRAILING_ENTER_MS = 400;

    const reset = () => {
        if (timer) clearTimeout(timer);
        timer = null;
        chars = '';
    };

    const submit = () => {
        const token = chars.trim();
        reset();
        submittedAt = Date.now();
        if (token.length < minLength) return;
        onScan(token);
    };

    // Readers that send no trailing Enter are submitted on the idle edge: the
    // buffer goes when no further character has arrived for idleMs.
    const armIdle = () => {
        if (timer) clearTimeout(timer);
        timer = setTimeout(submit, idleMs);
    };

    return {
        /**
         * @param {KeyboardEvent} e
         * @returns {boolean} true when the key belonged to a scan and the
         *          caller must not process it further.
         */
        handleKey(e) {
            if (e.ctrlKey || e.metaKey || e.altKey) return false;
            const printable = typeof e.key === 'string' && e.key.length === 1;

            if (chars !== '') {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    submit();
                    return true;
                }
                if (e.key === 'Escape') {
                    e.preventDefault();
                    reset();
                    return true;
                }
                if (printable) {
                    e.preventDefault();
                    chars += e.key;
                    armIdle();
                    return true;
                }
                return false;
            }

            if (printable && !(isKeypadKey ? isKeypadKey(e.key) : false)) {
                e.preventDefault();
                chars = e.key;
                if (onStart) onStart();
                armIdle();
                return true;
            }

            // The tail of a scan we already submitted.
            if (e.key === 'Enter' && submittedAt && Date.now() - submittedAt < TRAILING_ENTER_MS) {
                submittedAt = 0;
                e.preventDefault();
                return true;
            }

            return false;
        },
        reset,
    };
}
