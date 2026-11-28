// @ts-check
import React, { useEffect, useRef, useState } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { selectCartTotals } from '../store/slices/cart.slice.js';
import { createTerminalController, formatStripeTerminalStatus, interpretTerminalPaymentPoll, terminalTipLockForPhase } from '../services/stripeTerminal.js';
import { formatMoney } from '../util/money.js';
import { hasNativeTerminal } from '../util/nativeBridge.js';

export default function StripeTerminalPanel() {
    const stripeConfig = useStore(useShallow((s) => s.bootstrap.config?.stripe));
    const registerId = useStore((s) => s.bootstrap.config?.registerId);
    const sessionId = useStore((s) => s.bootstrap.config?.posRegisterSessionId);
    const totals = useStore(useShallow(selectCartTotals));
    // Pull the cashier-entered tip and bake it into the intent amount.
    // Without this the reader prompts the customer for the pre-tip
    // total — the tip on screen never reaches the card.
    const tipAmount = useStore((s) => Number(s.checkout?.tipAmount || 0));
    const grandTotal = Math.round((Number(totals.total || 0) + tipAmount) * 100) / 100;
    const cartId = useStore((s) => s.cart.cartId);
    const completeCardSale = useStore((s) => s.checkout.completeCardSale);
    const retryTerminal = useStore((s) => s.checkout.retryTerminal);
    const setTerminalTipLock = useStore((s) => s.checkout.setTerminalTipLock);
    const toast = useStore((s) => s.ui.toast);
    // The reader the cashier picked in the terminal picker (falls back to the
    // register's home reader). Drives which physical reader this sale goes to.
    const selectedReaderId = useStore((s) => s.terminal?.selectedReaderId || 0);
    const liveAssigned = useStore((s) => s.terminal?.assigned);
    const liveLabel = useStore((s) => s.terminal?.label);
    const availableTerminals = useStore(useShallow((s) => s.terminal?.availableTerminals || []));
    const takeOver = useStore((s) => s.terminal?.takeOver);
    const takeOverInFlight = useStore((s) => s.terminal?.takeOverInFlight);

    const terminal = stripeConfig?.terminal;
    // Whether this register can take a card-terminal payment. Reads the LIVE
    // slice (heartbeat binding + shared-reader picker), not just the frozen
    // page-load bootstrap flag — so a reader shared to this register after load,
    // or available only via the allow-list, still unlocks the panel without a
    // reload. The intent/status/cancel URLs always come from the bootstrap.
    const effectiveAssigned = !!terminal?.assigned || !!liveAssigned || Number(selectedReaderId) > 0;
    const selectedTerminal = availableTerminals.find((t) => Number(t.id) === Number(selectedReaderId));
    const headerLabel = selectedTerminal?.label || liveLabel || terminal?.label || 'Terminal';
    // A Bluetooth (mobile) reader collects via the Terminal SDK on the till
    // it is physically paired with — a plain browser (or an old APK) can't
    // drive it, so block before an intent is even created. When the picker
    // data hasn't loaded yet the server-side handoff check still catches it.
    const mobileBlocked = !!selectedTerminal?.is_mobile && !hasNativeTerminal();
    const [state, setState] = useState({ phase: 'idle', intentId: null, status: 'idle', detail: '', error: null });
    const ctrlRef = useRef(null);
    const startedRef = useRef(false);
    const completedRef = useRef(false);
    // The card is charged before the sale is recorded. When recording is
    // refused the customer has paid and no sale exists, so the panel must stop
    // reading "Succeeded" and say so until the cashier deals with it.
    const [recordError, setRecordError] = useState(null);
    const [recording, setRecording] = useState(false);

    const recordSale = (intentId) => {
        setRecording(true);
        setRecordError(null);
        completeCardSale(intentId)
            .catch((err) => {
                const message = err?.message || 'Could not record sale.';
                setRecordError(message);
                toast('error', message);
            })
            .finally(() => setRecording(false));
    };

    useEffect(() => {
        if (!effectiveAssigned || mobileBlocked) return undefined;
        if (!terminal?.intentUrl || !terminal?.statusUrl || !terminal?.cancelUrl) return undefined;
        if (startedRef.current) return undefined;
        startedRef.current = true;

        const ctrl = createTerminalController({
            intentUrl: terminal.intentUrl,
            statusUrlTemplate: terminal.statusUrl,
            cancelUrl: terminal.cancelUrl,
            registerId,
            sessionId,
            readerId: selectedReaderId,
        });
        ctrlRef.current = ctrl;
        const unsubscribe = ctrl.on((s) => setState(s));
        ctrl.start({ amount: grandTotal, cartFingerprint: `${cartId}-${grandTotal}` });

        return () => {
            unsubscribe();
            ctrl.dispose({ cancelReader: true });
            ctrlRef.current = null;
        };
        // Start once the register is effectively assigned (covers a reader
        // shared to it after the page already loaded). startedRef guards
        // against a second start.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [effectiveAssigned]);

    // When the controller reaches 'succeeded', record the sale once.
    useEffect(() => {
        if (state.phase !== 'succeeded' || completedRef.current) return;
        if (!state.intentId) return;
        completedRef.current = true;
        recordSale(state.intentId);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [state.phase, state.intentId]);

    // The reader is sent the amount once, when it is started. While it holds
    // that amount — and after the card has paid it — the tip must not move, or
    // the sale goes up at a figure the card never paid and is refused. The
    // cashier cancels the reader, sets the tip and sends it again.
    const tipLock = terminalTipLockForPhase(state.phase);
    useEffect(() => {
        setTerminalTipLock(tipLock);
    }, [tipLock, setTerminalTipLock]);
    useEffect(() => () => setTerminalTipLock(null), [setTerminalTipLock]);

    if (!effectiveAssigned) {
        return <div className="pos-react-modal__error" role="alert">No Stripe Terminal reader is assigned to this register.</div>;
    }

    if (mobileBlocked) {
        return (
            <div className="pos-react-modal__error" role="alert">
                {headerLabel} is a Bluetooth card reader — take this payment on the till it is paired with, or pick another reader.
            </div>
        );
    }

    const interp = interpretTerminalPaymentPoll(state.lastPayload || {});
    const phaseLabel = recordError ? 'Charged, not recorded' : formatStripeTerminalStatus(state.status || 'idle');
    const tone = recordError ? 'danger' : (interp?.tone || 'info');
    const canRetryTerminal = state.phase === 'error' || state.phase === 'canceled';
    const retryLabel = state.phase === 'canceled' ? 'Send to reader again' : 'Retry';

    return (
        <div className="pos-react-stripe-terminal">
            <header>
                <strong>{headerLabel}</strong>
                <span className={`pos-react-stripe-terminal__tone pos-react-stripe-terminal__tone--${tone}`}>
                    {phaseLabel}
                </span>
            </header>
            <p className="pos-react-stripe-terminal__detail" aria-live="polite">
                {state.detail || interp?.detailText || 'Waiting for reader…'}
            </p>
            <p className="pos-react-stripe-terminal__amount">
                {formatMoney(grandTotal)}
                {tipAmount > 0 && (
                    <small style={{ display: 'block', fontSize: '0.7rem', opacity: 0.7, fontWeight: 500 }}>
                        incl. {formatMoney(tipAmount)} tip
                    </small>
                )}
            </p>
            {state.error && <div className="pos-react-modal__error" role="alert">{state.error}</div>}
            {recordError && (
                <div className="pos-react-modal__error" role="alert">
                    <p>
                        The card was charged {formatMoney(grandTotal)}, but the sale was not recorded: {recordError}
                        {' '}Do not take the card again.
                    </p>
                    <button
                        type="button"
                        className="pos-react-btn pos-react-btn--primary"
                        disabled={recording}
                        onClick={() => recordSale(state.intentId)}
                    >
                        {recording ? 'Recording…' : 'Try recording the sale again'}
                    </button>
                </div>
            )}
            {state.phase === 'busy' && (
                <div className="pos-react-stripe-terminal__busy" role="alert">
                    <p>This reader is busy on <strong>{state.busyBy || 'another station'}</strong>.</p>
                    <button
                        type="button"
                        className="pos-react-btn pos-react-btn--danger"
                        disabled={takeOverInFlight}
                        onClick={async () => {
                            const ok = await takeOver?.(selectedReaderId);
                            if (ok) {
                                ctrlRef.current?.start({ amount: grandTotal, cartFingerprint: `${cartId}-${grandTotal}` });
                            }
                        }}
                    >
                        {takeOverInFlight ? 'Taking over…' : 'Take over reader'}
                    </button>
                </div>
            )}
            {(state.phase === 'starting' || state.phase === 'waiting') && (
                <button
                    type="button"
                    className="pos-react-btn pos-react-btn--danger"
                    onClick={() => ctrlRef.current?.cancel()}
                >
                    Cancel reader
                </button>
            )}
            {canRetryTerminal && (
                <button
                    type="button"
                    className="pos-react-btn pos-react-btn--primary"
                    onClick={retryTerminal}
                >
                    {retryLabel}
                </button>
            )}
        </div>
    );
}
