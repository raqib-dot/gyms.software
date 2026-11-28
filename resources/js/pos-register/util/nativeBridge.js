// @ts-check
//
// Thin wrappers over the Android till's WebView JS bridge
// (`window.AndroidPosBridgeNative`, registered by pos-android MainActivity).
//
// The React POS runs INSIDE the native till's WebView. The WebView itself
// cannot reach the LAN/receipt printer — the native app owns that socket — so
// for anything hardware (print, cash drawer) we hand off to the bridge when it
// exists. Every wrapper is a safe no-op in a plain browser (web POS) and
// returns a boolean so the caller can fall back to a server endpoint.

function bridge() {
    try {
        const b = (typeof window !== 'undefined') ? window.AndroidPosBridgeNative : null;
        return (b && typeof b === 'object') ? b : null;
    } catch (_e) {
        return null;
    }
}

/**
 * The bridge that prints and opens the drawer.
 *
 * On the gym till the card reader already answers to AndroidPosBridgeNative,
 * so printing has a bridge of its own, `window.GymPosPrinter`. A till app that
 * has no such bridge falls back to the shared one, where a method that is
 * missing simply reads as "this till cannot do that".
 */
function printBridge() {
    try {
        const own = (typeof window !== 'undefined') ? window.GymPosPrinter : null;
        if (own && typeof own === 'object') return own;
    } catch (_e) { /* noop */ }
    return bridge();
}

/** True when running inside the native till (the JS bridge is present). */
export function hasNativeBridge() {
    return !!bridge();
}

let printNudgeHandler = null;

/**
 * Say what prints the server's queued jobs on a till whose app does not fetch
 * them itself. The gym till app makes no calls to the site: the page is what
 * is signed in, so the page takes the jobs and hands them over one by one
 * (services/serverPrintJobs.js). One handler at a time: calling this again
 * replaces the last one.
 *
 * @param {(() => void)|null} handler
 */
export function onPrintNudge(handler) {
    printNudgeHandler = typeof handler === 'function' ? handler : null;
}

/**
 * Get the jobs the server has queued printed RIGHT NOW instead of at the next
 * heartbeat. Call this straight after an action that just created a
 * server-side print job (checkout, reprint, test, drawer) so the receipt
 * prints near-instantly. A till app that fetches its own jobs is told to
 * poll; on the gym till the page fetches them. Returns true if the nudge was
 * dispatched, false on a till that cannot print (the web POS).
 */
export function nudgePrintNow() {
    const b = printBridge();
    if (b && typeof b.pollPrintJobsNow === 'function') {
        try {
            b.pollPrintJobsNow();
            return true;
        } catch (_e) { /* noop */ }
    }
    if (printNudgeHandler && hasLocalPrint()) {
        try {
            printNudgeHandler();
            return true;
        } catch (_e) { /* noop */ }
    }
    return false;
}

/**
 * Fire the cash drawer instantly through the till's local printer kick — no
 * server round-trip, works offline. Returns true if the native kick was
 * dispatched; false (e.g. web POS) so the caller can fall back to the server
 * `/devices/cash-drawer/open` endpoint.
 *
 * @param {Record<string, unknown>} [payload]
 */
export function nativeOpenCashDrawer(payload) {
    const b = printBridge();
    if (b && typeof b.openCashDrawer === 'function') {
        try {
            // The gym till answers {"ok":false,...} when it has no printer to
            // kick the drawer through, so the caller can still try the server.
            const res = b.openCashDrawer(JSON.stringify(payload || {}));
            if (typeof res === 'string' && res !== '') {
                try {
                    return JSON.parse(res)?.ok !== false;
                } catch (_e) {
                    return true;
                }
            }
            return true;
        } catch (_e) { /* noop */ }
    }
    return false;
}

/**
 * True when the native till can accept a fully composed LOCAL print job
 * (persistent on-device queue + local render — the offline-capable path).
 * Old APKs lack the method, so callers fall back to the classic server queue.
 */
export function hasLocalPrint() {
    const b = printBridge();
    return !!(b && typeof b.printLocalJob === 'function');
}

/**
 * Hand a composed print job (receiptComposer.composeReceiptJob shape: html +
 * server-shape payload + client_ref/dedup_key/paper) to the native local
 * print queue. The native side persists it BEFORE returning, then renders +
 * prints with retry — so once this returns true the job survives reloads,
 * WAN loss and app restarts. Returns false (web POS / old APK / enqueue
 * error) so the caller can use the server path instead.
 *
 * @param {Record<string, unknown>} job
 */
export function nativePrintLocalJob(job) {
    const b = printBridge();
    if (b && typeof b.printLocalJob === 'function') {
        try {
            const res = b.printLocalJob(JSON.stringify(job || {}));
            if (typeof res === 'string' && res !== '') {
                try {
                    return JSON.parse(res)?.ok !== false;
                } catch (_e) {
                    return true;
                }
            }
            return true;
        } catch (_e) { /* noop */ }
    }
    return false;
}

/**
 * True when the native till runs the Stripe Terminal SDK and can collect a
 * card-present payment on a Bluetooth (mobile) reader such as the BBPOS
 * WisePad 3. Old APKs and plain browsers lack the method — those stations
 * simply can't take payments on a Bluetooth reader.
 */
export function hasNativeTerminal() {
    const b = bridge();
    return !!(b && typeof b.collectTerminalPayment === 'function');
}

/**
 * Current Bluetooth reader state straight from the native Terminal SDK:
 * `{ supported, connected, serial_number, battery_level, reader_label,
 * update_in_progress }`, or null when unavailable (web POS / old APK).
 */
export function nativeTerminalReaderStatus() {
    const b = bridge();
    if (b && typeof b.getTerminalReaderStatus === 'function') {
        try {
            const res = b.getTerminalReaderStatus();
            if (typeof res === 'string' && res !== '') {
                return JSON.parse(res);
            }
        } catch (_e) { /* noop */ }
    }
    return null;
}

/**
 * Hand a server-created card_present PaymentIntent to the native Terminal
 * SDK for collection on the paired Bluetooth reader. The native side answers
 * synchronously ({ok:false, message} when no reader is connected); payment
 * progress then streams back via 'ordello-native-terminal' CustomEvents
 * while the web POS keeps polling the server as the source of truth.
 *
 * @param {{client_secret: string, payment_intent_id: string, amount_minor?: number, currency?: string}} payload
 * @returns {{ok: boolean, message?: string}}
 */
export function nativeCollectTerminalPayment(payload) {
    const b = bridge();
    if (b && typeof b.collectTerminalPayment === 'function') {
        try {
            const res = b.collectTerminalPayment(JSON.stringify(payload || {}));
            if (typeof res === 'string' && res !== '') {
                try {
                    const parsed = JSON.parse(res);
                    return { ok: parsed?.ok !== false, message: parsed?.message || '' };
                } catch (_e) {
                    return { ok: true };
                }
            }
            return { ok: true };
        } catch (e) {
            return { ok: false, message: e?.message || 'Native terminal call failed.' };
        }
    }
    return { ok: false, message: 'This station cannot drive a Bluetooth card reader.' };
}

/** Cancel the native SDK's in-flight card collection (fire-and-forget). */
export function nativeCancelTerminalPayment() {
    const b = bridge();
    if (b && typeof b.cancelTerminalPayment === 'function') {
        try {
            b.cancelTerminalPayment();
            return true;
        } catch (_e) { /* noop */ }
    }
    return false;
}

/**
 * Push the receipt branding (company block + logo data: URL + paper size)
 * into the native till's on-disk cache so LOCAL prints stay branded across
 * restarts and fully offline boots. Fire-and-forget.
 *
 * @param {Record<string, unknown>|null} branding
 */
export function nativeUpdateBrandingCache(branding) {
    const b = printBridge();
    if (b && typeof b.updateBrandingCache === 'function' && branding && typeof branding === 'object') {
        try {
            b.updateBrandingCache(JSON.stringify(branding));
            return true;
        } catch (_e) { /* noop */ }
    }
    return false;
}

/**
 * Tell the native till which printer this register prints to, straight after
 * somebody picks one under Devices. (At start-up the till learns it from the
 * `printer` entry of the branding block above.) Pass null when the register
 * is no longer set to print anywhere.
 *
 * @param {{name?: string, address?: string, connection_type?: string}|null} printer
 */
export function nativeSetReceiptPrinter(printer) {
    const b = printBridge();
    if (b && typeof b.setReceiptPrinter === 'function') {
        try {
            b.setReceiptPrinter(JSON.stringify(printer && typeof printer === 'object' ? printer : null));
            return true;
        } catch (_e) { /* noop */ }
    }
    return false;
}

/**
 * True when the native till can look for printers on the gym's network. A web
 * page cannot, and a till app from before 1.0.10 lacks the method, so those
 * tills add a printer by typing its address.
 */
export function hasPrinterScan() {
    const b = printBridge();
    return !!(b && typeof b.scanForPrinters === 'function');
}

/**
 * Start a search of the till's own network for receipt printers. The native
 * side answers at once and the printers arrive a few seconds later through
 * onNativePrinterScan(). It only opens and drops a connection to each
 * address, so no printer is sent anything to print.
 *
 * @param {{skip?: string[]}} [options] skip — addresses of the printers already
 *   set up, which are not tried again
 * @returns {{ok: boolean, error?: string}} error is 'no_network',
 *   'scan_in_progress', or 'unsupported' on a till that cannot search
 */
export function nativeScanForPrinters(options) {
    const b = printBridge();
    if (b && typeof b.scanForPrinters === 'function') {
        try {
            const res = b.scanForPrinters(JSON.stringify(options || {}));
            if (typeof res === 'string' && res !== '') {
                const parsed = JSON.parse(res);
                return { ok: parsed?.ok !== false, error: String(parsed?.error || '') };
            }
            return { ok: true };
        } catch (_e) {
            return { ok: false, error: 'exception' };
        }
    }
    return { ok: false, error: 'unsupported' };
}

let printerScanHandler = null;
let printerScanListening = false;

/**
 * Hear what a search for printers found. It arrives as a
 * 'gym-pos-printer-scan' CustomEvent whose detail is `{status: 'done'|'failed',
 * subnets: string[], printers: [{host, port, address, make, model}]}`. One
 * handler at a time: calling this again replaces the last one.
 *
 * @param {(detail: Record<string, any>) => void} handler
 */
export function onNativePrinterScan(handler) {
    printerScanHandler = typeof handler === 'function' ? handler : null;
    if (printerScanListening || typeof window === 'undefined') return;
    printerScanListening = true;
    window.addEventListener('gym-pos-printer-scan', (event) => {
        try {
            if (printerScanHandler && event?.detail) printerScanHandler(event.detail);
        } catch (_e) { /* noop */ }
    });
}

/**
 * True when the till app can move a printer it found on a factory network
 * onto the gym's network. Tills from before 1.0.13 cannot.
 */
export function hasPrinterAdopt() {
    const b = printBridge();
    return !!(b && typeof b.adoptPrinter === 'function');
}

/**
 * Move a printer the search found on a factory network (192.168.123.100,
 * say) onto this network. The till app switches it to DHCP through its own
 * settings page, restarts it and looks for it again. Answers at once; the
 * outcome arrives through onNativePrinterAdopt() up to a minute later.
 *
 * @param {{host: string, skip?: string[]}} options host — the printer to
 *   move; skip — addresses of the printers already set up, left alone by the
 *   search afterwards
 * @returns {{ok: boolean, error?: string}} error is 'no_network',
 *   'scan_in_progress', or 'unsupported' on a till that cannot do it
 */
export function nativeAdoptPrinter(options) {
    return callPrintBridge('adoptPrinter', options);
}

/**
 * Hear how moving a printer went: a 'gym-pos-printer-adopt' CustomEvent
 * whose detail is `{status: 'done', host, port, address, make, model}` or
 * `{status: 'failed', error: 'no_root' | 'unsupported_printer' |
 * 'not_found_after' | 'exception'}`. One handler at a time.
 *
 * @param {(detail: Record<string, any>) => void} handler
 */
export function onNativePrinterAdopt(handler) {
    listenOnce('gym-pos-printer-adopt', 'adopt', handler);
}

/** True when the till app can say whether each printer is reachable right now. Tills from before 1.0.13 cannot. */
export function hasPrinterCheck() {
    const b = printBridge();
    return !!(b && typeof b.checkPrinters === 'function');
}

/**
 * Ask whether each printer can be reached. The till app connects to each
 * print port and drops the connection, sending nothing. Answers at once; the
 * result arrives through onNativePrinterStatus() a second or two later.
 *
 * @param {string[]} addresses
 * @returns {{ok: boolean, error?: string}}
 */
export function nativeCheckPrinters(addresses) {
    return callPrintBridge('checkPrinters', { addresses: Array.isArray(addresses) ? addresses : [] });
}

/**
 * Hear a connectivity check: a 'gym-pos-printer-status' CustomEvent whose
 * detail is `{status: 'done', printers: [{address, online}]}`. Bluetooth
 * printers are not on the network and are left out. One handler at a time.
 *
 * @param {(detail: Record<string, any>) => void} handler
 */
export function onNativePrinterStatus(handler) {
    listenOnce('gym-pos-printer-status', 'status', handler);
}

/** Call a bridge method that answers {"ok", "error"}; 'unsupported' when the till app lacks it. */
function callPrintBridge(method, payload) {
    const b = printBridge();
    if (b && typeof b[method] === 'function') {
        try {
            const res = b[method](JSON.stringify(payload || {}));
            if (typeof res === 'string' && res !== '') {
                const parsed = JSON.parse(res);
                return { ok: parsed?.ok !== false, error: String(parsed?.error || '') };
            }
            return { ok: true };
        } catch (_e) {
            return { ok: false, error: 'exception' };
        }
    }
    return { ok: false, error: 'unsupported' };
}

const eventHandlers = {};
const eventListening = {};

/** One handler per event: calling again replaces the last. The window listener is added once. */
function listenOnce(eventName, key, handler) {
    eventHandlers[key] = typeof handler === 'function' ? handler : null;
    if (eventListening[key] || typeof window === 'undefined') return;
    eventListening[key] = true;
    window.addEventListener(eventName, (event) => {
        try {
            if (eventHandlers[key] && event?.detail) eventHandlers[key](event.detail);
        } catch (_e) { /* noop */ }
    });
}

let printEventHandler = null;
let printEventListening = false;

/**
 * Hear how the native till's print jobs and drawer kicks went. They arrive as
 * 'gym-pos-print' CustomEvents whose detail is `{type: 'job'|'drawer',
 * status: 'printed'|'retrying'|'failed'|'opened', printer, error, attempt}`,
 * plus `id`, `job_type` and `client_ref` for a job. One handler at a time:
 * calling this again replaces the last one.
 *
 * @param {(detail: Record<string, any>) => void} handler
 */
export function onNativePrintEvent(handler) {
    printEventHandler = typeof handler === 'function' ? handler : null;
    if (printEventListening || typeof window === 'undefined') return;
    printEventListening = true;
    window.addEventListener('gym-pos-print', (event) => {
        try {
            if (printEventHandler && event?.detail) printEventHandler(event.detail);
        } catch (_e) { /* noop */ }
    });
}

/**
 * The tablet app itself, `window.GymKioskApp`, as distinct from the printer
 * and card reader it carries. A plain browser has none.
 */
function kioskAppBridge() {
    try {
        const b = (typeof window !== 'undefined') ? window.GymKioskApp : null;
        return (b && typeof b === 'object') ? b : null;
    } catch (_e) {
        return null;
    }
}

/**
 * True when Sign out can send this tablet back to its three-word pairing
 * screen. A browser, and a tablet app from before 1.0.11, sign out the
 * ordinary way and are left on the site's sign-in page.
 */
export function hasKioskSignOut() {
    const b = kioskAppBridge();
    return !!(b && typeof b.signOut === 'function');
}

/**
 * Send the tablet back to its pairing screen. The app forgets the gym and
 * clears its cookies, so sign out of the site first; the page is gone a
 * moment after this returns. Returns false when there is no app to ask.
 */
export function nativeSignOutKiosk() {
    const b = kioskAppBridge();
    if (b && typeof b.signOut === 'function') {
        try {
            b.signOut();
            return true;
        } catch (_e) { /* noop */ }
    }
    return false;
}
