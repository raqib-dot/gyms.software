// @ts-check
//
// The Bluetooth card reader paired with this tablet.
//
// A handheld reader — a BBPOS WisePad 3 — has no connection of its own. It
// talks over Bluetooth to the Stripe Terminal SDK inside the Android app, and
// that SDK is the only thing that can ask it for a card; Stripe will not take
// a payment command for one. So the server creates the PaymentIntent and stays
// the authority on whether money moved, and the app collects it.
//
// Two jobs live here because the native side cannot do either:
//
//  - Connection tokens. Getting one means an authenticated call to this gym's
//    own site, and the page is the thing that is signed in — a till holds a
//    staff session, a kiosk holds its token and secret. So when the SDK wants
//    a token it asks the page, through window.__gymCardReader.
//  - Registering the reader. Stripe does not create a reader object for a
//    handheld until the SDK attaches it to a location, which happens the first
//    time the tablet connects. The app says so, and the page tells the server,
//    which is how the reader turns up in Gym Settings at all.
//
// Everything is a safe no-op in a plain browser, so the web till and a
// check-out kiosk import this without caring.

/** The native object, under either name the app registers it as. */
function bridge() {
    try {
        if (typeof window === 'undefined') return null;
        const b = window.GymCardReader || window.AndroidPosBridgeNative;
        return (b && typeof b === 'object') ? b : null;
    } catch (_e) {
        return null;
    }
}

/**
 * Tell the app which reader this terminal is allowed to hold.
 *
 * The tablet remembers its pairing in its own storage and reconnects to that
 * serial on sight, so taking a reader off a terminal here had no effect on the
 * tablet: it went on connecting to a reader the gym had already removed. This
 * is how it finds out, and an empty serial means "hold nothing".
 *
 * Guarded like every other native call, so an APK built before this existed
 * simply carries on as it did.
 *
 * @param {Record<string, any> | null} b
 * @param {unknown} serial
 */
function tellPairedReader(b, serial) {
    if (!b || typeof b.deliverPairedReader !== 'function') return;

    try {
        b.deliverPairedReader(String(serial || ''));
    } catch (_e) { /* the app keeps whatever it had */ }
}

/**
 * True when this tablet can collect a card on a Bluetooth reader.
 *
 * False in a browser and on an app built without the Terminal SDK, which is
 * every flavor that takes no money. Checked per method rather than per object
 * so an older APK reports honestly instead of throwing.
 */
export function hasCardReaderBridge() {
    const b = bridge();
    return !!(b && typeof b.collectTerminalPayment === 'function');
}

/**
 * What the reader is doing: `{ supported, connected, serial_number,
 * battery_level, reader_label, device_type, update_in_progress, candidates }`,
 * or null where there is no reader to ask.
 */
export function cardReaderStatus() {
    const b = bridge();
    if (!b || typeof b.getTerminalReaderStatus !== 'function') return null;

    try {
        const raw = b.getTerminalReaderStatus();
        return (typeof raw === 'string' && raw !== '') ? JSON.parse(raw) : null;
    } catch (_e) {
        return null;
    }
}

/**
 * Hand a server-created payment to the reader.
 *
 * Answers straight away — `{ok:false, message}` when there is no reader to
 * collect on. After an ok answer the card prompts and the outcome arrive as
 * 'ordello-native-terminal' events, and the server poll stays the thing that
 * decides whether the payment succeeded.
 *
 * @param {{client_secret: string, payment_intent_id: string, amount_minor?: number, currency?: string}} payload
 * @returns {{ok: boolean, message?: string}}
 */
export function collectOnCardReader(payload) {
    const b = bridge();
    if (!b || typeof b.collectTerminalPayment !== 'function') {
        return { ok: false, message: 'This device cannot take a payment on a Bluetooth card reader.' };
    }

    try {
        const raw = b.collectTerminalPayment(JSON.stringify(payload || {}));
        if (typeof raw === 'string' && raw !== '') {
            try {
                const parsed = JSON.parse(raw);
                return { ok: parsed?.ok !== false, message: parsed?.message || '' };
            } catch (_e) {
                return { ok: true };
            }
        }
        return { ok: true };
    } catch (e) {
        return { ok: false, message: e?.message || 'The card reader did not answer.' };
    }
}

/** Stop a collection that is still waiting for a card. Fire and forget. */
export function cancelCardReaderCollection() {
    const b = bridge();
    if (b && typeof b.cancelTerminalPayment === 'function') {
        try {
            b.cancelTerminalPayment();
            return true;
        } catch (_e) { /* noop */ }
    }
    return false;
}

/** Look for readers in range, so somebody can pick one. */
export function discoverCardReaders() {
    const b = bridge();
    if (!b || typeof b.startTerminalDiscovery !== 'function') {
        return { ok: false, message: 'This device cannot look for Bluetooth card readers.' };
    }

    try {
        const raw = b.startTerminalDiscovery();
        const parsed = (typeof raw === 'string' && raw !== '') ? JSON.parse(raw) : null;
        return { ok: parsed?.ok !== false, message: parsed?.message || '' };
    } catch (e) {
        return { ok: false, message: e?.message || 'The card reader did not answer.' };
    }
}

/**
 * Pair with one of the readers discovery found.
 *
 * @param {{serial_number: string, label?: string}} payload
 */
export function pairCardReader(payload) {
    const b = bridge();
    if (!b || typeof b.connectTerminalReader !== 'function') {
        return { ok: false, message: 'This device cannot pair a Bluetooth card reader.' };
    }

    try {
        const raw = b.connectTerminalReader(JSON.stringify(payload || {}));
        const parsed = (typeof raw === 'string' && raw !== '') ? JSON.parse(raw) : null;
        return { ok: parsed?.ok !== false, message: parsed?.message || '' };
    } catch (e) {
        return { ok: false, message: e?.message || 'The card reader did not answer.' };
    }
}

/** True once this page has let its reader go, until it looks again. */
let released = false;

/**
 * Let go of the handheld this tablet is holding, so another terminal can have it.
 *
 * A Bluetooth reader answers to one tablet at a time, and while this one holds
 * it the reader stops advertising — so a sign-in kiosk assigned the same
 * handheld cannot even see it to try. Moving a reader between terminals is
 * therefore not something the gym's settings can do on their own: the tablet
 * holding it has to be told to let go.
 *
 * Pairing pauses afterwards, because this terminal is still assigned that
 * reader and would otherwise take it straight back within the minute.
 * Reloading the page, or resumeCardReaderPairing, starts looking again.
 */
export function forgetCardReader() {
    const b = bridge();
    if (!b || typeof b.forgetTerminalReader !== 'function') {
        return { ok: false, message: 'This tablet cannot let go of a card reader. Update the kiosk app first.' };
    }

    try {
        const raw = b.forgetTerminalReader();
        const parsed = (typeof raw === 'string' && raw !== '') ? JSON.parse(raw) : null;
        const answer = { ok: parsed?.ok !== false, message: parsed?.message || '' };

        if (answer.ok) {
            released = true;
        }

        return answer;
    } catch (e) {
        return { ok: false, message: e?.message || 'The card reader did not answer.' };
    }
}

/** Go back to looking for the assigned reader after a disconnect. */
export function resumeCardReaderPairing() {
    released = false;
}

/** How often a tablet with no reader connected goes looking for its own. */
const PAIRING_RETRY_MS = 45000;

/** How often the tablet says what its reader is doing, while anything is. */
const STATE_REPORT_MS = 8000;

/**
 * What to call what the app is doing, in the words the server stores.
 *
 * Returns '' for a tablet with nothing to say, which is what stops a quiet
 * till holding a stale "updating" on the Terminals page for ever.
 */
function pairingStateOf(status) {
    if (!status) return '';
    if (status.update_in_progress) return 'updating';
    if (status.connected) return 'connected';
    if (status.connecting) return 'pairing';

    return '';
}

/**
 * Keep this tablet paired with the one reader assigned to it.
 *
 * The gym adds a handheld in Settings by model and serial number, and puts it
 * beside a terminal. That serial reaches the tablet in its page payload, and
 * this is what acts on it: if the tablet is not connected to that reader, it
 * asks the app to find it and connect. It keeps asking, because the reader is
 * usually switched on some time after the tablet is — first thing in the
 * morning the tablet boots and the reader is still in a drawer.
 *
 * Nothing is asked while a connection or a reader update is already under
 * way; starting a fresh Bluetooth scan would cancel it.
 *
 * Call after installCardReaderBridge, since pairing needs a connection token.
 * Returns a teardown function. A no-op in a browser, and when the terminal has
 * no handheld assigned.
 *
 * @param {{serialNumber: string, label?: string, reportState?: (report: {serial_number: string, state: string, update_progress: number|null}) => void}} assigned
 * @returns {() => void}
 */
export function keepCardReaderPaired({ serialNumber, label, reportState }) {
    const serial = String(serialNumber || '').trim();

    if (typeof window === 'undefined' || !hasCardReaderBridge()) {
        return () => {};
    }

    // Tell the app which reader this terminal has been given — including when
    // that is none at all.
    //
    // This is said before the empty-serial exit below, and that order is the
    // whole point. A tablet remembers its pairing in its own storage and
    // reconnects to it on sight, so taking a reader off a terminal in Settings
    // left this function with nothing to ask for and the tablet still holding
    // the reader: it simply stopped being told, and carried on connecting to a
    // reader the gym had already removed. An empty serial is an instruction to
    // let go, not a reason to say nothing.
    tellPairedReader(bridge(), serial);

    if (serial === '') {
        return () => {};
    }

    const check = () => {
        // Somebody let this reader go on purpose, so another terminal could
        // take it. Grabbing it back a minute later would undo that.
        if (released) return;

        const status = cardReaderStatus();
        if (!status || status.connecting || status.update_in_progress) return;

        const connectedSerial = status.connected ? String(status.serial_number || '').trim() : '';
        if (connectedSerial === serial) return;

        // A tablet with no Bluetooth radio will never pair one, so asking
        // every 45 seconds for the rest of the day achieves nothing.
        if (status.blocker === 'no_bluetooth_hardware') return;

        const answer = pairCardReader({ serial_number: serial, label: String(label || '') });
        if (!answer.ok && answer.message) {
            try {
                console.warn('[card reader]', answer.message);
            } catch (_e) { /* noop */ }
        }

        // Say so straight away rather than waiting out the reporter's tick —
        // a pairing that has just started is the moment somebody refreshes
        // the Terminals page to see whether anything is happening.
        report();
    };

    let stopped = false;
    const checkUnlessStopped = () => {
        if (!stopped) check();
    };

    // The Terminals page is on somebody else's screen, and a handheld tells
    // Stripe nothing — Stripe reports every one of them offline. So a gym
    // watching that page can only be shown what this tablet says. It says it
    // while a pairing or a firmware update is running, and once more when that
    // stops, so the page is never left sitting on a state that has ended.
    let lastReported = null;
    const report = () => {
        if (stopped || typeof reportState !== 'function') return;

        const status = cardReaderStatus();
        const state = pairingStateOf(status);
        const progress = state === 'updating' ? Number(status?.update_progress || 0) : null;
        const signature = `${state}:${progress ?? ''}`;

        // Nothing happening and nothing said before: stay quiet rather than
        // posting "nothing" every eight seconds for the rest of the day.
        if (state === '' && lastReported === null) return;
        if (signature === lastReported) return;

        lastReported = signature;

        try {
            reportState({ serial_number: serial, state, update_progress: progress });
        } catch (_e) { /* the reader still works whether or not the page knows */ }
    };

    // The app cannot pair anything until it knows this gym's Stripe location,
    // and a tablet that has never had a reader has no way to find that out for
    // itself. Hand it over, and try to pair the moment it lands rather than
    // waiting out the retry — fetching it takes a round trip to this site, and
    // whoever is setting the reader up is standing there watching.
    try {
        const primed = window.__gymCardReader?.primeLocation?.();
        Promise.resolve(primed).then(checkUnlessStopped, () => {});
    } catch (_e) { /* the timers below still get their turn */ }

    // Give the page a moment to finish booting before the first Bluetooth scan.
    const first = window.setTimeout(checkUnlessStopped, 1500);
    const timer = window.setInterval(checkUnlessStopped, PAIRING_RETRY_MS);

    // Faster than the pairing retry, because this is the one thing somebody is
    // watching: a firmware update takes twenty minutes and a percentage that
    // only moves every forty-five seconds looks stuck.
    const reporter = window.setInterval(report, STATE_REPORT_MS);

    return () => {
        stopped = true;
        window.clearTimeout(first);
        window.clearInterval(timer);
        window.clearInterval(reporter);
    };
}

/**
 * Give the native SDK a way to get connection tokens, and report the reader it
 * connects to.
 *
 * Call once when the page boots. Returns a teardown function.
 *
 * @param {{
 *   fetchToken: () => Promise<{secret?: string, location_id?: string, error?: string}>,
 *   registerReader?: (detail: Record<string, unknown>) => Promise<unknown>,
 *   onReaderEvent?: (detail: Record<string, unknown>) => void,
 * }} options
 * @returns {() => void}
 */
export function installCardReaderBridge({ fetchToken, registerReader, onReaderEvent }) {
    if (typeof window === 'undefined' || !hasCardReaderBridge()) {
        return () => {};
    }

    /**
     * Tell the app this gym's reader location before anybody tries to pair.
     *
     * Stripe attaches a handheld to a location at the moment it connects and
     * will not connect without one, and only this site knows which location
     * that is. The app learns it from the answer to a connection token — but
     * the SDK only asks for a token once a connect has started, and the
     * connect cannot start without the location. Nothing broke that circle,
     * so a handheld was found over Bluetooth and then refused, every time,
     * silently. Handing the location over at boot breaks it from this side,
     * which matters because it works on the tablets already in gyms.
     */
    const primeLocation = async () => {
        const b = bridge();
        if (!b || typeof b.deliverConnectionToken !== 'function') return;

        try {
            const answer = await fetchToken();
            const locationId = String(answer?.location_id || '');
            if (locationId === '') return;

            // An empty request id is not a token the app asked for, so the
            // token goes nowhere and only the location is kept.
            b.deliverConnectionToken('', '', locationId, '');
        } catch (_e) {
            // Pairing asks again for itself, and says so when it cannot.
        }
    };

    window.__gymCardReader = {
        // Only a handheld needs this, so only keepCardReaderPaired calls it —
        // a till with a countertop reader should not be buying a connection
        // token it has no use for on every page load.
        primeLocation,

        async fetchConnectionToken(requestId) {
            const b = bridge();
            if (!b || typeof b.deliverConnectionToken !== 'function') return;

            let secret = '';
            let locationId = '';
            let error = '';

            try {
                const answer = await fetchToken();
                secret = String(answer?.secret || '');
                locationId = String(answer?.location_id || '');
                // A gym with no address has no reader location. The token is
                // still good, so the SDK starts; only pairing needs the
                // location, and the answer says what to fix when it is missing.
                if (secret === '') {
                    error = String(answer?.error || 'No card reader token came back.');
                }
            } catch (e) {
                error = e?.message || 'Could not reach the site for a card reader token.';
            }

            try {
                b.deliverConnectionToken(String(requestId || ''), secret, locationId, error);
            } catch (_e) { /* the SDK times the request out by itself */ }
        },
    };

    // A reader has just been attached to a Stripe location, so this is the
    // first moment it exists as something the gym can be shown.
    const handler = (event) => {
        const detail = event?.detail;
        if (!detail || typeof detail !== 'object' || detail.type !== 'reader') return;

        // Pairing a handheld used to fail without leaving a trace anywhere:
        // the app said why in an event, the till listened for none of them,
        // and the gym was left with a reader that never appeared. Whoever is
        // looking into one of those gets the last word the app said, whether
        // or not this page shows it.
        try {
            window.__gymCardReaderLastEvent = detail;
            if (/_failed$|^blocked$/.test(String(detail.phase || ''))) {
                console.warn('[card reader]', detail.phase, detail.message || '');
            }
        } catch (_e) { /* noop */ }

        onReaderEvent?.(detail);

        if (detail.phase !== 'connected' || !registerReader) return;
        if (!String(detail.serial_number || '').trim()) return;

        Promise.resolve(registerReader(detail)).catch(() => {
            // The reader still works — it is connected, and the payment path
            // checks the serial, not our record of it. The next connect
            // reports it again.
        });
    };

    window.addEventListener('ordello-native-terminal', handler);

    return () => {
        window.removeEventListener('ordello-native-terminal', handler);
        try {
            delete window.__gymCardReader;
        } catch (_e) { /* noop */ }
    };
}
