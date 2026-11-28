// @ts-check
import { refreshCsrfToken, postJson, getJson } from './api.js';
import { newUuid } from '../util/ids.js';
import {
    hasNativeTerminal,
    nativeCollectTerminalPayment,
    nativeCancelTerminalPayment,
    nativeTerminalReaderStatus,
} from '../util/nativeBridge.js';
import {
    formatStripeTerminalStatus,
    interpretTerminalPaymentPoll,
    terminalTipLockForPhase,
} from './stripeTerminalState.js';

// Pure-function helpers from the classic register. Re-exported here so the
// React UI consumes a single source of truth for terminal status semantics.
export {
    formatStripeTerminalStatus,
    interpretTerminalPaymentPoll,
    terminalTipLockForPhase,
};

/**
 * Stripe Terminal payment controller — owns the full client-side state
 * machine for terminal handoff (intent creation → reader polling → cancel
 * → completion). Lives outside the React tree so React lifecycle
 * (StrictMode double-invocation, effect cleanup) cannot accidentally
 * cancel a live reader transaction.
 *
 * Lifecycle:
 *   const ctrl = createTerminalController({...});
 *   ctrl.start({ amount });          // begin
 *   ctrl.on('status', cb);           // subscribe to state updates
 *   ctrl.cancel();                   // user pressed cancel
 *   ctrl.dispose({ cancelReader });  // tear down — idempotent
 */
export function createTerminalController({
    intentUrl,
    statusUrlTemplate,
    cancelUrl,
    registerId,
    sessionId = null,
    readerId = 0,
    pollIntervalMs = 1400,
}) {
    const listeners = new Set();
    /** @type {{ phase: string, intentId: string|null, status: string, detail?: string, error?: string|null }} */
    let state = { phase: 'idle', intentId: null, status: 'idle', detail: '', error: null };
    let pollTimer = null;
    let cancelTimers = [];
    let attemptId = '';
    let disposed = false;
    let cancelOnDispose = false;
    // Set while a Bluetooth (mobile) reader collection runs in the native
    // Terminal SDK — the server poll stays authoritative for success, but
    // the SDK is the only source of "insert card"/decline/cancel signals.
    let nativeCollection = false;
    let nativeEventUnsub = null;
    let pollErrorStreak = 0;
    // True from start() until the server has answered it. Until then there is
    // no payment id, so there is nothing a cancel could name.
    let startInFlight = false;
    // Cancel was pressed while the start was still out. start() cancels the
    // payment as soon as it has the id, instead of leaving the reader armed.
    let cancelAfterStart = false;
    // A page teardown mid-collect must stop the reader prompting — the
    // native side also reconciles on its next page load, but this catches
    // the SPA-alive cases (dispose covers unmounts; pagehide covers real
    // navigations/reloads where dispose never runs).
    const pageHideHandler = () => {
        if (nativeCollection) {
            nativeCancelTerminalPayment();
        }
    };
    if (typeof window !== 'undefined') {
        window.addEventListener('pagehide', pageHideHandler);
    }

    function inTerminalPhase() {
        return ['error', 'canceled', 'succeeded'].includes(String(state.phase || ''));
    }

    function statusUrlFor(intentId) {
        const url = (statusUrlTemplate || '').replace('__INTENT_ID__', encodeURIComponent(intentId));
        const finalUrl = url.includes('__INTENT_ID__')
            ? `${statusUrlTemplate}/${encodeURIComponent(intentId)}`
            : url;
        const statusQuery = `pos_register_id=${registerId}${readerId ? `&stripe_terminal_reader_id=${readerId}` : ''}`;
        return `${finalUrl}${finalUrl.includes('?') ? '&' : '?'}${statusQuery}`;
    }

    function emit(next) {
        state = { ...state, ...next };
        for (const fn of listeners) {
            try { fn(state); } catch (_e) { /* ignore */ }
        }
    }

    function clearTimers() {
        if (pollTimer) { clearTimeout(pollTimer); pollTimer = null; }
        cancelTimers.forEach((t) => clearTimeout(t));
        cancelTimers = [];
    }

    function responseIntentId(payload) {
        return String(
            payload?.payment_intent_id
            || payload?.id
            || payload?.payment_intent?.id
            || ''
        ).trim() || null;
    }

    function readerCancellationText(payload = {}) {
        return [
            payload?.status,
            payload?.reader_action_status,
            payload?.reader_action_failure_code,
            payload?.reader_action_failure_message,
        ].map((part) => String(part || '').toLowerCase()).join(' ');
    }

    function readerCancellationObserved(payload = {}) {
        return readerCancellationText(payload).includes('cancel');
    }

    function terminalActionMayBeActive() {
        return ['starting', 'waiting', 'canceling'].includes(String(state.phase || ''));
    }

    function cancelPayload(intentId = state.intentId) {
        return {
            payment_intent_id: intentId || undefined,
            pos_register_id: registerId,
            stripe_terminal_reader_id: readerId || undefined,
            checkout_attempt_id: attemptId || undefined,
        };
    }

    function fireCancel(intentId = state.intentId) {
        return postJson(cancelUrl, cancelPayload(intentId));
    }

    function cancelReaderBestEffort(intentId = state.intentId) {
        if (!cancelUrl) return;
        void fireCancel(intentId).catch(() => null);
    }

    function stopNativeEvents() {
        if (nativeEventUnsub) {
            nativeEventUnsub();
            nativeEventUnsub = null;
        }
    }

    /**
     * Terminal outcome reported by the native SDK ('failed' or 'canceled').
     * The SDK's word is not final: a confirm that "failed" on a network blip
     * may still have charged the customer, and a cancel can race an approved
     * confirm. One authoritative server check decides — if the intent
     * actually succeeded, the success path (and the sale record) wins.
     */
    async function settleNativeOutcome(phase, message) {
        nativeCollection = false;
        clearTimers();
        if (state.intentId) {
            try {
                const res = await getJson(statusUrlFor(state.intentId));
                if (disposed) return;
                if (interpretTerminalPaymentPoll(res).outcome === 'succeeded') {
                    stopNativeEvents();
                    emit({ phase: 'succeeded', status: 'succeeded', lastPayload: res, error: null });
                    return;
                }
            } catch (_e) { /* server unreachable — fall through to the SDK's verdict */ }
        }
        if (disposed) return;
        stopNativeEvents();
        if (phase === 'canceled') {
            emit({ phase: 'canceled', status: 'canceled', error: null, detail: message || 'Payment cancelled on the reader.' });
        } else {
            const text = message || 'Card payment was not completed.';
            emit({ phase: 'error', error: text, detail: text });
        }
        cancelReaderBestEffort();
    }

    /**
     * While the native Terminal SDK collects on a Bluetooth reader, its
     * 'ordello-native-terminal' CustomEvents carry the reader prompts and
     * the collect/confirm outcome. Failures surface here immediately (the
     * server poll would otherwise sit on requires_payment_method); success
     * is still confirmed by the server poll before the sale is recorded.
     */
    function watchNativeEvents() {
        stopNativeEvents();
        const handler = (event) => {
            if (disposed || !nativeCollection) return;
            const detail = event?.detail || {};
            const eventIntent = String(detail.payment_intent_id || '').trim();
            if (eventIntent && state.intentId && eventIntent !== state.intentId) return;

            if (detail.type === 'display' && detail.message) {
                emit({ detail: String(detail.message) });
                return;
            }
            if (detail.type !== 'payment') return;

            const phase = String(detail.phase || '');
            if (phase === 'collecting') {
                emit({ detail: detail.message || 'Present card on the reader' });
            } else if (phase === 'processing') {
                emit({ detail: detail.message || 'Processing payment…' });
            } else if (phase === 'confirmed') {
                emit({ detail: 'Confirming with Stripe…' });
            } else if (phase === 'canceled' || phase === 'failed') {
                void settleNativeOutcome(phase, detail.message || '');
            }
        };
        window.addEventListener('ordello-native-terminal', handler);
        nativeEventUnsub = () => window.removeEventListener('ordello-native-terminal', handler);
    }

    async function pollOnce() {
        if (disposed || inTerminalPhase()) return;
        try {
            const res = await getJson(statusUrlFor(state.intentId));
            // A native event (or cancel) may have settled the payment while
            // this request was in flight — its verdict must not be clobbered.
            if (disposed || inTerminalPhase()) return;
            pollErrorStreak = 0;
            const status = String(res?.status || '');
            const detail = String(res?.failure_message || res?.last_payment_error?.message || '');
            emit({ status, detail, lastPayload: res });

            const interpreted = interpretTerminalPaymentPoll(res);
            if (interpreted.outcome === 'succeeded') {
                nativeCollection = false;
                stopNativeEvents();
                emit({ phase: 'succeeded', error: null });
                return; // stop polling
            }
            if (interpreted.outcome === 'failed') {
                nativeCollection = false;
                stopNativeEvents();
                const cancelled = readerCancellationObserved(res);
                emit({
                    phase: cancelled ? 'canceled' : 'error',
                    error: cancelled ? null : (interpreted.detailText || interpreted.statusText || detail || 'Terminal payment was not completed'),
                    detail: interpreted.detailText || interpreted.statusText || detail || 'Terminal payment was not completed',
                });
                return;
            }
            if (['requires_payment_method', 'requires_confirmation', 'processing'].includes(status)) {
                pollTimer = setTimeout(pollOnce, pollIntervalMs);
                return;
            }
            // Unknown status — keep polling but flag once.
            pollTimer = setTimeout(pollOnce, pollIntervalMs);
        } catch (err) {
            if (disposed || inTerminalPhase()) return;
            // One blip must not abandon a live collection: the reader is
            // still armed, so failing here would leave an intent nobody is
            // watching. Retry a few times before giving up — and when we do
            // give up on a native collection, tear it down for real.
            pollErrorStreak += 1;
            if (pollErrorStreak < 4) {
                pollTimer = setTimeout(pollOnce, pollIntervalMs);
                return;
            }
            if (nativeCollection) {
                nativeCollection = false;
                nativeCancelTerminalPayment();
                stopNativeEvents();
                cancelReaderBestEffort();
            }
            emit({ phase: 'error', error: err?.message || 'Network error polling reader' });
        }
    }

    /**
     * Ask the server to take the payment off the reader and report what
     * really happened to it. The phase stays 'canceling' until it answers.
     */
    async function cancelOnServer() {
        try {
            const res = await fireCancel();
            if (disposed) return;
            // The customer can approve on the reader at the same moment
            // the cashier cancels — the server reports the intent's real
            // final state. 'succeeded' means money WAS captured: surface
            // it as success so the sale gets recorded, never "cancelled".
            if (res?.intent_status === 'succeeded' && state.intentId) {
                stopNativeEvents();
                emit({
                    phase: 'succeeded',
                    status: 'succeeded',
                    error: null,
                    detail: res?.message || 'The payment completed on the reader before it could be cancelled.',
                });
                return;
            }
            emit({
                phase: 'canceled',
                detail: res?.message || 'Payment request cancelled.',
                status: 'canceled',
                error: null,
                lastPayload: res || state.lastPayload,
            });
            cancelTimers.push(setTimeout(() => {
                cancelReaderBestEffort();
            }, 700));
        } catch (err) {
            if (disposed) return;
            emit({
                phase: 'error',
                error: err?.message || 'Could not cancel reader payment.',
                detail: err?.message || 'Could not cancel reader payment.',
                lastPayload: err?.payload || state.lastPayload,
            });
        }
    }

    return {
        getState: () => state,
        on(callback) {
            listeners.add(callback);
            callback(state);
            return () => listeners.delete(callback);
        },

        async start({ amount, cartFingerprint = '' }) {
            if (disposed) return;
            attemptId = newUuid();
            clearTimers();
            pollErrorStreak = 0;
            cancelAfterStart = false;
            startInFlight = true;
            emit({ phase: 'starting', error: null, detail: 'Creating reader intent…', status: 'idle' });
            try {
                await refreshCsrfToken({ force: true });
                const res = await postJson(intentUrl, {
                    amount: Number(amount),
                    pos_register_id: registerId,
                    pos_register_session_id: sessionId,
                    stripe_terminal_reader_id: readerId || undefined,
                    cart_fingerprint: cartFingerprint || undefined,
                    checkout_attempt_id: attemptId,
                    // Bluetooth readers are refused server-side unless this
                    // client can run the on-till Terminal SDK handoff.
                    supports_native_sdk: hasNativeTerminal() || undefined,
                });
                startInFlight = false;
                const intentId = responseIntentId(res);
                if (disposed) {
                    if (cancelOnDispose && intentId) {
                        cancelReaderBestEffort(intentId);
                    }
                    return;
                }

                // Cancel was pressed while this request was out. The reader
                // now holds the payment, so take it back off before anything
                // else: the phase stays 'canceling' (never 'waiting') until
                // the server says what became of it.
                if (cancelAfterStart) {
                    cancelAfterStart = false;
                    emit({ intentId });
                    await cancelOnServer();
                    return;
                }

                // Bluetooth (mobile) reader: the server only created the
                // intent — collection happens in the till's Terminal SDK.
                const needsNativeCollection = String(res?.collection_mode || '') === 'native_sdk';
                if (needsNativeCollection) {
                    if (!hasNativeTerminal()) {
                        emit({
                            phase: 'error',
                            intentId,
                            error: 'This reader is a Bluetooth card reader — take the payment on the till it is paired with.',
                        });
                        cancelReaderBestEffort(intentId);
                        return;
                    }
                    // Refuse when the till is physically connected to a
                    // DIFFERENT reader than this intent targets — collecting
                    // would silently charge on the wrong device.
                    const targetSerial = String(res?.reader?.serial_number || '').trim();
                    const connectedSerial = String(nativeTerminalReaderStatus()?.serial_number || '').trim();
                    if (targetSerial && connectedSerial && targetSerial !== connectedSerial) {
                        emit({
                            phase: 'error',
                            intentId,
                            error: `This till is connected to a different card reader (${connectedSerial}). Pick that reader, or reconnect ${targetSerial} in the till settings.`,
                        });
                        cancelReaderBestEffort(intentId);
                        return;
                    }
                    nativeCollection = true;
                    watchNativeEvents();
                    const handoff = nativeCollectTerminalPayment({
                        client_secret: String(res?.client_secret || ''),
                        payment_intent_id: intentId || '',
                        amount_minor: Number(res?.amount || 0),
                        currency: String(res?.currency || ''),
                    });
                    if (!handoff.ok) {
                        nativeCollection = false;
                        stopNativeEvents();
                        emit({
                            phase: 'error',
                            intentId,
                            error: handoff.message || 'The Bluetooth reader is not connected to this till.',
                        });
                        cancelReaderBestEffort(intentId);
                        return;
                    }
                }

                emit({
                    phase: 'waiting',
                    intentId,
                    status: res?.status || 'requires_payment_method',
                    detail: needsNativeCollection ? 'Present card on the reader' : 'Waiting for card on reader',
                });
                if (state.intentId) {
                    pollTimer = setTimeout(pollOnce, 600);
                }
            } catch (err) {
                // The start failed, so a cancel that was waiting on it has
                // nothing left to cancel.
                startInFlight = false;
                cancelAfterStart = false;
                // 409 = the reader is busy on another station. Surface a
                // distinct 'busy' phase so the panel can offer "Take over".
                if (err?.status === 409 && err?.payload?.busy) {
                    emit({
                        phase: 'busy',
                        status: 'busy',
                        busyBy: err.payload.busy_by || 'another station',
                        error: null,
                        detail: err?.message || 'Reader busy on another station',
                    });
                    return;
                }
                emit({ phase: 'error', error: err?.message || 'Could not start reader payment' });
            }
        },

        async cancel() {
            if (disposed || state.phase === 'idle' || state.phase === 'canceled' || state.phase === 'succeeded') return;
            clearTimers();
            if (startInFlight) {
                // The reader payment is still being created: there is no id
                // to cancel yet, and the server refuses a cancel without one.
                // Hold in 'canceling'; start() cancels the payment the moment
                // its id arrives.
                cancelAfterStart = true;
                emit({ phase: 'canceling', detail: 'Cancelling reader action…' });
                return;
            }
            if (nativeCollection) {
                nativeCollection = false;
                nativeCancelTerminalPayment();
            }
            emit({ phase: 'canceling', detail: 'Cancelling reader action…' });
            await cancelOnServer();
        },

        dispose({ cancelReader = false } = {}) {
            if (disposed) return;
            if (cancelReader) {
                cancelOnDispose = true;
            }
            const shouldCancelReader = cancelReader && terminalActionMayBeActive();
            disposed = true;
            clearTimers();
            if (typeof window !== 'undefined') {
                window.removeEventListener('pagehide', pageHideHandler);
            }
            if (nativeCollection && shouldCancelReader) {
                nativeCancelTerminalPayment();
            }
            nativeCollection = false;
            stopNativeEvents();
            if (shouldCancelReader) {
                cancelReaderBestEffort();
            }
            listeners.clear();
        },
    };
}
