// @ts-check
import { postJson } from '../../services/api.js';

/**
 * Why End day was refused with sales still queued, and what to do next. The
 * advice has to fit the cause: checking the internet connection does nothing
 * for a sale the server answered with an error, and nothing ends the day until
 * that sale is saved or discarded.
 *
 * @param {Object} why
 * @param {number} why.waiting   queued sales, sent or not
 * @param {Array<{last_error?: string|null}>} why.refused
 *   queued sales the server answered for and could not save
 * @param {boolean} why.listed   a refused sale is on the sync log's stuck list
 * @param {any} why.flushError   what the flush threw, if it threw
 * @param {boolean} [why.online]
 */
function queuedSalesMessage({ waiting, refused, listed, flushError, online }) {
    const one = waiting === 1;
    const it = one ? 'it' : 'them';
    const notSent = `${one ? '1 sale taken on this till has' : `${waiting} sales taken on this till have`} `
        + `not been sent yet, so the end of day figures would leave ${it} out.`;
    const status = Number(flushError?.status) || 0;

    // No answer at all: the till is offline or the request never arrived.
    if (online === false || (flushError && !status)) {
        return `${notSent} Check the internet connection and try again.`;
    }
    if (status === 401 || status === 419) {
        return `${notSent} This till has been signed out. Sign in again, then close the shift.`;
    }
    if (status === 403 && flushError?.payload?.message) {
        return `${notSent} The server said: “${String(flushError.payload.message).trim()}”`;
    }
    if (refused.length > 0) {
        const oneRefused = refused.length === 1;
        const them = oneRefused ? 'it' : 'them';
        const lead = `${oneRefused ? '1 sale taken on this till was' : `${refused.length} sales taken on this till were`} `
            + `sent but could not be saved, so the end of day figures would leave ${them} out.`;
        const reason = String(refused.find((r) => r.last_error)?.last_error || '').trim();
        const said = reason ? `The server said: “${reason}”` : 'The till keeps trying.';
        const next = listed
            ? `Open the sync log (“stuck” in the top bar) to send ${them} again or discard ${them}.`
            : 'Try again in a minute.';
        return `${lead} ${said} ${next}`;
    }
    if (status) {
        return `${notSent} The server could not take ${it} just now. Try again in a minute.`;
    }
    return `${notSent} Try again. If that does not work, check the internet connection.`;
}

/**
 * Shift slice — PIN-verified open / resume / takeover flow.
 *
 * Backend endpoints land at
 *   POST /pos/kiosk/{secret}/shift/authenticate   (kiosk)
 *   POST /pos/register/{r}/shift/authenticate     (owner)
 *
 * Both validate the PIN against User::access_pin_hash + canUsePosRegister
 * (mirrors Livewire's Screen::openShift / resumeShift / takeoverShift),
 * open or resume a PosRegisterSession, and return the session id. The
 * shell stays gated until the server responds OK.
 */
export function createShiftSlice(set, get, _store) {
    return {
        sessionId: null,
        openedByUserId: null,
        openedByName: null,
        requiresTakeover: false,
        resumeUnlocked: false,         // gates the shell; true once cashier confirms
        resumedOffline: false,         // true when a kiosk auto-resumed a cached shift offline
        posPin: '',
        openingFloat: '',
        closingFloat: '',
        sessionNotes: '',
        showShiftForm: false,
        endOfDaySummary: null,
        error: null,
        busy: false,
        // Owner-mode tills are not gated on load, so nothing ever showed the
        // keypad that opens a shift. "Open shift" in the menu sets this to
        // show it on request; Cancel or a successful sign-on clears it.
        gateRequested: false,

        requestGate() {
            set((state) => {
                state.shift.gateRequested = true;
                state.shift.requiresTakeover = false;
                state.shift.error = null;
            });
        },

        cancelGate() {
            set((state) => {
                state.shift.gateRequested = false;
                state.shift.requiresTakeover = false;
                state.shift.error = null;
            });
        },

        applyFromSnapshot(snapshot) {
            const register = snapshot?.register || {};
            set((state) => {
                state.shift.sessionId = register.active_session_id ?? null;
                state.shift.openedByUserId = register.session_user_id ?? null;
                state.shift.openedByName = register.session_user_name ?? null;
                // Kiosk mode must gate every paint: no active session means
                // the cashier has to sign in; an existing session still
                // requires a PIN to resume so a shared kiosk can't be used
                // anonymously. Owner mode is already gated by Laravel auth,
                // so the React gate stays informational there.
                const config = state.bootstrap?.config || null;
                const isKiosk = (config?.mode === 'kiosk') || !!config?.kioskMode;

                // OFFLINE resume: the PIN gate authenticates against the
                // server, which is unreachable offline — so a kiosk that
                // boots with no internet would otherwise be bricked at the
                // keypad. When we're offline AND a shift was already open
                // (someone authenticated to open it before the drop), trust
                // the cached session and let the cashier keep working. The
                // PIN gate returns in full as soon as connectivity is back.
                const hasActiveSession = !!register.active_session_id;
                const isOffline = typeof navigator !== 'undefined' && navigator.onLine === false;
                state.shift.resumeUnlocked = !isKiosk || (isOffline && hasActiveSession);
                state.shift.resumedOffline = isKiosk && isOffline && hasActiveSession;
            });
        },

        setPin(value) {
            set((state) => {
                state.shift.posPin = String(value ?? '');
            });
        },

        unlockShell() {
            set((state) => {
                state.shift.resumeUnlocked = true;
                state.shift.error = null;
            });
        },

        /**
         * Submit the PIN to the server. Returns true on success, false on
         * failure (error message is set on the slice so the gate can show
         * it). The shell stays gated unless the server returns ok:true —
         * any PIN that previously worked because the gate optimistically
         * unlocked is now rejected.
         */
        async submitPin(mode, { pin, floatAmount, note } = {}) {
            const config = get().bootstrap?.config || {};
            const isKiosk = (config?.mode === 'kiosk') || !!config?.kioskMode;
            const secret = config?.kioskSecret || '';
            const registerId = config?.registerId;

            const url = isKiosk
                ? `/pos/kiosk/${encodeURIComponent(secret)}/shift/authenticate`
                : `/pos/register/${registerId}/shift/authenticate`;

            const body = {
                pin: String(pin || ''),
                mode: String(mode || 'open'),
                opening_float: floatAmount ? Number(floatAmount) : 0,
                note: note || '',
            };
            // Kiosk token — POSTed as form field so the controller can
            // verify against PosRegister.kiosk_token. The bootstrap stores
            // it in localStorage under kioskUrls.tokenStorageKey.
            if (isKiosk) {
                try {
                    const key = config?.kioskUrls?.tokenStorageKey;
                    const token = key ? (localStorage.getItem(key) || '') : '';
                    if (token) body.token = token;
                } catch (_e) { /* private mode or no storage */ }
            }

            set((s) => { s.shift.busy = true; s.shift.error = null; });
            try {
                const res = await postJson(url, body);
                if (!res?.ok) {
                    set((s) => {
                        s.shift.busy = false;
                        s.shift.error = res?.message || 'Could not sign in.';
                    });
                    return false;
                }

                const sessionId = Number(res?.session?.id || 0) || null;
                const userName = String(res?.user?.name || res?.session?.opened_by_name || '');
                const userId = Number(res?.user?.id || 0) || null;

                set((s) => {
                    s.shift.sessionId = sessionId;
                    s.shift.openedByUserId = userId;
                    s.shift.openedByName = userName;
                    s.shift.requiresTakeover = false;
                    s.shift.resumeUnlocked = true;
                    s.shift.gateRequested = false;
                    s.shift.busy = false;
                    s.shift.error = null;
                    s.shift.posPin = '';
                });
                return true;
            } catch (err) {
                const status = err?.status || 0;
                const payload = err?.payload || null;
                let msg = payload?.message || err?.message || 'Could not sign in.';
                // No HTTP status = the request never reached the server
                // (offline). The PIN check is server-side, so we can't
                // authenticate a NEW shift offline — say so plainly
                // rather than surfacing a raw "Failed to fetch".
                if (!status) {
                    set((s) => {
                        s.shift.busy = false;
                        s.shift.error = 'You\'re offline — connect to the internet to open or switch shifts. An already-open shift keeps working offline.';
                    });
                    return false;
                }
                if (status === 401 || payload?.error === 'invalid_pin') {
                    msg = 'Invalid PIN.';
                } else if (status === 409 || payload?.error === 'takeover_required') {
                    // Switch the gate into takeover mode and surface the
                    // previous opener's name. The cashier can re-enter
                    // their PIN with mode=takeover.
                    set((s) => {
                        s.shift.busy = false;
                        s.shift.requiresTakeover = true;
                        s.shift.openedByName = payload?.opened_by_name || s.shift.openedByName;
                        s.shift.error = payload?.message || 'Another cashier opened this shift. Use takeover.';
                    });
                    return false;
                } else if (status === 403 && payload?.error === 'no_pin') {
                    // The server says where to set one (the profile page).
                    msg = payload?.message || 'You do not have a till PIN yet. Set one on your profile page, then try again.';
                }
                set((s) => {
                    s.shift.busy = false;
                    s.shift.error = msg;
                });
                return false;
            }
        },

        setError(msg) {
            set((state) => {
                state.shift.error = msg ? String(msg) : null;
            });
        },

        /**
         * Called by the operations-summary heartbeat when the server's active
         * session opener no longer matches the kiosk's local cashier. Boots
         * the shell back behind the gate so the displaced cashier can't keep
         * ringing sales under someone else's session.
         *
         * Idempotent — safe to call repeatedly when the heartbeat keeps
         * returning the new opener.
         *
         * @param {{ id?: number, opened_by_user_id?: number|null, opened_by_name?: string }} session
         */
        applySessionTakenOver(session) {
            set((state) => {
                const config = state.bootstrap?.config || null;
                const isKiosk = (config?.mode === 'kiosk') || !!config?.kioskMode;
                state.shift.sessionId = Number(session?.id || 0) || null;
                state.shift.openedByUserId = Number(session?.opened_by_user_id || 0) || null;
                state.shift.openedByName = String(session?.opened_by_name || '');
                state.shift.requiresTakeover = false;
                // Kiosk: re-gate so this terminal stops acting on the new
                // cashier's behalf. Owner mode is gated by Laravel auth,
                // not the React keypad, so leaving the shell unlocked is fine.
                if (isKiosk) {
                    state.shift.resumeUnlocked = false;
                    state.shift.posPin = '';
                    state.shift.error = session?.opened_by_name
                        ? `Shift taken over by ${session.opened_by_name}. Sign in again to continue.`
                        : 'Shift taken over by another cashier. Sign in again to continue.';
                }
            });
        },

        showSummary(summary) {
            set((state) => {
                state.shift.endOfDaySummary = summary || null;
            });
        },
        dismissSummary() {
            set((state) => {
                state.shift.endOfDaySummary = null;
            });
        },

        /**
         * Close the active shift via the backend, then populate
         * `endOfDaySummary` with the real numbers the controller returns
         * (sales count, revenue, tax, discounts, payments by method,
         * opening vs closing float + variance).
         *
         * `closingFloat` is what the cashier counts in the drawer at end
         * of shift — defaults to 0 if the cashier just wants to close
         * without counting (the summary still shows the EXPECTED amount
         * so they can reconcile later).
         */
        async closeShift({ closingFloat, note } = {}) {
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId) return false;
            set((s) => { s.shift.busy = true; s.shift.error = null; });
            let toastMs = 5000;
            try {
                // The end of day figures are worked out when the shift is
                // closed and are not worked out again, so every sale taken on
                // this till has to be on the server first. Send the queue,
                // and stop here if a sale is still waiting.
                const sync = get().offline?.syncClient;
                if (sync?.flush) {
                    let flushError = null;
                    try {
                        await sync.flush({ retryParked: true });
                    } catch (e) {
                        flushError = e || new Error('The queue could not be sent.');
                    }
                    const waiting = sync.pendingCountOf?.('sale.checkout') ?? 0;
                    if (waiting > 0) {
                        // An attempt is only counted when the server answered
                        // for the sale and could not save it.
                        const refused = (sync.stuckRows?.(1) || [])
                            .filter((r) => r.event_type === 'sale.checkout');
                        // The sync log is where a refused sale is sent again
                        // or discarded, so only point to it once the sale is
                        // on its list.
                        get().offline?.refreshStuckEvents?.();
                        const listed = (get().offline?.stuckEvents || [])
                            .some((e) => e.event_type === 'sale.checkout');
                        toastMs = 10000;
                        throw new Error(queuedSalesMessage({
                            waiting,
                            refused,
                            listed,
                            flushError,
                            online: get().offline?.online,
                        }));
                    }
                }
                const res = await postJson(`/pos/register/${registerId}/shift/end-day`, {
                    closing_float: Number(closingFloat) || 0,
                    note: note || '',
                });
                if (!res?.ok) {
                    throw new Error(res?.message || 'Could not end day.');
                }
                set((s) => {
                    s.shift.busy = false;
                    s.shift.error = null;
                    // Clear local session state — the gate will re-lock
                    // on the next paint so the cashier has to PIN-in
                    // again for the next shift.
                    s.shift.sessionId = null;
                    s.shift.openedByUserId = null;
                    s.shift.openedByName = null;
                    s.shift.resumeUnlocked = false;
                    s.shift.endOfDaySummary = {
                        session_id: res.session_id,
                        opened_at: res.opened_at,
                        closed_at: res.closed_at,
                        duration_minutes: res.duration_minutes,
                        sales_count: res.sales_count,
                        total_revenue: res.total_revenue,
                        subtotal_total: res.subtotal_total,
                        discount_total: res.discount_total,
                        tax_total: res.tax_total,
                        net_total: res.net_total,
                        average_ticket: res.average_ticket,
                        voided_count: res.voided_count,
                        voided_total: res.voided_total,
                        refund_count: res.refund_count,
                        refund_total: res.refund_total,
                        opening_float: res.opening_float,
                        closing_float: res.closing_float,
                        cash_taken: res.cash_taken,
                        expected_in_drawer: res.expected_in_drawer,
                        variance: res.variance,
                        payments: Array.isArray(res.payments) ? res.payments : [],
                        by_service: Array.isArray(res.by_service) ? res.by_service : [],
                        by_channel: Array.isArray(res.by_channel) ? res.by_channel : [],
                        by_hour: Array.isArray(res.by_hour) ? res.by_hour : [],
                        top_items: Array.isArray(res.top_items) ? res.top_items : [],
                    };
                });
                return true;
            } catch (err) {
                set((s) => {
                    s.shift.busy = false;
                    s.shift.error = err?.message || 'Could not end day.';
                });
                try {
                    get().ui?.toast?.('error', err?.message || 'Could not end day.', toastMs);
                } catch (_e) { /* noop */ }
                return false;
            }
        },
    };
}
