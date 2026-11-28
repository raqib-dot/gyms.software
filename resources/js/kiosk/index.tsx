import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { createRoot, type Root } from 'react-dom/client';
import '../kiosk-sounds.js';
import {
    cancelCardReaderCollection,
    cardReaderStatus,
    collectOnCardReader,
    hasCardReaderBridge,
    installCardReaderBridge,
    keepCardReaderPaired,
} from '../card-reader/native.js';
import { initialAccessMethodOverlay, postSuccessAccessMethodOverlay, preferredInitialAccessMethod } from './accessMethodDefaults.js';
import { KioskKeyboard, kioskKeyboardField, type KioskFieldKeyboard } from './keyboard';
import {
    ArrowLeft,
    ArrowRight,
    BadgeCheck,
    Building2,
    CalendarDays,
    Camera,
    Check,
    ChevronDown,
    ChevronRight,
    CircleCheck,
    CircleUserRound,
    Clock,
    CreditCard,
    Delete,
    DoorOpen,
    Fingerprint,
    Globe2,
    Grip,
    HardHat,
    Headphones,
    HelpCircle,
    Home,
    IdCard,
    Loader2,
    LockKeyhole,
    LogOut,
    Mail,
    MapPin,
    MessageSquare,
    MessageSquareMore,
    Phone,
    Plus,
    Minus,
    Nfc,
    QrCode,
    ReceiptText,
    RotateCcw,
    Search,
    ScanBarcode,
    ShieldCheck,
    ShoppingCart,
    Siren,
    Star,
    Truck,
    User,
    UserPlus,
    Users,
    Wallet,
    Trash2,
    X,
    Zap,
} from './icons';

type AnyRecord = Record<string, any>;
type AccessMethodOverlay = 'pin' | 'qr_code' | 'fingerprint' | 'rfid' | 'visitor' | null;
type FingerprintCapturePhase = 'idle' | 'initializing' | 'ready' | 'captured' | 'checking' | 'unreadable';
type RegistrationFingerprintGuide = {
    phase: 'idle' | 'initializing' | 'ready' | 'captured' | 'checking' | 'saved' | 'error';
    activeIndex: number | null;
    message: string;
};
type AccessSubmitOverrides = {
    pin?: string;
    qrCode?: string;
    /** How the code reached us. Scanner-detected codes come from the camera. */
    qrEntryMode?: 'manual' | 'scanner';
    /** What the RFID reader (a keyboard wedge) typed for the card. */
    cardId?: string;
};

type KioskPayload = {
    screen: string;
    token: string;
    apiBase: string;
    /** Where the PC in the gym is, when the gym has one. */
    offline: KioskOffline;
    fingerprintWsUrl?: string;
    locale?: string;
    gym?: AnyRecord;
    settings?: AnyRecord;
    methods?: Record<string, boolean>;
    routes?: Record<string, string>;
    paymentOptions?: AnyRecord;
    data?: AnyRecord;
};

type MountableNode = HTMLElement & {
    _kioskReactRoot?: Root;
};

const DEFAULT_METHODS = {
    pin: false,
    qr_code: false,
    fingerprint: false,
    rfid: false,
};

const PIN_LENGTH = 5;
const KIOSK_IDLE_ACTIVE_MS  = 60_000;
const KIOSK_IDLE_WARNING_MS = 30_000;
const PIN_ENTRY_IDLE_REDIRECT_MS = KIOSK_IDLE_ACTIVE_MS + KIOSK_IDLE_WARNING_MS;
// Every register page lets go of the terminal sooner than the sign-in screens:
// 30s of stillness, then a 15s "Are you still there?" before returning home.
const REGISTER_IDLE_ACTIVE_MS = 30_000;
const REGISTER_IDLE_WARNING_MS = 15_000;
const REGISTER_IDLE_REDIRECT_MS = REGISTER_IDLE_ACTIVE_MS + REGISTER_IDLE_WARNING_MS;
const REGISTRATION_IDLE_EVENTS = ['pointerdown', 'pointermove', 'keydown', 'touchstart', 'click'] as const;
const REGISTRATION_SUCCESS_RETURN_MS = 10000;
/* How often the registration screen asks whether the member has tapped the
   link in their email yet. Often enough that the screen moves on while they
   are still looking at it, rare enough to be free. */
const EMAIL_VERIFICATION_POLL_MS = 3000;
/* How long the registration screen holds its idle countdown off while the
   member is on their phone tapping that link. */
const EMAIL_LINK_IDLE_GRACE_MS = 180_000;
/* Often enough that the foyer count is believable, rare enough that a wall
   of terminals does not hammer the endpoint. */
const OCCUPANCY_REFRESH_MS = 60_000;
const SUCCESS_RETURN_SECONDS = 5;
const FINGERPRINT_READER_INITIALIZE_DELAY_MS = 1200;
const FINGERPRINT_VERIFY_TIMEOUT_MS = 10000;
// A PIN check that never answers would otherwise sit on a full pad with the
// idle timer paused, and the kiosk would need staff to clear it. A card tap
// pauses the same countdown, so it needs the same deadline.
const PIN_VERIFY_TIMEOUT_MS = 12000;
const RFID_VERIFY_TIMEOUT_MS = 12000;
// A scanned QR code hands over to a check that marks the screen busy. If the
// overlay is still open this long after the scan and nothing is busy, the code
// was not accepted and the camera scans again.
const QR_RESCAN_SETTLE_MS = 600;
// A refused code is usually still being held up. It is read again only after
// it has been out of frame this long, or it would be sent several times a second.
const QR_REFUSED_CODE_IGNORE_MS = 2500;
const FINGERPRINT_UNCLEAR_RETRY_MIN_SCORE = 0.25;
const FINGERPRINT_UNCLEAR_MAX_RETRIES = 2;
const FINGERPRINT_UNCLEAR_RETRY_DELAY_MS = 700;
// The reader gives up after 15 s with nobody touching it. A capture that fails
// sooner than this had a finger on it: the reader turned that finger away
// (placed too early, off centre, too dry, read as a fake) or could not get a
// usable frame from it. Reader start-up is not counted, so the margin under
// 15 s only has to cover clock jitter.
const FINGERPRINT_NOBODY_THERE_MS = 13500;
const FINGERPRINT_UNREADABLE_MAX_RETRIES = 2;
// Long enough to read the line and lift the finger before the reader restarts:
// a finger resting on it while it calibrates is turned away again.
const FINGERPRINT_UNREADABLE_RETRY_DELAY_MS = 2200;
// A fingerprint error nobody answers must not greet the next member.
const FINGERPRINT_ERROR_DISMISS_MS = 20000;
const FINGERPRINT_UNREADABLE_MESSAGE = 'We could not read your finger. Lift it off the scanner.';
const FINGERPRINT_RESTARTING_MESSAGE = 'Keep your finger lifted while the scanner starts again.';
const FINGERPRINT_GAVE_UP_MESSAGE = 'We could not read your fingerprint. Please try again or ask a member of staff.';
const REGISTRATION_FINGERPRINT_RELEASE_DELAY_MS = 700;

type PinPadChange = React.Dispatch<React.SetStateAction<string>>;
type PinPadAction = 'digit' | 'delete' | 'clear';

const nextPinValue = (previousPin: string, action: PinPadAction, digit = ''): string => {
    if (action === 'clear') {
        return '';
    }

    if (action === 'delete') {
        return previousPin.slice(0, -1);
    }

    return previousPin.length < PIN_LENGTH ? `${previousPin}${digit}` : previousPin;
};

const debugPinPress = (action: PinPadAction, digit = '') => {
    if ((import.meta as any).env?.DEV) {
        console.debug('[kiosk-pin-pad] press', action === 'digit' ? digit : action);
    }
};

const initialRegistrationFingerprintGuide = (): RegistrationFingerprintGuide => ({
    phase: 'idle',
    activeIndex: null,
    message: 'Start a guided 3-scan capture.',
});

const createAbortError = (): Error => {
    const error = new Error('Fingerprint sign in cancelled.');
    error.name = 'AbortError';
    return error;
};

const isAbortError = (error: unknown): boolean => (
    error instanceof Error && error.name === 'AbortError'
);

function useIdleCountdown(
    totalMs: number,
    onTimeout: () => void,
    paused: boolean,
    warningMs: number = 0,
): { remainingMs: number; isWarning: boolean; resetTimer: () => void } {
    const [token, setToken] = useState(0);
    const [remainingMs, setRemainingMs] = useState(totalMs);
    const onTimeoutRef = useRef(onTimeout);

    useEffect(() => { onTimeoutRef.current = onTimeout; });

    const resetTimer = useCallback(() => setToken((t) => t + 1), []);

    useEffect(() => {
        setRemainingMs(totalMs);

        if (paused) {
            return;
        }

        const start = Date.now();

        const id = window.setInterval(() => {
            const elapsed = Date.now() - start;
            const rem = Math.max(0, totalMs - elapsed);
            setRemainingMs(rem);
            if (rem <= 0) {
                window.clearInterval(id);
                onTimeoutRef.current();
            }
        }, 100);

        return () => window.clearInterval(id);
    }, [token, paused, totalMs]);

    const isWarning = warningMs > 0 && remainingMs > 0 && remainingMs <= warningMs;

    return { remainingMs, isWarning, resetTimer };
}

/**
 * The kiosk page itself runs an inactivity timer that reloads the browser
 * (Settings → Kiosk → idle timeout). On screens where React counts the member
 * down itself, that reload lands right on top of "Are you still there?" and
 * wipes it off the screen mid-countdown. While our countdown owns the screen,
 * hold the page's reload off and let ours finish.
 */
const useOwnsIdleTimeout = (active = true): void => {
    useEffect(() => {
        if (!active) {
            return undefined;
        }

        const holdOff = (event: Event) => event.preventDefault();
        document.addEventListener('kiosk:idle-timeout', holdOff);

        return () => document.removeEventListener('kiosk:idle-timeout', holdOff);
    }, [active]);
};

type CardReaderPayment = {
    reference: string;
    status: string;
    settled: boolean;
    succeeded: boolean;
    readerLabel: string;
    amountLabel: string;
    failureMessage: string;
    // A handheld reader is collected on by this tablet's own Terminal SDK, so
    // these three only ever arrive for one of those. The secret is what lets
    // the SDK pick up the payment; the serial is checked against the reader
    // actually in the tablet's hand before anything is charged.
    collectionMode: string;
    clientSecret: string;
    serialNumber: string;
    // What the tablet's SDK said when it gave up on a handheld reader. Its
    // word is not final, so the payment stays open under this until the
    // server has asked Stripe whether the card was charged.
    readerStopped: string;
};

/**
 * How often the kiosk asks whether the card has been tapped yet.
 *
 * Stripe publishes no recommended interval. This is fast enough that the screen
 * changes about when the reader beeps, and slow enough not to hammer the API
 * for the minute or two a member may take to find their card.
 */
const CARD_READER_POLL_MS = 1500;

const readCardReaderPayment = (data: AnyRecord, fallbackLabel = ''): CardReaderPayment => ({
    reference: String(data.reference || ''),
    status: String(data.status || 'pending'),
    settled: Boolean(data.settled),
    succeeded: Boolean(data.succeeded),
    readerLabel: String(data.reader_label || fallbackLabel || ''),
    amountLabel: data.amount ? formatCurrency(data.amount, String(data.currency || 'GBP')) : '',
    // A card the reader refused says so in last_payment_error and nowhere
    // else when the tablet's SDK did the collecting — there is no Stripe-side
    // reader action to read a decline off.
    failureMessage: String(data.failure_message || data.last_payment_error_message || ''),
    collectionMode: String(data.collection_mode || ''),
    clientSecret: String(data.client_secret || ''),
    serialNumber: String(data.reader_serial_number || ''),
    readerStopped: '',
});

/**
 * Driving a payment on the card reader from a kiosk screen.
 *
 * The kiosk holds a reference, never a Stripe id, and asks the server what has
 * happened to it until the answer stops changing. Two things this owns that a
 * caller would otherwise have to remember:
 *
 *  - the page's own idle timer is held off while a member is standing at the
 *    reader, so the browser does not reload out from under a live payment;
 *  - polling stops the moment the payment settles, including when the screen
 *    goes away mid-payment.
 */
/**
 * Keep this tablet's Bluetooth card reader usable.
 *
 * Two errands the Android app cannot run itself. Its Terminal SDK needs a
 * Stripe connection token, and getting one takes this kiosk's token and
 * secret, which only the page has. And when the app pairs with a reader,
 * Stripe issues an id for it for the first time — so the reader has to be
 * reported, or it would never appear in Gym Settings for an owner to name.
 *
 * A third errand sits on top of those: pairing. The gym picks the reader for
 * this terminal in Gym Settings, and the tablet goes and finds that one.
 *
 * Runs once for the whole app, not per payment screen. The reader has to be
 * paired and ready before a member reaches the pay button — and a WisePad 3
 * pairing for the first time needs a member of staff to confirm a code, which
 * cannot wait until somebody is standing there with a card.
 *
 * A no-op in a browser and on a kiosk build with no SDK in it.
 */
const useKioskCardReaderBridge = (payload: KioskPayload): void => {
    useEffect(() => installCardReaderBridge({
        fetchToken: async () => {
            const data = await requestJson(payload, '/card-reader/connection-token', undefined, {
                method: 'GET',
                allowFailurePayload: true,
            });

            return {
                secret: String(data.secret || ''),
                location_id: String(data.location_id || ''),
                error: String(data.location_error || data.message || ''),
            };
        },
        registerReader: async (detail) => {
            await requestJson(payload, '/card-reader/mobile-readers', {
                serial_number: String(detail.serial_number || ''),
                device_type: String(detail.device_type || ''),
                stripe_reader_id: String(detail.stripe_reader_id || ''),
                stripe_location_id: String(detail.location_id || ''),
                label: String(detail.label || ''),
            });
        },
    }), [payload]);

    // Which handheld this terminal has been given in Gym Settings. A check-in
    // kiosk carries it with its renewal options and a registration kiosk with
    // its registration options; a countertop reader sends no serial at all.
    const assigned = [payload.paymentOptions?.renewal, payload.paymentOptions?.registration]
        .find((options) => options && typeof options === 'object' && String(options.card_reader_serial_number || '') !== '');
    const serialNumber = String(assigned?.card_reader_serial_number || '');
    const label = String(assigned?.card_reader_label || '');

    // Declared after the bridge above, so the token provider is in place
    // before the first pairing attempt asks Stripe for a token.
    useEffect(() => keepCardReaderPaired({
        serialNumber,
        label,
        // Stripe reports every Bluetooth reader as offline, so Gym Settings >
        // Terminals can only show what this tablet says — including how far
        // through its firmware update a newly paired reader is.
        reportState: (report) => {
            requestJson(payload, '/card-reader/reader-state', report).catch(() => {
                // Never worth interrupting a member at the kiosk over. The
                // next tick tries again, and the page treats silence as
                // "nothing is happening".
            });
        },
    }), [serialNumber, label, payload]);
};

const useCardReaderPayment = (payload: KioskPayload) => {
    const [payment, setPayment] = useState<CardReaderPayment | null>(null);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const [prompt, setPrompt] = useState('');
    const waiting = payment !== null && !payment.settled;

    useOwnsIdleTimeout(waiting);

    // What the reader is asking for. On a handheld there is no screen on the
    // device worth reading from across a desk, so "insert your card" and
    // "try another card" have to appear on the kiosk instead. A decline also
    // arrives here first — the server only finds out on its next poll.
    useEffect(() => {
        const handler = (event: Event): void => {
            const detail = (event as CustomEvent).detail;
            if (!detail || typeof detail !== 'object') return;

            if (detail.type === 'display' && detail.message) {
                setPrompt(String(detail.message));

                return;
            }

            if (detail.type !== 'payment') return;

            const phase = String(detail.phase || '');
            if (phase === 'collecting' || phase === 'processing') {
                setPrompt(String(detail.message || ''));
            } else if (phase === 'canceled' || phase === 'failed') {
                const message = String(detail.message || '')
                    || (phase === 'canceled'
                        ? 'The payment was cancelled on the reader.'
                        : 'The payment was not completed.');

                setPrompt('');

                // The reader has stopped asking for a card, but the server's
                // payment is still open — a cancel on the reader leaves the
                // intent waiting for a payment method, so the plain poll never
                // settles it, and the member was left looking at "Tap your
                // card" with nothing asking for one.
                //
                // It is not settled here either. The SDK calls every confirm
                // that went wrong "failed", including one where the tablet
                // lost its network after Stripe had charged the card. Taking
                // its word showed "Payment not taken" with Try again, and the
                // member paid twice. The payment is marked as stopped and the
                // poll below gets the real answer from the server.
                setPayment((current) => (current && !current.settled
                    ? { ...current, readerStopped: message }
                    : current));
            } else if (phase === 'confirmed') {
                setPrompt('');
            }
        };

        window.addEventListener('ordello-native-terminal', handler);

        return () => window.removeEventListener('ordello-native-terminal', handler);
    }, []);

    useEffect(() => {
        if (!payment || payment.settled) {
            return undefined;
        }

        let stopped = false;
        const reference = payment.reference;
        const readerStopped = payment.readerStopped !== '';

        const tick = async () => {
            try {
                // Once the reader has given up, ask for a cancel rather than
                // the status. The server asks Stripe first: a card that was
                // charged comes back paid, one being authorised stays open,
                // and only a payment nobody was charged for is cancelled.
                const data = readerStopped
                    ? await requestJson(payload, `/card-reader/payments/${encodeURIComponent(reference)}/cancel`, {})
                    : await requestJson(payload, `/card-reader/payments/${encodeURIComponent(reference)}`, undefined, { method: 'GET' });
                if (!stopped) {
                    setPayment((current) => {
                        if (!current || current.reference !== reference) {
                            return current;
                        }

                        const next = readCardReaderPayment(data, current.readerLabel);
                        if (current.readerStopped === '') {
                            return next;
                        }

                        // Not charged: the reader's own reason is the one to show.
                        return next.settled && !next.succeeded
                            ? { ...next, readerStopped: current.readerStopped, failureMessage: current.readerStopped }
                            : { ...next, readerStopped: current.readerStopped };
                    });
                }
            } catch {
                // A dropped poll is not a failed payment. Keep asking: the
                // member is still standing at the reader either way.
            }
        };

        if (readerStopped) {
            void tick();
        }
        const timer = window.setInterval(tick, CARD_READER_POLL_MS);

        return () => {
            stopped = true;
            window.clearInterval(timer);
        };
    }, [payload, payment?.reference, payment?.settled, payment?.readerStopped]);

    // The reader's reason reaches the screen behind the prompt only once the
    // server agrees nobody was charged.
    useEffect(() => {
        if (payment?.settled && !payment.succeeded && payment.readerStopped !== '') {
            setError(payment.readerStopped);
        }
    }, [payment?.settled, payment?.succeeded, payment?.readerStopped]);

    const start = async (body: AnyRecord): Promise<void> => {
        setBusy(true);
        setError('');
        try {
            const data = await requestJson(payload, '/card-reader/payments', body);
            const started = readCardReaderPayment(data);

            // A handheld reader gets nothing from Stripe: this tablet's own
            // Terminal SDK has to ask it for the card. The server has created
            // the payment and stays the authority on whether it went through,
            // so if the handoff fails the payment is cancelled rather than
            // left sitting there looking live.
            //
            // A renewal the reader had already taken comes back paid. There
            // is nothing to collect, and it goes straight to being recorded.
            if (started.collectionMode === 'native_sdk' && !started.settled) {
                const connected = String(cardReaderStatus()?.serial_number || '').trim();

                if (!hasCardReaderBridge()) {
                    setError('This screen cannot take a card on the reader. Please ask a member of staff.');
                    void requestJson(payload, `/card-reader/payments/${encodeURIComponent(started.reference)}/cancel`, {})
                        .catch(() => undefined);

                    return;
                }

                // Charging the wrong device is worse than not charging at all,
                // so a mismatch stops here.
                if (started.serialNumber && connected && started.serialNumber !== connected) {
                    setError('This screen is paired with a different card reader. Please ask a member of staff.');
                    void requestJson(payload, `/card-reader/payments/${encodeURIComponent(started.reference)}/cancel`, {})
                        .catch(() => undefined);

                    return;
                }

                const handoff = collectOnCardReader({
                    client_secret: started.clientSecret,
                    payment_intent_id: started.reference,
                });

                if (!handoff.ok) {
                    setError(handoff.message || 'The card reader is not connected. Please ask a member of staff.');
                    void requestJson(payload, `/card-reader/payments/${encodeURIComponent(started.reference)}/cancel`, {})
                        .catch(() => undefined);

                    return;
                }
            }

            setPayment(started);
        } catch (err) {
            setError(err instanceof Error ? err.message : 'Unable to start the card reader.');
        } finally {
            setBusy(false);
        }
    };

    const cancel = async (): Promise<void> => {
        if (!payment || payment.settled) {
            setPayment(null);

            return;
        }

        setBusy(true);
        // Stop the reader prompting first. On a handheld the SDK owns the
        // prompt, and the server has no way to take it off the screen.
        if (payment.collectionMode === 'native_sdk') {
            cancelCardReaderCollection();
        }
        try {
            const data = await requestJson(payload, `/card-reader/payments/${encodeURIComponent(payment.reference)}/cancel`, {});
            const next = readCardReaderPayment(data, payment.readerLabel);
            // Stripe will not cancel once a card is being authorised. If it
            // refused, the payment is still live and the poll settles it.
            setPayment((current) => (next.succeeded
                ? next
                : (next.settled ? null : { ...next, readerStopped: current?.readerStopped ?? '' })));
        } catch {
            // The cancel never reached the server, so the amount may still be
            // on the reader. Dropping the payment here would lose the only
            // handle we have on it — keep polling and say so.
            setError('That did not cancel. Wait a moment, or ask a member of staff.');
        } finally {
            setBusy(false);
        }
    };

    const clear = (): void => {
        setPayment(null);
        setError('');
        setPrompt('');
    };

    return { payment, error, busy, waiting, prompt, start, cancel, clear, setError };
};

/**
 * The screen a member sees while the reader is waiting for their card.
 *
 * Rendered over whatever screen started it, with its own colours, because the
 * registration and renewal screens do not share a palette and this has to read
 * the same on both.
 */
const CardReaderPrompt = ({
    payment,
    busy,
    onCancel,
    onRetry,
    onDismiss,
}: {
    payment: CardReaderPayment;
    busy: boolean;
    onCancel: () => void;
    onRetry?: () => void;
    onDismiss: () => void;
}) => {
    const failed = payment.settled && !payment.succeeded;
    // The reader gave up and the server has not yet said whether the card was
    // charged. No buttons: Try again here is how a member pays twice. Not
    // shown over a Cancel the member pressed themselves, which is answered
    // in a moment.
    const checking = !payment.settled && payment.readerStopped !== '' && !busy;

    return (
        <div className="fixed inset-0 z-[120] flex items-center justify-center bg-slate-950/80 p-6 backdrop-blur-sm">
            <div className="w-full max-w-md rounded-3xl bg-white p-8 text-center shadow-2xl">
                {checking ? (
                    <>
                        <div className="mx-auto h-14 w-14 animate-pulse rounded-full bg-blue-100" aria-hidden="true" />
                        <h2 className="mt-5 text-2xl font-black text-slate-900">Checking your payment</h2>
                        <p className="mt-3 text-base text-slate-600">
                            The card reader stopped. Please wait while we check whether your card was charged.
                        </p>
                        <p className="mt-3 text-sm text-slate-500">
                            If this screen does not change, ask a member of staff. Do not pay again.
                        </p>
                    </>
                ) : failed ? (
                    <>
                        <h2 className="text-2xl font-black text-slate-900">Payment not taken</h2>
                        <p className="mt-3 text-base text-slate-600">
                            {payment.failureMessage || 'The card was declined. Try another card, or ask a member of staff.'}
                        </p>
                        <div className="mt-7 flex flex-col gap-2">
                            {onRetry ? (
                                <button type="button" onClick={onRetry} disabled={busy} className="rounded-xl bg-blue-600 px-5 py-3 text-base font-bold text-white disabled:opacity-60">
                                    Try again
                                </button>
                            ) : null}
                            <button type="button" onClick={onDismiss} disabled={busy} className="rounded-xl border border-slate-300 px-5 py-3 text-base font-bold text-slate-700 disabled:opacity-60">
                                Back
                            </button>
                        </div>
                    </>
                ) : (
                    <>
                        <div className="mx-auto h-14 w-14 animate-pulse rounded-full bg-blue-100" aria-hidden="true" />
                        <h2 className="mt-5 text-2xl font-black text-slate-900">Tap your card</h2>
                        <p className="mt-3 text-base text-slate-600">
                            {payment.amountLabel
                                ? `Present your card on the reader to pay ${payment.amountLabel}.`
                                : 'Present your card on the reader.'}
                        </p>
                        {payment.readerLabel ? (
                            <p className="mt-1 text-sm text-slate-400">{payment.readerLabel}</p>
                        ) : null}
                        <button type="button" onClick={onCancel} disabled={busy} className="mt-7 w-full rounded-xl border border-slate-300 px-5 py-3 text-base font-bold text-slate-700 disabled:opacity-60">
                            Cancel
                        </button>
                    </>
                )}
            </div>
        </div>
    );
};

/** How far a finger may drift on these panels and still have meant to press. */
const TAP_SLOP_PX = 24;
/** Long enough for the browser's own click to arrive first, short enough not to feel slow. */
const TAP_RESCUE_MS = 90;
/** The PIN pad and the on-screen keyboard act on pointerdown themselves. */
const SELF_HANDLED_KEYS = '.kiosk-pin-key, .kiosk-kb-key, .kiosk-kb-hide';

const pressableFor = (node: EventTarget | null): HTMLElement | null => {
    if (!(node instanceof Element)) {
        return null;
    }

    const pressable = node.closest<HTMLElement>('button, a[href], [role="button"]');
    if (!pressable || pressable.matches(SELF_HANDLED_KEYS)) {
        return null;
    }

    const inert = (pressable as HTMLButtonElement).disabled === true
        || pressable.getAttribute('aria-disabled') === 'true';

    return inert ? null : pressable;
};

/**
 * The PIN pad is the one part of the kiosk that always feels right, and the
 * reason is that it acts on pointerdown. Everything else waits for a click,
 * and a click never arrives if the finger drifts a few pixels on the way up —
 * the browser calls that a scroll, not a tap. On a wall-mounted panel people
 * press at an angle and roll their finger, so presses go missing, and the
 * member presses again harder.
 *
 * This does two things for every button and link on the kiosk: paints the
 * press straight onto the DOM node so it feels instant, and, if the browser
 * swallowed the click, sends it on. Firing on pointerdown like the PIN pad
 * would be wrong here — a graze must not submit a registration.
 */
const useKioskTapRescue = (): void => {
    useEffect(() => {
        let pressed: HTMLElement | null = null;
        let pointerId = -1;
        let startX = 0;
        let startY = 0;
        let timer = 0;
        let rescued: HTMLElement | null = null;
        let rescuedTimer = 0;
        let sendingRescue = false;

        const releasePress = () => {
            pressed?.classList.remove('kiosk-pressed');
            pressed = null;
        };

        const onPointerDown = (event: PointerEvent) => {
            const target = pressableFor(event.target);
            if (!target) {
                return;
            }

            releasePress();
            pressed = target;
            pointerId = event.pointerId;
            startX = event.clientX;
            startY = event.clientY;
            target.classList.add('kiosk-pressed');
        };

        const onPointerUp = (event: PointerEvent) => {
            const target = pressed;
            releasePress();

            if (!target || event.pointerId !== pointerId || !target.isConnected) {
                return;
            }

            // Drifted far enough that they were scrolling, not pressing.
            if (Math.hypot(event.clientX - startX, event.clientY - startY) > TAP_SLOP_PX) {
                return;
            }

            window.clearTimeout(timer);
            timer = window.setTimeout(() => {
                if (!target.isConnected) {
                    return;
                }

                rescued = target;
                window.clearTimeout(rescuedTimer);
                // A late real click must not land on top of ours and submit twice.
                rescuedTimer = window.setTimeout(() => { rescued = null; }, 500);
                // click() dispatches synchronously, so this flag is set for
                // exactly our own event and nothing else. isTrusted would not do:
                // anything else in the app calling .click() looks the same.
                sendingRescue = true;
                target.click();
                sendingRescue = false;
            }, TAP_RESCUE_MS);
        };

        const onClickCapture = (event: MouseEvent) => {
            const target = pressableFor(event.target);
            if (!target) {
                return;
            }

            if (sendingRescue) {
                return; // Ours. Let it run.
            }

            if (target === rescued) {
                event.preventDefault();
                event.stopImmediatePropagation();
                return;
            }

            window.clearTimeout(timer); // The browser delivered it after all.
        };

        document.addEventListener('pointerdown', onPointerDown, true);
        document.addEventListener('pointerup', onPointerUp, true);
        document.addEventListener('pointercancel', releasePress, true);
        document.addEventListener('click', onClickCapture, true);

        return () => {
            window.clearTimeout(timer);
            window.clearTimeout(rescuedTimer);
            releasePress();
            document.removeEventListener('pointerdown', onPointerDown, true);
            document.removeEventListener('pointerup', onPointerUp, true);
            document.removeEventListener('pointercancel', releasePress, true);
            document.removeEventListener('click', onClickCapture, true);
        };
    }, []);
};

const CircularCountdown = ({ totalSeconds, remainingMs, tone = 'dark' }: { totalSeconds: number; remainingMs: number; tone?: 'light' | 'dark' }) => {
    const size = 52;
    const sw = 4;
    const r = (size - sw) / 2;
    const circ = 2 * Math.PI * r;
    const frac = Math.max(0, Math.min(1, remainingMs / (totalSeconds * 1000)));
    const offset = circ * (1 - frac);
    const secs = Math.ceil(remainingMs / 1000);
    const color = frac <= 0.3 ? '#f87171' : frac <= 0.6 ? '#fbbf24' : '#34d399';
    const trackColor = tone === 'light' ? 'rgba(15,23,42,0.10)' : 'rgba(255,255,255,0.12)';
    const secondsColor = tone === 'light' ? '#111827' : color;

    return (
        <div className="relative shrink-0" style={{ width: size, height: size }}>
            <svg width={size} height={size} style={{ transform: 'rotate(-90deg)' }}>
                <circle cx={size / 2} cy={size / 2} r={r} fill="none" stroke={trackColor} strokeWidth={sw} />
                <circle
                    cx={size / 2} cy={size / 2} r={r}
                    fill="none"
                    stroke={color}
                    strokeWidth={sw}
                    strokeLinecap="round"
                    strokeDasharray={circ}
                    strokeDashoffset={offset}
                    style={{ transition: 'stroke-dashoffset 0.1s linear, stroke 0.4s' }}
                />
            </svg>
            <div className="absolute inset-0 flex items-center justify-center">
                <span className="text-sm font-black leading-none tabular-nums" style={{ color: secondsColor }}>{secs}</span>
            </div>
        </div>
    );
};

const KioskIdleWarning = ({
    remainingMs,
    onDismiss,
    fullPage = false,
    warningSeconds = KIOSK_IDLE_WARNING_MS / 1000,
}: {
    remainingMs: number;
    onDismiss: () => void;
    fullPage?: boolean;
    warningSeconds?: number;
}) => {
    // The stage is its own stacking context, so an inline z-50 still loses to
    // anything pinned to the body — the on-screen keyboard included. The
    // full-page warning goes to the body and sits above all of it.
    const containerClass = fullPage
        ? 'fixed inset-0 z-[95] flex items-center justify-center bg-slate-950/80 backdrop-blur-md'
        : 'absolute inset-0 z-20 flex items-center justify-center rounded-[inherit] bg-slate-950/95 backdrop-blur-sm';

    const panel = (
        <div className={containerClass}>
            <div className="flex w-full max-w-sm flex-col items-center gap-6 rounded-3xl border border-white/12 bg-slate-900/98 p-10 text-center text-white shadow-[0_32px_80px_rgba(0,0,0,0.6)]">
                <CircularCountdown totalSeconds={warningSeconds} remainingMs={remainingMs} />
                <div>
                    <h2 className="text-2xl font-black tracking-tight">Are you still there?</h2>
                    <p className="mt-2 text-sm font-medium leading-relaxed text-white/55">
                        You'll be returned to the home screen shortly.
                    </p>
                </div>
                <button
                    type="button"
                    onClick={onDismiss}
                    className="inline-flex min-h-12 w-full items-center justify-center gap-2 rounded-2xl border border-white/20 bg-white/10 px-8 text-sm font-black text-white transition hover:border-white/30 hover:bg-white/15 active:scale-[0.98]"
                >
                    Yes, I'm here
                </button>
            </div>
        </div>
    );

    return fullPage ? <OverlayPortal>{panel}</OverlayPortal> : panel;
};

/**
 * Idle handling for the register pages. The kiosk layout's own timer reloads
 * the current URL, which would leave the terminal parked on a half-filled
 * register form; this counts the visitor down and sends them home instead.
 * Pass `paused` while a submit is in flight or the screen is already leaving.
 */
function useRegisterIdleReturn(payload: KioskPayload, paused = false): { overlay: React.ReactNode; resetTimer: () => void } {
    const homeUrl = String(payload.routes?.home || '').trim();
    const active = homeUrl !== '';

    useOwnsIdleTimeout(active);

    const { remainingMs, isWarning, resetTimer } = useIdleCountdown(
        REGISTER_IDLE_REDIRECT_MS,
        () => { kioskGo(homeUrl); },
        !active || paused,
        REGISTER_IDLE_WARNING_MS,
    );

    useEffect(() => {
        REGISTRATION_IDLE_EVENTS.forEach((evt) => window.addEventListener(evt, resetTimer, { passive: true }));
        return () => {
            REGISTRATION_IDLE_EVENTS.forEach((evt) => window.removeEventListener(evt, resetTimer));
        };
    }, [resetTimer]);

    return {
        overlay: isWarning
            ? (
                <KioskIdleWarning
                    remainingMs={remainingMs}
                    onDismiss={resetTimer}
                    warningSeconds={REGISTER_IDLE_WARNING_MS / 1000}
                    fullPage
                />
            )
            : null,
        resetTimer,
    };
}

const isFingerprintNoImageCaptureFailure = (error: unknown): boolean => {
    const message = error instanceof Error ? error.message : String(error || '');

    return message.toLowerCase().includes('capture failed (no image)');
};

type FingerprintCaptureError = Error & { waitedMs?: number };

/** A capture failure that remembers how long the reader had been waiting. */
const fingerprintCaptureError = (message: string, waitedMs: number): FingerprintCaptureError => (
    Object.assign(new Error(message), { waitedMs })
);

/**
 * What an empty capture means. The Android app sends the same "no image" text
 * whether nobody came near the reader or the reader turned a finger away, and
 * the kiosk used to treat both as an empty room: it went home without a word
 * while a member stood there with a finger on the scanner. Only the wait tells
 * them apart, so a failure with no wait recorded is taken as a finger — saying
 * something to an empty room costs less than saying nothing to a member.
 */
const fingerprintCaptureOutcome = (error: unknown): 'nobody_there' | 'unreadable' | 'other' => {
    if (!isFingerprintNoImageCaptureFailure(error)) {
        return 'other';
    }

    const waitedMs = Number((error as FingerprintCaptureError).waitedMs);

    return Number.isFinite(waitedMs) && waitedMs >= FINGERPRINT_NOBODY_THERE_MS ? 'nobody_there' : 'unreadable';
};

const redirectToKioskHome = (payload: KioskPayload): boolean => {
    const homeUrl = String(payload.routes?.home || payload.routes?.checkIn || '').trim();
    if (homeUrl === '') {
        return false;
    }

    kioskGo(homeUrl);
    return true;
};

const wait = (milliseconds: number, signal?: AbortSignal): Promise<void> => new Promise((resolve, reject) => {
    if (signal?.aborted) {
        reject(createAbortError());
        return;
    }

    let timeout: number;
    const cleanup = () => {
        signal?.removeEventListener('abort', onAbort);
    };
    const onAbort = () => {
        window.clearTimeout(timeout);
        cleanup();
        reject(createAbortError());
    };

    timeout = window.setTimeout(() => {
        cleanup();
        resolve();
    }, milliseconds);

    signal?.addEventListener('abort', onAbort, { once: true });
});

function createTimeoutSignal(signal?: AbortSignal, timeoutMs?: number): { signal?: AbortSignal; cleanup: () => void; didTimeout: () => boolean } {
    if (!timeoutMs || timeoutMs <= 0) {
        return { signal, cleanup: () => undefined, didTimeout: () => false };
    }

    const controller = new AbortController();
    let timedOut = false;
    let timeout: number | null = null;
    const cleanup = () => {
        if (timeout !== null) {
            window.clearTimeout(timeout);
            timeout = null;
        }
        signal?.removeEventListener('abort', onAbort);
    };
    const onAbort = () => {
        cleanup();
        controller.abort();
    };

    if (signal?.aborted) {
        controller.abort();
    } else {
        signal?.addEventListener('abort', onAbort, { once: true });
        timeout = window.setTimeout(() => {
            timedOut = true;
            cleanup();
            controller.abort();
        }, timeoutMs);
    }

    return { signal: controller.signal, cleanup, didTimeout: () => timedOut };
}

const screenTitle: Record<string, string> = {
    'check-in': 'Member sign in',
    'check-out': 'Member sign out',
    registration: 'How can we help you today?',
    'member-registration': 'Member registration',
    'guest-registration': 'Visitor entry',
    classes: 'Book a class',
    pos: 'POS terminal',
    feedback: 'Share feedback',
};

const getCsrfToken = (): string => {
    const node = document.querySelector('meta[name="csrf-token"]');
    return node instanceof HTMLMetaElement ? node.content : '';
};

/**
 * Where this tablet sends its requests.
 *
 * A gym can have a PC in the building holding a copy of itself, so the kiosks
 * keep working when the line drops. The gym's server always comes first: the
 * tablet only turns to the PC while the server cannot be reached, and goes
 * back the moment the server answers again. The PC then sends up everything
 * that happened on it while it stood in (docs/KIOSK_OFFLINE_MODE.md).
 *
 * hubUrl is null for every gym without a PC, which is all of them until one is
 * set up, and the tablet then behaves exactly as it always has.
 */
type KioskOffline = {
    hubUrl: string | null;
    probeTimeoutMs: number;
    probeIntervalMs: number;
    cloudProbeIntervalMs: number;
};

const normalizeOffline = (raw: unknown): KioskOffline => {
    const source = raw && typeof raw === 'object' ? raw as AnyRecord : {};
    const hubUrl = typeof source.hubUrl === 'string' && source.hubUrl.trim() !== ''
        ? source.hubUrl.trim()
        : null;

    return {
        hubUrl,
        probeTimeoutMs: Number(source.probeTimeoutMs) > 0 ? Number(source.probeTimeoutMs) : 1500,
        probeIntervalMs: Number(source.probeIntervalMs) > 0 ? Number(source.probeIntervalMs) : 15000,
        cloudProbeIntervalMs: Number(source.cloudProbeIntervalMs) > 0 ? Number(source.cloudProbeIntervalMs) : 5000,
    };
};

/**
 * Whether the gym's server and the PC in the gym are answering.
 *
 * Module-level rather than React state on purpose: requestJson is called from
 * timers, camera callbacks and scanner handlers that are not inside a
 * component, and every one of them has to agree about where requests go. Two
 * sources of truth here would mean a sign-in going to the PC and the photo
 * that belongs to it going to the server.
 */
const reachability = {
    // Both start hopeful: 0 means "never checked", and the first real request
    // is a better probe than a probe is.
    cloudUp: true,
    cloudCheckedAt: 0,
    hubUp: true,
    hubCheckedAt: 0,
};

const markCloud = (up: boolean): void => {
    reachability.cloudUp = up;
    reachability.cloudCheckedAt = Date.now();
};

const markHub = (up: boolean): void => {
    reachability.hubUp = up;
    reachability.hubCheckedAt = Date.now();
};

// The server is used whenever it is thought to be up, and asked again every
// few seconds while it is not, so the tablet is back on it as soon as it is.
const shouldTryCloudFirst = (offline: KioskOffline): boolean => (
    reachability.cloudUp || Date.now() - reachability.cloudCheckedAt >= offline.cloudProbeIntervalMs
);

const shouldTryHub = (offline: KioskOffline): boolean => {
    if (offline.hubUrl === null) {
        return false;
    }

    if (reachability.hubUp) {
        return true;
    }

    // It was down. Look again occasionally — a gym that reboots the PC should
    // not have to reboot the tablets too.
    return Date.now() - reachability.hubCheckedAt >= offline.probeIntervalMs;
};

// Asks the gym's server whether it is there, without sending it anything that
// changes something. Gives up when the caller does.
const cloudAnswers = async (offline: KioskOffline, signal?: AbortSignal): Promise<boolean> => {
    if (signal?.aborted) {
        return false;
    }

    const controller = new AbortController();
    const giveUp = window.setTimeout(() => controller.abort(), Math.max(2000, offline.probeTimeoutMs * 2));
    const abort = (): void => controller.abort();
    signal?.addEventListener('abort', abort);
    try {
        const response = await fetch(`${window.location.origin}/up`, {
            method: 'GET',
            cache: 'no-store',
            credentials: 'same-origin',
            signal: controller.signal,
        });

        // A proxy answering 502/503/504 for a server it cannot reach is the
        // server not being there, as far as the tablet is concerned.
        return response.status < 500;
    } catch {
        return false;
    } finally {
        window.clearTimeout(giveUp);
        signal?.removeEventListener('abort', abort);
    }
};

let cloudWatchStarted = false;

/**
 * Keep asking the gym's server whether it is there, so the tablet knows the
 * line has dropped before a member taps — not by making them wait out a
 * request that will never come back — and knows it is back within seconds.
 * Only for gyms with a PC to fall back to.
 */
const startCloudWatch = (offline: KioskOffline): void => {
    if (cloudWatchStarted || offline.hubUrl === null || typeof window === 'undefined') {
        return;
    }
    cloudWatchStarted = true;

    let inFlight = false;
    const check = async (): Promise<void> => {
        if (inFlight) {
            return;
        }
        inFlight = true;
        try {
            markCloud(await cloudAnswers(offline));
        } finally {
            inFlight = false;
        }
    };

    window.addEventListener('offline', () => markCloud(false));
    window.addEventListener('online', () => void check());
    window.setInterval(() => void check(), offline.cloudProbeIntervalMs);
    void check();
};

const normalizePayload = (raw: unknown): KioskPayload => {
    const source = raw && typeof raw === 'object' ? raw as AnyRecord : {};

    return {
        screen: String(source.screen || 'check-in'),
        token: String(source.token || ''),
        apiBase: String(source.apiBase || ''),
        offline: normalizeOffline(source.offline),
        fingerprintWsUrl: String(source.fingerprintWsUrl || ''),
        locale: String(source.locale || 'en-GB'),
        gym: source.gym && typeof source.gym === 'object' ? source.gym : {},
        settings: source.settings && typeof source.settings === 'object' ? source.settings : {},
        methods: { ...DEFAULT_METHODS, ...(source.methods || {}) },
        routes: source.routes && typeof source.routes === 'object' ? source.routes : {},
        paymentOptions: source.paymentOptions && typeof source.paymentOptions === 'object' ? source.paymentOptions : {},
        data: source.data && typeof source.data === 'object' ? source.data : {},
    };
};

const parsePayload = (): KioskPayload => {
    const payloadNode = document.getElementById('kiosk-react-payload');
    if (!payloadNode?.textContent) {
        return normalizePayload({});
    }

    try {
        return normalizePayload(JSON.parse(payloadNode.textContent));
    } catch {
        return normalizePayload({});
    }
};

type CameraRotation = 0 | 90 | 180 | 270;

/**
 * How the terminal's camera is physically mounted (Settings → Terminals →
 * Camera rotation). Previews are turned by this so members look upright, and
 * captured photos are drawn turned the same way so what is saved matches.
 */
const cameraRotationFor = (payload: KioskPayload): CameraRotation => {
    const raw = Number((payload.settings as AnyRecord | undefined)?.camera_rotation ?? 0);
    return raw === 90 || raw === 180 || raw === 270 ? raw : 0;
};

/**
 * Style that turns a preview so the member appears upright, showing the whole
 * frame. Cameras differ (some already hand over portrait-sized frames with
 * sideways content), so the shrink needed after a quarter turn is worked out
 * from the real videoWidth/videoHeight against the element's box once the
 * stream is up, rather than guessed.
 */
const useRotatedPreviewStyle = (
    videoRef: React.RefObject<HTMLVideoElement | null>,
    rotation: CameraRotation,
    active = true,
): React.CSSProperties | undefined => {
    const [scale, setScale] = useState(1);

    useEffect(() => {
        const video = videoRef.current;
        if (!video || !active || rotation === 0 || rotation === 180) {
            return undefined;
        }
        const update = () => {
            const vw = video.videoWidth;
            const vh = video.videoHeight;
            const boxW = video.clientWidth;
            const boxH = video.clientHeight;
            if (!vw || !vh || !boxW || !boxH) {
                return;
            }
            // The frame as object-fit: contain lays it out in the box...
            const fit = Math.min(boxW / vw, boxH / vh);
            const frameW = vw * fit;
            const frameH = vh * fit;
            // ...then turned a quarter: frameH wide, frameW tall. Scale it to the
            // largest size that still shows the whole frame inside the box.
            setScale(Math.min(boxW / frameH, boxH / frameW));
        };
        update();
        video.addEventListener('loadedmetadata', update);
        video.addEventListener('playing', update);
        video.addEventListener('resize', update);
        window.addEventListener('resize', update);
        return () => {
            video.removeEventListener('loadedmetadata', update);
            video.removeEventListener('playing', update);
            video.removeEventListener('resize', update);
            window.removeEventListener('resize', update);
        };
    }, [videoRef, rotation, active]);

    if (rotation === 0) {
        return undefined;
    }
    if (rotation === 180) {
        return { transform: 'rotate(180deg)', transformOrigin: 'center center' };
    }
    return {
        objectFit: 'contain',
        transform: `rotate(${rotation}deg) scale(${scale.toFixed(4)})`,
        transformOrigin: 'center center',
    };
};

/**
 * Draw the current video frame onto the canvas, turned so the photo is upright.
 * Pass bounds to shrink large frames before they are encoded and uploaded.
 */
const drawRotatedFrame = (
    video: HTMLVideoElement,
    canvas: HTMLCanvasElement,
    rotation: CameraRotation,
    bounds?: { maxWidth: number; maxHeight: number },
): void => {
    const width = video.videoWidth || 640;
    const height = video.videoHeight || 480;
    const quarterTurn = rotation === 90 || rotation === 270;
    const frameWidth = quarterTurn ? height : width;
    const frameHeight = quarterTurn ? width : height;
    const scale = bounds
        ? Math.min(bounds.maxWidth / frameWidth, bounds.maxHeight / frameHeight, 1)
        : 1;
    canvas.width = Math.max(1, Math.round(frameWidth * scale));
    canvas.height = Math.max(1, Math.round(frameHeight * scale));
    const ctx = canvas.getContext('2d');
    if (!ctx) {
        return;
    }
    const drawWidth = width * scale;
    const drawHeight = height * scale;
    ctx.save();
    ctx.translate(canvas.width / 2, canvas.height / 2);
    ctx.rotate((rotation * Math.PI) / 180);
    ctx.drawImage(video, -drawWidth / 2, -drawHeight / 2, drawWidth, drawHeight);
    ctx.restore();
};

/** Wait until the element is actually playing frames, not just holding a stream. */
const waitForVideoFrame = async (video: HTMLVideoElement, timeoutMs = 4000): Promise<void> => {
    const startedAt = Date.now();
    while (video.readyState < 2 || !video.videoWidth || !video.videoHeight) {
        if (Date.now() - startedAt > timeoutMs) {
            throw new Error('Camera did not produce a frame in time.');
        }
        await wait(80);
    }
};

/**
 * One camera for the whole kiosk.
 *
 * Tablets and kiosk boards usually only let one page consumer hold the camera,
 * so the QR scanner, the photo steps and the silent check-in capture all share
 * a single stream instead of each opening their own. Consumers attach and
 * detach; the stream itself lives until the page goes away.
 */
const kioskCamera = (() => {
    const constraints: MediaStreamConstraints = {
        video: { width: { ideal: 640 }, height: { ideal: 480 }, facingMode: { ideal: 'user' } },
        audio: false,
    };
    let stream: MediaStream | null = null;
    let opening: Promise<MediaStream> | null = null;
    let offscreenVideo: HTMLVideoElement | null = null;
    let teardownBound = false;

    const isLive = (candidate: MediaStream | null): boolean => !!candidate
        && candidate.getVideoTracks().some((track) => track.readyState === 'live');

    const stop = (): void => {
        stream?.getTracks().forEach((track) => track.stop());
        stream = null;
        if (offscreenVideo) {
            offscreenVideo.srcObject = null;
            offscreenVideo.remove();
            offscreenVideo = null;
        }
    };

    const open = (): Promise<MediaStream> => {
        if (isLive(stream)) {
            return Promise.resolve(stream as MediaStream);
        }

        stream = null;
        if (!opening) {
            if (!navigator.mediaDevices?.getUserMedia) {
                return Promise.reject(new Error('This kiosk browser cannot use the camera.'));
            }
            if (!teardownBound) {
                teardownBound = true;
                window.addEventListener('pagehide', stop);
            }
            opening = navigator.mediaDevices.getUserMedia(constraints)
                .then((opened) => {
                    stream = opened;
                    return opened;
                })
                .finally(() => {
                    opening = null;
                });
        }

        return opening;
    };

    /** Put the shared camera on screen in this element and start it playing. */
    const show = async (video: HTMLVideoElement | null): Promise<MediaStream> => {
        const shared = await open();
        if (video && video.srcObject !== shared) {
            video.srcObject = shared;
        }
        if (video) {
            try {
                await video.play();
            } catch {
                // Some kiosk browsers start playback without an explicit play().
            }
        }

        return shared;
    };

    /** An off-screen element playing the shared camera, for captures with no preview open. */
    const frameSource = async (): Promise<HTMLVideoElement> => {
        const shared = await open();
        if (!offscreenVideo) {
            offscreenVideo = document.createElement('video');
            offscreenVideo.muted = true;
            offscreenVideo.playsInline = true;
            offscreenVideo.setAttribute('aria-hidden', 'true');
            offscreenVideo.style.cssText = 'position:fixed;left:-9999px;top:0;width:1px;height:1px;opacity:0;pointer-events:none;';
            document.body.appendChild(offscreenVideo);
        }
        if (offscreenVideo.srcObject !== shared) {
            offscreenVideo.srcObject = shared;
        }
        try {
            await offscreenVideo.play();
        } catch {
            // Ignore: readiness is checked below.
        }
        await waitForVideoFrame(offscreenVideo);

        return offscreenVideo;
    };

    return {
        open,
        show,
        frameSource,
        stop,
        isOpen: (): boolean => isLive(stream),
        detach: (video: HTMLVideoElement | null): void => {
            if (video) {
                video.srcObject = null;
            }
        },
    };
})();

const CHECK_IN_CAPTURE_BOUNDS = { maxWidth: 640, maxHeight: 480 };

/** Reads QR codes out of live preview frames for the scan overlay. */
type QrFrameDecoder = {
    detect: (video: HTMLVideoElement) => Promise<string>;
};

const JSQR_SCAN_WIDTH = 640;

/**
 * Pure-JS QR decoding via jsQR (lazy-loaded chunk): frames are downscaled onto
 * a canvas and decoded on the CPU. The slow path, but it works on any browser
 * that can draw video to canvas.
 */
const createJsQrDecoder = async (): Promise<QrFrameDecoder> => {
    const { default: jsQR } = await import('jsqr');
    const canvas = document.createElement('canvas');
    const context = canvas.getContext('2d', { willReadFrequently: true });
    if (!context) {
        throw new Error('Camera frames cannot be read on this kiosk.');
    }

    return {
        detect: async (video) => {
            const width = video.videoWidth;
            const height = video.videoHeight;
            if (!width || !height) {
                return '';
            }
            const scale = Math.min(1, JSQR_SCAN_WIDTH / width);
            canvas.width = Math.max(1, Math.round(width * scale));
            canvas.height = Math.max(1, Math.round(height * scale));
            context.drawImage(video, 0, 0, canvas.width, canvas.height);
            const image = context.getImageData(0, 0, canvas.width, canvas.height);
            const result = jsQR(image.data, image.width, image.height, { inversionAttempts: 'dontInvert' });

            return String(result?.data ?? '').trim();
        },
    };
};

/**
 * Pulls the scan path into memory while the terminal is idle: probes the
 * native detector once and, where it is unusable, fetches the jsQR chunk so
 * a member's first scan is not also a 47 KB download + parse on the weakest
 * hardware. Never called at boot — only after first paint, and only when the
 * terminal offers QR sign-in.
 */
const warmQrFrameDecoder = (): void => {
    void createNativeQrDecoder()
        .then((native) => (native ? undefined : import('jsqr').then(() => undefined)))
        .catch(() => undefined);
};

/**
 * The browser's own BarcodeDetector, but only when it truly supports QR:
 * WebViews without Google Play services still expose the constructor while
 * getSupportedFormats() comes back empty and every detect() throws
 * NotSupportedError, so an existence check alone is not enough.
 */
const createNativeQrDecoder = async (): Promise<QrFrameDecoder | null> => {
    const Detector = (window as any).BarcodeDetector;
    if (typeof Detector !== 'function') {
        return null;
    }
    try {
        const formats = await Detector.getSupportedFormats?.();
        if (!Array.isArray(formats) || !formats.includes('qr_code')) {
            return null;
        }
    } catch {
        return null;
    }

    let detector: { detect: (source: HTMLVideoElement) => Promise<AnyRecord[]> };
    try {
        detector = new Detector({ formats: ['qr_code'] });
    } catch {
        detector = new Detector();
    }

    return {
        detect: async (video) => {
            const results = await detector.detect(video);
            return String(results?.[0]?.rawValue || '').trim();
        },
    };
};

const createQrFrameDecoder = async (): Promise<QrFrameDecoder> =>
    (await createNativeQrDecoder()) ?? createJsQrDecoder();

/** A frame of nothing but darkness — the camera is covered or has not woken up yet. */
const frameLooksBlank = (ctx: CanvasRenderingContext2D, width: number, height: number): boolean => {
    const fractions = [0.25, 0.5, 0.75];
    try {
        for (const fy of fractions) {
            for (const fx of fractions) {
                const x = Math.min(width - 1, Math.max(0, Math.floor(width * fx)));
                const y = Math.min(height - 1, Math.max(0, Math.floor(height * fy)));
                const [red, green, blue, alpha] = ctx.getImageData(x, y, 1, 1).data;
                if (alpha > 0 && red + green + blue > 30) {
                    return false;
                }
            }
        }
    } catch {
        // Pixel sampling blocked: keep whatever we captured.
        return false;
    }

    return true;
};

/**
 * The photo shown beside a check-in on the gym's live activity feed. Nobody
 * poses for it: the kiosk takes a frame from the shared camera as soon as the
 * check-in lands and attaches it to that check-in.
 */
const captureCheckInAuditPhoto = async (payload: KioskPayload, checkInId: number): Promise<void> => {
    const video = await kioskCamera.frameSource();
    const canvas = document.createElement('canvas');
    let image = '';

    // Cameras often hand over a black frame or two right after waking up.
    for (let attempt = 0; attempt < 3 && image === ''; attempt += 1) {
        if (attempt > 0) {
            await wait(150);
        }
        await waitForVideoFrame(video);
        drawRotatedFrame(video, canvas, cameraRotationFor(payload), CHECK_IN_CAPTURE_BOUNDS);
        const ctx = canvas.getContext('2d');
        if (!ctx || !frameLooksBlank(ctx, canvas.width, canvas.height)) {
            image = canvas.toDataURL('image/jpeg', 0.85);
        }
    }

    if (image === '') {
        throw new Error('Camera feed is blank.');
    }

    await requestJson(payload, `/check-in/${checkInId}/webcam-capture`, { webcam_capture: image }, { allowFailurePayload: true });
};

/** Fire and forget: a missing feed photo must never hold up or fail a check-in. */
const queueCheckInAuditPhoto = (payload: KioskPayload, data: AnyRecord | null): void => {
    const checkIn = data?.check_in as AnyRecord | undefined;
    const checkInId = Number(data?.check_in_id ?? checkIn?.id ?? 0);
    if (!Number.isFinite(checkInId) || checkInId <= 0) {
        return;
    }

    void captureCheckInAuditPhoto(payload, checkInId).catch((error) => {
        console.error('Check-in photo capture failed (non-blocking):', error);
    });
};

const formatCurrency = (value: unknown, currency = 'GBP'): string => {
    const amount = Number(value || 0);
    try {
        return new Intl.NumberFormat('en-GB', {
            style: 'currency',
            currency,
            minimumFractionDigits: amount % 1 === 0 ? 0 : 2,
        }).format(Number.isFinite(amount) ? amount : 0);
    } catch {
        return `GBP ${Number.isFinite(amount) ? amount.toFixed(2) : '0.00'}`;
    }
};

/*
 * Who a plan is for. A gym that charges women and men differently sells a plan
 * for each. A plan the server sends without the field is open to anyone, which
 * is how every plan behaved before the field existed.
 */
const planAudience = (plan: AnyRecord): string => {
    const audience = String(plan?.audience ?? 'anyone').trim().toLowerCase();

    return audience === 'women' || audience === 'men' ? audience : 'anyone';
};

/* One gendered plan in the list means this gym splits its pricing. */
const hasGenderedPlans = (plans: AnyRecord[]): boolean => plans.some((plan) => planAudience(plan) !== 'anyone');

/*
 * The group a gender puts someone in, or null where we do not know it. Gyms
 * store "Male"/"Female" from the staff and member forms and lowercase
 * "male"/"female"/"other" from the platform admin, so read it loosely and
 * treat anything else as not knowing.
 */
const audienceForGender = (gender: unknown): string | null => {
    const normalized = String(gender ?? '').trim().toLowerCase();

    if (normalized === 'female' || normalized === 'woman' || normalized === 'women' || normalized === 'f') {
        return 'women';
    }
    if (normalized === 'male' || normalized === 'man' || normalized === 'men' || normalized === 'm') {
        return 'men';
    }

    return null;
};

/*
 * The plans this group may buy: the ones for anyone, plus the ones for them.
 * Not knowing who someone is hides nothing — the whole list comes back.
 */
const plansForAudience = (plans: AnyRecord[], audience: string | null): AnyRecord[] => {
    if (audience === null) {
        return plans;
    }

    return plans.filter((plan) => {
        const planFor = planAudience(plan);

        return planFor === 'anyone' || planFor === audience;
    });
};

const formatKioskTime = (value: unknown, locale = 'en-GB'): string => {
    const date = value ? new Date(String(value)) : new Date();
    const safeDate = Number.isNaN(date.getTime()) ? new Date() : date;

    try {
        return new Intl.DateTimeFormat(locale, {
            hour: '2-digit',
            minute: '2-digit',
        }).format(safeDate);
    } catch {
        return safeDate.toLocaleTimeString(locale, {
            hour: '2-digit',
            minute: '2-digit',
        });
    }
};

/* 12-hour with an upper-cased meridiem ("02:19 PM"), the same face the header
   clock shows, so the sign-out sheet's times read as the same clock. */
const formatKioskMeridiemTime = (value: unknown, locale = 'en-GB'): string => {
    const date = value ? new Date(String(value)) : new Date();
    const safeDate = Number.isNaN(date.getTime()) ? new Date() : date;

    try {
        return new Intl.DateTimeFormat(locale, {
            hour: '2-digit',
            minute: '2-digit',
            hour12: true,
        }).format(safeDate).toUpperCase();
    } catch {
        return safeDate.toLocaleTimeString(locale, {
            hour: '2-digit',
            minute: '2-digit',
            hour12: true,
        }).toUpperCase();
    }
};

const formatKioskDate = (value: unknown, locale = 'en-GB'): string => {
    const date = value ? new Date(String(value)) : new Date();
    const safeDate = Number.isNaN(date.getTime()) ? new Date() : date;

    try {
        return new Intl.DateTimeFormat(locale, {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
        }).format(safeDate);
    } catch {
        return safeDate.toLocaleDateString(locale, {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
        });
    }
};

/*
 * When a visit started, on a sheet that spans a week.
 *
 * The sign-out list reaches back seven days, so a bare clock time cannot tell
 * last night's 11:59 PM from Tuesday's. Today keeps the plain time; anything
 * older says which day, so the overnight visitor tapping out at 4 AM picks
 * their own row rather than closing somebody else's visit.
 */
const formatKioskVisitStart = (value: unknown, locale = 'en-GB'): string => {
    const time = formatKioskMeridiemTime(value, locale);

    const date = value ? new Date(String(value)) : new Date();
    if (Number.isNaN(date.getTime())) {
        return time;
    }

    const startOfDay = (d: Date) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
    const daysAgo = Math.round((startOfDay(new Date()) - startOfDay(date)) / 86_400_000);

    if (daysAgo <= 0) {
        return time;
    }

    if (daysAgo === 1) {
        return `Yesterday, ${time}`;
    }

    try {
        const day = new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short' }).format(date);

        return `${day}, ${time}`;
    } catch {
        return time;
    }
};

/* Minutes as a receipt reads them: "45 min", "1 hr", "1 hr 32 min". */
const formatKioskDuration = (minutes: number): string => {
    const whole = Math.max(0, Math.round(minutes));
    if (whole < 60) {
        return `${whole} min`;
    }

    const hours = Math.floor(whole / 60);
    const rest = whole % 60;

    return rest === 0 ? `${hours} hr` : `${hours} hr ${rest} min`;
};

const resolveKioskMemberName = (member: AnyRecord | null): string => {
    const explicitName = String(member?.name || '').trim();
    if (explicitName !== '') {
        return explicitName;
    }

    const splitName = [member?.first_name, member?.last_name]
        .map((part) => String(part || '').trim())
        .filter(Boolean)
        .join(' ');

    return splitName || 'Member';
};

const useKioskClock = (locale = 'en-GB') => {
    const [now, setNow] = useState(() => new Date());

    useEffect(() => {
        const timer = window.setInterval(() => setNow(new Date()), 1000);

        return () => window.clearInterval(timer);
    }, []);

    return useMemo(() => {
        const time = new Intl.DateTimeFormat(locale, {
            hour: '2-digit',
            minute: '2-digit',
            hour12: true,
        }).format(now);
        const [timeValue, meridiem = ''] = time.split(' ');
        const date = new Intl.DateTimeFormat(locale, {
            weekday: 'long',
            month: 'long',
            day: 'numeric',
        }).format(now);

        return { timeValue, meridiem, date };
    }, [locale, now]);
};

const extractMessage = (payload: AnyRecord | null, fallback: string): string => {
    const message = payload?.message;
    if (typeof message === 'string' && message.trim() !== '') {
        return message;
    }

    return fallback;
};

const payloadFromError = (error: unknown): AnyRecord | null => {
    if (!error || typeof error !== 'object') {
        return null;
    }

    const payload = (error as AnyRecord).payload;
    return payload && typeof payload === 'object' ? payload as AnyRecord : null;
};

const existingMemberDetails = (payload: AnyRecord | null): AnyRecord | null => (
    payload?.existing_member ? payload : null
);

const apiError = (message: string, payload: AnyRecord | null, status: number): Error & { payload?: AnyRecord; status?: number } => {
    const error = new Error(message) as Error & { payload?: AnyRecord; status?: number };
    error.payload = payload || undefined;
    error.status = status;
    return error;
};

const requestJson = async (
    payload: KioskPayload,
    path: string,
    body?: AnyRecord,
    options: { method?: 'GET' | 'POST'; allowFailurePayload?: boolean; signal?: AbortSignal; timeoutMs?: number; timeoutMessage?: string; skipHub?: boolean } = {},
): Promise<AnyRecord> => {
    const method = options.method || (body ? 'POST' : 'GET');
    const timeout = createTimeoutSignal(options.signal, options.timeoutMs);

    const send = (base: string, signal: AbortSignal): Promise<Response> => fetch(`${base}${path}`, {
        method,
        credentials: 'same-origin',
        signal,
        headers: {
            Accept: 'application/json',
            ...(method !== 'GET' ? {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
            } : {}),
        },
        ...(method !== 'GET' ? { body: JSON.stringify(body || {}) } : {}),
    });

    let response: Response;
    const offline = payload.offline;
    const hubAllowed = offline.hubUrl !== null && !options.skipHub;

    // A gym with no PC, or work only the server can do (email verification
    // sends mail, and its link has to open on the member's phone, which a LAN
    // address will not): straight to the server, as always.
    if (!hubAllowed) {
        try {
            response = await send(payload.apiBase, timeout.signal);
        } catch (error) {
            if (timeout.didTimeout()) {
                throw new Error(options.timeoutMessage || 'Fingerprint check timed out. Please try again.');
            }

            throw error;
        } finally {
            timeout.cleanup();
        }

        return readJson(response, options);
    }

    // Asks one place with its own deadline, still giving up when the caller
    // does. Resolves null when that place could not be reached — not when it
    // said no: a refusal is a real answer and comes back as a response.
    const attempt = async (base: string, deadlineMs: number | null): Promise<Response | null> => {
        const own = new AbortController();
        const giveUp = deadlineMs === null ? null : window.setTimeout(() => own.abort(), deadlineMs);
        const abortAll = (): void => own.abort();
        timeout.signal?.addEventListener('abort', abortAll);

        try {
            return await send(base, deadlineMs === null && timeout.signal ? timeout.signal : own.signal);
        } catch {
            return null;
        } finally {
            if (giveUp !== null) {
                window.clearTimeout(giveUp);
            }
            timeout.signal?.removeEventListener('abort', abortAll);
        }
    };

    const gaveUp = (): Error => (
        timeout.didTimeout()
            ? new Error(options.timeoutMessage || 'Fingerprint check timed out. Please try again.')
            : new Error(options.timeoutMessage || 'That took too long. Please try again.')
    );

    try {
        let triedCloud = false;
        let tryCloud = shouldTryCloudFirst(offline);
        let cloudWasUp = reachability.cloudUp;

        // A change is never the request that finds out whether a server marked
        // down is back. It would get the short deadline below, and one the
        // server took but answered late would go to the PC as well. So /up is
        // asked first, and the change is then sent to one place only.
        if (tryCloud && !cloudWasUp && method !== 'GET') {
            cloudWasUp = await cloudAnswers(offline, timeout.signal);
            if (timeout.signal?.aborted) {
                throw gaveUp();
            }

            markCloud(cloudWasUp);
            tryCloud = cloudWasUp;
            triedCloud = true;
        }

        if (tryCloud) {
            triedCloud = true;

            // A server believed to be up gets the whole budget. One that was
            // down is only being asked, by a read, whether it is back, so it
            // gets the same short deadline as the PC.
            const cloud = await attempt(payload.apiBase, cloudWasUp ? null : offline.probeTimeoutMs * 2);
            if (cloud !== null) {
                markCloud(true);

                return await readJson(cloud, options);
            }

            // The request's own deadline passed (or the caller left) while the
            // server was being asked. A server that could not answer inside the
            // whole budget is treated as gone, but this request is over.
            if (timeout.signal?.aborted) {
                if (timeout.didTimeout()) {
                    markCloud(false);
                }
                throw gaveUp();
            }

            markCloud(false);

            // A change sent to a server we thought was up, whose answer never
            // came, may still have landed there. Sending it to the PC as well
            // could sign somebody in twice or ring a sale up twice, so the
            // member is asked to try again — and that retry goes to the PC,
            // because the server is now marked down. Reads are safe to repeat.
            if (cloudWasUp && method !== 'GET') {
                throw new Error('The connection to the gym dropped. Please try again.');
            }
        }

        if (shouldTryHub(offline)) {
            const hub = await attempt(offline.hubUrl as string, offline.probeTimeoutMs);
            if (hub !== null) {
                markHub(true);

                return await readJson(hub, options);
            }

            if (timeout.signal?.aborted) {
                throw gaveUp();
            }

            markHub(false);
        }

        // Neither answered. If the server was skipped because it was thought
        // to be down, give it the rest of the budget as a last resort.
        if (!triedCloud) {
            try {
                response = await send(payload.apiBase, timeout.signal as AbortSignal);
            } catch (error) {
                if (timeout.didTimeout()) {
                    throw gaveUp();
                }

                throw error;
            }
            markCloud(true);

            return await readJson(response, options);
        }

        throw new Error('The gym cannot be reached right now. Please ask a member of staff.');
    } finally {
        timeout.cleanup();
    }
};

/**
 * Turn a reply into data, or into the right error.
 *
 * Split out so it can be used on the answer from the PC in the gym and on the
 * answer from the cloud without the two drifting apart. Both are the same app,
 * so both are read the same way.
 */
const readJson = async (
    response: Response,
    options: { allowFailurePayload?: boolean } = {},
): Promise<AnyRecord> => {
    let data: AnyRecord | null = null;
    // A body we could not read is not the same as no body. 204 is the one
    // status that promises nothing to read.
    let unreadableBody = false;
    try {
        data = await response.json();
    } catch {
        data = null;
        unreadableBody = response.status !== 204;
    }

    if (!response.ok || data?.success === false) {
        if (options.allowFailurePayload && data) {
            return data;
        }

        throw apiError(extractMessage(data, 'Something went wrong. Please try again.'), data, response.status);
    }

    // A 200 carrying something other than our JSON did not come from the app:
    // a captive portal the tablet drifted onto, a filtering proxy, a
    // maintenance page. Handing back {} let the visitor sheet read that as an
    // empty roster and tell somebody standing in front of it that they are not
    // signed in — a claim about a person, made from a failure.
    if (unreadableBody) {
        throw apiError('Something went wrong. Please try again.', null, response.status);
    }

    return data || {};
};

const isRetryableFingerprintUnclear = (data: AnyRecord | null): boolean => {
    if (!data) {
        return false;
    }

    const retryable = data.fingerprint_retryable === true;
    if (!retryable) {
        return false;
    }

    const matchScore = Number(data.match_score ?? 0);
    const threshold = Number(data.threshold ?? 0.7);

    return Number.isFinite(matchScore)
        && Number.isFinite(threshold)
        && matchScore >= FINGERPRINT_UNCLEAR_RETRY_MIN_SCORE
        && matchScore < threshold;
};

const captureFingerprint = async (payload: KioskPayload, onCaptured?: () => void, signal?: AbortSignal, onReady?: () => void): Promise<string> => {
    let captureNotified = false;
    let readyNotified = false;
    const notifyReady = () => {
        if (readyNotified) {
            return;
        }

        readyNotified = true;
        onReady?.();
    };
    const notifyCaptured = () => {
        if (captureNotified) {
            return;
        }

        captureNotified = true;
        onCaptured?.();
    };

    const bridge = (window as any).DigitalPersona;
    if (bridge && typeof bridge.captureAsync === 'function') {
        return new Promise((resolve, reject) => {
            if (signal?.aborted) {
                reject(createAbortError());
                return;
            }

            const callbackId = `fingerprint_${Date.now()}_${Math.random().toString(36).slice(2)}`;
            const callbacks = ((window as any).__kioskDigitalPersonaCaptureCallbacks ||= {});
            let settled = false;
            // The reader's 15 s runs from the moment it is open, which the app
            // reports. Until then the clock starts at the request, and the
            // start-up time only pushes an empty-room timeout further over.
            let waitingSince = Date.now();

            const cleanup = () => {
                delete callbacks[callbackId];
                signal?.removeEventListener('abort', onAbort);
            };
            const settle = (next: () => void) => {
                if (settled) {
                    return;
                }

                settled = true;
                cleanup();
                next();
            };
            const onAbort = () => {
                try {
                    if (typeof bridge.cancelCapture === 'function') {
                        bridge.cancelCapture(callbackId);
                    }
                } catch {
                    // ignore
                }
                settle(() => reject(createAbortError()));
            };

            callbacks[callbackId] = (result: AnyRecord | string | null) => {
                if (signal?.aborted) {
                    settle(() => reject(createAbortError()));
                    return;
                }

                const message = result && typeof result === 'object' ? result as AnyRecord : {};
                if (message.type === 'scanner_ready' || message.type === 'reader_ready') {
                    if (message.ready !== false && message.scannerReady !== false) {
                        waitingSince = Date.now();
                        notifyReady();
                    }
                    return;
                }

                const template = String(message.template || message.fingerprint_data || message.data || '').trim();
                if (message.success !== false && template !== '') {
                    notifyCaptured();
                    settle(() => resolve(template));
                    return;
                }

                settle(() => reject(fingerprintCaptureError(
                    String(message.message || message.error || 'Fingerprint capture failed.'),
                    Date.now() - waitingSince,
                )));
            };

            signal?.addEventListener('abort', onAbort, { once: true });

            try {
                bridge.captureAsync(callbackId);
            } catch (error) {
                settle(() => reject(error instanceof Error ? error : new Error('Fingerprint capture failed.')));
            }
        });
    }

    if (bridge && typeof bridge.capture === 'function') {
        if (signal?.aborted) {
            throw createAbortError();
        }

        // Blocks until the reader answers, so start-up is inside this wait. An
        // empty-room timeout is still 15 s plus start-up, well over the line.
        const waitingSince = Date.now();
        const template = String(bridge.capture() || '').trim();
        if (template !== '') {
            notifyCaptured();
            return template;
        }

        const lastError = typeof bridge.getLastError === 'function'
            ? String(bridge.getLastError() || '').trim()
            : '';
        throw fingerprintCaptureError(lastError || 'Fingerprint capture failed.', Date.now() - waitingSince);
    }

    const wsUrl = String(payload.fingerprintWsUrl || '').trim();
    if (wsUrl === '') {
        throw new Error('Fingerprint service is not configured.');
    }

    return new Promise((resolve, reject) => {
        if (signal?.aborted) {
            reject(createAbortError());
            return;
        }

        let socket: WebSocket | null = null;
        let settled = false;
        const cleanup = () => {
            window.clearTimeout(timeout);
            signal?.removeEventListener('abort', onAbort);
        };
        const settle = (next: () => void) => {
            if (settled) {
                return;
            }

            settled = true;
            cleanup();
            next();
        };
        const onAbort = () => {
            try {
                socket?.close();
            } catch {
                // ignore
            }
            settle(() => reject(createAbortError()));
        };
        const resolveCapture = (template: string) => {
            notifyCaptured();
            settle(() => resolve(template));
        };

        const timeout = window.setTimeout(() => {
            try {
                socket?.close();
            } catch {
                // ignore
            }
            settle(() => reject(new Error('Fingerprint capture timed out.')));
        }, 30000);

        signal?.addEventListener('abort', onAbort, { once: true });

        try {
            socket = new WebSocket(wsUrl);
        } catch (error) {
            settle(() => reject(error instanceof Error ? error : new Error('Cannot connect to fingerprint service.')));
            return;
        }

        socket.onopen = () => {
            socket?.send(JSON.stringify({ type: 'capture' }));
        };

        socket.onerror = () => {
            settle(() => reject(new Error('Cannot connect to fingerprint service.')));
        };

        socket.onmessage = (event) => {
            const raw = String(event.data || '').trim();
            let message: AnyRecord = {};
            let isJson = false;
            try {
                message = JSON.parse(raw);
                isJson = true;
            } catch {
                // not JSON — treat raw string as the template directly
            }

            if (!isJson) {
                if (raw !== '') {
                    window.clearTimeout(timeout);
                    socket?.close();
                    resolveCapture(raw);
                }
                return;
            }

            if (message.type === 'capture_error' || message.type === 'error') {
                socket?.close();
                settle(() => reject(new Error(String(message.message || message.error || 'Fingerprint capture failed.'))));
                return;
            }

            if (message.type === 'scanner_ready' || message.type === 'reader_ready') {
                if (message.ready !== false && message.scannerReady !== false) {
                    notifyReady();
                }
                return;
            }

            // Accept any message that carries template data, regardless of type field
            const template = String(
                message.template || message.fingerprint_data || message.data || message.result || ''
            ).trim();
            if (template !== '') {
                socket?.close();
                resolveCapture(template);
            }
        };
    });
};

// The Android app says the reader is ready a moment before it starts waiting
// for a finger. A cancel that gets in first stops nothing, and the reader then
// waits its full 15 s for a finger nobody asked for.
const FINGERPRINT_READER_CHECK_SETTLE_MS = 300;

/**
 * Finds out whether a fingerprint reader is there, without keeping a scan.
 * Resolves when one answers and rejects when there is none.
 *
 * The Android app can only be asked by starting a capture. The caller aborts
 * `signal` once this resolves, and that stops the reader.
 *
 * The fingerprint service on a Windows kiosk must not be asked that way. It
 * carries on with a capture after the socket closes, for the reader's full
 * 15 s, and takes captures one at a time. The member's first real scan would
 * queue behind the abandoned one, which would swallow their first touch. So
 * the service is asked for its status, and no capture is started.
 */
const checkFingerprintReader = (payload: KioskPayload, signal: AbortSignal): Promise<void> => {
    const bridge = (window as any).DigitalPersona;
    if (bridge && (typeof bridge.captureAsync === 'function' || typeof bridge.capture === 'function')) {
        return new Promise((resolve, reject) => {
            let answered = false;
            const onReady = () => {
                answered = true;
                wait(FINGERPRINT_READER_CHECK_SETTLE_MS, signal).then(resolve, reject);
            };

            captureFingerprint(payload, undefined, signal, onReady).then(() => resolve(), (error) => {
                // A reader that answered is there, whatever the capture did next.
                if (!answered) {
                    reject(error);
                }
            });
        });
    }

    const wsUrl = String(payload.fingerprintWsUrl || '').trim();
    if (wsUrl === '') {
        return Promise.reject(new Error('Fingerprint service is not configured.'));
    }

    return new Promise((resolve, reject) => {
        if (signal.aborted) {
            reject(createAbortError());
            return;
        }

        let socket: WebSocket | null = null;
        let settled = false;
        const settle = (next: () => void) => {
            if (settled) {
                return;
            }

            settled = true;
            signal.removeEventListener('abort', onAbort);
            try {
                socket?.close();
            } catch {
                // ignore
            }
            next();
        };
        const onAbort = () => settle(() => reject(createAbortError()));
        const unreachable = () => settle(() => reject(new Error('Cannot connect to fingerprint service.')));

        signal.addEventListener('abort', onAbort, { once: true });

        try {
            socket = new WebSocket(wsUrl);
        } catch {
            unreachable();
            return;
        }

        socket.onopen = () => {
            try {
                socket?.send(JSON.stringify({ type: 'check_scanner' }));
            } catch {
                unreachable();
            }
        };
        socket.onerror = unreachable;
        socket.onclose = unreachable;

        socket.onmessage = (event) => {
            let message: AnyRecord = {};
            try {
                message = JSON.parse(String(event.data || ''));
            } catch {
                return;
            }

            if (message.type === 'scanner_status') {
                if (message.ready === true || message.scannerReady === true) {
                    settle(() => resolve());
                } else {
                    settle(() => reject(new Error(String(message.reason || 'Fingerprint scanner is not ready.'))));
                }
                return;
            }

            if (message.type === 'error') {
                settle(() => reject(new Error(String(message.message || 'Fingerprint service did not answer.'))));
            }
        };
    });
};

// AppHeader-based screens render straight into the unpadded react stage, so
// each needs its own inset; this is the shared one.
/**
 * "Need help?" — the panel the classic kiosk chrome carried.
 *
 * The sign-in screen has always called window.showHelp, which the deleted Blade
 * layout defined; with that layout gone the language chip and the Staff
 * Assistance button were doing nothing. This puts the panel back in React and
 * makes it available from every screen's footer, not just sign-in.
 */
const KIOSK_HELP_ITEMS = [
    { title: 'PIN sign-in', detail: `Enter your ${PIN_LENGTH}-digit PIN on the keypad.` },
    { title: 'Fingerprint', detail: 'Place your enrolled finger flat on the scanner.' },
    { title: 'Member QR', detail: 'Hold the QR code in your member app up to the camera.' },
    { title: 'Forgot your PIN?', detail: 'A staff member at the front desk can reset it for you.' },
    { title: 'New here?', detail: 'Tap Register, or speak to our team to get set up.' },
];

const KioskHelpOverlay = ({ open, onClose }: { open: boolean; onClose: () => void }) => {
    // Escape closes it, same as tapping the backdrop — a member who opens this
    // by accident must always have a way back to the screen behind it.
    useEffect(() => {
        if (!open) {
            return;
        }
        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        document.addEventListener('keydown', onKey);

        return () => document.removeEventListener('keydown', onKey);
    }, [open, onClose]);

    if (!open) {
        return null;
    }

    return (
        <OverlayPortal>
            <div
                className="fixed inset-0 z-[92] flex items-center justify-center bg-slate-950/70 p-6 backdrop-blur-xl"
                role="dialog"
                aria-modal="true"
                aria-label="Need help?"
                onClick={(event) => { if (event.target === event.currentTarget) onClose(); }}
            >
                <div className="kiosk-help-modal-card">
                    <h2 className="text-2xl font-bold mb-4">Need help?</h2>
                    <div className="space-y-4">
                        {KIOSK_HELP_ITEMS.map((item) => (
                            <p key={item.title}><strong>{item.title}:</strong> {item.detail}</p>
                        ))}
                    </div>
                    <button type="button" className="kiosk-staff-btn mt-6 w-full" onClick={onClose}>Close</button>
                </div>
            </div>
        </OverlayPortal>
    );
};

/**
 * The terminal chrome the sign-in screen established: brand + clock header, a
 * titled body, and a footer carrying Home, an optional hint and staff
 * assistance. Every kiosk screen renders inside this so a member moving between
 * sign-in, classes, POS and registration stays on one surface instead of
 * crossing into a differently-styled app.
 *
 * `variant` only picks the background treatment — sign-in keeps its own.
 */
/* Every kiosk page carries the platform brand mark, styled once in
   kiosk-surface.css and shared with the lock screen's blade. */
const KioskPoweredBy = () => (
    <div className="kiosk-powered-by" aria-label="Powered by gyms.software">
        <span className="kiosk-powered-by__label">Powered by</span>
        <img src="/images/logo-black.png" alt="gyms.software" className="kiosk-powered-by__logo" />
    </div>
);

const KioskShell = ({
    payload,
    title,
    subtitle,
    footerHint,
    variant = '',
    headerExtra,
    children,
}: {
    payload: KioskPayload;
    title: React.ReactNode;
    subtitle?: React.ReactNode;
    footerHint?: React.ReactNode;
    variant?: string;
    headerExtra?: React.ReactNode;
    children: React.ReactNode;
}) => {
    const locale = payload.locale || 'en-GB';
    const clock = useKioskClock(locale);
    const gymName = String(payload.gym?.name || 'Your Gym').trim() || 'Your Gym';
    const gymSubtitle = String(payload.gym?.location || payload.gym?.city || clock.date || 'Member access').trim();
    const homeUrl = String(payload.routes?.home || payload.routes?.checkIn || '#');
    const [helpOpen, setHelpOpen] = useState(false);

    return (
        <div className={`kiosk-shell ${variant}`.trim()}>
            <KioskHelpOverlay open={helpOpen} onClose={() => setHelpOpen(false)} />
            <div className="kiosk-content">
                <header className="kiosk-header">
                    <div className="kiosk-header-brand">
                        <img
                            src={String(payload.gym?.logoUrl || '/images/logo-black.png')}
                            alt={gymName}
                            onError={(event) => { event.currentTarget.src = '/images/logo-black.png'; }}
                        />
                        <div className="kiosk-header-brand-meta">
                            <div className="kiosk-header-brand-name">{gymName}</div>
                            <div className="kiosk-header-brand-sub">{gymSubtitle}</div>
                        </div>
                    </div>
                    <div className="kiosk-header-actions">
                        {headerExtra}
                        <div className="kiosk-time">{clock.timeValue}{clock.meridiem ? ` ${clock.meridiem}` : ''}</div>
                    </div>
                </header>

                <main className="kiosk-body">
                    <h1 className="kiosk-title">{title}</h1>
                    {subtitle ? <p className="kiosk-subtitle">{subtitle}</p> : null}
                    {children}
                </main>

                <footer className="kiosk-footer">
                    {homeUrl !== '#' ? (
                        <button type="button" className="kiosk-back" onClick={() => kioskGo(homeUrl)}>
                            <Home className="h-4 w-4" />
                            Home
                        </button>
                    ) : <span />}
                    <span className="kiosk-footer-hint">{footerHint}</span>
                    <button type="button" className="kiosk-back" onClick={() => setHelpOpen(true)}>
                        <Headphones className="h-4 w-4" />
                        Staff Assistance
                    </button>
                </footer>
                <KioskPoweredBy />
            </div>
        </div>
    );
};

const Panel = ({ children, className = '' }: { children: React.ReactNode; className?: string }) => (
    <div className={`rounded-3xl border border-white/14 bg-white/[0.08] p-5 shadow-2xl shadow-black/20 backdrop-blur-xl ${className}`}>
        {children}
    </div>
);

const PrimaryButton = ({ children, className = '', ...props }: React.ButtonHTMLAttributes<HTMLButtonElement>) => (
    <button
        {...props}
        className={`inline-flex min-h-12 items-center justify-center gap-2 rounded-2xl bg-blue-500 px-5 py-3 text-sm font-bold text-white shadow-lg shadow-blue-950/30 transition hover:bg-blue-400 disabled:cursor-not-allowed disabled:opacity-55 ${className}`}
    >
        {children}
    </button>
);

const SecondaryButton = ({ children, className = '', ...props }: React.ButtonHTMLAttributes<HTMLButtonElement>) => (
    <button
        {...props}
        className={`inline-flex min-h-12 items-center justify-center gap-2 rounded-2xl border border-white/16 bg-white/10 px-5 py-3 text-sm font-bold text-white transition hover:bg-white/16 disabled:cursor-not-allowed disabled:opacity-55 ${className}`}
    >
        {children}
    </button>
);

const keyboardForInputType = (inputType: unknown): KioskFieldKeyboard => {
    const type = typeof inputType === 'string' ? inputType : '';
    if (type === 'email') return 'email';
    if (type === 'tel') return 'phone';
    if (type === 'number') return 'numeric';
    // Date and time inputs draw their own picker, which inputmode can't
    // suppress — managing them would stack our keyboard on top of it.
    if (type === 'date' || type === 'datetime-local' || type === 'month' || type === 'time' || type === 'week') return 'native';
    return 'letters';
};

// The kiosk keyboard props go on last on purpose: nothing a caller passes may
// bring Android's keyboard back, and autofill stays off on a shared terminal.
const Field = ({ keyboard = 'letters', ...props }: React.InputHTMLAttributes<HTMLInputElement> & { keyboard?: KioskFieldKeyboard }) => (
    <input
        {...props}
        {...kioskKeyboardField(keyboard)}
        className={`min-h-12 appearance-none rounded-2xl border border-transparent bg-black/20 px-4 text-white placeholder-white/45 outline-none ring-0 transition focus:border-blue-300/55 focus:outline-none focus:ring-2 focus:ring-blue-400/30 focus-visible:outline-none focus-visible:ring-0 focus-visible:ring-offset-0 ${props.className || ''}`}
    />
);

const IconLabelField = ({ label, icon, className = '', keyboard = 'letters', ...inputProps }: React.InputHTMLAttributes<HTMLInputElement> & { label: string; icon: React.ReactNode; keyboard?: KioskFieldKeyboard }) => (
    <div className={className}>
        <span className="mb-2 block text-xs font-bold uppercase tracking-wider text-white/50">{label}</span>
        <label className="flex min-h-14 cursor-text items-center gap-3 rounded-xl border border-transparent bg-white/[0.05] px-4 shadow-[inset_0_0_0_1px_rgba(15,23,42,0.25)] backdrop-blur-sm transition focus-within:border-cyan-300/45 focus-within:ring-2 focus-within:ring-cyan-300/15">
            <span className="flex h-5 w-5 shrink-0 items-center justify-center text-white/30">{icon}</span>
            <input
                {...inputProps}
                {...kioskKeyboardField(keyboard)}
                aria-label={label}
                className={`kiosk-native-control min-w-0 flex-1 appearance-none border-0 bg-transparent text-sm font-semibold text-white outline-none ring-0 placeholder:text-white/25 focus:outline-none focus:ring-0 focus-visible:outline-none focus-visible:ring-0 focus-visible:ring-offset-0 ${inputProps.className || ''}`}
            />
        </label>
    </div>
);

const IconLabelSelect = ({
    label,
    icon,
    className = '',
    children,
    ...selectProps
}: React.SelectHTMLAttributes<HTMLSelectElement> & { label: string; icon: React.ReactNode }) => (
    <div className={className}>
        <span className="mb-2 block text-xs font-bold uppercase tracking-wider text-white/50">{label}</span>
        <label className="flex min-h-14 cursor-pointer items-center gap-3 rounded-xl border border-transparent bg-cyan-300/[0.07] px-4 shadow-[0_0_28px_rgba(34,211,238,0.08)] backdrop-blur-sm transition focus-within:border-cyan-300/55 focus-within:ring-2 focus-within:ring-cyan-300/18">
            <span className="flex h-5 w-5 shrink-0 items-center justify-center text-cyan-200/75">{icon}</span>
            <select
                {...selectProps}
                className={`kiosk-native-control min-w-0 flex-1 appearance-none border-0 bg-transparent text-sm font-black text-white outline-none ring-0 focus:border-0 focus:outline-none focus:ring-0 focus-visible:outline-none focus-visible:ring-0 focus-visible:ring-offset-0 ${selectProps.className || ''}`}
            >
                {children}
            </select>
            <ChevronDown className="h-4 w-4 shrink-0 text-white/35" aria-hidden="true" />
        </label>
    </div>
);

const ADDRESS_COUNTRY_OPTIONS = [
    'United Kingdom',
    'United States',
    'Canada',
    'Ireland',
    'Australia',
    'New Zealand',
    'United Arab Emirates',
    'India',
    'Pakistan',
    'South Africa',
    'Other',
];

const resolveAddressCountryLabels = (country: string) => {
    const normalized = country.trim().toLowerCase();

    if (['united kingdom', 'uk', 'great britain', 'england', 'scotland', 'wales', 'northern ireland'].includes(normalized)) {
        return {
            city: 'City / Town',
            region: 'County / State / Region',
            postal: 'Postcode',
            postalPlaceholder: 'Postcode',
            findAddressSupported: true,
        };
    }

    if (['united states', 'united states of america', 'usa', 'us'].includes(normalized)) {
        return {
            city: 'City / Town',
            region: 'State',
            postal: 'ZIP Code',
            postalPlaceholder: 'ZIP Code',
            findAddressSupported: true,
        };
    }

    if (['canada', 'ca'].includes(normalized)) {
        return {
            city: 'City / Town',
            region: 'Province',
            postal: 'Postal Code',
            postalPlaceholder: 'Postal Code',
            findAddressSupported: true,
        };
    }

    return {
        city: 'City / Town',
        region: 'Region',
        postal: 'Postal Code',
        postalPlaceholder: 'Postal Code',
        findAddressSupported: false,
    };
};

/*
 * Member registration's own fields (the kreg-* rules in kiosk-surface.css).
 *
 * They are memoised and take an icon component rather than an element, and the
 * form hands every one of them the same change handler. A key pressed on the
 * on-screen keyboard then re-renders the field being typed into, not all of
 * them — on the RK3566 that is the difference between a key that lands and one
 * that lags.
 */
type RegIcon = React.ComponentType<{ className?: string }>;

const RegRequiredMark = () => <span className="kreg-req" aria-hidden="true">*</span>;

const RegField = React.memo(({ label, icon: Icon, required = false, className = '', keyboard = 'letters', ...inputProps }: React.InputHTMLAttributes<HTMLInputElement> & { label: string; icon: RegIcon; keyboard?: KioskFieldKeyboard }) => (
    <div className={`kreg-field ${className}`.trim()}>
        <span className="kreg-label">{label}{required ? <RegRequiredMark /> : null}</span>
        <label className="kreg-control">
            <Icon />
            <input
                {...inputProps}
                {...kioskKeyboardField(keyboard)}
                aria-label={label}
                aria-required={required || undefined}
                className="kiosk-native-control"
            />
        </label>
    </div>
));

const RegSelect = React.memo(({ label, icon: Icon, required = false, className = '', children, ...selectProps }: React.SelectHTMLAttributes<HTMLSelectElement> & { label: string; icon: RegIcon }) => (
    <div className={`kreg-field ${className}`.trim()}>
        <span className="kreg-label">{label}{required ? <RegRequiredMark /> : null}</span>
        <label className="kreg-control is-select">
            <Icon />
            <select
                {...selectProps}
                aria-label={selectProps['aria-label'] || label}
                aria-required={required || undefined}
                className={`kiosk-native-control ${selectProps.value === '' ? 'is-empty' : ''}`.trim()}
            >
                {children}
            </select>
            <ChevronDown className="kreg-chevron" aria-hidden="true" />
        </label>
    </div>
));

const DOB_MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const DOB_MINIMUM_AGE = 16;

// Old enough on today's date, not just born in an early enough year: someone
// who turns 16 later this year is still 15.
const dobIsOldEnough = (value: string): boolean => {
    const today = new Date();
    const latest = [
        String(today.getFullYear() - DOB_MINIMUM_AGE),
        String(today.getMonth() + 1).padStart(2, '0'),
        String(today.getDate()).padStart(2, '0'),
    ].join('-');

    return value !== '' && value <= latest;
};

const DobPicker = React.memo(({ value, onChange, className = '', disabled = false, required = false }: { value: string; onChange: (v: string) => void; className?: string; disabled?: boolean; required?: boolean }) => {
    const parsed = (value || '').split('-');
    const [year, setYear] = useState(parsed[0] || '');
    const [month, setMonth] = useState(parsed[1] || '');
    const [day, setDay] = useState(parsed[2] || '');

    // Follows the form both ways: cleared when the form resets, filled when a
    // saved draft is restored after a reload.
    useEffect(() => {
        if (!value) {
            setYear(''); setMonth(''); setDay('');
            return;
        }
        const [ny = '', nm = '', nd = ''] = value.split('-');
        setYear(ny); setMonth(nm); setDay(nd);
    }, [value]);

    const emit = (ny: string, nm: string, nd: string) => {
        onChange(ny && nm && nd ? `${ny}-${nm}-${nd}` : '');
    };

    const years = useMemo(() => {
        const maxYear = new Date().getFullYear() - DOB_MINIMUM_AGE;
        return Array.from({ length: maxYear - 1919 }, (_, i) => maxYear - i);
    }, []);
    const daysInMonth = month && year ? new Date(parseInt(year), parseInt(month), 0).getDate() : 31;

    return (
        <div className={`kreg-field ${className}`.trim()}>
            <span className="kreg-label">Date of birth{required ? <RegRequiredMark /> : null}</span>
            <div className="kreg-dob">
                <label className="kreg-control is-select">
                    <select value={day} onChange={(e) => { setDay(e.target.value); emit(year, month, e.target.value); }} className={`kiosk-native-control ${day === '' ? 'is-empty' : ''}`.trim()} aria-label="Day" disabled={disabled}>
                        <option value="">Day</option>
                        {Array.from({ length: daysInMonth }, (_, i) => String(i + 1).padStart(2, '0')).map((d) => (
                            <option key={d} value={d}>{parseInt(d)}</option>
                        ))}
                    </select>
                    <ChevronDown className="kreg-chevron" aria-hidden="true" />
                </label>
                <label className="kreg-control is-select">
                    <select value={month} onChange={(e) => { setMonth(e.target.value); emit(year, e.target.value, day); }} className={`kiosk-native-control ${month === '' ? 'is-empty' : ''}`.trim()} aria-label="Month" disabled={disabled}>
                        <option value="">Month</option>
                        {DOB_MONTHS.map((mn, i) => (
                            <option key={mn} value={String(i + 1).padStart(2, '0')}>{mn}</option>
                        ))}
                    </select>
                    <ChevronDown className="kreg-chevron" aria-hidden="true" />
                </label>
                <label className="kreg-control is-select">
                    <select value={year} onChange={(e) => { setYear(e.target.value); emit(e.target.value, month, day); }} className={`kiosk-native-control ${year === '' ? 'is-empty' : ''}`.trim()} aria-label="Year" disabled={disabled}>
                        <option value="">Year</option>
                        {years.map((yr) => <option key={yr} value={String(yr)}>{yr}</option>)}
                    </select>
                    <ChevronDown className="kreg-chevron" aria-hidden="true" />
                </label>
            </div>
        </div>
    );
});

const StatusPanel = ({ status }: { status: { tone: string; message: string } | null }) => {
    if (!status) {
        return null;
    }

    const toneClass = status.tone === 'success'
        ? 'border-emerald-300/30 bg-emerald-400/12 text-emerald-100'
        : status.tone === 'error'
            ? 'border-red-300/30 bg-red-400/12 text-red-100'
            : 'border-blue-300/30 bg-blue-400/12 text-blue-100';

    return (
        <div className={`mt-4 rounded-2xl border px-4 py-3 text-sm font-semibold ${toneClass}`}>
            {status.message}
        </div>
    );
};

const AppHeader = ({ payload, subtitle, title, compact = false }: { payload: KioskPayload; subtitle?: string; title?: string; compact?: boolean }) => (
    <div className={`${compact ? 'mb-4' : 'mb-7'} flex flex-col gap-5 text-white lg:flex-row ${compact ? 'lg:items-center' : 'lg:items-end'} lg:justify-between`}>
        <div>
            <div className={`${compact ? '' : 'mb-3 '}flex items-center gap-3`}>
                {payload.gym?.logoUrl ? (
                    <img src={String(payload.gym.logoUrl)} alt={String(payload.gym?.name || 'Gym')} className="h-10 w-auto max-w-36 rounded-xl object-contain" />
                ) : null}
                <p className="text-sm font-semibold uppercase tracking-[0.18em] text-blue-200/80">
                    {payload.gym?.name || 'Gym'}
                </p>
            </div>
            {compact ? null : (
                <>
                    <h1 className="text-4xl font-black tracking-tight md:text-5xl">
                        {title || screenTitle[payload.screen] || 'Kiosk terminal'}
                    </h1>
                    <p className="mt-3 max-w-2xl text-base text-white/68">
                        {subtitle || 'Fast, reliable self-service for members, visitors, and staff.'}
                    </p>
                </>
            )}
        </div>
        {payload.routes?.home ? (
            <a className="inline-flex min-h-12 items-center justify-center gap-2 rounded-2xl border border-white/16 bg-white/10 px-5 text-sm font-bold text-white hover:bg-white/16" href={payload.routes.home}>
                <Home className="h-4 w-4" />
                Home
            </a>
        ) : null}
    </div>
);

const OverlayPortal = ({ children }: { children: React.ReactNode }) => createPortal(children, document.body);

const PIN_KEYPAD_KEYS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', 'clear', '0', 'delete'];

const pinKeyLabel = (digit: string): string => (
    digit === 'clear' ? 'Clear PIN' : digit === 'delete' ? 'Delete PIN digit' : `PIN digit ${digit}`
);

// The kiosk boards are slow, so a key paints its own press straight onto the
// DOM node. React never re-renders the pad to show a tap.
const flashPinKey = (key: HTMLButtonElement) => {
    key.classList.add('is-pressed');
    window.setTimeout(() => key.classList.remove('is-pressed'), 110);
};

const PinKeypad = React.memo(({
    onPress,
    tone = 'light',
}: {
    onPress: (action: PinPadAction, digit?: string) => void;
    tone?: 'light' | 'dark';
}) => {
    const handleKeyPress = (event: React.PointerEvent<HTMLButtonElement>, digit: string) => {
        // pointerdown, not click: the digit lands on touch-down and no ghost
        // click follows it.
        event.preventDefault();
        flashPinKey(event.currentTarget);

        if (digit === 'clear') {
            onPress('clear');
            return;
        }

        if (digit === 'delete') {
            onPress('delete');
            return;
        }

        onPress('digit', digit);
    };

    return (
        <div className={tone === 'dark' ? 'kiosk-pin-keys is-dark' : 'kiosk-pin-keys'}>
            {PIN_KEYPAD_KEYS.map((digit) => (
                <button
                    key={digit}
                    type="button"
                    aria-label={pinKeyLabel(digit)}
                    className={`kiosk-pin-key${digit === 'clear' ? ' is-clear' : digit === 'delete' ? ' is-delete' : ''}`}
                    onPointerDown={(event) => handleKeyPress(event, digit)}
                    onContextMenu={(event) => event.preventDefault()}
                >
                    {digit === 'clear' ? 'C' : digit === 'delete' ? <Delete className="h-8 w-8" aria-hidden="true" /> : digit}
                </button>
            ))}
        </div>
    );
});
PinKeypad.displayName = 'PinKeypad';

const PinDots = React.memo(({ filled, tone = 'light' }: { filled: number; tone?: 'light' | 'dark' }) => (
    <div className={tone === 'dark' ? 'kiosk-pin-beads is-dark' : 'kiosk-pin-beads'} aria-hidden="true">
        {Array.from({ length: PIN_LENGTH }).map((_, index) => (
            <span key={index} className={index < filled ? 'kiosk-pin-bead is-filled' : 'kiosk-pin-bead'} />
        ))}
    </div>
));
PinDots.displayName = 'PinDots';

const PIN_ASSURANCES = [
    { Icon: ShieldCheck, title: 'Secure & Private', detail: 'Your data is protected' },
    { Icon: Zap, title: 'Quick Access', detail: 'Check in in seconds' },
    { Icon: HelpCircle, title: 'Need Help?', detail: 'Ask our staff' },
];

const PinAssurances = React.memo(() => (
    <div className="kiosk-pin-assurance">
        {PIN_ASSURANCES.map(({ Icon, title, detail }) => (
            <div key={title} className="kiosk-pin-assurance-item">
                <span className="kiosk-pin-assurance-icon">
                    <Icon className="h-5 w-5" aria-hidden="true" />
                </span>
                <span>
                    <span className="kiosk-pin-assurance-title">{title}</span>
                    <span className="kiosk-pin-assurance-sub">{detail}</span>
                </span>
            </div>
        ))}
    </div>
));
PinAssurances.displayName = 'PinAssurances';

// The inline keypad on the check-out and class-booking screens. Those sit on
// the light kiosk panel now, same as sign-in, so it takes the light tone; the
// dark tone belongs to PinEntryOverlay, which floats over a dimmed screen.
const PinPad = ({ value, onChange }: { value: string; onChange: PinPadChange }) => {
    const press = useCallback((action: PinPadAction, digit = '') => {
        debugPinPress(action, digit);
        onChange((previousPin) => nextPinValue(previousPin, action, digit));
    }, [onChange]);

    return (
        <div className="flex flex-col items-center gap-5">
            <PinDots filled={value.length} />
            <PinKeypad onPress={press} />
        </div>
    );
};

const PinEntryOverlay = ({
    open,
    value,
    onChange,
    onClose,
    onIdleTimeout,
    onSubmit,
    busy,
    status,
    eyebrow = 'Secure check-in',
}: {
    open: boolean;
    value: string;
    onChange: PinPadChange;
    onClose: () => void;
    onIdleTimeout: () => void;
    onSubmit: (pin?: string) => void;
    busy: boolean;
    status: { tone: string; message: string } | null;
    /* The sign-out door runs the same keypad; only the eyebrow tells the
       member which way they are going. */
    eyebrow?: string;
}) => {
    const [entered, setEntered] = useState(value);
    const enteredRef = useRef(value);
    const submittedRef = useRef('');
    const inFlightRef = useRef(false);
    const busyRef = useRef(busy);
    const onChangeRef = useRef(onChange);
    const onSubmitRef = useRef(onSubmit);
    const onCloseRef = useRef(onClose);
    useOwnsIdleTimeout(open);

    const { remainingMs: pinRemainingMs, isWarning: pinIsWarning, resetTimer: noteActivity } = useIdleCountdown(
        PIN_ENTRY_IDLE_REDIRECT_MS,
        onIdleTimeout,
        !open || busy,
        KIOSK_IDLE_WARNING_MS,
    );

    // The screen hands down fresh callbacks on every render. Holding them in
    // refs keeps the keypad's own handler identity stable, so the pad renders
    // once and a press never waits on React.
    useEffect(() => {
        busyRef.current = busy;
        onChangeRef.current = onChange;
        onSubmitRef.current = onSubmit;
        onCloseRef.current = onClose;
    });

    // Whatever the answer was, the pad takes presses again once the check-in
    // request has finished.
    useEffect(() => {
        if (!busy) {
            inFlightRef.current = false;
        }
    }, [busy]);

    // A failed attempt clears the PIN on the screen; the pad follows it so the
    // member can start typing immediately.
    useEffect(() => {
        if (value === enteredRef.current) {
            return;
        }

        enteredRef.current = value;
        setEntered(value);
        if (value.length < PIN_LENGTH) {
            submittedRef.current = '';
            inFlightRef.current = false;
        }
    }, [value]);

    const submitEntered = useCallback(() => {
        const enteredPin = enteredRef.current;

        if (busyRef.current || inFlightRef.current) {
            return;
        }

        if (enteredPin.length !== PIN_LENGTH || submittedRef.current === enteredPin) {
            return;
        }

        submittedRef.current = enteredPin;
        inFlightRef.current = true;
        onChangeRef.current(enteredPin);
        onSubmitRef.current(enteredPin);
    }, []);

    const applyKey = useCallback((action: PinPadAction, digit = '') => {
        if (busyRef.current || inFlightRef.current) {
            return;
        }

        debugPinPress(action, digit);
        const nextPin = nextPinValue(enteredRef.current, action, digit);
        if (nextPin === enteredRef.current) {
            return;
        }

        enteredRef.current = nextPin;
        setEntered(nextPin);

        if (nextPin.length < PIN_LENGTH) {
            submittedRef.current = '';
            return;
        }

        // The last digit is the sign-in — there is nothing else to press.
        submitEntered();
    }, [submitEntered]);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.defaultPrevented) {
                return;
            }

            if (/^\d$/.test(event.key)) {
                event.preventDefault();
                noteActivity();
                applyKey('digit', event.key);
                return;
            }

            if (event.key === 'Backspace') {
                event.preventDefault();
                noteActivity();
                applyKey('delete');
                return;
            }

            if (event.key === 'Delete') {
                event.preventDefault();
                noteActivity();
                applyKey('clear');
                return;
            }

            if (event.key === 'Escape') {
                event.preventDefault();
                noteActivity();
                onCloseRef.current();
                return;
            }

            if (event.key === 'Enter') {
                event.preventDefault();
                noteActivity();
                submitEntered();
            }
        };

        window.addEventListener('keydown', handleKeyDown);

        return () => {
            window.removeEventListener('keydown', handleKeyDown);
        };
    }, [applyKey, noteActivity, open, submitEntered]);

    if (!open) {
        return null;
    }

    const note = busy
        ? { tone: 'info', message: 'Checking your PIN' }
        : (status && status.message ? status : null);

    return (
        <OverlayPortal>
        <div
            data-kiosk-pin-overlay="true"
            onPointerDown={noteActivity}
            onKeyDown={noteActivity}
            className="kiosk-pin-overlay"
        >
            <div role="dialog" aria-modal="true" aria-labelledby="kiosk-pin-overlay-title" className="kiosk-pin-card">
                {pinIsWarning ? (
                    <KioskIdleWarning remainingMs={pinRemainingMs} onDismiss={noteActivity} />
                ) : null}
                <div className="kiosk-pin-tools">
                    <CircularCountdown tone="light" totalSeconds={KIOSK_IDLE_ACTIVE_MS / 1000} remainingMs={Math.max(0, pinRemainingMs - KIOSK_IDLE_WARNING_MS)} />
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Close PIN keypad"
                        className="kiosk-pin-close"
                    >
                        <X className="h-6 w-6" />
                    </button>
                </div>

                <div className="kiosk-pin-main">
                    <p className="kiosk-pin-eyebrow">
                        <LockKeyhole className="h-4 w-4" aria-hidden="true" />
                        {eyebrow}
                    </p>
                    <h2 id="kiosk-pin-overlay-title" className="kiosk-pin-heading">Enter your PIN</h2>
                    <p className="kiosk-pin-lede">Enter your {PIN_LENGTH}-digit PIN to continue</p>

                    <PinDots filled={entered.length} />
                    <PinKeypad onPress={applyKey} />

                    <div className="kiosk-pin-feedback" role="status" aria-live="polite">
                        {note ? (
                            <p className={`kiosk-pin-note is-${note.tone === 'error' ? 'error' : note.tone === 'success' ? 'success' : 'info'}`}>
                                {busy ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" /> : null}
                                {note.message}
                            </p>
                        ) : null}
                    </div>
                </div>

                <PinAssurances />
            </div>
        </div>
        </OverlayPortal>
    );
};

const QrEntryOverlay = ({
    open,
    value,
    onChange,
    onDetected,
    onClose,
    onIdleTimeout,
    onSubmit,
    busy,
    status,
    cameraRotation = 0,
}: {
    open: boolean;
    value: string;
    onChange: (value: string) => void;
    onDetected: (value: string) => void;
    onClose: () => void;
    onIdleTimeout: () => void;
    onSubmit: () => void;
    busy: boolean;
    status: { tone: string; message: string } | null;
    cameraRotation?: CameraRotation;
}) => {
    useOwnsIdleTimeout(open);

    const { remainingMs: qrRemainingMs, isWarning: qrIsWarning, resetTimer: qrResetTimer } = useIdleCountdown(
        PIN_ENTRY_IDLE_REDIRECT_MS,
        onIdleTimeout,
        !open || busy,
        KIOSK_IDLE_WARNING_MS,
    );
    const videoRef = useRef<HTMLVideoElement | null>(null);
    const scanTimerRef = useRef<number | null>(null);
    const detectedRef = useRef(false);
    const lastScanRef = useRef({ code: '', at: 0, ignoreUntil: 0 });
    const busyRef = useRef(busy);
    const previewStyle = useRotatedPreviewStyle(videoRef, cameraRotation, open);
    const onChangeRef = useRef(onChange);
    const [cameraStatus, setCameraStatus] = useState<{ tone: string; message: string } | null>(null);

    useEffect(() => {
        onChangeRef.current = onChange;
    }, [onChange]);

    useEffect(() => {
        busyRef.current = busy;
    }, [busy]);

    // Pre-warm the shared camera so the stream is ready both for the scanner
    // and for the check-in photo the feed shows — but after the board has
    // painted: getUserMedia's device spin-up competing with hydration CPU was
    // part of the slow boot on the RK3566. Idle (or a beat later) is still
    // long before a member can reach the QR or photo flows.
    useEffect(() => {
        const warm = () => { void kioskCamera.open().catch(() => { /* ignore pre-warm failure; retried when opened */ }); };
        if (typeof window.requestIdleCallback === 'function') {
            const idleId = window.requestIdleCallback(warm, { timeout: 2000 });
            return () => window.cancelIdleCallback(idleId);
        }
        const timer = window.setTimeout(warm, 1200);
        return () => window.clearTimeout(timer);
    }, []);

    useEffect(() => {
        const stopScanLoop = () => {
            if (scanTimerRef.current !== null) {
                window.clearTimeout(scanTimerRef.current);
                scanTimerRef.current = null;
            }
        };

        if (!open) {
            stopScanLoop();
            kioskCamera.detach(videoRef.current);
            setCameraStatus(null);
            detectedRef.current = false;
            lastScanRef.current = { code: '', at: 0, ignoreUntil: 0 };
            return undefined;
        }

        let cancelled = false;
        detectedRef.current = false;
        lastScanRef.current = { code: '', at: 0, ignoreUntil: 0 };

        const startScan = async () => {
            if (cancelled) return;

            let decoder: QrFrameDecoder;
            try {
                decoder = await createQrFrameDecoder();
            } catch {
                setCameraStatus({ tone: 'info', message: 'Camera is live. Auto-scan is not supported on this browser, so enter the code below.' });
                return;
            }
            if (cancelled) return;

            setCameraStatus({ tone: 'info', message: 'Camera live. Hold the member QR code in frame.' });

            let triedJsFallback = false;
            const scan = async () => {
                if (cancelled || !videoRef.current) return;
                const lastScan = lastScanRef.current;
                if (detectedRef.current) {
                    // The check this scan started has finished and the overlay
                    // is still open, so the code was not accepted. Scan again:
                    // stopping here left a live camera that read nothing.
                    if (!busyRef.current && Date.now() - lastScan.at >= QR_RESCAN_SETTLE_MS) {
                        detectedRef.current = false;
                        lastScan.ignoreUntil = Date.now() + QR_REFUSED_CODE_IGNORE_MS;
                        setCameraStatus({ tone: 'info', message: 'Camera live. Hold the member QR code in frame.' });
                    }
                    scanTimerRef.current = window.setTimeout(scan, 260);
                    return;
                }
                try {
                    if (videoRef.current.readyState >= 2) {
                        const rawValue = await decoder.detect(videoRef.current);
                        if (rawValue !== '' && lastScan.code === rawValue && Date.now() < lastScan.ignoreUntil) {
                            // The refused code is still in frame.
                            lastScan.ignoreUntil = Date.now() + QR_REFUSED_CODE_IGNORE_MS;
                        } else if (rawValue !== '') {
                            detectedRef.current = true;
                            lastScanRef.current = { code: rawValue, at: Date.now(), ignoreUntil: 0 };
                            onChangeRef.current(rawValue);
                            setCameraStatus({ tone: 'success', message: 'QR detected. Checking membership...' });
                            onDetected(rawValue);
                        }
                    }
                } catch {
                    // Some boards expose BarcodeDetector but every detect() throws
                    // (no barcode service behind the API) — swap to the JS decoder
                    // instead of erroring on every frame.
                    if (!triedJsFallback) {
                        triedJsFallback = true;
                        try {
                            decoder = await createJsQrDecoder();
                        } catch {
                            setCameraStatus({ tone: 'error', message: 'Camera scanner had trouble reading the code. Enter it below if needed.' });
                        }
                    } else {
                        setCameraStatus({ tone: 'error', message: 'Camera scanner had trouble reading the code. Enter it below if needed.' });
                    }
                }
                scanTimerRef.current = window.setTimeout(scan, 260);
            };

            scanTimerRef.current = window.setTimeout(scan, 300);
        };

        const activate = async () => {
            if (!navigator.mediaDevices?.getUserMedia) {
                setCameraStatus({ tone: 'error', message: 'Camera scanning is not supported here. Enter the QR code below.' });
                return;
            }
            setCameraStatus(kioskCamera.isOpen()
                ? { tone: 'info', message: 'Camera live. Hold the member QR code in frame.' }
                : { tone: 'info', message: 'Starting tablet camera...' });
            try {
                await kioskCamera.show(videoRef.current);
                if (cancelled) return;
                await startScan();
            } catch (error) {
                setCameraStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Camera unavailable. Enter the QR code below.' });
            }
        };

        void activate();

        return () => {
            cancelled = true;
            stopScanLoop();
            kioskCamera.detach(videoRef.current);
            // The shared camera keeps running so the next scan — and the photo
            // the live feed shows — start without waiting for it again.
        };
    }, [open]);

    if (!open) {
        return null;
    }

    return (
        <OverlayPortal>
        <div data-kiosk-qr-overlay="true" onPointerDown={qrResetTimer} onKeyDown={qrResetTimer} className="fixed inset-0 z-[80] flex items-center justify-center bg-slate-950/82 px-4 py-6 text-white backdrop-blur-2xl">
            <div role="dialog" aria-modal="true" aria-labelledby="kiosk-qr-overlay-title" className="relative w-full max-w-[38rem] rounded-[1.4rem] border border-emerald-300/24 bg-slate-950/92 p-6 shadow-[0_0_60px_rgba(16,185,129,0.25)]">
                {qrIsWarning ? (
                    <KioskIdleWarning remainingMs={qrRemainingMs} onDismiss={qrResetTimer} />
                ) : null}
                <div className="absolute right-4 top-4 flex items-center gap-2">
                    <CircularCountdown totalSeconds={KIOSK_IDLE_ACTIVE_MS / 1000} remainingMs={Math.max(0, qrRemainingMs - KIOSK_IDLE_WARNING_MS)} />
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Close QR code entry"
                        className="grid h-11 w-11 place-items-center rounded-full border border-white/12 bg-white/8 text-white transition hover:bg-white/14 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        <X className="h-5 w-5" />
                    </button>
                </div>

                <div className="pr-28">
                    <p className="text-xs font-black uppercase tracking-[0.22em] text-emerald-200/80">Member QR</p>
                    <h2 id="kiosk-qr-overlay-title" className="mt-2 text-3xl font-black tracking-tight text-white">Scan or enter code</h2>
                </div>

                <div className="mt-7">
                    <div className="overflow-hidden rounded-[1.1rem] border border-emerald-300/20 bg-black/50 shadow-inner shadow-black/60">
                        <video data-kiosk-qr-camera-preview="true" ref={videoRef} className="aspect-video w-full object-cover" style={previewStyle} autoPlay muted playsInline />
                    </div>
                    {cameraStatus ? (
                        <div className={`mt-3 rounded-2xl border px-4 py-3 text-sm font-semibold ${cameraStatus.tone === 'error' ? 'border-red-300/30 bg-red-400/12 text-red-100' : cameraStatus.tone === 'success' ? 'border-emerald-300/30 bg-emerald-400/12 text-emerald-100' : 'border-emerald-300/24 bg-emerald-400/10 text-emerald-100'}`}>
                            {cameraStatus.message}
                        </div>
                    ) : null}
                    <Field className="mt-4 w-full" keyboard="scan" value={value} onChange={(event) => { qrResetTimer(); onChange(event.target.value); }} placeholder="Scan or enter QR code" />
                    <PrimaryButton className="mt-5 w-full bg-gradient-to-r from-emerald-500 to-cyan-500 shadow-[0_0_24px_rgba(16,185,129,0.28)]" onClick={onSubmit} disabled={busy || value.trim() === ''}>
                        {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <QrCode className="h-4 w-4" />}
                        {busy ? 'Checking...' : 'Submit QR code'}
                    </PrimaryButton>
                    <StatusPanel status={status} />
                </div>
            </div>
        </div>
        </OverlayPortal>
    );
};

const FingerprintEntryOverlay = ({
    open,
    onClose,
    onSubmit,
    busy,
    status,
    capturePhase,
    eyebrow = 'Biometric sign in',
}: {
    open: boolean;
    onClose: () => void;
    onSubmit: () => void;
    busy: boolean;
    status: { tone: string; message: string } | null;
    capturePhase: FingerprintCapturePhase;
    /* Shared with the sign-out door, which is going the other way. */
    eyebrow?: string;
}) => {
    const [initiated, setInitiated] = useState(false);
    const onSubmitRef = useRef(onSubmit);
    const autoStartedRef = useRef(false);

    useEffect(() => {
        onSubmitRef.current = onSubmit;
    }, [onSubmit]);

    useEffect(() => {
        if (!open) {
            autoStartedRef.current = false;
            setInitiated(false);
            return;
        }

        if (capturePhase === 'idle') {
            setInitiated(false);
        }
    }, [capturePhase, open]);

    const handleSubmit = () => {
        if (initiated || busy) return;
        setInitiated(true);
        window.setTimeout(() => onSubmitRef.current(), 0);
    };

    useEffect(() => {
        if (!open || autoStartedRef.current || busy || capturePhase !== 'idle') {
            return;
        }

        autoStartedRef.current = true;
        const timer = window.setTimeout(() => {
            setInitiated(true);
            onSubmitRef.current();
        }, 0);

        return () => window.clearTimeout(timer);
    }, [busy, capturePhase, open]);

    const isCaptured = capturePhase === 'captured' || capturePhase === 'checking';
    const isInitializing = capturePhase === 'initializing';
    const isReady = capturePhase === 'ready';
    const isChecking = capturePhase === 'checking';
    // The reader turned the finger away and is about to start again.
    const isUnreadable = capturePhase === 'unreadable';
    const isActive = initiated || busy || capturePhase !== 'idle';
    // Stopped on an error, with the reader off: the button is the way back in.
    const hasFailed = !isActive && status?.tone === 'error';
    const title = isCaptured
        ? 'Fingerprint captured'
        : isUnreadable
            ? 'Finger not read'
            : isInitializing
                ? 'Please Wait'
                : isReady
                    ? 'Place your finger'
                    : 'Scan fingerprint';
    const helperText = isCaptured
        ? 'You can release your finger now.'
        : isUnreadable
            ? 'Lift your finger off the scanner. It will start again in a moment.'
            : isInitializing
                ? 'Initialising fingerprint reader.'
                : isReady
                    ? 'Place your registered finger on the scanner.'
                    : hasFailed
                        ? 'Press Try again to scan your finger.'
                        : 'Place your index finger on the scanner.';
    const actionText = isCaptured
        ? 'Release finger'
        : isUnreadable
            ? 'Lift your finger'
            : isInitializing
                ? 'Please Wait'
                : isReady
                    ? 'Place your registered finger on the scanner'
                    : hasFailed
                        ? 'Try again'
                        : '';
    const actionLabel = isCaptured
        ? 'Fingerprint captured'
        : isUnreadable
            ? 'Finger not read, scanner restarting'
            : isInitializing
                ? 'Fingerprint reader starting'
                : isReady
                    ? 'Waiting for registered fingerprint'
                    : hasFailed
                        ? 'Try again'
                        : 'Scan fingerprint';

    if (!open) {
        return null;
    }

    return (
        <OverlayPortal>
        <div data-kiosk-fingerprint-overlay="true" className="fixed inset-0 z-[80] flex items-center justify-center bg-slate-950/82 px-4 py-6 text-white backdrop-blur-2xl">
            <div role="dialog" aria-modal="true" aria-labelledby="kiosk-fingerprint-overlay-title" className="kiosk-fingerprint-card relative w-full max-w-[32rem] rounded-[1.4rem] border border-fuchsia-300/24 bg-slate-950/92 p-6 text-center shadow-[0_0_60px_rgba(168,85,247,0.25)]">
                <button
                    type="button"
                    onClick={onClose}
                    aria-label="Close fingerprint scanner"
                    className="absolute right-4 top-4 grid h-11 w-11 place-items-center rounded-full border border-white/12 bg-white/8 text-white transition hover:bg-white/14 disabled:cursor-not-allowed disabled:opacity-50"
                >
                    <X className="h-5 w-5" />
                </button>

                <div
                    className="kiosk-fingerprint-orb mx-auto grid h-20 w-20 place-items-center rounded-full border transition-all duration-500"
                    style={isCaptured
                        ? { borderColor: 'rgba(52,211,153,0.78)', background: 'rgba(52,211,153,0.16)', boxShadow: '0 0 38px rgba(52,211,153,0.42)' }
                        : isUnreadable
                        ? { borderColor: 'rgba(251,191,36,0.7)', background: 'rgba(251,191,36,0.12)', boxShadow: '0 0 32px rgba(251,191,36,0.3)' }
                        : isActive
                        ? { borderColor: 'rgba(52,211,153,0.6)', background: 'rgba(52,211,153,0.1)', boxShadow: '0 0 32px rgba(52,211,153,0.35)' }
                        : { borderColor: 'rgba(168,85,247,0.5)', background: 'rgba(168,85,247,0.12)', boxShadow: '0 0 32px rgba(168,85,247,0.32)' }
                    }
                >
                    {isCaptured ? (
                        <BadgeCheck className="h-11 w-11 text-emerald-200 transition-colors duration-500" />
                    ) : (
                        <Fingerprint className={`h-11 w-11 transition-colors duration-500 ${isUnreadable ? 'text-amber-200' : isActive ? 'text-emerald-300' : 'text-fuchsia-100'}`} />
                    )}
                </div>
                <p className="mt-6 text-xs font-black uppercase tracking-[0.22em] text-fuchsia-200/80">{eyebrow}</p>
                <h2 id="kiosk-fingerprint-overlay-title" className="mt-2 text-3xl font-black tracking-tight text-white">
                    {title}
                </h2>
                <p className="mx-auto mt-3 max-w-sm text-sm font-medium text-slate-300/72">
                    {helperText}
                </p>

                {isCaptured ? (
                    <div data-kiosk-fingerprint-captured="true" className="mx-auto mt-5 flex w-full max-w-xs items-center justify-center gap-2 rounded-2xl border border-emerald-300/30 bg-emerald-400/12 px-4 py-3 text-sm font-black text-emerald-100 shadow-[0_0_24px_rgba(52,211,153,0.16)]">
                        <BadgeCheck className="h-4 w-4" />
                        <span>{isChecking ? 'Release your finger. Checking member...' : 'You can release your finger now.'}</span>
                    </div>
                ) : isUnreadable ? (
                    <div data-kiosk-fingerprint-unreadable="true" role="alert" className="mx-auto mt-5 flex w-full max-w-xs items-center justify-center gap-2 rounded-2xl border border-amber-300/40 bg-amber-400/12 px-4 py-3 text-sm font-bold text-amber-100">
                        <Fingerprint className="h-4 w-4" />
                        <span>Lift your finger</span>
                    </div>
                ) : isInitializing ? (
                    <div className="mx-auto mt-5 flex w-full max-w-xs items-center justify-center gap-2 rounded-2xl border border-sky-300/28 bg-sky-400/10 px-4 py-3 text-sm font-bold text-sky-100">
                        <Loader2 className="h-4 w-4 animate-spin" />
                        <span>Please Wait</span>
                    </div>
                ) : isReady ? (
                    <div className="mx-auto mt-5 flex w-full max-w-xs items-center justify-center gap-2 rounded-2xl border border-sky-300/28 bg-sky-400/10 px-4 py-3 text-sm font-bold text-sky-100">
                        <Fingerprint className="h-4 w-4" />
                        <span>Place your registered finger on the scanner</span>
                    </div>
                ) : null}

                <PrimaryButton
                    aria-label={actionLabel}
                    title={actionLabel}
                    className="mt-7 w-full bg-gradient-to-r from-violet-600 to-fuchsia-500 shadow-[0_0_24px_rgba(168,85,247,0.3)]"
                    onClick={handleSubmit}
                    disabled={isActive}
                >
                    {isCaptured ? <BadgeCheck className="h-4 w-4" /> : isInitializing ? <Loader2 className="h-4 w-4 animate-spin" /> : <Fingerprint className="h-4 w-4" />}
                    {actionText}
                </PrimaryButton>
                <StatusPanel status={status} />
            </div>
        </div>
        </OverlayPortal>
    );
};

/**
 * RFID card capture for the sign-out kiosk. The reader is a keyboard wedge —
 * it types what the card was programmed with and presses Enter — so the
 * overlay listens at the window and a tap lands with nothing focused. The
 * visible field is the fallback for a card that will not read.
 */
const RfidEntryOverlay = ({
    open,
    value,
    onChange,
    onClose,
    onIdleTimeout,
    onSubmit,
    busy,
    status,
    actionLabel = 'Sign out',
}: {
    open: boolean;
    value: string;
    onChange: (value: string) => void;
    onClose: () => void;
    onIdleTimeout: () => void;
    onSubmit: () => void;
    busy: boolean;
    status: { tone: string; message: string } | null;
    actionLabel?: string;
}) => {
    useOwnsIdleTimeout(open);

    const { remainingMs: rfidRemainingMs, isWarning: rfidIsWarning, resetTimer: rfidResetTimer } = useIdleCountdown(
        PIN_ENTRY_IDLE_REDIRECT_MS,
        onIdleTimeout,
        !open || busy,
        KIOSK_IDLE_WARNING_MS,
    );

    const valueRef = useRef(value);
    const busyRef = useRef(busy);
    const onChangeRef = useRef(onChange);
    const onSubmitRef = useRef(onSubmit);
    const onCloseRef = useRef(onClose);
    const noteActivityRef = useRef(rfidResetTimer);

    useEffect(() => {
        valueRef.current = value;
        busyRef.current = busy;
        onChangeRef.current = onChange;
        onSubmitRef.current = onSubmit;
        onCloseRef.current = onClose;
        noteActivityRef.current = rfidResetTimer;
    });

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.defaultPrevented) {
                return;
            }

            // The manual field routes through its own onChange; this listener
            // is for the wedge typing while nothing on screen has focus.
            if (event.target instanceof HTMLInputElement || event.target instanceof HTMLTextAreaElement) {
                return;
            }

            // A wedge burst reaches document.body, outside this portal's React
            // tree, so the wrapper's onKeyDown never sees it. Without this the
            // countdown could fire mid-scan and send the member home.
            noteActivityRef.current();

            if (event.key === 'Enter') {
                event.preventDefault();
                if (!busyRef.current && valueRef.current.trim() !== '') {
                    onSubmitRef.current();
                }
                return;
            }

            if (event.key === 'Escape') {
                event.preventDefault();
                onCloseRef.current();
                return;
            }

            if (event.key === 'Backspace') {
                event.preventDefault();
                onChangeRef.current(valueRef.current.slice(0, -1));
                return;
            }

            if (event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) {
                event.preventDefault();
                onChangeRef.current(valueRef.current + event.key);
            }
        };

        window.addEventListener('keydown', handleKeyDown);

        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [open]);

    if (!open) {
        return null;
    }

    return (
        <OverlayPortal>
        <div data-kiosk-rfid-overlay="true" onPointerDown={rfidResetTimer} onKeyDown={rfidResetTimer} className="fixed inset-0 z-[80] flex items-center justify-center bg-slate-950/82 px-4 py-6 text-white backdrop-blur-2xl">
            <div role="dialog" aria-modal="true" aria-labelledby="kiosk-rfid-overlay-title" className="relative w-full max-w-[32rem] rounded-[1.4rem] border border-sky-300/24 bg-slate-950/92 p-6 text-center shadow-[0_0_60px_rgba(56,189,248,0.25)]">
                {rfidIsWarning ? (
                    <KioskIdleWarning remainingMs={rfidRemainingMs} onDismiss={rfidResetTimer} />
                ) : null}
                <div className="absolute right-4 top-4 flex items-center gap-2">
                    <CircularCountdown totalSeconds={KIOSK_IDLE_ACTIVE_MS / 1000} remainingMs={Math.max(0, rfidRemainingMs - KIOSK_IDLE_WARNING_MS)} />
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Close RFID card entry"
                        className="grid h-11 w-11 place-items-center rounded-full border border-white/12 bg-white/8 text-white transition hover:bg-white/14 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        <X className="h-5 w-5" />
                    </button>
                </div>

                <div className="mx-auto mt-2 grid h-20 w-20 place-items-center rounded-full border border-sky-300/40 bg-sky-400/12 shadow-[0_0_32px_rgba(56,189,248,0.3)]">
                    <Nfc className={`h-11 w-11 ${busy ? 'text-emerald-300' : 'text-sky-100'}`} />
                </div>
                <p className="mt-6 text-xs font-black uppercase tracking-[0.22em] text-sky-200/80">RFID card</p>
                <h2 id="kiosk-rfid-overlay-title" className="mt-2 text-3xl font-black tracking-tight text-white">Tap your card</h2>
                <p className="mx-auto mt-3 max-w-sm text-sm font-medium text-slate-300/72">
                    Hold your card or fob on the reader. If it will not read, type the number on the card below.
                </p>

                <Field className="mt-6 w-full" keyboard="scan" value={value} onChange={(event) => { rfidResetTimer(); onChange(event.target.value); }} onKeyDown={(event) => { if (event.key === 'Enter' && value.trim() !== '' && !busy) onSubmit(); }} placeholder="Card number" autoFocus />
                <PrimaryButton className="mt-5 w-full bg-gradient-to-r from-sky-500 to-cyan-500 shadow-[0_0_24px_rgba(56,189,248,0.28)]" onClick={onSubmit} disabled={busy || value.trim() === ''}>
                    {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <Nfc className="h-4 w-4" />}
                    {busy ? 'Checking...' : actionLabel}
                </PrimaryButton>
                <StatusPanel status={status} />
            </div>
        </div>
        </OverlayPortal>
    );
};

/* An API answer (throttled, visit already closed) explains itself; a dropped
   network's "Failed to fetch" is not language for a lobby screen. Only errors
   the API composed carry a status. */
const visitorErrorMessage = (error: unknown, fallback: string): string => (
    error instanceof Error
        && typeof (error as { status?: number }).status === 'number'
        && error.message.trim() !== ''
        ? error.message
        : fallback
);

/**
 * The sign-out sheet for visitors: whoever the desk signed in finds their own
 * entry and taps it. Fetched fresh each time the overlay opens, so it shows
 * exactly who is still in the building.
 */
const VisitorSignOutOverlay = ({
    open,
    payload,
    onClose,
    onIdleTimeout,
    onSignedOut,
}: {
    open: boolean;
    payload: KioskPayload;
    onClose: () => void;
    onIdleTimeout: () => void;
    onSignedOut: (result: AnyRecord) => void;
}) => {
    useOwnsIdleTimeout(open);

    const { remainingMs: visitorRemainingMs, isWarning: visitorIsWarning, resetTimer: visitorResetTimer } = useIdleCountdown(
        PIN_ENTRY_IDLE_REDIRECT_MS,
        onIdleTimeout,
        !open,
        KIOSK_IDLE_WARNING_MS,
    );

    const locale = payload.locale || 'en-GB';
    const [visitors, setVisitors] = useState<AnyRecord[]>([]);
    // Starts true: a list nobody has asked for yet is a third answer, and it
    // must not paint "nobody is signed in" for the frame before the fetch.
    const [loading, setLoading] = useState(true);
    // An empty list and a list we could not fetch are different answers, and
    // only one of them may say "nobody is signed in".
    const [loadFailed, setLoadFailed] = useState(false);
    const [busyId, setBusyId] = useState(0);
    const [status, setStatus] = useState<{ tone: string; message: string } | null>(null);
    // Bumped to reload the list — after an error the visit may have been
    // closed at the desk since the list was fetched, so show what is left.
    const [loadTick, setLoadTick] = useState(0);
    // Set when that reload was asked for by a failed sign-out, whose message
    // the reload would otherwise clear before anyone read it.
    const keepStatusRef = useRef(false);
    // The list scrolls when the lobby is fuller than the card; on a touch
    // screen with no scrollbar the arrow is the only hint that rows continue
    // below the fold.
    const listRef = useRef<HTMLDivElement | null>(null);
    const [moreBelow, setMoreBelow] = useState(false);

    const updateScrollHint = useCallback(() => {
        const el = listRef.current;
        setMoreBelow(el ? el.scrollHeight - el.scrollTop - el.clientHeight > 8 : false);
    }, []);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        updateScrollHint();
        window.addEventListener('resize', updateScrollHint);

        return () => window.removeEventListener('resize', updateScrollHint);
    }, [open, visitors, loading, updateScrollHint]);

    const scrollHintTap = () => {
        const el = listRef.current;
        if (!el) {
            return;
        }

        const reduceMotion = typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        el.scrollBy({ top: el.clientHeight * 0.8, behavior: reduceMotion ? 'auto' : 'smooth' });
    };

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        let cancelled = false;
        setLoading(true);
        // A reload the failed sign-out asked for must not wipe the message it
        // just set — that is the only place the visitor is told why.
        if (keepStatusRef.current) {
            keepStatusRef.current = false;
        } else {
            setStatus(null);
        }
        setLoadFailed(false);
        requestJson(payload, '/check-out/visitors', undefined, { method: 'GET' })
            .then((data) => {
                if (!cancelled) {
                    setVisitors(Array.isArray(data.visitors) ? data.visitors : []);
                }
            })
            .catch((error) => {
                if (!cancelled) {
                    setLoadFailed(true);
                    setVisitors([]);
                    setStatus({ tone: 'error', message: visitorErrorMessage(error, 'Could not load the visitor list. Please see staff.') });
                }
            })
            .finally(() => {
                if (!cancelled) {
                    setLoading(false);
                }
            });

        return () => {
            cancelled = true;
        };
    }, [open, payload, loadTick]);

    const signOutVisitor = async (visitor: AnyRecord) => {
        const id = Number(visitor.id);
        if (busyId !== 0 || !Number.isFinite(id) || id <= 0) {
            return;
        }

        setBusyId(id);
        setStatus(null);
        try {
            const data = await requestJson(payload, '/check-out/guest', { check_in_id: id });
            onSignedOut(data);
        } catch (error) {
            (window as any).KioskSounds?.playError?.();
            keepStatusRef.current = true;
            setStatus({ tone: 'error', message: visitorErrorMessage(error, 'Unable to sign the visitor out. Please see staff.') });
            setLoadTick((tick) => tick + 1);
        } finally {
            setBusyId(0);
        }
    };

    if (!open) {
        return null;
    }

    return (
        <OverlayPortal>
        <div data-kiosk-visitor-overlay="true" onPointerDown={visitorResetTimer} onKeyDown={visitorResetTimer} className="kiosk-visitor-overlay">
            <div role="dialog" aria-modal="true" aria-labelledby="kiosk-visitor-overlay-title" className="kiosk-visitor-card">
                {visitorIsWarning ? (
                    <KioskIdleWarning remainingMs={visitorRemainingMs} onDismiss={visitorResetTimer} />
                ) : null}
                <div className="kiosk-visitor-tools">
                    <CircularCountdown tone="light" totalSeconds={KIOSK_IDLE_ACTIVE_MS / 1000} remainingMs={Math.max(0, visitorRemainingMs - KIOSK_IDLE_WARNING_MS)} />
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Close visitor sign out"
                        className="kiosk-visitor-close"
                    >
                        <X className="h-6 w-6" />
                    </button>
                </div>

                <p className="kiosk-visitor-eyebrow">Visitor</p>
                <h2 id="kiosk-visitor-overlay-title" className="kiosk-visitor-heading">Tap your name to sign out</h2>
                <p className="kiosk-visitor-lede">Select your name from the list below to complete sign out.</p>

                <div className="kiosk-visitor-table">
                    <div className="kiosk-visitor-cols kiosk-visitor-table-head">
                        <span>Visitor name</span>
                        <span>Visitor type</span>
                        <span>Signed in</span>
                    </div>
                    <div className="kiosk-visitor-table-body" ref={listRef} onScroll={updateScrollHint}>
                        {loading ? (
                            <div className="kiosk-visitor-state">
                                <Loader2 className="h-6 w-6 animate-spin" aria-hidden="true" />
                                <span>Loading visitors...</span>
                            </div>
                        ) : loadFailed ? (
                            <div className="kiosk-visitor-state">
                                <span>The visitor list did not load.</span>
                                <button
                                    type="button"
                                    className="kiosk-visitor-retry"
                                    onClick={() => setLoadTick((tick) => tick + 1)}
                                >
                                    <RotateCcw className="h-4 w-4" />
                                    Try again
                                </button>
                            </div>
                        ) : visitors.length === 0 ? (
                            <div className="kiosk-visitor-state">
                                No visitors are signed in right now.
                            </div>
                        ) : (
                            visitors.map((visitor) => {
                                const id = Number(visitor.id);
                                const detail = String(visitor.company || '').trim();

                                return (
                                    <button
                                        key={id}
                                        type="button"
                                        data-kiosk-visitor-row="true"
                                        onClick={() => { void signOutVisitor(visitor); }}
                                        disabled={busyId !== 0}
                                        className="kiosk-visitor-cols kiosk-visitor-row"
                                    >
                                        <span className="kiosk-visitor-who">
                                            <span className="kiosk-visitor-avatar" aria-hidden="true"><User /></span>
                                            <span className="min-w-0">
                                                <span className="kiosk-visitor-name">{String(visitor.name || 'Visitor')}</span>
                                                {detail !== '' ? (
                                                    <span className="kiosk-visitor-detail">{detail}</span>
                                                ) : null}
                                            </span>
                                        </span>
                                        {/* A member's guest taps none of the four
                                            site-visitor tiles, so they are simply a guest. */}
                                        <span className="kiosk-visitor-type">
                                            {String(visitor.category || '').trim() || 'Guest'}
                                        </span>
                                        <span className="kiosk-visitor-in">
                                            <Clock aria-hidden="true" />
                                            {formatKioskVisitStart(visitor.checked_in_at, locale)}
                                        </span>
                                        <span className="kiosk-visitor-chevron" aria-hidden="true">
                                            {busyId === id ? <Loader2 className="h-5 w-5 animate-spin" /> : <ChevronRight />}
                                        </span>
                                    </button>
                                );
                            })
                        )}
                    </div>
                    {moreBelow ? (
                        <button
                            type="button"
                            className="kiosk-visitor-scroll-hint"
                            aria-label="Scroll for more visitors"
                            onClick={scrollHintTap}
                        >
                            <ChevronDown />
                        </button>
                    ) : null}
                </div>
                <div className="kiosk-visitor-feedback" role="status" aria-live="polite">
                    {status ? (
                        <p className={`kiosk-visitor-note is-${status.tone === 'error' ? 'error' : status.tone === 'success' ? 'success' : 'info'}`}>
                            {status.message}
                        </p>
                    ) : null}
                </div>
            </div>
        </div>
        </OverlayPortal>
    );
};

const successConfettiPieces = [
    { left: '9%', top: '16%', size: 'h-2 w-2', tone: 'bg-lime-300/70' },
    { left: '13%', top: '25%', size: 'h-1.5 w-1.5', tone: 'bg-emerald-300/45' },
    { left: '18%', top: '13%', size: 'h-2.5 w-2.5', tone: 'bg-cyan-300/75' },
    { left: '23%', top: '23%', size: 'h-1.5 w-1.5', tone: 'bg-lime-300/55' },
    { left: '28%', top: '15%', size: 'h-2 w-2', tone: 'bg-lime-300/80' },
    { left: '33%', top: '27%', size: 'h-1.5 w-1.5', tone: 'bg-cyan-300/70' },
    { left: '38%', top: '18%', size: 'h-1.5 w-1.5', tone: 'bg-emerald-300/45' },
    { left: '64%', top: '16%', size: 'h-2 w-2', tone: 'bg-cyan-300/85' },
    { left: '69%', top: '24%', size: 'h-1.5 w-1.5', tone: 'bg-emerald-300/70' },
    { left: '74%', top: '13%', size: 'h-2 w-2', tone: 'bg-lime-300/55' },
    { left: '78%', top: '22%', size: 'h-2.5 w-2.5', tone: 'bg-cyan-300/75' },
    { left: '84%', top: '15%', size: 'h-2 w-2', tone: 'bg-lime-300/75' },
    { left: '90%', top: '24%', size: 'h-1.5 w-1.5', tone: 'bg-emerald-300/45' },
    { left: '94%', top: '17%', size: 'h-2.5 w-2.5', tone: 'bg-lime-300/65' },
] as const;

/* How long the renewal question stays up before it counts as "not now". */
const RENEWAL_PROMPT_SECONDS = 20;

/*
 * "Renew your membership automatically?" — asked once, on the sign-in
 * success screen, of members on a rolling plan that lets them choose. It has
 * its own deadline: a member who walks off leaves nothing on screen for the
 * next person to answer.
 */
const RenewalPromptCard = ({
    payload,
    prompt,
    onAnswered,
}: {
    payload: KioskPayload;
    prompt: AnyRecord;
    onAnswered: (message: string) => void;
}) => {
    const [busy, setBusy] = useState(false);
    const [secondsLeft, setSecondsLeft] = useState(Number(prompt.timeout_seconds) || RENEWAL_PROMPT_SECONDS);
    const answeredRef = useRef(false);
    const options = Array.isArray(prompt.options) ? prompt.options : [];

    const answer = useCallback(async (mode: string) => {
        if (answeredRef.current) {
            return;
        }
        answeredRef.current = true;
        setBusy(true);
        try {
            const data = await requestJson(payload, '/check-in/renewal-preference', {
                check_in_id: prompt.check_in_id,
                membership_id: prompt.membership_id,
                mode,
            }, { allowFailurePayload: true });
            onAnswered(extractMessage(data, mode === 'later' ? 'No problem.' : 'Saved.'));
        } catch (error) {
            onAnswered(error instanceof Error ? error.message : 'That could not be saved. You can change it in your account.');
        }
    }, [payload, prompt, onAnswered]);

    useEffect(() => {
        const timer = window.setInterval(() => {
            setSecondsLeft((current) => {
                if (current <= 1) {
                    window.clearInterval(timer);
                    void answer('later');
                    return 0;
                }

                return current - 1;
            });
        }, 1000);

        return () => window.clearInterval(timer);
    }, [answer]);

    return (
        <div data-kiosk-renewal-prompt="true" className="mt-8 rounded-2xl border border-cyan-300/30 bg-slate-900/60 p-5 text-left sm:p-6">
            <p className="text-xs font-black uppercase tracking-[0.35em] text-cyan-300">One quick question</p>
            <h3 className="mt-2 text-2xl font-black text-white">{String(prompt.title || 'Renew your membership automatically?')}</h3>
            <p className="mt-2 text-base font-medium text-white/75">{String(prompt.body || '')}</p>
            <div className="mt-4 grid gap-3 sm:grid-cols-3">
                {options.map((option: AnyRecord) => (
                    <button
                        key={String(option.mode)}
                        type="button"
                        disabled={busy}
                        data-kiosk-renewal-option={String(option.mode)}
                        onClick={() => { void answer(String(option.mode)); }}
                        className="min-h-24 rounded-2xl border border-white/15 bg-white/[0.06] px-4 py-3 text-left transition hover:border-cyan-300/60 hover:bg-cyan-400/10 disabled:opacity-60"
                    >
                        <span className="block text-base font-black text-white">{String(option.label)}</span>
                        <span className="mt-1 block text-sm font-medium text-white/65">{String(option.hint || '')}</span>
                    </button>
                ))}
            </div>
            <p className="mt-3 text-xs font-semibold uppercase tracking-[0.18em] text-white/40">
                {busy ? 'Saving…' : `Closes in ${secondsLeft}s`}
            </p>
        </div>
    );
};

const CheckInSuccessOverlay = ({
    result,
    locale,
    onDone,
    payload,
}: {
    result: AnyRecord | null;
    locale: string;
    onDone: () => void;
    payload?: KioskPayload;
}) => {
    const [countdown, setCountdown] = useState(SUCCESS_RETURN_SECONDS);
    const onDoneRef = useRef(onDone);
    const [prompt, setPrompt] = useState<AnyRecord | null>(null);
    const [promptAnswer, setPromptAnswer] = useState('');
    // While the question is up the return countdown waits; the question's
    // own timer makes sure that wait is short.
    const promptOpenRef = useRef(false);

    useEffect(() => {
        onDoneRef.current = onDone;
    }, [onDone]);

    useEffect(() => {
        const next = payload && result?.renewal_prompt && typeof result.renewal_prompt === 'object'
            ? result.renewal_prompt as AnyRecord
            : null;
        setPrompt(next);
        setPromptAnswer('');
        promptOpenRef.current = Boolean(next);
    }, [result, payload]);

    const onPromptAnswered = useCallback((message: string) => {
        promptOpenRef.current = false;
        setPrompt(null);
        setPromptAnswer(message);
        // Leave the answer on screen long enough to read.
        setCountdown((current) => Math.max(current, 6));
    }, []);

    useEffect(() => {
        if (!result) {
            return undefined;
        }

        setCountdown(SUCCESS_RETURN_SECONDS);

        const interval = window.setInterval(() => {
            setCountdown((current) => {
                if (promptOpenRef.current) {
                    return current;
                }

                if (current <= 1) {
                    window.clearInterval(interval);
                    onDoneRef.current();
                    return 0;
                }

                return current - 1;
            });
        }, 1000);

        return () => window.clearInterval(interval);
    }, [result]);

    if (!result) {
        return null;
    }

    const rawMember = result.member && typeof result.member === 'object'
        ? result.member
        : result.data?.member && typeof result.data.member === 'object'
            ? result.data.member
            : null;
    const member = rawMember as AnyRecord | null;
    const memberPhotoUrl = member ? String(member.photo_url || '').trim() : '';
    const memberName = resolveKioskMemberName(member);
    const membership = result.membership && typeof result.membership === 'object'
        ? result.membership as AnyRecord
        : result.data?.membership && typeof result.data.membership === 'object'
            ? result.data.membership as AnyRecord
            : null;
    const firstPresent = (...values: unknown[]): unknown => values.find((value) => String(value || '').trim() !== '');
    const checkedInAt = firstPresent(result.checked_in_at, result.data?.check_in?.checked_in_at, new Date().toISOString());
    const memberPlan = String(firstPresent(
        result.plan_name,
        result.data?.plan_name,
        membership?.plan_name,
        membership?.plan?.name,
        membership?.membership_plan?.name,
        member?.plan,
        'Active Member',
    ));
    const memberIdentifier = String(firstPresent(
        member?.membership_number,
        membership?.membership_number,
        result.membership_number,
        result.data?.membership_number,
        member?.member_id,
        result.member_id,
        member?.id ? `ID ${member.id}` : null,
        'Member',
    ));
    const accessLabel = String(firstPresent(result.access_label, result.data?.access_label, 'All Areas'));
    const accessNote = String(firstPresent(result.access_note, result.data?.access_note, 'Full gym access granted'));
    const expirySource = firstPresent(
        result.membership_expires_at,
        result.expiry_date,
        result.expires_at,
        result.data?.membership_expires_at,
        result.data?.expiry_date,
        result.data?.expires_at,
        membership?.expiry_date,
        membership?.end_date,
        membership?.expires_at,
        membership?.next_billing_date,
        member?.membership_expires_at,
        member?.expiry_date,
    );
    /* Only where a card or Direct Debit will take the next payment by itself does the date
       mean a renewal. Everyone else still sees when their membership ends. */
    const renewsAt = member?.membership_renews_automatically === true ? member?.membership_renews_at : null;
    const expiryDetail = renewsAt
        ? `Renews on ${formatKioskDate(renewsAt, locale)}`
        : (expirySource ? `Expires ${formatKioskDate(expirySource, locale)}` : 'Active membership');
    const checkInDate = formatKioskDate(checkedInAt, locale);
    const checkInTime = formatKioskTime(checkedInAt, locale);

    return (
        <OverlayPortal>
        <div data-kiosk-success-screen="true" data-member-photo-url={memberPhotoUrl || undefined} className="fixed inset-0 z-[90] flex items-center justify-center bg-slate-950/90 px-3 py-4 text-white backdrop-blur-2xl sm:px-5">
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby="kiosk-success-title"
                data-kiosk-success-mockup-panel="true"
                className="relative w-full max-w-[72rem] overflow-hidden rounded-[1.35rem] border border-cyan-200/15 bg-slate-950/72 px-5 py-8 text-center shadow-[0_34px_110px_rgba(0,0,0,0.58),inset_0_1px_0_rgba(255,255,255,0.08)] sm:px-8 md:px-12 md:py-10"
            >
                <div className="pointer-events-none absolute inset-0 bg-[radial-gradient(circle_at_50%_11%,rgba(34,211,238,0.16),transparent_30%),radial-gradient(circle_at_50%_0%,rgba(163,230,53,0.16),transparent_18%),linear-gradient(180deg,rgba(15,23,42,0.18),rgba(2,6,23,0.72))]" />
                {successConfettiPieces.map((piece, index) => (
                    <span
                        key={`${piece.left}-${piece.top}`}
                        aria-hidden="true"
                        className={`absolute rotate-45 rounded-[2px] ${piece.size} ${piece.tone}`}
                        style={{
                            left: piece.left,
                            top: piece.top,
                            transform: `rotate(45deg) scale(${index % 3 === 0 ? 1.12 : 1})`,
                        }}
                    />
                ))}

                <div className="relative z-10">
                    <div className="mx-auto grid h-32 w-32 place-items-center rounded-full border-[0.55rem] border-cyan-300 bg-slate-950/30 text-emerald-200 shadow-[0_0_34px_rgba(34,211,238,0.62),0_0_52px_rgba(163,230,53,0.38),inset_0_0_28px_rgba(34,211,238,0.16)] sm:h-36 sm:w-36">
                        <Check className="h-20 w-20 stroke-[3.4] text-emerald-300 drop-shadow-[0_0_18px_rgba(45,212,191,0.72)]" />
                    </div>

                    <h2 id="kiosk-success-title" className="mt-8 text-4xl font-black tracking-tight text-white sm:text-5xl">
                        Sign in <span className="bg-gradient-to-r from-lime-300 to-cyan-300 bg-clip-text text-transparent">successful!</span>
                    </h2>
                    <p aria-label="Welcome back!" className="mt-5 text-2xl font-black text-white">
                        Welcome back, <span className="text-lime-300">{memberName}</span>
                    </p>
                    <p className="mt-3 text-xl font-medium leading-relaxed text-white/82">
                        You have been signed in successfully.
                        <br />
                        Enjoy your workout!
                    </p>

                    <div className="my-8 h-px w-full bg-gradient-to-r from-transparent via-white/18 to-transparent" />

                    <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
                        <div data-member-identity-card="true" data-kiosk-success-stat="member-id" className="min-h-[10.75rem] rounded-2xl border border-white/13 bg-slate-900/48 p-5 shadow-[inset_0_1px_0_rgba(255,255,255,0.06)]">
                            <div className="mx-auto grid h-16 w-16 place-items-center rounded-full border border-lime-300/25 bg-lime-300/10 text-lime-300 shadow-[0_0_22px_rgba(163,230,53,0.18)]">
                                <CircleUserRound className="h-10 w-10" />
                            </div>
                            <div className="mt-5 text-base font-semibold text-white">Member ID</div>
                            <div className="mt-2 break-words text-xl font-black text-lime-300">{memberIdentifier}</div>
                        </div>

                        <div data-kiosk-success-stat="check-in-time" className="min-h-[10.75rem] rounded-2xl border border-white/13 bg-slate-900/48 p-5 shadow-[inset_0_1px_0_rgba(255,255,255,0.06)]">
                            <div className="mx-auto grid h-16 w-16 place-items-center rounded-full border border-lime-300/25 bg-lime-300/10 text-lime-300 shadow-[0_0_22px_rgba(163,230,53,0.18)]">
                                <CalendarDays className="h-10 w-10" />
                            </div>
                            <div className="mt-5 text-base font-semibold text-white">Check-in Time</div>
                            <div className="mt-2 text-2xl font-black text-lime-300">{checkInTime}</div>
                            <div className="mt-2 text-base font-medium text-white/70">{checkInDate}</div>
                        </div>

                        <div data-kiosk-success-stat="access" className="min-h-[10.75rem] rounded-2xl border border-white/13 bg-slate-900/48 p-5 shadow-[inset_0_1px_0_rgba(255,255,255,0.06)]">
                            <div className="mx-auto grid h-16 w-16 place-items-center rounded-full border border-lime-300/25 bg-lime-300/10 text-lime-300 shadow-[0_0_22px_rgba(163,230,53,0.18)]">
                                <MapPin className="h-10 w-10" />
                            </div>
                            <div className="mt-5 text-base font-semibold text-white">Access</div>
                            <div className="mt-2 text-xl font-black text-lime-300">{accessLabel}</div>
                            <div className="mt-2 text-base font-medium leading-snug text-white/70">{accessNote}</div>
                        </div>

                        <div data-kiosk-success-stat="membership-plan" className="min-h-[10.75rem] rounded-2xl border border-white/13 bg-slate-900/48 p-5 shadow-[inset_0_1px_0_rgba(255,255,255,0.06)]">
                            <div className="mx-auto grid h-16 w-16 place-items-center rounded-full border border-lime-300/25 bg-lime-300/10 text-lime-300 shadow-[0_0_22px_rgba(163,230,53,0.18)]">
                                <CalendarDays className="h-10 w-10" />
                            </div>
                            <div className="mt-5 text-base font-semibold text-white">Membership Plan</div>
                            <div className="mt-2 text-xl font-black text-lime-300">{memberPlan}</div>
                            <div className="mt-2 text-base font-medium text-white/70">{expiryDetail}</div>
                        </div>
                    </div>

                    {prompt && payload ? (
                        <RenewalPromptCard payload={payload} prompt={prompt} onAnswered={onPromptAnswered} />
                    ) : null}
                    {promptAnswer ? (
                        <p className="mt-6 text-lg font-bold text-lime-200" data-kiosk-renewal-answer="true" role="status">{promptAnswer}</p>
                    ) : null}

                    <p aria-label="Redirecting in" className="mt-7 text-sm font-semibold uppercase tracking-[0.18em] text-white/45">
                        Returning home in <span className="text-white/80">{countdown}</span>s
                    </p>
                </div>
            </div>
        </div>
        </OverlayPortal>
    );
};

const staticKioskMethodMeta = {
    fingerprint: {
        label: 'Fingerprint',
        subtitle: 'Fastest sign-in',
        Icon: Fingerprint,
        primary: true,
    },
    qr_code: {
        label: 'Member QR',
        subtitle: 'Scan your code',
        Icon: QrCode,
        primary: false,
    },
    pin: {
        label: 'PIN',
        subtitle: `${PIN_LENGTH}-digit member PIN`,
        Icon: DoorOpen,
        primary: false,
    },
    rfid: {
        label: 'RFID Card',
        subtitle: 'Tap your card',
        Icon: Nfc,
        primary: false,
    },
} as const;

type StaticKioskMethodId = keyof typeof staticKioskMethodMeta;

/* Class booking keeps the first three — there is no RFID class-booking
   endpoint — while the sign-in landing offers all four. */
const staticKioskMethodOrder: StaticKioskMethodId[] = ['fingerprint', 'qr_code', 'pin'];
const signInMethodOrder: StaticKioskMethodId[] = ['fingerprint', 'qr_code', 'pin', 'rfid'];

const StaticSignInScreen = ({
    payload,
    methods,
    method,
    pin,
    setPin,
    qr,
    setQr,
    card,
    setCard,
    status,
    busy,
    submit,
    activeMethodOverlay,
    fingerprintCapturePhase,
    openMethodOverlay,
    closeMethodOverlay,
    successResult,
    onSuccessDone,
    renewal,
    photoContext,
    onRenewalDone,
    onPhotoDone,
    onPhotoClose,
    onPanelIdleTimeout,
    occupancy,
}: {
    payload: KioskPayload;
    methods: Record<string, boolean>;
    method: string;
    pin: string;
    setPin: (pin: string) => void;
    qr: string;
    setQr: (qr: string) => void;
    card: string;
    setCard: (card: string) => void;
    status: { tone: string; message: string } | null;
    busy: boolean;
    submit: (selectedMethod?: string, overrides?: AccessSubmitOverrides) => Promise<void>;
    activeMethodOverlay: AccessMethodOverlay;
    fingerprintCapturePhase: FingerprintCapturePhase;
    openMethodOverlay: (method: Exclude<AccessMethodOverlay, null>) => void;
    closeMethodOverlay: () => void;
    successResult: AnyRecord | null;
    onSuccessDone: () => void;
    renewal: AnyRecord | null;
    photoContext: AnyRecord | null;
    onRenewalDone: (message: string) => void;
    onPhotoDone: (message: string, result?: AnyRecord) => void;
    onPhotoClose: () => void;
    onPanelIdleTimeout: () => void;
    occupancy: { busy: number; checked_in: number; max_capacity: number };
}) => {
    const locale = payload.locale || 'en-GB';
    const clock = useKioskClock(locale);
    const gymName = String(payload.gym?.name || 'Your Gym').trim() || 'Your Gym';
    const gymSubtitle = String(payload.gym?.location || payload.gym?.city || clock.date || 'Member access').trim();
    const options = signInMethodOrder.filter((id) => methods[id]);
    const activeMethod = ((activeMethodOverlay || method) in staticKioskMethodMeta
        ? (activeMethodOverlay || method)
        : options[0] || 'pin') as StaticKioskMethodId;
    const checkedInCount = occupancy.checked_in;
    const busyCount = occupancy.busy;
    const registrationUrl = payload.routes?.registrationFromCheckIn || payload.routes?.registration || payload.routes?.memberRegistrationFromCheckIn || payload.routes?.memberRegistration || '#';
    const homeUrl = String(payload.routes?.home || payload.routes?.checkIn || '#');
    const [helpOpen, setHelpOpen] = useState(false);

    return (
        <>
        <KioskHelpOverlay open={helpOpen} onClose={() => setHelpOpen(false)} />
        <div className="kiosk-signin-shell kiosk-shell">
            <div className="kiosk-content">
                <header className="kiosk-header">
                    <div className="kiosk-header-brand">
                        <img
                            src={String(payload.gym?.logoUrl || '/images/logo-black.png')}
                            alt={gymName}
                            onError={(event) => { event.currentTarget.src = '/images/logo-black.png'; }}
                        />
                        <div className="kiosk-header-brand-meta">
                            <div className="kiosk-header-brand-name">{gymName}</div>
                            <div className="kiosk-header-brand-sub">{gymSubtitle}</div>
                        </div>
                    </div>
                    <div className="kiosk-header-actions">
                        <div className="kiosk-time">{clock.timeValue}{clock.meridiem ? ` ${clock.meridiem}` : ''}</div>
                        <button type="button" className="kiosk-lang" onClick={() => setHelpOpen(true)}>
                            <Globe2 className="h-4 w-4" />
                            EN
                        </button>
                    </div>
                </header>

                <main className="kiosk-body">
                    <h1 className="kiosk-title">Welcome to {gymName}.</h1>
                    <p className="kiosk-subtitle">Place your finger on the reader to sign in. New here? Tap Register.</p>

                    {options.length > 0 || registrationUrl !== '#' ? (
                        <div className="kiosk-grid">
                            {options.map((id) => {
                                const meta = staticKioskMethodMeta[id];
                                const Icon = meta.Icon;
                                const active = activeMethod === id;

                                return (
                                    <button
                                        key={id}
                                        type="button"
                                        onClick={() => openMethodOverlay(id)}
                                        aria-pressed={active}
                                        className={meta.primary ? 'kiosk-tile is-primary' : 'kiosk-tile'}
                                    >
                                        <Icon size={68} strokeWidth={1.5} />
                                        <span>
                                            {meta.label}
                                            <span className="kiosk-tile-sub">{meta.subtitle}</span>
                                        </span>
                                    </button>
                                );
                            })}

                            {registrationUrl !== '#' ? (
                                <button
                                    type="button"
                                    className="kiosk-tile"
                                    onClick={() => kioskGo(registrationUrl)}
                                >
                                    <UserPlus size={68} strokeWidth={1.5} />
                                    <span>
                                        Register
                                        <span className="kiosk-tile-sub">Sign up here</span>
                                    </span>
                                </button>
                            ) : null}
                        </div>
                    ) : (
                        <div className="mt-12 rounded-3xl border border-amber-200 bg-amber-50 px-8 py-6 text-center text-lg font-bold text-amber-900">
                            Sign-in methods are currently unavailable. Please see staff for assistance.
                        </div>
                    )}
                </main>

                <footer className="kiosk-footer">
                    {homeUrl !== '#' ? (
                        <a href={homeUrl} className="kiosk-back">
                            <Home className="h-4 w-4" />
                            Home
                        </a>
                    ) : <span />}
                    <span className="kiosk-footer-hint">
                        {Number.isFinite(checkedInCount) ? checkedInCount : 0} checked in
                        {Number.isFinite(busyCount) ? ` - Busy: ${busyCount}` : ''}
                    </span>
                    <button type="button" className="kiosk-back" onClick={() => setHelpOpen(true)}>
                        <Headphones className="h-4 w-4" />
                        Staff Assistance
                    </button>
                </footer>
                <KioskPoweredBy />
            </div>
        </div>

            {activeMethodOverlay === 'pin' ? (
                <PinEntryOverlay
                    open
                    value={pin}
                    onChange={setPin}
                    onClose={closeMethodOverlay}
                    onIdleTimeout={() => {
                        closeMethodOverlay();
                        redirectToKioskHome(payload);
                    }}
                    onSubmit={(nextPin) => submit('pin', { pin: nextPin })}
                    busy={busy}
                    status={status}
                />
            ) : null}
            <QrEntryOverlay
                open={activeMethodOverlay === 'qr_code'}
                value={qr}
                onChange={setQr}
                onDetected={(code) => {
                    setQr(code);
                    void submit('qr_code', { qrCode: code, qrEntryMode: 'scanner' });
                }}
                onClose={closeMethodOverlay}
                onIdleTimeout={() => {
                    closeMethodOverlay();
                    redirectToKioskHome(payload);
                }}
                onSubmit={() => submit('qr_code')}
                cameraRotation={cameraRotationFor(payload)}
                busy={busy}
                status={status}
            />
            {activeMethodOverlay === 'fingerprint' ? (
                <FingerprintEntryOverlay
                    open
                    onClose={closeMethodOverlay}
                    onSubmit={() => submit('fingerprint')}
                    busy={busy}
                    status={status}
                    capturePhase={fingerprintCapturePhase}
                />
            ) : null}
            {activeMethodOverlay === 'rfid' ? (
                <RfidEntryOverlay
                    open
                    value={card}
                    onChange={setCard}
                    onClose={closeMethodOverlay}
                    onIdleTimeout={() => {
                        closeMethodOverlay();
                        redirectToKioskHome(payload);
                    }}
                    onSubmit={() => submit('rfid')}
                    busy={busy}
                    status={status}
                    actionLabel="Sign in"
                />
            ) : null}
            {renewal ? (
                <OverlayPortal>
                <div className="kiosk-renewal-overlay">
                    <div className="kiosk-renewal-scroll">
                        <RenewalPanel payload={payload} renewal={renewal} onDone={onRenewalDone} onClose={() => onRenewalDone('')} onIdleTimeout={onPanelIdleTimeout} />
                    </div>
                </div>
                </OverlayPortal>
            ) : null}
            {photoContext ? (
                <OverlayPortal>
                <div className="fixed inset-0 z-[85] overflow-y-auto bg-slate-950/82 px-4 py-6 text-white backdrop-blur-2xl">
                    <div className="mx-auto w-full max-w-[64rem]">
                        <PhotoCapturePanel payload={payload} photoContext={photoContext} onDone={onPhotoDone} onClose={onPhotoClose} onIdleTimeout={onPanelIdleTimeout} />
                    </div>
                </div>
                </OverlayPortal>
            ) : null}
            {successResult ? (
                <CheckInSuccessOverlay
                    result={successResult}
                    locale={locale}
                    onDone={onSuccessDone}
                    payload={payload}
                />
            ) : null}
        </>
    );
};

/**
 * The idle clock for the renewal and photo panels.
 *
 * Both open over the sign-in screen. That screen is the kiosk's home, where
 * the page's own idle timer leaves everything as it is, so a panel the member
 * walked away from used to stay up for whoever came next. A component of its
 * own for the same reason as RegistrationIdleGuard: only this re-renders on
 * each tick.
 */
const SignInPanelIdleGuard = React.memo(({ paused, onTimeout }: { paused: boolean; onTimeout: () => void }) => {
    useOwnsIdleTimeout();

    const { remainingMs, isWarning, resetTimer } = useIdleCountdown(
        PIN_ENTRY_IDLE_REDIRECT_MS,
        onTimeout,
        paused,
        KIOSK_IDLE_WARNING_MS,
    );

    useEffect(() => {
        REGISTRATION_IDLE_EVENTS.forEach((evt) => window.addEventListener(evt, resetTimer, { passive: true }));
        return () => {
            REGISTRATION_IDLE_EVENTS.forEach((evt) => window.removeEventListener(evt, resetTimer));
        };
    }, [resetTimer]);

    return isWarning ? <KioskIdleWarning remainingMs={remainingMs} onDismiss={resetTimer} fullPage /> : null;
});

const PhotoCapturePanel = ({
    payload,
    photoContext,
    onDone,
    onClose,
    onIdleTimeout,
}: {
    payload: KioskPayload;
    photoContext: AnyRecord;
    onDone: (message: string, result?: AnyRecord) => void;
    onClose?: () => void;
    onIdleTimeout?: () => void;
}) => {
    const videoRef = useRef<HTMLVideoElement | null>(null);
    const canvasRef = useRef<HTMLCanvasElement | null>(null);
    const [photoData, setPhotoData] = useState('');
    const [challengeAnswer, setChallengeAnswer] = useState('');
    const previewStyle = useRotatedPreviewStyle(videoRef, cameraRotationFor(payload), photoData === '');
    const [missingValues, setMissingValues] = useState<Record<string, string>>({});
    const [status, setStatus] = useState<{ tone: string; message: string } | null>(null);
    const [busy, setBusy] = useState(false);

    // What the server actually needs from this member: a verification challenge
    // only when the check-in did not authenticate them (manual/guest), and any
    // required profile details that are genuinely missing. A member who signed
    // in with their PIN and only lacks a photo just takes the photo.
    const verification: AnyRecord = photoContext.member?.verification || {};
    const challenge: AnyRecord | null = verification.challenge && typeof verification.challenge === 'object'
        ? verification.challenge
        : null;
    const missingFields: AnyRecord[] = Array.isArray(photoContext.member?.missing_required_fields)
        ? photoContext.member.missing_required_fields.filter((field: AnyRecord) => typeof field?.key === 'string' && field.key !== '')
        : [];
    const needsDetails = challenge !== null || missingFields.length > 0;
    const challengeReady = challenge === null || challengeAnswer.trim().length >= Number(challenge.required_length || 1);
    const missingReady = missingFields.every((field) => (missingValues[String(field.key)] || '').trim() !== '');

    const startCamera = async () => {
        try {
            await kioskCamera.show(videoRef.current);
            setStatus({ tone: 'info', message: 'Camera ready. Take the photo when the member is centered.' });
        } catch {
            setStatus({ tone: 'error', message: 'Camera is unavailable. Check browser or kiosk permissions.' });
        }
    };

    useEffect(() => {
        void startCamera();
        return () => {
            kioskCamera.detach(videoRef.current);
        };
    }, []);

    const takePhoto = async () => {
        if (!videoRef.current || !canvasRef.current) {
            await startCamera();
            return;
        }

        const video = videoRef.current;
        const canvas = canvasRef.current;
        // No camera, or no picture from it yet. Drawing now gives a black
        // image, and saving that made it the member's profile photo.
        if (!video.srcObject || !video.videoWidth || !video.videoHeight) {
            await startCamera();
            return;
        }
        drawRotatedFrame(video, canvas, cameraRotationFor(payload));
        const ctx = canvas.getContext('2d');
        if (ctx && frameLooksBlank(ctx, canvas.width, canvas.height)) {
            setStatus({ tone: 'error', message: 'That photo came out black. Check nothing is covering the camera, then take it again.' });
            return;
        }
        setPhotoData(canvas.toDataURL('image/jpeg', 0.86));
        setStatus({ tone: 'success', message: 'Photo captured. Submit to finish.' });
    };

    const submitPhoto = async () => {
        setBusy(true);
        setStatus(null);
        try {
            const body: AnyRecord = {
                check_in_id: photoContext.check_in_id,
                member_id: photoContext.member?.id,
                photo_data: photoData,
            };
            if (challenge && challengeAnswer.trim() !== '') {
                body[challenge.method === 'email_chars' ? 'email_chars' : 'phone_last4'] = challengeAnswer.trim();
            }
            missingFields.forEach((field) => {
                const value = (missingValues[String(field.key)] || '').trim();
                if (value !== '') {
                    body[String(field.key)] = value;
                }
            });

            const data = await requestJson(payload, '/check-in/member-profile-photo', body);
            onDone(extractMessage(data, 'Photo saved. Member sign-in is complete.'), {
                ...photoContext,
                ...data,
                member: data.member || photoContext.member,
                visit_count: data.visit_count || photoContext.visit_count,
                upcoming_class: data.upcoming_class || photoContext.upcoming_class,
                checked_in_at: data.checked_in_at || photoContext.checked_in_at,
            });
        } catch (error) {
            setStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Photo upload failed.' });
        } finally {
            setBusy(false);
        }
    };

    const challengePrompt = challenge
        ? (challenge.method === 'email_chars'
            ? `Type the first ${Number(challenge.required_length || 3)} letters of the email on file${challenge.masked_value ? ` (${challenge.masked_value})` : ''}.`
            : `Type the last 4 digits of the phone on file${challenge.masked_value ? ` (${challenge.masked_value})` : ''}.`)
        : '';
    const subtitle = needsDetails
        ? 'Capture a clear photo and fill in the details below.'
        : 'Look at the camera and take a clear photo.';
    // Named, so the next person in the queue can see this is not their photo.
    const memberName = String(photoContext.member?.name || '').trim();

    return (
        <Panel className="mt-6">
            {onIdleTimeout ? <SignInPanelIdleGuard paused={busy} onTimeout={onIdleTimeout} /> : null}
            <div className={needsDetails ? 'grid gap-6 lg:grid-cols-[1.1fr_0.9fr]' : 'grid gap-6'}>
                <div>
                    <div className="mb-4 flex items-center gap-3 text-white">
                        <Camera className="h-7 w-7 text-blue-200" />
                        <div>
                            <h2 className="text-2xl font-black">Profile photo required{memberName ? ` for ${memberName}` : ''}</h2>
                            <p className="text-sm text-white/60">{subtitle}</p>
                        </div>
                        {onClose ? (
                            <button
                                type="button"
                                onClick={onClose}
                                disabled={busy}
                                aria-label="Close"
                                className="ml-auto grid h-11 w-11 shrink-0 place-items-center rounded-full border border-white/12 bg-white/8 text-white transition hover:bg-white/14 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                <X className="h-5 w-5" />
                            </button>
                        ) : null}
                    </div>
                    <div className="overflow-hidden rounded-3xl border border-white/14 bg-black/35">
                        {photoData ? (
                            <img src={photoData} alt="Captured member" className="aspect-video w-full object-cover" />
                        ) : (
                            <video ref={videoRef} className="aspect-video w-full object-cover" style={previewStyle} muted playsInline />
                        )}
                        <canvas ref={canvasRef} className="hidden" />
                    </div>
                    <div className="mt-4 flex flex-wrap gap-3">
                        <SecondaryButton onClick={startCamera} disabled={busy}>Start camera</SecondaryButton>
                        <PrimaryButton onClick={takePhoto} disabled={busy}>Take photo</PrimaryButton>
                    </div>
                </div>
                <div className="space-y-3">
                    {challenge ? (
                        <>
                            <p className="rounded-2xl border border-white/12 bg-white/8 px-4 py-3 text-sm text-white/70">{challengePrompt}</p>
                            <Field
                                placeholder={challenge.method === 'email_chars' ? 'First letters of your email' : 'Last 4 digits of your phone'}
                                value={challengeAnswer}
                                keyboard={challenge.method === 'email_chars' ? 'letters' : 'numeric'}
                                maxLength={challenge.method === 'email_chars' ? Number(challenge.required_length || 3) : 4}
                                onChange={(event) => setChallengeAnswer(event.target.value)}
                            />
                        </>
                    ) : null}
                    {missingFields.length > 0 ? (
                        <p className="rounded-2xl border border-white/12 bg-white/8 px-4 py-3 text-sm text-white/70">
                            {missingFields.length === 1 ? `We just need your ${String(missingFields[0].label || 'details').toLowerCase()}.` : 'A few details are missing from your profile.'}
                        </p>
                    ) : null}
                    {missingFields.map((field) => (
                        <Field
                            key={String(field.key)}
                            type={typeof field.input_type === 'string' ? field.input_type : 'text'}
                            keyboard={keyboardForInputType(field.input_type)}
                            placeholder={String(field.placeholder || field.label || field.key)}
                            value={missingValues[String(field.key)] || ''}
                            onChange={(event) => setMissingValues((current) => ({ ...current, [String(field.key)]: event.target.value }))}
                        />
                    ))}
                    <PrimaryButton className="w-full" onClick={submitPhoto} disabled={busy || !photoData || !challengeReady || !missingReady}>
                        {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <BadgeCheck className="h-4 w-4" />}
                        Save photo
                    </PrimaryButton>
                    <StatusPanel status={status} />
                </div>
            </div>
        </Panel>
    );
};

const RenewalPanel = ({
    payload,
    renewal,
    onDone,
    onClose,
    onIdleTimeout,
}: {
    payload: KioskPayload;
    renewal: AnyRecord;
    onDone: (message: string) => void;
    onClose?: () => void;
    onIdleTimeout?: () => void;
}) => {
    const renewalPlanOptions = renewal.renewal_plan_options;
    const arrivedPlans = Array.isArray(renewalPlanOptions)
        ? renewalPlanOptions
        : (Array.isArray(renewalPlanOptions?.plans) ? renewalPlanOptions.plans : []);
    /*
     * A payment that did not go through is settled on the plan it was for,
     * and a contract is not swapped mid-term at the door: no plan picker for
     * either, and the wording says "payment", not "renewal".
     */
    const paymentFailed = Boolean(renewal.payment_failed);
    const underContract = Boolean(renewal.membership?.is_contract);
    const paysAtGym = String(renewal.membership?.renewal_mode || '') === 'at_gym';
    /*
     * The server has already dropped the plans this member cannot buy, so the
     * list is shown as it arrived. The one gap is a member whose gender the gym
     * never recorded: at a gym that prices women and men differently we ask
     * here rather than guess. The answer only narrows what is on screen — it is
     * never written to the member's record.
     */
    const memberGender = renewal.member?.gender ?? renewal.membership?.member?.gender ?? null;
    const knownAudience = audienceForGender(memberGender);
    const gymHasGenderedPlans = hasGenderedPlans(arrivedPlans);
    const [audienceChoice, setAudienceChoice] = useState('');
    const askForAudience = gymHasGenderedPlans && knownAudience === null;
    const chosenAudience = askForAudience
        ? (audienceChoice === 'women' || audienceChoice === 'men' ? audienceChoice : null)
        : knownAudience;
    /* The plans on screen. Everything below picks from these, never from the
       full list, so the selection is always something the member can see. */
    const plans = useMemo(() => plansForAudience(arrivedPlans, chosenAudience), [arrivedPlans, chosenAudience]);
    const showPlanPicker = plans.length > 0 && !paymentFailed && !underContract;
    const membershipId = renewal.membership_id || renewal.membership?.id;
    const renewalPlanSelectionKey = membershipId ? `kiosk-renewal-plan:${membershipId}` : '';
    const storedRenewalPlanId = renewalPlanSelectionKey
        ? String(window.sessionStorage.getItem(renewalPlanSelectionKey) || '')
        : '';
    /*
     * A plan id left in sessionStorage from an earlier visit, or one the gym
     * has since stopped offering, would otherwise select a plan nobody can see.
     * The same goes for the ids the renewal itself carries, so the whole chain
     * is checked against the list before it is used.
     */
    const planIsOffered = (candidate: unknown): boolean => {
        const id = String(candidate ?? '');

        return id !== '' && plans.some((plan: AnyRecord) => String(plan.id) === id);
    };
    const currentOrFirstPlanId = String(
        plans.find((plan: AnyRecord) => Boolean(plan.is_current))?.id
        || plans[0]?.id
        || '',
    );
    const validStoredRenewalPlanId = planIsOffered(storedRenewalPlanId) ? storedRenewalPlanId : '';
    const preferredPlanId = String(
        validStoredRenewalPlanId
        || renewal.membership_plan_id
        || renewal.plan?.id
        || renewalPlanOptions?.selected_plan_id
        || currentOrFirstPlanId
        || '',
    );
    const defaultPlanId = planIsOffered(preferredPlanId) ? preferredPlanId : currentOrFirstPlanId;
    const [planId, setPlanId] = useState(defaultPlanId);
    const [showPlans, setShowPlans] = useState(false);
    const [status, setStatus] = useState<{ tone: string; message: string } | null>(null);
    const [busy, setBusy] = useState(false);
    const selectedPlan = plans.find((plan: AnyRecord) => String(plan.id) === String(planId)) || plans[0] || null;
    const renewalPaymentOptions = renewal.payment_options && typeof renewal.payment_options === 'object'
        ? renewal.payment_options as AnyRecord
        : (payload.paymentOptions?.renewal && typeof payload.paymentOptions.renewal === 'object' ? payload.paymentOptions.renewal as AnyRecord : {});
    const hasRenewalPaymentOptions = Object.keys(renewalPaymentOptions).length > 0;
    const cardPaymentEnabled = hasRenewalPaymentOptions
        ? Boolean(renewalPaymentOptions.card_present_enabled || renewalPaymentOptions.stripe_enabled)
        : true;
    const gymTakesPaymentAtReception = hasRenewalPaymentOptions
        ? renewalPaymentOptions.pay_at_reception_enabled !== false
        : true;
    /*
     * The server only takes "Pay at reception" with the pass it issued to a
     * sign-in that proved who the member is. A typed or printed member number
     * gets no pass, and the button would always fail, so the member is told
     * to see reception instead.
     */
    const hasReceptionPass = typeof renewal.renewal_token === 'string' && renewal.renewal_token !== '';
    const payAtReceptionEnabled = gymTakesPaymentAtReception && hasReceptionPass;
    const seeReceptionToPay = gymTakesPaymentAtReception && !hasReceptionPass;
    const cardReaderEnabled = Boolean(renewalPaymentOptions.card_reader_enabled);
    const cashOnlyRenewal = gymTakesPaymentAtReception && !cardPaymentEnabled && !cardReaderEnabled;
    const gymName = String(payload.gym?.name || 'This gym').trim() || 'This gym';
    const selectedPlanName = selectedPlan?.name || 'Membership package';
    const selectedPlanPrice = paymentFailed && renewal.amount_due_label
        ? String(renewal.amount_due_label)
        : (selectedPlan ? formatCurrency(selectedPlan.price, selectedPlan.currency || 'GBP') : '');
    const selectedPlanSummary = selectedPlan
        ? `${selectedPlanName} - ${selectedPlanPrice}`
        : 'Choose a plan';
    /*
     * The line under the heading. A missed payment keeps the server's wording,
     * which names the amount and the day it failed. Every other renewal asks
     * the member to pick a plan, unless there is no plan on screen to pick.
     */
    const renewalMessage = paymentFailed && renewal.message
        ? String(renewal.message)
        : (showPlanPicker
            ? 'You do not have valid membership. Please select a plan and pay.'
            : 'This membership needs renewing before sign-in can continue.');
    const showRenewalAside = paymentFailed || showPlanPicker;

    /*
     * "Renew automatically from now on?" Only put where the server says the
     * choice is the member's (asks_renewal, per plan) and only when a card is
     * being taken, because the yes is kept on that card. A missed payment is
     * settled, not re-decided, and "Pay at reception" never needs an answer.
     */
    const [autoRenew, setAutoRenew] = useState<boolean | null>(null);
    const planAsksRenewal = !paymentFailed
        && !cashOnlyRenewal
        && (cardReaderEnabled || cardPaymentEnabled)
        && Boolean(selectedPlan?.asks_renewal);
    const renewalOutstanding = planAsksRenewal && autoRenew === null;
    const memberChoseAutomatic = planAsksRenewal && autoRenew === true;
    const planPeriodLabel = String(selectedPlan?.period_label || 'month');

    const cardReader = useCardReaderPayment(payload);
    // Set when a card has been charged but the renewal could not be written.
    // Nothing on this screen may take another payment after that.
    const [settlementStuck, setSettlementStuck] = useState(false);

    useEffect(() => {
        setPlanId(defaultPlanId);
    }, [defaultPlanId]);

    // A different plan is a different price and period: ask again.
    useEffect(() => {
        setAutoRenew(null);
    }, [planId]);

    const startCardPayment = async () => {
        setBusy(true);
        setStatus(null);
        try {
            /*
             * createCheckInRenewalPaymentSession requires a provider and 422s
             * without one, so this button did nothing at all. The kiosk only
             * ever offers a card: renewalPaymentProviderAvailabilityForGym
             * mirrors card_present into stripe_enabled and hard-disables PayPal
             * on terminals, so prefer the reader and fall back to Stripe.
             */
            const provider = renewalPaymentOptions.card_present_enabled
                ? 'card_present'
                : 'stripe';
            const data = await requestJson(payload, '/check-in/renewal/payment-session', {
                provider,
                membership_id: membershipId,
                membership_plan_id: planId || undefined,
                auto_renew: memberChoseAutomatic,
            });
            const checkoutUrl = data.checkout_url || data.approval_url;
            if (checkoutUrl) {
                window.location.assign(String(checkoutUrl));
                return;
            }
            setStatus({ tone: 'success', message: extractMessage(data, 'Payment session created.') });
        } catch (error) {
            setStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Unable to start payment.' });
        } finally {
            setBusy(false);
        }
    };

    /*
     * The reader path is a different shape from the hosted checkout above: no
     * redirect, no return trip through a query string. The amount goes on the
     * device, the member taps, and this screen finishes the renewal itself once
     * the payment settles. If this screen never manages it (the tablet drops
     * off the network, or is closed) the server records it on its own within
     * a few minutes (kiosk:record-reader-renewals), so the money is not lost.
     */
    const [stuckReference, setStuckReference] = useState('');
    const settleCardReaderRenewal = async (reference: string) => {
        setBusy(true);
        setStatus(null);
        // The card is already charged, so a dropped connection or a busy
        // server is asked again a few times before the member is sent to
        // staff. Asking again is safe: the server records one payment once,
        // and says it worked if it already has.
        const retryDelaysMs = [0, 2000, 5000, 10000];
        let refused = false;
        try {
            for (const delayMs of retryDelaysMs) {
                if (delayMs > 0) {
                    await wait(delayMs);
                }
                try {
                    const data = await requestJson(payload, '/check-in/renewal/complete', {
                        provider: 'stripe_reader',
                        payment_token: reference,
                        membership_id: membershipId,
                        membership_plan_id: planId || undefined,
                    });
                    cardReader.clear();
                    setSettlementStuck(false);
                    setStuckReference('');
                    onDone(extractMessage(data, 'Payment received. Your membership is renewed.'));
                    return;
                } catch (error) {
                    const httpStatus = (error as { status?: unknown } | null)?.status;
                    // No status means the request never got an answer. A 5xx,
                    // 409 (another request is recording it) or 429 may pass.
                    // Anything else is a real refusal and will not change.
                    const worthAskingAgain = typeof httpStatus !== 'number'
                        || httpStatus >= 500
                        || httpStatus === 409
                        || httpStatus === 429;
                    if (!worthAskingAgain) {
                        refused = true;
                        break;
                    }
                }
            }

            // The card has been charged and the renewal has not been written.
            // Offering the pay buttons again here is how the same member pays
            // twice, so the screen stops asking for money and sends them to a
            // person. When the server never answered it also keeps a way to
            // try again; a refusal will not change, so it does not. The
            // server's own wording is left out: it was written for staff and
            // read oddly in the middle of this.
            setSettlementStuck(true);
            setStuckReference(refused ? '' : reference);
            setStatus({
                tone: 'error',
                message: refused
                    ? 'Your payment went through, but your membership could not be updated. Please ask a member of staff. Do not pay again.'
                    : 'Your payment went through, but your membership has not been updated yet. Tap Try again, or ask a member of staff. Do not pay again.',
            });
        } finally {
            setBusy(false);
        }
    };

    const startCardReaderPayment = async () => {
        setStatus(null);
        await cardReader.start({
            purpose: 'renewal',
            membership_id: membershipId,
            membership_plan_id: planId || undefined,
            auto_renew: memberChoseAutomatic,
        });
    };

    useEffect(() => {
        if (cardReader.payment?.succeeded) {
            void settleCardReaderRenewal(cardReader.payment.reference);
        }
    }, [cardReader.payment?.succeeded, cardReader.payment?.reference]);

    useEffect(() => {
        if (cardReader.error) {
            setStatus({ tone: 'error', message: cardReader.error });
        }
    }, [cardReader.error]);

    const payAtReception = async () => {
        setBusy(true);
        setStatus(null);
        try {
            const data = await requestJson(payload, '/check-in/renewal/pay-at-reception', {
                membership_id: membershipId,
                membership_plan_id: planId || undefined,
                // Issued with the renewal by the sign-in that opened it; the
                // server refuses a reception handoff without it.
                renewal_token: renewal.renewal_token || undefined,
            });
            onDone(extractMessage(data, 'Reception payment recorded. Please see staff to complete payment.'));
        } catch (error) {
            setStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Unable to create reception handoff.' });
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            {/* A member at the card reader is not idle, and a charged card
                that could not be recorded keeps its message on screen. */}
            {onIdleTimeout ? <SignInPanelIdleGuard paused={busy || cardReader.busy || cardReader.waiting || settlementStuck} onTimeout={onIdleTimeout} /> : null}
            <div className={`kiosk-renewal-card${showPlans ? ' is-expanded' : ''}`}>
                {onClose ? (
                    <button type="button" onClick={onClose} className="kiosk-renewal-close" aria-label="Close">
                        <X aria-hidden="true" />
                    </button>
                ) : null}
                <div className={`kiosk-renewal-top${showRenewalAside ? '' : ' is-single'}`}>
                    <div className="kiosk-renewal-main">
                        <p className="kiosk-renewal-eyebrow">
                            {paymentFailed ? 'Payment' : 'Renewal required'}
                        </p>
                        <h2 className="kiosk-renewal-heading" data-kiosk-renewal-heading={paymentFailed ? 'payment-failed' : 'renewal'}>
                            {paymentFailed
                                ? 'Your payment did not go through'
                                : (paysAtGym ? 'Time to renew' : 'Membership needs attention')}
                        </h2>
                        <p className="kiosk-renewal-lede">{renewalMessage}</p>
                        {cashOnlyRenewal ? (
                            <div className="kiosk-renewal-notice">
                                <CreditCard aria-hidden="true" />
                                <span>{gymName} only accepts cash payments.</span>
                            </div>
                        ) : null}
                        {planAsksRenewal ? (
                            <div className="kiosk-renewal-auto" data-kiosk-renewal-auto="true">
                                <p className="kiosk-renewal-audience-title">Renew automatically from now on?</p>
                                <div className="kiosk-renewal-audience-options">
                                    <button
                                        type="button"
                                        aria-pressed={autoRenew === true}
                                        onClick={() => setAutoRenew(true)}
                                        disabled={busy || cardReader.busy || settlementStuck}
                                        className="kiosk-renewal-audience-option"
                                    >
                                        Yes, use this card
                                    </button>
                                    <button
                                        type="button"
                                        aria-pressed={autoRenew === false}
                                        onClick={() => setAutoRenew(false)}
                                        disabled={busy || cardReader.busy || settlementStuck}
                                        className="kiosk-renewal-audience-option"
                                    >
                                        No, I will pay at the gym
                                    </button>
                                </div>
                                <p className="kiosk-renewal-auto-hint">
                                    {autoRenew === true
                                        ? `We keep the card you pay with now and take ${selectedPlan ? formatCurrency(selectedPlan.price, selectedPlan.currency || 'GBP') : 'the payment'} each ${planPeriodLabel} when it is due. You can stop it any time.`
                                        : (autoRenew === false
                                            ? `Pay at the kiosk or reception when your ${planPeriodLabel} is up.`
                                            : 'Choose one to pay by card.')}
                                </p>
                            </div>
                        ) : null}
                        <div className="kiosk-renewal-actions">
                            {settlementStuck && stuckReference ? (
                                <button
                                    type="button"
                                    className="kiosk-renewal-pay"
                                    onClick={() => { void settleCardReaderRenewal(stuckReference); }}
                                    disabled={busy}
                                    data-kiosk-renewal-retry="true"
                                >
                                    {busy ? <Loader2 className="animate-spin" aria-hidden="true" /> : <RotateCcw aria-hidden="true" />}
                                    Try again
                                </button>
                            ) : null}
                            {cashOnlyRenewal ? (
                                payAtReceptionEnabled ? (
                                    <button type="button" className="kiosk-renewal-pay" onClick={payAtReception} disabled={busy}>
                                        {busy ? <Loader2 className="animate-spin" aria-hidden="true" /> : <ReceiptText aria-hidden="true" />}
                                        Pay at reception
                                    </button>
                                ) : (
                                    <p className="kiosk-renewal-auto-hint" data-kiosk-see-reception="true">Please see reception to pay.</p>
                                )
                            ) : (
                                <>
                                    {/* A reader assigned to this terminal takes the money.
                                        Only a terminal without one sends the member to
                                        the card form on screen. */}
                                    {cardReaderEnabled || cardPaymentEnabled ? (
                                        <button
                                            type="button"
                                            className="kiosk-renewal-pay"
                                            onClick={cardReaderEnabled ? startCardReaderPayment : startCardPayment}
                                            disabled={busy || cardReader.busy || settlementStuck || renewalOutstanding}
                                            data-kiosk-pay-with={cardReaderEnabled ? 'card-reader' : 'screen'}
                                        >
                                            <CreditCard aria-hidden="true" />
                                            Pay now
                                        </button>
                                    ) : null}
                                    {payAtReceptionEnabled ? (
                                        <button type="button" className="kiosk-renewal-secondary" onClick={payAtReception} disabled={busy || settlementStuck}>
                                            Pay at reception
                                        </button>
                                    ) : null}
                                    {seeReceptionToPay ? (
                                        <p className="kiosk-renewal-auto-hint" data-kiosk-see-reception="true">Or see reception to pay.</p>
                                    ) : null}
                                </>
                            )}
                        </div>
                    </div>
                    {showRenewalAside ? (
                        <div className="kiosk-renewal-aside">
                            {paymentFailed ? (
                                <div className="kiosk-renewal-plan" data-kiosk-amount-due="true">
                                    <p className="kiosk-renewal-plan-label">Amount due</p>
                                    <p className="kiosk-renewal-plan-value">{selectedPlanPrice || selectedPlanSummary}</p>
                                </div>
                            ) : null}
                            {showPlanPicker ? (
                                <>
                                    {selectedPlan ? (
                                        <div className="kiosk-renewal-plan">
                                            <p className="kiosk-renewal-plan-label">Selected plan</p>
                                            <p className="kiosk-renewal-plan-value">{selectedPlanSummary}</p>
                                        </div>
                                    ) : null}
                                    <button
                                        type="button"
                                        onClick={() => setShowPlans((current) => !current)}
                                        className="kiosk-renewal-toggle"
                                        aria-expanded={showPlans}
                                    >
                                        <CalendarDays aria-hidden="true" />
                                        {showPlans ? 'Hide plans' : 'Show plans'}
                                    </button>
                                </>
                            ) : null}
                        </div>
                    ) : null}
                </div>
                {showPlans ? (
                    <div className="kiosk-renewal-plans">
                        <div className="kiosk-renewal-plans-head">
                            <div>
                                <p className="kiosk-renewal-plans-title">Membership plans</p>
                                <p className="kiosk-renewal-plans-sub">Choose the plan to renew today.</p>
                            </div>
                            {selectedPlan ? (
                                <span className="kiosk-renewal-chip">Selected: {selectedPlan.name}</span>
                            ) : null}
                        </div>
                        {askForAudience ? (
                            <div className="kiosk-renewal-audience">
                                <p className="kiosk-renewal-audience-title">Which plans should we show you?</p>
                                <div className="kiosk-renewal-audience-options">
                                    {[{ value: 'women', label: 'Women only' }, { value: 'men', label: 'Men only' }].map((option) => (
                                        <button
                                            key={option.value}
                                            type="button"
                                            aria-pressed={audienceChoice === option.value}
                                            onClick={() => setAudienceChoice(option.value)}
                                            className="kiosk-renewal-audience-option"
                                        >
                                            {option.label}
                                        </button>
                                    ))}
                                    <button
                                        type="button"
                                        aria-pressed={audienceChoice === 'all'}
                                        onClick={() => setAudienceChoice('all')}
                                        className="kiosk-renewal-audience-option is-quiet"
                                    >
                                        Anyone
                                    </button>
                                </div>
                            </div>
                        ) : null}
                        <div className="kiosk-renewal-plan-grid">
                            {plans.map((plan: AnyRecord) => {
                                const selected = String(plan.id) === String(planId);
                                const highlights = Array.isArray(plan.feature_highlights) ? plan.feature_highlights : [];
                                /* Tells the two halves of a split price list apart. */
                                const audienceLabel = planAudience(plan) === 'anyone'
                                    ? ''
                                    : String(plan.audience_label || (planAudience(plan) === 'women' ? 'Women only' : 'Men only'));

                                return (
                                    <button
                                        key={plan.id}
                                        type="button"
                                        aria-pressed={selected}
                                        onClick={() => {
                                            setPlanId(String(plan.id));
                                            if (renewalPlanSelectionKey) {
                                                window.sessionStorage.setItem(renewalPlanSelectionKey, String(plan.id));
                                            }
                                        }}
                                        className={`kiosk-renewal-option${selected ? ' is-selected' : ''}`}
                                    >
                                        <span className="kiosk-renewal-option-top">
                                            <span>
                                                <span className="kiosk-renewal-option-name">{plan.name}</span>
                                                {plan.is_current ? <span className="kiosk-renewal-option-tag is-current">Current plan</span> : null}
                                                {audienceLabel ? <span className="kiosk-renewal-option-tag">{audienceLabel}</span> : null}
                                            </span>
                                            <span className="kiosk-renewal-option-check" aria-hidden="true">
                                                <Check />
                                            </span>
                                        </span>
                                        <span className="kiosk-renewal-option-price">
                                            {formatCurrency(plan.price, plan.currency || 'GBP')}
                                        </span>
                                        <span className="kiosk-renewal-option-term">
                                            {plan.billing_description || plan.duration_label || 'Membership renewal'}
                                        </span>
                                        {plan.description ? (
                                            <span className="kiosk-renewal-option-desc">{String(plan.description)}</span>
                                        ) : null}
                                        {highlights.length > 0 ? (
                                            <span className="kiosk-renewal-option-highlights">
                                                {highlights.slice(0, 3).map((highlight: unknown) => (
                                                    <span key={String(highlight)}>{String(highlight)}</span>
                                                ))}
                                            </span>
                                        ) : null}
                                    </button>
                                );
                            })}
                        </div>
                    </div>
                ) : null}
                {status ? (
                    <div className={`kiosk-renewal-status ${status.tone === 'success' ? 'is-success' : status.tone === 'error' ? 'is-error' : 'is-info'}`}>
                        {status.message}
                    </div>
                ) : null}
            </div>
            {/* Kept outside the card so the card can never become the box
                this fixed prompt positions itself against. */}
            {cardReader.payment && !cardReader.payment.succeeded ? (
                <CardReaderPrompt
                    payment={cardReader.payment}
                    busy={cardReader.busy || busy}
                    onCancel={cardReader.cancel}
                    onRetry={() => {
                        cardReader.clear();
                        void startCardReaderPayment();
                    }}
                    onDismiss={cardReader.clear}
                />
            ) : null}
        </>
    );
};

/**
 * Shown when the front desk has put a hold on this member from the monitoring
 * station: they are stopped here, at the sign-in and the sign-out kiosk alike,
 * until a member of staff clears it.
 */
/* How long the sign-out receipt stays up before the terminal resets itself. */
const CHECK_OUT_CONFIRM_SECONDS = 12;

/* Same order and icons the sign-in tiles use, so a member meets one visual
   vocabulary for "how do I identify myself" across every terminal. */
const ACCESS_METHOD_CHIPS = staticKioskMethodOrder.map((id) => ({
    id: id as string,
    label: staticKioskMethodMeta[id].label,
    Icon: staticKioskMethodMeta[id].Icon,
}));

/**
 * Spots left on a class, or null when the gym runs it uncapped. `capacity` of 0
 * means "no limit" rather than "nobody may book", so it must not render as Full.
 */
const classSpotsRemaining = (schedule: AnyRecord): number | null => {
    const capacity = Number(schedule?.capacity ?? 0);
    if (!Number.isFinite(capacity) || capacity <= 0) {
        return null;
    }

    const booked = Number(schedule?.booked_count ?? 0);

    return Math.max(0, capacity - (Number.isFinite(booked) ? booked : 0));
};

const formatClassWhen = (schedule: AnyRecord, locale: string): string => {
    const startsAt = schedule?.starts_at;
    if (typeof startsAt !== 'string' || startsAt === '') {
        return 'Time to be confirmed';
    }

    const start = new Date(startsAt);
    if (Number.isNaN(start.getTime())) {
        return 'Time to be confirmed';
    }

    const when = new Intl.DateTimeFormat(locale, {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    }).format(start);

    const endsAt = schedule?.ends_at;
    if (typeof endsAt === 'string' && endsAt !== '') {
        const end = new Date(endsAt);
        if (!Number.isNaN(end.getTime())) {
            const until = new Intl.DateTimeFormat(locale, { hour: '2-digit', minute: '2-digit' }).format(end);

            return `${when} – ${until}`;
        }
    }

    return when;
};

/**
 * What everyone sees after signing out — the goodbye mockup: a green tick,
 * who left, the sign-out time and how long they were in. Every method (PIN,
 * QR, fingerprint, RFID, visitor) lands here; a visitor's second stat reads
 * "Visit duration" because a guest has no training session. When the gym asks
 * for feedback the same screen offers it — the only route to the feedback
 * terminal, so without this the screen is orphaned.
 */
const CheckOutConfirmation = ({
    payload,
    result,
    onDone,
}: {
    payload: KioskPayload;
    result: AnyRecord;
    onDone: () => void;
}) => {
    const locale = payload.locale || 'en-GB';
    const clock = useKioskClock(locale);
    const gymName = String(payload.gym?.name || 'Your Gym').trim() || 'Your Gym';
    const member = (result.member && typeof result.member === 'object' ? result.member : {}) as AnyRecord;
    const checkIn = (result.check_in && typeof result.check_in === 'object' ? result.check_in : {}) as AnyRecord;
    const isVisitor = result.guest === true;
    const name = String(member.name || member.first_name || (isVisitor ? 'Visitor' : 'Member')).trim();
    const checkedOutAt = result.checked_out_at || checkIn.checked_out_at;
    const timeLabel = checkedOutAt ? formatKioskMeridiemTime(checkedOutAt, locale) : '--';
    const rawDuration = Number(checkIn.duration_minutes ?? result.duration_minutes);
    const duration = Number.isFinite(rawDuration) && rawDuration >= 0 ? formatKioskDuration(rawDuration) : '--';
    const feedbackUrl = payload.settings?.show_feedback_prompt === false
        ? ''
        : String(payload.routes?.feedback || '');
    const homeUrl = String(payload.routes?.home || payload.routes?.checkOut || '');
    const [helpOpen, setHelpOpen] = useState(false);

    // The terminal must return itself to a neutral screen for the next member.
    const [secondsLeft, setSecondsLeft] = useState(CHECK_OUT_CONFIRM_SECONDS);
    useEffect(() => {
        const timer = window.setInterval(() => setSecondsLeft((current) => current - 1), 1000);

        return () => window.clearInterval(timer);
    }, []);
    useEffect(() => {
        if (secondsLeft > 0) {
            return;
        }
        onDone();
    }, [onDone, secondsLeft]);

    return (
        <>
        <KioskHelpOverlay open={helpOpen} onClose={() => setHelpOpen(false)} />
        <div className="kiosk-signin-shell kiosk-shell" data-kiosk-checkout-done={isVisitor ? 'visitor' : 'member'}>
            <div className="kiosk-content">
                <header className="kiosk-header">
                    <div className="kiosk-header-brand">
                        <img
                            src={String(payload.gym?.logoUrl || '/images/logo-black.png')}
                            alt={gymName}
                            onError={(event) => { event.currentTarget.src = '/images/logo-black.png'; }}
                        />
                        <div className="kiosk-header-brand-meta">
                            <div className="kiosk-header-brand-name">{gymName}</div>
                            <div className="kiosk-header-brand-sub">{clock.date}</div>
                        </div>
                    </div>
                    <div className="kiosk-header-actions">
                        <div className="kiosk-time">{clock.timeValue}{clock.meridiem ? ` ${clock.meridiem}` : ''}</div>
                    </div>
                </header>

                <main className="kiosk-body">
                    <div className="kiosk-signout-done-badge"><Check /></div>
                    <h1 className="kiosk-title kiosk-signout-done-title">
                        Goodbye, <span className="kiosk-signout-done-name">{name}.</span>
                    </h1>
                    <p className="kiosk-subtitle kiosk-signout-done-subtitle">You are signed out. Have a great rest of your day!</p>

                    <div className="kiosk-signout-done-card">
                        <span className="kiosk-signout-done-card-icon"><LogOut /></span>
                        <div className="kiosk-signout-done-stat">
                            <span className="kiosk-signout-done-stat-label">Signed out</span>
                            <span className="kiosk-signout-done-stat-value">{timeLabel}</span>
                        </div>
                        <span className="kiosk-signout-done-card-divider" aria-hidden="true" />
                        <div className="kiosk-signout-done-stat">
                            <span className="kiosk-signout-done-stat-label">{isVisitor ? 'Visit duration' : 'Session duration'}</span>
                            <span className="kiosk-signout-done-stat-value">{duration}</span>
                        </div>
                    </div>

                    <div className="kiosk-signout-done-actions">
                        {feedbackUrl !== '' ? (
                            <button type="button" className="kiosk-signout-done-feedback" onClick={() => kioskGo(feedbackUrl)}>
                                <MessageSquareMore />
                                Leave feedback
                            </button>
                        ) : null}
                        <button type="button" className="kiosk-signout-done-close" onClick={onDone}>
                            <CircleCheck />
                            Done
                        </button>
                    </div>
                </main>

                <footer className="kiosk-signout-done-footer">
                    {homeUrl !== '' ? (
                        <button type="button" className="kiosk-signout-done-nav" onClick={() => kioskGo(homeUrl)}>
                            <Home />
                            <span>
                                <span className="kiosk-signout-done-nav-title">Home</span>
                                <span className="kiosk-signout-done-nav-text">Return to home screen</span>
                            </span>
                        </button>
                    ) : <span />}
                    <div className="kiosk-signout-done-return">
                        <ShieldCheck />
                        Returning to the sign-out screen in {Math.max(0, secondsLeft)}s
                    </div>
                    <button type="button" className="kiosk-signout-done-nav" onClick={() => setHelpOpen(true)}>
                        <Headphones />
                        <span>
                            <span className="kiosk-signout-done-nav-title">Staff Assistance</span>
                            <span className="kiosk-signout-done-nav-text">Get help from staff</span>
                        </span>
                        <ChevronRight className="kiosk-signout-done-nav-arrow" />
                    </button>
                </footer>
                <KioskPoweredBy />
            </div>
        </div>
        </>
    );
};

/**
 * Full-screen answer to a fingerprint nobody matched, shown at the sign-in and
 * the sign-out door alike. The screen returns itself home a beat later.
 */
const FingerprintUnrecognizedNotice = ({ mode }: { mode: 'check-in' | 'check-out' | 'classes' }) => (
    <OverlayPortal>
        <div className="fixed inset-0 z-[90] flex flex-col items-center justify-center bg-slate-950/95 px-6 text-center text-white backdrop-blur-2xl">
            <div className="mx-auto grid h-24 w-24 place-items-center rounded-full border border-red-400/40 bg-red-500/15 shadow-[0_0_48px_rgba(239,68,68,0.3)]">
                <Fingerprint className="h-12 w-12 text-red-300" />
            </div>
            <p className="mt-6 text-xs font-black uppercase tracking-[0.22em] text-red-400/80">Not recognised</p>
            <h2 className="mt-2 text-3xl font-black tracking-tight">Fingerprint not recognised</h2>
            <p className="mx-auto mt-3 max-w-sm text-base font-medium text-slate-300/80">
                {mode === 'check-out'
                    ? 'Please try again, or see staff to sign out.'
                    : 'Please register as a new member to use fingerprint sign in.'}
            </p>
            <p className="mt-8 text-sm text-slate-400">Returning to home screen…</p>
        </div>
    </OverlayPortal>
);

const DeskHoldNotice = ({ payload, mode }: { payload: AnyRecord; mode: 'check-in' | 'check-out' | 'classes' }) => (
    <OverlayPortal>
        <div data-kiosk-desk-hold="true" className="fixed inset-0 z-[92] flex flex-col items-center justify-center bg-slate-950/95 px-6 text-center text-white backdrop-blur-2xl">
            <div className="mx-auto grid h-24 w-24 place-items-center rounded-full border border-amber-300/40 bg-amber-400/15 shadow-[0_0_48px_rgba(251,191,36,0.28)]">
                <Headphones className="h-12 w-12 text-amber-200" />
            </div>
            <p className="mt-6 text-xs font-black uppercase tracking-[0.22em] text-amber-300/80">Held at the desk</p>
            <h2 className="mt-2 text-3xl font-black tracking-tight">Please see the front desk</h2>
            <p className="mx-auto mt-3 max-w-md text-base font-medium text-slate-300/80">
                {extractMessage(payload, mode === 'check-out'
                    ? 'Please see the front desk before you sign out.'
                    : 'Please see the front desk before you sign in.')}
            </p>
            <p className="mt-8 text-sm text-slate-400">Returning to home screen…</p>
        </div>
    </OverlayPortal>
);

/* How long a renewal result stays over the sign-in screen. A problem stays
   longer: "your card was charged, see staff" is the one that has to be read. */
const RENEWAL_RESULT_MS = 8000;
const RENEWAL_RESULT_PROBLEM_MS = 30000;

/**
 * What happened to a renewal, shown over the sign-in screen.
 *
 * The result used to go into the screen's status, which is only drawn inside
 * the PIN, QR, fingerprint and card overlays. None of them is open when a
 * renewal ends, so a member who had just paid was shown nothing at all,
 * including the warning that their card was charged and the membership was
 * not renewed. They signed in again, were asked to renew again, and paid twice.
 */
const RenewalResultNotice = ({ result, onClose }: { result: { tone: string; message: string }; onClose: () => void }) => {
    const problem = result.tone === 'error';
    const close = useLatestCallback(onClose);

    useEffect(() => {
        const timer = window.setTimeout(close, problem ? RENEWAL_RESULT_PROBLEM_MS : RENEWAL_RESULT_MS);
        return () => window.clearTimeout(timer);
    }, [close, problem, result.message]);

    return (
        <OverlayPortal>
            <div
                data-kiosk-renewal-result={problem ? 'problem' : 'done'}
                role="alertdialog"
                aria-modal="true"
                aria-labelledby="kiosk-renewal-result-message"
                className="fixed inset-0 z-[90] flex flex-col items-center justify-center bg-slate-950/95 px-6 text-center text-white backdrop-blur-2xl"
            >
                {problem ? (
                    <div className="mx-auto grid h-24 w-24 place-items-center rounded-full border border-red-400/40 bg-red-500/15 shadow-[0_0_48px_rgba(239,68,68,0.3)]">
                        <CreditCard className="h-12 w-12 text-red-300" />
                    </div>
                ) : (
                    <div className="mx-auto grid h-24 w-24 place-items-center rounded-full border border-emerald-300/30 bg-emerald-400/12">
                        <BadgeCheck className="h-12 w-12 text-emerald-300" />
                    </div>
                )}
                <h2 id="kiosk-renewal-result-message" className="mx-auto mt-6 max-w-2xl text-3xl font-black tracking-tight">
                    {result.message}
                </h2>
                <button type="button" className="kiosk-cta mt-8 w-48" onClick={close}>OK</button>
            </div>
        </OverlayPortal>
    );
};

/**
 * Stripe sends the member back to the sign-in screen with the outcome in the
 * query string. Nothing read it, so a completed checkout landed on a blank
 * kiosk with the money taken and the membership still expired — and there is no
 * webhook fallback, the Stripe webhook controller handles no
 * checkout.session.completed. The params are stripped from the URL once read so
 * a reload cannot replay them.
 */
const useCheckInRenewalReturn = (
    payload: KioskPayload,
    onResolved: (status: { tone: string; message: string }) => void,
) => {
    const handled = useRef(false);

    useEffect(() => {
        if (handled.current) {
            return;
        }

        const params = new URLSearchParams(window.location.search);
        if (params.get('renewal_flow') !== '1') {
            return;
        }
        handled.current = true;

        const status = String(params.get('renewal_status') || '');
        const membershipId = Number(params.get('renewal_membership_id') || 0);
        const planId = Number(params.get('renewal_membership_plan_id') || 0);
        const provider = String(params.get('renewal_provider') || 'stripe');
        const paymentToken = String(params.get('renewal_payment_token') || '');

        const clean = new URL(window.location.href);
        for (const key of [
            'renewal_flow', 'renewal_status', 'renewal_provider',
            'renewal_payment_token', 'renewal_membership_id', 'renewal_membership_plan_id',
        ]) {
            clean.searchParams.delete(key);
        }
        window.history.replaceState({}, '', clean.toString());

        if (status === 'cancelled') {
            onResolved({ tone: 'error', message: 'Payment cancelled. Your membership has not been renewed.' });

            return;
        }

        if (status !== 'success' || membershipId <= 0 || paymentToken === '') {
            return;
        }

        void (async () => {
            try {
                const data = await requestJson(payload, '/check-in/renewal/complete', {
                    membership_id: membershipId,
                    membership_plan_id: planId > 0 ? planId : undefined,
                    provider,
                    payment_token: paymentToken,
                });
                onResolved({ tone: 'success', message: extractMessage(data, 'Membership renewed. You can sign in now.') });
            } catch (error) {
                // The money is already taken at this point, so the member must be
                // told to see staff rather than be left guessing.
                onResolved({
                    tone: 'error',
                    message: error instanceof Error
                        ? `${error.message} Please see a staff member — your payment went through.`
                        : 'Your payment went through but the renewal did not complete. Please see a staff member.',
                });
            }
        })();
    }, [onResolved, payload]);
};

/* The five sign-out methods, in the mockup's order. Visitor is not an access
   method and carries no gate at all: it is the only way somebody the building
   already let in can record that they left. */
const signOutMethodTiles = [
    { id: 'pin', label: 'PIN', description: 'Enter your PIN to sign out.', Icon: Grip },
    { id: 'qr_code', label: 'QR Code', description: 'Scan the QR code to sign out.', Icon: QrCode },
    { id: 'visitor', label: 'Visitor', description: 'Sign out as a registered visitor.', Icon: IdCard },
    { id: 'fingerprint', label: 'Fingerprint', description: 'Use your fingerprint to sign out.', Icon: Fingerprint },
    { id: 'rfid', label: 'RFID Card', description: 'Tap your RFID card to sign out.', Icon: Nfc },
] as const;

/**
 * The sign-out terminal's home screen: one card per way of identifying
 * yourself on the way out, matching the sign-in landing's tile pattern so a
 * member meets the same vocabulary at both doors. Cards only appear for
 * methods the gym has switched on.
 */
const StaticSignOutScreen = ({
    payload,
    methods,
    pin,
    setPin,
    qr,
    setQr,
    card,
    setCard,
    status,
    busy,
    submit,
    activeMethodOverlay,
    fingerprintCapturePhase,
    openMethodOverlay,
    closeMethodOverlay,
    onVisitorSignedOut,
}: {
    payload: KioskPayload;
    methods: Record<string, boolean>;
    pin: string;
    setPin: (pin: string) => void;
    qr: string;
    setQr: (qr: string) => void;
    card: string;
    setCard: (card: string) => void;
    status: { tone: string; message: string } | null;
    busy: boolean;
    submit: (selectedMethod?: string, overrides?: AccessSubmitOverrides) => Promise<void>;
    activeMethodOverlay: AccessMethodOverlay;
    fingerprintCapturePhase: FingerprintCapturePhase;
    openMethodOverlay: (method: Exclude<AccessMethodOverlay, null>) => void;
    closeMethodOverlay: () => void;
    onVisitorSignedOut: (result: AnyRecord) => void;
}) => {
    const locale = payload.locale || 'en-GB';
    const clock = useKioskClock(locale);
    const gymName = String(payload.gym?.name || 'Your Gym').trim() || 'Your Gym';
    const gymSubtitle = String(payload.gym?.location || payload.gym?.city || 'Member access').trim();
    // The Visitor tile used to follow data.allowGuest, which merges the
    // check-out terminal's own settings snapshot over the gym's. That snapshot
    // carries allow_guest_checkin even though the check-out terminal's settings
    // card never renders the switch, so saving that card once wrote a false
    // nobody could see and nobody could clear — and every visitor who signed in
    // at reception then reached a sign-out screen with no Visitor tile on it.
    // It follows one thing now: the gym's own Site visitors switch on the
    // Terminals page, which the owner can see and no terminal can override.
    // An empty list already says in its own words that nobody is signed in.
    const siteVisitorsOn = payload.data?.allowSiteVisitors !== false;
    const tiles = signOutMethodTiles.filter((tile) => (tile.id === 'visitor' ? siteVisitorsOn : Boolean(methods[tile.id])));
    const [helpOpen, setHelpOpen] = useState(false);

    return (
        <>
        <KioskHelpOverlay open={helpOpen} onClose={() => setHelpOpen(false)} />
        <div className="kiosk-signin-shell kiosk-shell">
            <div className="kiosk-content">
                <header className="kiosk-header">
                    <div className="kiosk-header-brand">
                        <img
                            src={String(payload.gym?.logoUrl || '/images/logo-black.png')}
                            alt={gymName}
                            onError={(event) => { event.currentTarget.src = '/images/logo-black.png'; }}
                        />
                        <div className="kiosk-header-brand-meta">
                            <div className="kiosk-header-brand-name">{gymName}</div>
                            <div className="kiosk-header-brand-sub">{gymSubtitle}</div>
                        </div>
                    </div>
                    <div className="kiosk-header-actions">
                        <div className="kiosk-clock-block">
                            <div className="kiosk-time">{clock.timeValue}{clock.meridiem ? ` ${clock.meridiem}` : ''}</div>
                            <div className="kiosk-date">{clock.date}</div>
                        </div>
                    </div>
                </header>

                <main className="kiosk-body">
                    <h1 className="kiosk-title">Sign Out</h1>
                    <p className="kiosk-subtitle">Choose a method to sign out from the facility.</p>

                    {tiles.length > 0 ? (
                        <div className="kiosk-signout-grid">
                            {tiles.map((tile) => {
                                const Icon = tile.Icon;

                                return (
                                    <button
                                        key={tile.id}
                                        type="button"
                                        data-kiosk-signout-tile={tile.id}
                                        className="kiosk-signout-tile"
                                        onClick={() => openMethodOverlay(tile.id)}
                                    >
                                        <span className="kiosk-signout-tile-icon"><Icon /></span>
                                        <span className="kiosk-signout-tile-label">{tile.label}</span>
                                        <span className="kiosk-signout-tile-desc">{tile.description}</span>
                                        <span className="kiosk-signout-tile-arrow" aria-hidden="true"><ChevronRight /></span>
                                    </button>
                                );
                            })}
                        </div>
                    ) : (
                        <div className="mt-12 rounded-3xl border border-amber-200 bg-amber-50 px-8 py-6 text-center text-lg font-bold text-amber-900">
                            Sign-out methods are currently unavailable. Please see staff for assistance.
                        </div>
                    )}
                </main>

                <footer className="kiosk-signout-bar">
                    <div className="kiosk-signout-bar-item">
                        <span className="kiosk-signout-bar-icon"><ShieldCheck /></span>
                        <span>
                            <span className="kiosk-signout-bar-title">Before you leave</span>
                            <span className="kiosk-signout-bar-text">Please ensure you have signed out. Thank you!</span>
                        </span>
                    </div>
                    <button type="button" className="kiosk-signout-bar-item" onClick={() => setHelpOpen(true)}>
                        <span className="kiosk-signout-bar-icon"><Headphones /></span>
                        <span>
                            <span className="kiosk-signout-bar-title">Need help?</span>
                            <span className="kiosk-signout-bar-text">Contact reception or staff for assistance.</span>
                        </span>
                    </button>
                </footer>
                <KioskPoweredBy />
            </div>
        </div>

        {activeMethodOverlay === 'pin' ? (
            <PinEntryOverlay
                open
                value={pin}
                onChange={setPin}
                onClose={closeMethodOverlay}
                onIdleTimeout={() => {
                    closeMethodOverlay();
                    redirectToKioskHome(payload);
                }}
                onSubmit={(nextPin) => submit('pin', { pin: nextPin })}
                busy={busy}
                status={status}
                eyebrow="Secure sign out"
            />
        ) : null}
        <QrEntryOverlay
            open={activeMethodOverlay === 'qr_code'}
            value={qr}
            onChange={setQr}
            onDetected={(code) => {
                setQr(code);
                void submit('qr_code', { qrCode: code, qrEntryMode: 'scanner' });
            }}
            onClose={closeMethodOverlay}
            onIdleTimeout={() => {
                closeMethodOverlay();
                redirectToKioskHome(payload);
            }}
            onSubmit={() => submit('qr_code')}
            cameraRotation={cameraRotationFor(payload)}
            busy={busy}
            status={status}
        />
        {activeMethodOverlay === 'fingerprint' ? (
            <FingerprintEntryOverlay
                open
                onClose={closeMethodOverlay}
                onSubmit={() => submit('fingerprint')}
                busy={busy}
                status={status}
                capturePhase={fingerprintCapturePhase}
                eyebrow="Biometric sign out"
            />
        ) : null}
        {activeMethodOverlay === 'rfid' ? (
            <RfidEntryOverlay
                open
                value={card}
                onChange={setCard}
                onClose={closeMethodOverlay}
                onIdleTimeout={() => {
                    closeMethodOverlay();
                    redirectToKioskHome(payload);
                }}
                onSubmit={() => submit('rfid')}
                busy={busy}
                status={status}
            />
        ) : null}
        {activeMethodOverlay === 'visitor' ? (
            <VisitorSignOutOverlay
                open
                payload={payload}
                onClose={closeMethodOverlay}
                onIdleTimeout={() => {
                    closeMethodOverlay();
                    redirectToKioskHome(payload);
                }}
                onSignedOut={onVisitorSignedOut}
            />
        ) : null}
        </>
    );
};

const AccessScreen = ({ payload, mode }: { payload: KioskPayload; mode: 'check-in' | 'check-out' | 'classes' }) => {
    const methods = payload.methods || DEFAULT_METHODS;
    const firstMethod = preferredInitialAccessMethod(mode, methods);
    const [method, setMethod] = useState(firstMethod);
    const [pin, setPin] = useState('');
    const [qr, setQr] = useState('');
    const [card, setCard] = useState('');
    const [selectedClassId, setSelectedClassId] = useState('');
    const [status, setStatus] = useState<{ tone: string; message: string } | null>(null);
    const [busy, setBusy] = useState(false);
    const [renewal, setRenewal] = useState<AnyRecord | null>(null);
    const [photoContext, setPhotoContext] = useState<AnyRecord | null>(null);
    const [successResult, setSuccessResult] = useState<AnyRecord | null>(null);
    const [activeMethodOverlay, setActiveMethodOverlay] = useState<AccessMethodOverlay>(() => initialAccessMethodOverlay(mode, methods) as AccessMethodOverlay);
    const [fingerprintCapturePhase, setFingerprintCapturePhase] = useState<FingerprintCapturePhase>('idle');
    const [fingerprintUnrecognized, setFingerprintUnrecognized] = useState(false);
    // The front desk has asked to see this member (monitoring station → Hold at
    // desk). They stay stopped here until staff clear it.
    const [deskHold, setDeskHold] = useState<AnyRecord | null>(null);
    const [checkOutResult, setCheckOutResult] = useState<AnyRecord | null>(null);
    // A member signed in without a fingerprint: the welcome waits behind the
    // three scans (or "Not now").
    const [fingerprintEnrolment, setFingerprintEnrolment] = useState<{ token: string; result: AnyRecord } | null>(null);

    const showCheckInSuccess = (result: AnyRecord) => {
        const enrolmentToken = fingerprintEnrolmentTokenFrom(result);
        if (enrolmentToken !== '') {
            setFingerprintEnrolment({ token: enrolmentToken, result });
            return;
        }
        setSuccessResult(result);
    };

    // Kept apart from `status`, which only the method overlays draw and which
    // opening one clears. See RenewalResultNotice.
    const [renewalResult, setRenewalResult] = useState<{ tone: string; message: string } | null>(null);
    const onRenewalReturn = useCallback((next: { tone: string; message: string }) => {
        setRenewalResult(next);
    }, []);
    useCheckInRenewalReturn(payload, onRenewalReturn);

    useEffect(() => {
        if (!deskHold) return;
        const homeUrl = String(payload.routes?.home || payload.routes?.checkIn || '').trim();
        if (!homeUrl) return;
        const timer = window.setTimeout(() => { kioskGo(homeUrl); }, 8000);
        return () => window.clearTimeout(timer);
    }, [deskHold]);

    useEffect(() => {
        if (!fingerprintUnrecognized) return;
        const homeUrl = String(payload.routes?.home || payload.routes?.checkIn || '').trim();
        if (!homeUrl) return;
        const timer = window.setTimeout(() => { kioskGo(homeUrl); }, 4000);
        return () => window.clearTimeout(timer);
    }, [fingerprintUnrecognized]);

    useEffect(() => {
        if (activeMethodOverlay !== 'fingerprint') {
            setFingerprintCapturePhase('idle');
        }
    }, [activeMethodOverlay]);

    const [occupancy, setOccupancy] = useState({
        busy: Number(payload.data?.occupancy?.busy ?? payload.data?.occupancy?.active ?? 0),
        checked_in: Number(payload.data?.occupancy?.checked_in ?? payload.data?.occupancy?.checkedIn ?? 0),
        max_capacity: Number(payload.data?.occupancy?.max_capacity ?? 100),
    });

    /*
     * "N checked in" was written once at page load and then frozen. A sign-in
     * terminal sits on the same page all day, so by mid-morning it was showing
     * a number from hours earlier — and the classic kiosk polled /occupancy for
     * exactly this reason. Only on the sign-in screen, which is the only one
     * that displays it.
     */
    useEffect(() => {
        if (mode !== 'check-in') {
            return;
        }

        let cancelled = false;
        const refresh = async () => {
            try {
                const data = await requestJson(payload, '/occupancy', undefined, { method: 'GET' });
                if (cancelled) {
                    return;
                }
                setOccupancy((current) => ({
                    busy: Number(data?.busy ?? data?.active ?? current.busy),
                    checked_in: Number(data?.checked_in ?? data?.checkedIn ?? current.checked_in),
                    max_capacity: Number(data?.max_capacity ?? current.max_capacity),
                }));
            } catch {
                // A stale count is better than a screen that reports an error.
            }
        };

        const timer = window.setInterval(refresh, OCCUPANCY_REFRESH_MS);

        return () => {
            cancelled = true;
            window.clearInterval(timer);
        };
    }, [mode, payload]);

    // True once a check-in response has written counts on this mount. The
    // revalidation's counts were read at navigation time — older by
    // construction — so once an event has spoken, the payload stays quiet.
    const occupancyEventRef = useRef(false);

    // A switch back to this screen paints the cached payload first and lets a
    // quiet revalidation follow; the live counts have to follow it too, or the
    // footer would keep the stale numbers the fast paint arrived with.
    useEffect(() => {
        if (occupancyEventRef.current) {
            return;
        }
        setOccupancy({
            busy: Number(payload.data?.occupancy?.busy ?? payload.data?.occupancy?.active ?? 0),
            checked_in: Number(payload.data?.occupancy?.checked_in ?? payload.data?.occupancy?.checkedIn ?? 0),
            max_capacity: Number(payload.data?.occupancy?.max_capacity ?? 100),
        });
    }, [payload]);
    const submitInFlightRef = useRef(false);
    const schedules = Array.isArray(payload.data?.schedules) ? payload.data?.schedules : [];
    const submitAbortRef = useRef<AbortController | null>(null);

    const endpoint = (selectedMethod: string): string => {
        if (mode === 'classes') {
            const suffix = selectedMethod === 'qr_code' ? 'qr' : selectedMethod;
            return `/classes/book/${suffix}`;
        }
        const base = mode === 'check-out' ? '/check-out' : '/check-in';
        const suffix = selectedMethod === 'qr_code' ? 'qr' : selectedMethod;
        return `${base}/${suffix}`;
    };

    const bodyForMethod = async (
        selectedMethod: string,
        overrides: AccessSubmitOverrides = {},
        signal?: AbortSignal,
        fingerprintStartMessage = 'Please wait while the fingerprint reader starts.',
    ): Promise<AnyRecord> => {
        const body: AnyRecord = {};
        if (mode === 'classes') {
            if (!selectedClassId) {
                throw new Error('Choose a class first.');
            }
            body.class_schedule_id = selectedClassId;
        }
        if (selectedMethod === 'pin') {
            const pinValue = String(overrides.pin ?? pin);
            if (pinValue.length !== PIN_LENGTH) {
                throw new Error(`Enter the ${PIN_LENGTH} digit PIN.`);
            }
            body.pin = pinValue;
        } else if (selectedMethod === 'qr_code') {
            const qrCode = String(overrides.qrCode ?? qr).trim();
            if (qrCode === '') {
                throw new Error('Scan or enter the QR code.');
            }
            body.qr_code = qrCode;
            body.qr_entry_mode = overrides.qrEntryMode ?? 'manual';
        } else if (selectedMethod === 'rfid') {
            const cardId = String(overrides.cardId ?? card).trim();
            if (cardId === '') {
                throw new Error('Tap your card on the reader, or enter the card number.');
            }
            body.card_id = cardId;
        } else {
            let fingerprintCaptured = false;
            let fingerprintCaptureSettled = false;
            let fingerprintReadyNotified = false;
            const notifyFingerprintReady = () => {
                if (fingerprintReadyNotified || fingerprintCaptured || fingerprintCaptureSettled || signal?.aborted) {
                    return;
                }

                fingerprintReadyNotified = true;
                (window as any).KioskSounds?.playFingerprintReady?.();
                setFingerprintCapturePhase('ready');
                setStatus({ tone: 'info', message: 'Place your registered finger on the scanner.' });
            };
            setFingerprintCapturePhase('initializing');
            setStatus({ tone: 'info', message: fingerprintStartMessage });
            const fingerprintCapture = captureFingerprint(payload, () => {
                fingerprintCaptured = true;
                (window as any).KioskSounds?.playFingerprintCaptured?.();
                setFingerprintCapturePhase('captured');
                setStatus({ tone: 'success', message: 'Fingerprint captured. You can release your finger.' });
            }, signal, notifyFingerprintReady).finally(() => {
                fingerprintCaptureSettled = true;
            });
            void fingerprintCapture.catch(() => undefined);
            const fingerprintReadyDelay = wait(FINGERPRINT_READER_INITIALIZE_DELAY_MS, signal).then(() => {
                notifyFingerprintReady();
            });
            await Promise.race([fingerprintReadyDelay, fingerprintCapture.then(() => undefined)]);
            body.fingerprint_data = await fingerprintCapture;
        }
        return body;
    };

    const submit = async (selectedMethod = method, overrides: AccessSubmitOverrides = {}) => {
        if (submitInFlightRef.current) {
            return;
        }

        submitInFlightRef.current = true;
        const abortController = new AbortController();
        submitAbortRef.current = abortController;
        setBusy(true);
        const isFingerprintSubmit = selectedMethod === 'fingerprint';
        if (!isFingerprintSubmit) {
            setFingerprintCapturePhase('idle');
        }
        setStatus({ tone: 'info', message: selectedMethod === 'fingerprint' ? 'Please wait...' : 'Checking...' });
        setRenewal(null);
        setPhotoContext(null);
        setSuccessResult(null);
        setDeskHold(null);
        try {
            let fingerprintRetryCount = 0;
            let fingerprintUnreadableCount = 0;
            let fingerprintStartMessage: string | undefined;
            while (true) {
                let body: AnyRecord;
                try {
                    body = await bodyForMethod(selectedMethod, overrides, abortController.signal, fingerprintStartMessage);
                } catch (error) {
                    if (!isFingerprintSubmit || fingerprintCaptureOutcome(error) !== 'unreadable') {
                        throw error;
                    }
                    // The reader turned a finger away. The member is standing
                    // here, so tell them and start again where they are. This
                    // used to send the kiosk home with nothing on screen.
                    if (fingerprintUnreadableCount >= FINGERPRINT_UNREADABLE_MAX_RETRIES) {
                        throw new Error(FINGERPRINT_GAVE_UP_MESSAGE);
                    }
                    fingerprintUnreadableCount += 1;
                    (window as any).KioskSounds?.playError?.();
                    setFingerprintCapturePhase('unreadable');
                    setStatus(null);
                    await wait(FINGERPRINT_UNREADABLE_RETRY_DELAY_MS, abortController.signal);
                    fingerprintStartMessage = FINGERPRINT_RESTARTING_MESSAGE;
                    continue;
                }
                if (isFingerprintSubmit) {
                    setFingerprintCapturePhase('checking');
                }
                const isPinSubmit = selectedMethod === 'pin';
                const isRfidSubmit = selectedMethod === 'rfid';
                const data = await requestJson(payload, endpoint(selectedMethod), body, {
                    allowFailurePayload: true,
                    signal: abortController.signal,
                    timeoutMs: isFingerprintSubmit
                        ? FINGERPRINT_VERIFY_TIMEOUT_MS
                        : isPinSubmit
                            ? PIN_VERIFY_TIMEOUT_MS
                            : isRfidSubmit
                                ? RFID_VERIFY_TIMEOUT_MS
                                : undefined,
                    timeoutMessage: isPinSubmit
                        ? 'That took too long. Please try your PIN again.'
                        : isRfidSubmit
                            ? 'That took too long. Please tap your card again.'
                            : undefined,
                });
                if (isFingerprintSubmit && isRetryableFingerprintUnclear(data) && fingerprintRetryCount < FINGERPRINT_UNCLEAR_MAX_RETRIES) {
                    fingerprintRetryCount += 1;
                    setFingerprintCapturePhase('ready');
                    setStatus({ tone: 'info', message: 'Finger not clear, please place it flat again.' });
                    await wait(FINGERPRINT_UNCLEAR_RETRY_DELAY_MS, abortController.signal);
                    continue;
                }
                if (mode === 'check-in') {
                    // Attach the photo the gym's live activity feed shows beside
                    // this check-in — for turned-away attempts as well as members
                    // who got in.
                    queueCheckInAuditPhoto(payload, data);
                }
                if (data.success === false && data.requires_renewal && data.renewal) {
                    setActiveMethodOverlay(null);
                    (window as any).KioskSounds?.playError?.();
                    setRenewal(data.renewal);
                    setStatus({ tone: 'error', message: extractMessage(data, 'Membership renewal required.') });
                    return;
                }
                if (data.success === false && data.failure_reason === 'held_at_desk') {
                    setActiveMethodOverlay(null);
                    (window as any).KioskSounds?.playError?.();
                    setDeskHold(data);
                    setStatus(null);
                    return;
                }
                if (data.success === false && data.failure_reason === 'fingerprint_not_recognized' && selectedMethod === 'fingerprint') {
                    setActiveMethodOverlay(null);
                    (window as any).KioskSounds?.playError?.();
                    setFingerprintUnrecognized(true);
                    return;
                }
                if (data.success === false) {
                    throw apiError(extractMessage(data, 'Unable to complete kiosk action.'), data, 400);
                }
                if (data.photo_capture_required) {
                    setActiveMethodOverlay(null);
                    (window as any).KioskSounds?.playPhotoRequired?.();
                    setPhotoContext(data);
                    setStatus({ tone: 'info', message: 'Member verified. Capture their profile photo to finish.' });
                    return;
                }
                setActiveMethodOverlay(null);
                (window as any).KioskSounds?.playSuccess?.();
                if (mode === 'check-in') {
                    showCheckInSuccess(data);
                    setStatus(null);
                    occupancyEventRef.current = true;
                    if (data.occupancy && typeof data.occupancy === 'object') {
                        setOccupancy({
                            busy: Number(data.occupancy.busy ?? data.occupancy.active ?? 0),
                            checked_in: Number(data.occupancy.checked_in ?? data.occupancy.checkedIn ?? 0),
                            max_capacity: Number(data.occupancy.max_capacity ?? 100),
                        });
                    } else {
                        setOccupancy((prev) => ({ ...prev, busy: prev.busy + 1, checked_in: prev.checked_in + 1 }));
                    }
                } else if (mode === 'check-out') {
                    // Hold the result so the confirmation can show who left, when
                    // and how long they trained — the classic terminal's receipt.
                    // A PIN sign-out without a fingerprint is asked for one first.
                    const enrolmentToken = fingerprintEnrolmentTokenFrom(data);
                    if (enrolmentToken !== '') {
                        setFingerprintEnrolment({ token: enrolmentToken, result: data });
                    } else {
                        setCheckOutResult(data);
                    }
                    // Feedback is a separate page load; hand it the member so
                    // "send with my name" can actually attribute the rating.
                    // A sign-out with no member id clears the last one instead.
                    rememberCheckOutMember(
                        String(payload.token || ''),
                        (data.member && typeof data.member === 'object' ? data.member : null) as AnyRecord | null,
                    );
                    setStatus(null);
                } else {
                    setStatus({ tone: 'success', message: extractMessage(data, 'Class booking complete.') });
                }
                setPin('');
                setQr('');
                setCard('');
                return;
            }
        } catch (error) {
            if (isAbortError(error)) {
                setStatus(null);
                return;
            }

            // The reader waited its full 15 s and nobody came. Put the screen
            // back without beeping an error at an empty room. A finger the
            // reader turned away never reaches here: see the retry above.
            if (isFingerprintSubmit && fingerprintCaptureOutcome(error) === 'nobody_there') {
                setFingerprintCapturePhase('idle');
                setActiveMethodOverlay(null);
                setStatus(null);
                redirectToKioskHome(payload);
                return;
            }

            if (isFingerprintSubmit) {
                setFingerprintCapturePhase('idle');
            }
            const errorPayload = payloadFromError(error);
            if (errorPayload?.failure_reason === 'held_at_desk') {
                setActiveMethodOverlay(null);
                (window as any).KioskSounds?.playError?.();
                setDeskHold(errorPayload);
                setStatus(null);
                return;
            }
            // Any PIN attempt that did not go through — wrong digits, a dropped
            // connection — empties the pad so the member can retype straight
            // away instead of clearing it themselves. A failed card read gets
            // the same treatment: the next tap must not append to the last one.
            if (selectedMethod === 'pin') {
                setPin('');
            }
            if (selectedMethod === 'rfid') {
                setCard('');
            }
            (window as any).KioskSounds?.playError?.();
            setStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Unable to complete kiosk action.' });
        } finally {
            if (submitAbortRef.current === abortController) {
                submitAbortRef.current = null;
            }
            submitInFlightRef.current = false;
            setBusy(false);
        }
    };

    const openMethodOverlay = (selectedMethod: Exclude<AccessMethodOverlay, null>) => {
        // Drop whatever the previous method had in flight, or its request would
        // hold the in-flight lock and swallow this member's first attempt.
        submitAbortRef.current?.abort();
        submitAbortRef.current = null;
        submitInFlightRef.current = false;
        setBusy(false);

        setMethod(selectedMethod);
        setPin('');
        setQr('');
        setCard('');
        setStatus(null);
        setRenewal(null);
        setPhotoContext(null);
        setSuccessResult(null);
        setFingerprintCapturePhase('idle');
        setActiveMethodOverlay(selectedMethod);
    };

    const closeMethodOverlay = () => {
        submitAbortRef.current?.abort();
        submitAbortRef.current = null;
        submitInFlightRef.current = false;
        setBusy(false);

        setActiveMethodOverlay(null);
        setPin('');
        setQr('');
        setCard('');
        setStatus(null);
        setSuccessResult(null);
        setFingerprintCapturePhase('idle');
    };

    const clearSuccessResult = () => {
        setSuccessResult(null);
        setStatus(null);
        setMethod(firstMethod);
        setActiveMethodOverlay(postSuccessAccessMethodOverlay() as AccessMethodOverlay);
        setPin('');
        setQr('');
        setCard('');
        setRenewal(null);
        setPhotoContext(null);
        setFingerprintCapturePhase('idle');
    };

    const closePhotoPanel = () => {
        setPhotoContext(null);
        setStatus(null);
    };

    // A renewal or photo panel nobody finished. Left up, the next person could
    // act on this member's renewal, or save their own face as this member's
    // profile photo.
    const abandonMemberPanels = () => {
        setRenewal(null);
        setPhotoContext(null);
        setStatus(null);
        redirectToKioskHome(payload);
    };

    // The fingerprint overlay has no idle countdown of its own, so an error
    // nobody answers would sit there for whoever walks up next.
    const fingerprintErrorShowing = activeMethodOverlay === 'fingerprint' && !busy && status?.tone === 'error';
    useEffect(() => {
        if (!fingerprintErrorShowing) {
            return;
        }

        const timer = window.setTimeout(closeMethodOverlay, FINGERPRINT_ERROR_DISMISS_MS);
        return () => window.clearTimeout(timer);
    }, [fingerprintErrorShowing]);

    useEffect(() => {
        // The overlay stays up while it matches the method that is selected.
        // This used to be gated on check-in, which meant check-out and classes
        // closed the camera the instant it opened.
        if (method === activeMethodOverlay) {
            return;
        }

        setActiveMethodOverlay(null);
    }, [activeMethodOverlay, method, mode]);

    const locale = payload.locale || 'en-GB';
    const selectedSchedule = schedules.find((schedule: AnyRecord) => String(schedule.id) === selectedClassId) || null;

    if (mode === 'check-in') {
        return (
            <>
                <StaticSignInScreen
                    payload={payload}
                    methods={methods}
                    method={method}
                    pin={pin}
                    setPin={setPin}
                    qr={qr}
                    setQr={setQr}
                    card={card}
                    setCard={setCard}
                    status={status}
                    busy={busy}
                    submit={submit}
                    activeMethodOverlay={activeMethodOverlay}
                    fingerprintCapturePhase={fingerprintCapturePhase}
                    openMethodOverlay={openMethodOverlay}
                    closeMethodOverlay={closeMethodOverlay}
                    successResult={successResult}
                    onSuccessDone={clearSuccessResult}
                    renewal={renewal}
                    photoContext={photoContext}
                    onRenewalDone={(message) => { setRenewal(null); if (message) setRenewalResult({ tone: 'success', message }); }}
                    onPhotoDone={(message, result) => {
                        setPhotoContext(null);
                        if (result) {
                            showCheckInSuccess(result);
                            setStatus(null);
                            return;
                        }

                        setStatus({ tone: 'success', message });
                    }}
                    onPhotoClose={closePhotoPanel}
                    onPanelIdleTimeout={abandonMemberPanels}
                    occupancy={occupancy}
                />
                {deskHold && <DeskHoldNotice payload={deskHold} mode={mode} />}
                {fingerprintUnrecognized && <FingerprintUnrecognizedNotice mode={mode} />}
                {renewalResult ? (
                    <RenewalResultNotice result={renewalResult} onClose={() => setRenewalResult(null)} />
                ) : null}
                {fingerprintEnrolment ? (
                    <KioskFingerprintEnrolment
                        key={fingerprintEnrolment.token}
                        payload={payload}
                        enrolmentToken={fingerprintEnrolment.token}
                        memberName={String(fingerprintEnrolment.result.member?.name || '')}
                        onFinished={() => {
                            const { result } = fingerprintEnrolment;
                            setFingerprintEnrolment(null);
                            setSuccessResult(result);
                        }}
                    />
                ) : null}
            </>
        );
    }

    if (checkOutResult) {
        return (
            <CheckOutConfirmation
                payload={payload}
                result={checkOutResult}
                onDone={() => {
                    // Done, or the receipt timing out, means nobody is going on
                    // to leave feedback, so the next person must not inherit
                    // this member's name on the feedback screen.
                    forgetCheckOutMember(String(payload.token || ''));
                    setCheckOutResult(null);
                    setStatus(null);
                    setMethod(firstMethod);
                    setActiveMethodOverlay(null);
                }}
            />
        );
    }

    if (mode === 'check-out') {
        return (
            <>
                <StaticSignOutScreen
                    payload={payload}
                    methods={methods}
                    pin={pin}
                    setPin={setPin}
                    qr={qr}
                    setQr={setQr}
                    card={card}
                    setCard={setCard}
                    status={status}
                    busy={busy}
                    submit={submit}
                    activeMethodOverlay={activeMethodOverlay}
                    fingerprintCapturePhase={fingerprintCapturePhase}
                    openMethodOverlay={openMethodOverlay}
                    closeMethodOverlay={closeMethodOverlay}
                    onVisitorSignedOut={(result) => {
                        (window as any).KioskSounds?.playSuccess?.();
                        // A visitor has no member account. Drop any member left
                        // over from an earlier sign-out, or the visitor's
                        // feedback could go out under that member's name.
                        forgetCheckOutMember(String(payload.token || ''));
                        setActiveMethodOverlay(null);
                        setCheckOutResult(result);
                        setStatus(null);
                    }}
                />
                {deskHold && <DeskHoldNotice payload={deskHold} mode={mode} />}
                {fingerprintUnrecognized && <FingerprintUnrecognizedNotice mode={mode} />}
                {fingerprintEnrolment ? (
                    <KioskFingerprintEnrolment
                        key={fingerprintEnrolment.token}
                        payload={payload}
                        enrolmentToken={fingerprintEnrolment.token}
                        memberName={String(fingerprintEnrolment.result.member?.name || '')}
                        onFinished={() => {
                            const { result } = fingerprintEnrolment;
                            setFingerprintEnrolment(null);
                            setCheckOutResult(result);
                        }}
                    />
                ) : null}
            </>
        );
    }

    const methodChips =ACCESS_METHOD_CHIPS.filter((chip) => methods[chip.id]);
    const anyMethod = methodChips.length > 0;
    const actionLabel = 'Book class';

    return (
        <KioskShell
            payload={payload}
            variant="kiosk-shell--content"
            title="Book a class"
            subtitle="Pick a class, then confirm who you are."
            footerHint={selectedSchedule ? `Selected: ${selectedSchedule.name}` : undefined}
        >
            {mode === 'classes' ? (
                <div className="kiosk-stack">
                    <div className="kiosk-panel">
                        <div className="kiosk-panel-title"><CalendarDays className="h-5 w-5" /> Upcoming classes</div>
                        {schedules.length === 0 ? (
                            <div className="kiosk-empty">No classes are scheduled right now. Please see a staff member.</div>
                        ) : (
                            <div className="kiosk-card-grid">
                                {schedules.map((schedule: AnyRecord) => {
                                    const id = String(schedule.id);
                                    const spots = classSpotsRemaining(schedule);
                                    const full = spots !== null && spots <= 0;
                                    // The booking endpoint puts a member on the
                                    // waitlist itself when the class is full, so
                                    // a full-but-waitlistable class must stay
                                    // tappable rather than reading as a dead end.
                                    const waitlist = Boolean(schedule.has_waitlist_space);

                                    return (
                                        <button
                                            key={id}
                                            type="button"
                                            className="kiosk-card"
                                            aria-pressed={selectedClassId === id}
                                            disabled={full && !waitlist}
                                            onClick={() => {
                                                setSelectedClassId(id);
                                                setStatus(null);
                                            }}
                                        >
                                            <span className="kiosk-card-title">{String(schedule.name || 'Class')}</span>
                                            <span className="kiosk-card-meta">{formatClassWhen(schedule, locale)}</span>
                                            {schedule.trainer ? <span className="kiosk-card-meta">Trainer: {String(schedule.trainer)}</span> : null}
                                            {schedule.location ? <span className="kiosk-card-meta">{String(schedule.location)}</span> : null}
                                            {spots === null ? null : (
                                                <span className={full && !waitlist ? 'kiosk-badge kiosk-badge--full' : 'kiosk-badge kiosk-badge--ok'}>
                                                    {full
                                                        ? (waitlist ? 'Full — join the waitlist' : 'Full')
                                                        : `${spots} ${spots === 1 ? 'spot' : 'spots'} available`}
                                                </span>
                                            )}
                                        </button>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                </div>
            ) : null}

            {anyMethod ? (
                <div className="kiosk-stack">
                    <div className="kiosk-panel">
                        <div className="kiosk-toolbar" role="group" aria-label="Confirm with">
                            {methodChips.map((chip) => {
                                const Icon = chip.Icon;

                                return (
                                    <button
                                        key={chip.id}
                                        type="button"
                                        className="kiosk-chip"
                                        aria-pressed={method === chip.id}
                                        onClick={() => {
                                            setMethod(chip.id);
                                            setStatus(null);
                                        }}
                                    >
                                        <Icon className="h-4 w-4" />
                                        {chip.label}
                                    </button>
                                );
                            })}
                        </div>

                        {method === 'pin' ? (
                            <>
                                <PinPad value={pin} onChange={setPin} />
                                <button type="button" className="kiosk-cta kiosk-cta--wide mt-5" onClick={() => submit('pin')} disabled={busy || pin.length !== PIN_LENGTH}>
                                    {busy ? <Loader2 className="h-5 w-5 animate-spin" /> : <BadgeCheck className="h-5 w-5" />}
                                    {busy ? 'Checking…' : actionLabel}
                                </button>
                            </>
                        ) : method === 'qr_code' ? (
                            <div className="mx-auto w-full max-w-xl">
                                <label className="kiosk-field-label" htmlFor="kiosk-access-qr">Membership QR code</label>
                                <input
                                    id="kiosk-access-qr"
                                    className="kiosk-input"
                                    {...kioskKeyboardField('scan')}
                                    value={qr}
                                    onChange={(event) => setQr(event.target.value)}
                                    onKeyDown={(event) => { if (event.key === 'Enter' && qr.trim() !== '') submit('qr_code'); }}
                                    placeholder="Scan or enter QR code"
                                    autoFocus
                                />
                                <div className="mt-4 flex flex-col gap-3 sm:flex-row">
                                    {/* Sign-in has always offered the camera; these two screens
                                        rendered only the text field, so on a terminal with no
                                        scanner the QR chip led nowhere. */}
                                    <button type="button" className="kiosk-cta flex-1" onClick={() => openMethodOverlay('qr_code')} disabled={busy}>
                                        <Camera className="h-5 w-5" />
                                        Scan with camera
                                    </button>
                                    <button type="button" className="kiosk-cta kiosk-cta--ghost flex-1" onClick={() => submit('qr_code')} disabled={busy || qr.trim() === ''}>
                                        <QrCode className="h-5 w-5" />
                                        {actionLabel}
                                    </button>
                                </div>
                            </div>
                        ) : (
                            <div className="mx-auto w-full max-w-xl text-center">
                                <Fingerprint className="mx-auto h-20 w-20 text-[#006bff]" />
                                <p className="kiosk-card-meta mt-4">Place your thumb on the scanner, then tap below.</p>
                                <button type="button" className="kiosk-cta kiosk-cta--wide mt-5" onClick={() => submit('fingerprint')} disabled={busy}>
                                    {busy ? <Loader2 className="h-5 w-5 animate-spin" /> : <Fingerprint className="h-5 w-5" />}
                                    {actionLabel}
                                </button>
                            </div>
                        )}

                        {status ? (
                            <div className={`kiosk-note ${status.tone === 'success' ? 'kiosk-note--success' : status.tone === 'error' ? 'kiosk-note--error' : ''}`.trim()}>
                                {status.message}
                            </div>
                        ) : null}
                    </div>
                </div>
            ) : (
                <div className="kiosk-stack">
                    <div className="kiosk-empty">
                        Class booking methods are currently unavailable. Please see staff for assistance.
                    </div>
                </div>
            )}

            {renewal ? <RenewalPanel payload={payload} renewal={renewal} onDone={(message) => { setRenewal(null); if (message) setStatus({ tone: 'success', message }); }} onClose={() => setRenewal(null)} onIdleTimeout={abandonMemberPanels} /> : null}
            {photoContext ? <PhotoCapturePanel payload={payload} photoContext={photoContext} onClose={closePhotoPanel} onIdleTimeout={abandonMemberPanels} onDone={(message) => {
                setPhotoContext(null);
                setStatus({ tone: 'success', message });
            }} /> : null}
            {deskHold ? <DeskHoldNotice payload={deskHold} mode={mode} /> : null}

            <QrEntryOverlay
                open={activeMethodOverlay === 'qr_code'}
                value={qr}
                onChange={setQr}
                onDetected={(code) => {
                    setQr(code);
                    void submit('qr_code', { qrCode: code, qrEntryMode: 'scanner' });
                }}
                onClose={closeMethodOverlay}
                onIdleTimeout={() => {
                    closeMethodOverlay();
                    redirectToKioskHome(payload);
                }}
                onSubmit={() => submit('qr_code')}
                cameraRotation={cameraRotationFor(payload)}
                busy={busy}
                status={status}
            />
        </KioskShell>
    );
};

const withQueryParam = (url: string | undefined, key: string, value: string): string | undefined => {
    if (!url) {
        return url;
    }

    return `${url}${url.includes('?') ? '&' : '?'}${key}=${encodeURIComponent(value)}`;
};

const RegistrationLanding = ({ payload }: { payload: KioskPayload }) => {
    const { overlay: idleOverlay } = useRegisterIdleReturn(payload);
    const fromCheckIn = Boolean(payload.data?.fromCheckIn);
    const allowGuest = payload.data?.allowGuest !== false;
    const memberUrl = fromCheckIn ? payload.routes?.memberRegistrationFromCheckIn : payload.routes?.memberRegistration;
    const guestBaseUrl = fromCheckIn ? payload.routes?.guestRegistrationFromCheckIn : payload.routes?.guestRegistration;
    const gymName = String(payload.gym?.name || 'the gym').trim() || 'the gym';

    // The gym's Site visitors switch takes the tile away altogether, on the
    // sign-in terminal's register screen and the registration terminal alike.
    const siteVisitorsOn = payload.data?.allowSiteVisitors !== false;

    const options: { href?: string; title: string; sub: string; Icon: typeof UserPlus; primary?: boolean }[] = [
        { href: memberUrl, title: 'Member registration', sub: 'Join and pick a plan', Icon: UserPlus, primary: true },
        { href: withQueryParam(guestBaseUrl, 'type', 'guest'), title: 'Guest check-in', sub: 'Day pass, class or trial', Icon: Users },
        ...(siteVisitorsOn
            ? [{ href: withQueryParam(guestBaseUrl, 'type', 'visitor'), title: 'Site visitor', sub: 'Contractor or delivery', Icon: IdCard }]
            : []),
    ];

    return (
        <>
            {idleOverlay}
            <KioskShell
                payload={payload}
                title={`Welcome to ${gymName}.`}
                subtitle="How would you like to sign up?"
                footerHint={allowGuest ? undefined : 'Guest check-in is off — please speak to staff at the desk.'}
            >
                <div className="kiosk-grid">
                    {options.map((option) => {
                        const Icon = option.Icon;
                        const blocked = !option.primary && !allowGuest;

                        return (
                            <button
                                key={option.title}
                                type="button"
                                className={option.primary ? 'kiosk-tile is-primary' : 'kiosk-tile'}
                                disabled={blocked || !option.href}
                                onClick={() => option.href && kioskGo(option.href)}
                            >
                                <Icon size={68} strokeWidth={1.5} />
                                <span>
                                    {option.title}
                                    <span className="kiosk-tile-sub">{blocked ? 'Unavailable' : option.sub}</span>
                                </span>
                            </button>
                        );
                    })}
                </div>
            </KioskShell>
        </>
    );
};

const GUEST_VISIT_REASONS = ['Visiting with a member', 'Day pass', 'Class visit', 'Free trial'];
const OTHER_VISIT_REASON = 'Other';

type VisitorIcon = React.ComponentType<{ className?: string }>;

type VisitorCategory = {
    key: 'emergency' | 'delivery' | 'contractor' | 'authorised';
    title: string;
    description: string;
    Icon: VisitorIcon;
    thanks: string;
    reason: string;
    primary: {
        label: string;
        kind: 'select' | 'text';
        Icon: VisitorIcon;
        options?: string[];
        placeholder: string;
        hint?: string;
        optional?: boolean;
        /** Where the value lands on the check-in record. */
        submitAs: 'service' | 'company';
    };
    name: {
        label: string;
        placeholder: string;
        hint?: string;
    };
};

const VISITOR_CATEGORIES: VisitorCategory[] = [
    {
        key: 'emergency',
        title: 'Emergency services',
        description: 'Police, ambulance, fire and other emergency responders.',
        Icon: Siren,
        thanks: 'Thank you for keeping our community safe.',
        reason: 'Emergency services',
        primary: {
            label: 'Service type',
            kind: 'select',
            Icon: ShieldCheck,
            options: ['Police', 'Ambulance', 'Fire & Rescue', 'Other emergency service'],
            placeholder: 'Select your service',
            hint: 'e.g. Police, Ambulance, Fire & Rescue',
            submitAs: 'service',
        },
        name: {
            label: 'Name / Identifier',
            placeholder: 'Your name or identifier',
            hint: 'e.g. Officer name, Crew identifier',
        },
    },
    {
        key: 'delivery',
        title: 'Delivery personnel',
        description: 'Delivering goods or parcels to the facility.',
        Icon: Truck,
        thanks: 'Please sign in so we know who is on site.',
        reason: 'Delivery',
        primary: {
            label: 'Courier company',
            kind: 'text',
            Icon: Truck,
            placeholder: 'Company you deliver for',
            hint: 'e.g. Royal Mail, DPD, Amazon',
            submitAs: 'company',
        },
        name: {
            label: 'Name / Identifier',
            placeholder: 'Driver name',
        },
    },
    {
        key: 'contractor',
        title: 'Contractor / tradesperson',
        description: 'Contractors, maintenance or service providers.',
        Icon: HardHat,
        thanks: 'Please sign in so we know who is on site.',
        reason: 'Contractor / tradesperson',
        primary: {
            label: 'Company / trade',
            kind: 'text',
            Icon: HardHat,
            placeholder: 'Company name or trade',
            hint: 'e.g. ACME Maintenance, Electrician',
            submitAs: 'company',
        },
        name: {
            label: 'Name',
            placeholder: 'Your name',
        },
    },
    {
        key: 'authorised',
        title: 'Authorised visit',
        description: 'Visiting for business, meetings or other authorised access.',
        Icon: IdCard,
        thanks: 'Please sign in so we know who is on site.',
        reason: 'Authorised visit',
        primary: {
            label: 'Organisation',
            kind: 'text',
            Icon: Building2,
            placeholder: 'Company or organisation',
            optional: true,
            submitAs: 'company',
        },
        name: {
            label: 'Name',
            placeholder: 'Your name',
        },
    },
];

const VisitorCategoryScreen = ({
    payload,
    onSelect,
}: {
    payload: KioskPayload;
    onSelect: (category: VisitorCategory) => void;
}) => {
    const { overlay: idleOverlay } = useRegisterIdleReturn(payload);

    return (
        <>
            {idleOverlay}
            <KioskShell
                payload={payload}
                title="Who are you?"
                subtitle="Select the option that best describes your visit."
                footerHint="All visits are recorded for the safety of everyone on site."
            >
                <div className="kiosk-grid">
                    {VISITOR_CATEGORIES.map((category) => (
                        <button
                            key={category.key}
                            type="button"
                            className="kiosk-tile"
                            onClick={() => onSelect(category)}
                        >
                            <category.Icon className="h-16 w-16" />
                            <span>
                                {category.title}
                                <span className="kiosk-tile-sub">{category.description}</span>
                            </span>
                        </button>
                    ))}
                </div>
            </KioskShell>
        </>
    );
};

const VisitorDetailScreen = ({
    payload,
    category,
    onBack,
}: {
    payload: KioskPayload;
    category: VisitorCategory;
    onBack: () => void;
}) => {
    const [primaryValue, setPrimaryValue] = useState('');
    const [nameValue, setNameValue] = useState('');
    const [status, setStatus] = useState<{ tone: string; message: string } | null>(null);
    const [busy, setBusy] = useState(false);
    const [done, setDone] = useState(false);
    const [waiverAccepted, setWaiverAccepted] = useState(false);
    // Contractors and delivery drivers sign the same site waiver as anyone else.
    const waiverRequired = payload.data?.requireWaiver !== false;

    // Once the visit is registered its own return-home timer owns the screen.
    const { overlay: idleOverlay } = useRegisterIdleReturn(payload, busy || done);

    const homeUrl = String(payload.routes?.home || '').trim();

    useEffect(() => {
        if (!done || !homeUrl) return;
        const timer = window.setTimeout(() => { kioskGo(homeUrl); }, 8000);
        return () => window.clearTimeout(timer);
    }, [done, homeUrl]);

    const primaryMissing = !category.primary.optional && primaryValue.trim() === '';
    const canSubmit = !busy && !primaryMissing && nameValue.trim() !== '';

    const submit = async () => {
        if (!canSubmit) return;
        setBusy(true);
        setStatus(null);
        try {
            const primary = primaryValue.trim();
            const reason = category.primary.submitAs === 'service' && primary !== ''
                ? `${category.reason}: ${primary}`
                : category.reason;
            const data = await requestJson(payload, '/check-in/guest', {
                name: nameValue.trim(),
                company_name: category.primary.submitAs === 'company' ? primary : '',
                // The tile itself, kept apart from the reason: the desk and the
                // sign-out sheet can say "Delivery personnel" without reading
                // anybody's reason for the visit back out.
                visitor_category: category.key,
                reason_for_visit: reason.slice(0, 100),
                transactional_consent: true,
                // No email is collected here, so CheckInService writes no user
                // row and there is nobody to email — but the value must still be
                // the truth rather than an assertion.
                marketing_consent: false,
                waiver_accepted: !waiverRequired || waiverAccepted,
            });
            queueCheckInAuditPhoto(payload, data);
            setDone(true);
        } catch (error) {
            setStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Visit registration failed.' });
        } finally {
            setBusy(false);
        }
    };

    if (done) {
        return (
            <>
                {idleOverlay}
                <KioskShell
                    payload={payload}
                    title="Visit registered"
                    subtitle={`Thanks, ${nameValue.trim()}. You are signed in as ${category.title.toLowerCase()}.`}
                    footerHint={homeUrl ? 'Returning to the home screen…' : undefined}
                >
                    <div className="kiosk-receipt">
                        <div className="kiosk-receipt-photo grid place-items-center bg-white">
                            <Check className="h-12 w-12 text-[#006bff]" />
                        </div>
                    </div>
                </KioskShell>
            </>
        );
    }

    return (
        <>
            {idleOverlay}
            <KioskShell
                payload={payload}
                variant="kiosk-shell--content"
                title="Site visitor registration"
                subtitle={category.thanks}
                footerHint="Your details are used only for safety and security, and are not shared."
                headerExtra={(
                    <button type="button" className="kiosk-chip" onClick={onBack} disabled={busy}>
                        <ArrowLeft className="h-4 w-4" />
                        Back
                    </button>
                )}
            >
                <div className="kiosk-stack">
                    <div className="kiosk-panel">
                        <div className="kiosk-panel-title">
                            <category.Icon className="h-5 w-5" />
                            {category.title}
                        </div>

                        <div className="kiosk-field-row">
                            <div>
                                <label className="kiosk-field-label" htmlFor="visitor-primary">
                                    {category.primary.label}{category.primary.optional ? ' (optional)' : ''}
                                </label>
                                {category.primary.kind === 'select' ? (
                                    <select
                                        id="visitor-primary"
                                        className="kiosk-select"
                                        value={primaryValue}
                                        onChange={(event) => setPrimaryValue(event.target.value)}
                                    >
                                        <option value="">{category.primary.placeholder}</option>
                                        {(category.primary.options || []).map((option) => (
                                            <option key={option} value={option}>{option}</option>
                                        ))}
                                    </select>
                                ) : (
                                    <input
                                        id="visitor-primary"
                                        className="kiosk-input"
                                        placeholder={category.primary.placeholder}
                                        maxLength={255}
                                        value={primaryValue}
                                        onChange={(event) => setPrimaryValue(event.target.value)}
                                        {...kioskKeyboardField('letters')}
                                    />
                                )}
                                {category.primary.hint ? <p className="kiosk-card-meta mt-2">{category.primary.hint}</p> : null}
                            </div>
                            <div>
                                <label className="kiosk-field-label" htmlFor="visitor-name">{category.name.label}</label>
                                <input
                                    id="visitor-name"
                                    className="kiosk-input"
                                    placeholder={category.name.placeholder}
                                    maxLength={255}
                                    value={nameValue}
                                    onChange={(event) => setNameValue(event.target.value)}
                                    {...kioskKeyboardField('letters')}
                                />
                                {category.name.hint ? <p className="kiosk-card-meta mt-2">{category.name.hint}</p> : null}
                            </div>
                        </div>

                        {waiverRequired ? (
                            <button
                                type="button"
                                className="kiosk-chip mt-5"
                                aria-pressed={waiverAccepted}
                                onClick={() => setWaiverAccepted((current) => !current)}
                            >
                                {waiverAccepted ? <Check className="h-4 w-4" /> : <ShieldCheck className="h-4 w-4" />}
                                I accept the site waiver
                            </button>
                        ) : null}

                        <button type="button" className="kiosk-cta kiosk-cta--wide mt-4" onClick={submit} disabled={!canSubmit || (waiverRequired && !waiverAccepted)}>
                            {busy ? <Loader2 className="h-5 w-5 animate-spin" /> : <ShieldCheck className="h-5 w-5" />}
                            Register &amp; continue
                        </button>

                        {status ? (
                            <div className={`kiosk-note ${status.tone === 'success' ? 'kiosk-note--success' : status.tone === 'error' ? 'kiosk-note--error' : ''}`.trim()}>
                                {status.message}
                            </div>
                        ) : null}
                    </div>
                </div>
            </KioskShell>
        </>
    );
};

const SiteVisitorFlow = ({ payload }: { payload: KioskPayload }) => {
    const initialCategory = VISITOR_CATEGORIES.find((category) => category.key === payload.data?.visitorCategory) || null;
    const [category, setCategory] = useState<VisitorCategory | null>(initialCategory);

    if (!category) {
        return <VisitorCategoryScreen payload={payload} onSelect={setCategory} />;
    }

    return <VisitorDetailScreen payload={payload} category={category} onBack={() => setCategory(null)} />;
};

const GuestCheckInDisabledScreen = ({
    payload,
    title = 'Guest check-in unavailable',
    subtitle = 'Guest and visitor check-in is switched off for this terminal. Please speak to staff at the desk to sign in.',
}: {
    payload: KioskPayload;
    title?: string;
    subtitle?: string;
}) => (
    <KioskShell
        payload={payload}
        title={title}
        subtitle={subtitle}
    >
        <div className="kiosk-grid">
            {payload.routes?.home ? (
                <button type="button" className="kiosk-tile is-primary" onClick={() => kioskGo(String(payload.routes?.home))}>
                    <Home size={68} strokeWidth={1.5} />
                    <span>
                        Back to home
                        <span className="kiosk-tile-sub">Return to the main screen</span>
                    </span>
                </button>
            ) : null}
        </div>
    </KioskShell>
);

const GuestRegistration = ({ payload }: { payload: KioskPayload }) => {
    const visitorType = payload.data?.visitorType === 'visitor' ? 'visitor' : 'guest';

    if (payload.data?.allowGuest === false) {
        return <GuestCheckInDisabledScreen payload={payload} />;
    }

    if (visitorType === 'visitor') {
        // Reached by an old link or a screen that loaded before the gym
        // switched site visitors off: say so rather than offer a form the
        // server will refuse.
        if (payload.data?.allowSiteVisitors === false) {
            return (
                <GuestCheckInDisabledScreen
                    payload={payload}
                    title="Site visitor sign-in unavailable"
                    subtitle="Site visitors cannot sign in on this kiosk. Please speak to staff at the desk."
                />
            );
        }

        return <SiteVisitorFlow payload={payload} />;
    }

    return <MemberGuestRegistration payload={payload} />;
};

const MemberGuestRegistration = ({ payload }: { payload: KioskPayload }) => {
    const [form, setForm] = useState({ first_name: '', last_name: '', email: '', phone: '', company_name: '', reason_for_visit: GUEST_VISIT_REASONS[0] });
    const [otherReason, setOtherReason] = useState('');
    const [marketingConsent, setMarketingConsent] = useState(false);
    const [waiverAccepted, setWaiverAccepted] = useState(false);
    const [status, setStatus] = useState<{ tone: string; message: string } | null>(null);
    const [busy, setBusy] = useState(false);
    const { overlay: idleOverlay } = useRegisterIdleReturn(payload, busy);
    // Read the payload flag, not payload.settings: getKioskSettings applies no
    // defaults, so the settings key is simply absent on a gym that has never
    // saved kiosk settings while requireWaiverForGym() still returns true.
    const waiverRequired = payload.data?.requireWaiver !== false;
    const update = (key: string, value: string) => setForm((current) => ({ ...current, [key]: value }));

    const submit = async () => {
        setBusy(true);
        setStatus(null);
        try {
            const reason = form.reason_for_visit === OTHER_VISIT_REASON
                ? (otherReason.trim() || OTHER_VISIT_REASON)
                : form.reason_for_visit;
            const data = await requestJson(payload, '/check-in/guest', {
                ...form,
                reason_for_visit: reason.slice(0, 100),
                transactional_consent: true,
                marketing_consent: marketingConsent,
                waiver_accepted: !waiverRequired || waiverAccepted,
            });
            queueCheckInAuditPhoto(payload, data);
            setStatus({ tone: 'success', message: extractMessage(data, 'Guest checked in successfully.') });
            // Empty the form so a stray second tap can't file the same guest twice.
            setForm({ first_name: '', last_name: '', email: '', phone: '', company_name: '', reason_for_visit: GUEST_VISIT_REASONS[0] });
            setOtherReason('');
            setMarketingConsent(false);
            setWaiverAccepted(false);
        } catch (error) {
            setStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Guest check-in failed.' });
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            {idleOverlay}
            <KioskShell
                payload={payload}
                variant="kiosk-shell--content"
                title="Guest check-in"
                subtitle="Fill in your details and we will sign you in."
            >
                <div className="kiosk-stack">
                    <div className="kiosk-panel">
                        <div className="kiosk-panel-title"><Users className="h-5 w-5" /> Your details</div>
                        <div className="kiosk-field-row">
                            <div>
                                <label className="kiosk-field-label" htmlFor="guest-first-name">First name</label>
                                <input id="guest-first-name" className="kiosk-input" {...kioskKeyboardField('alphanumeric')} value={form.first_name} onChange={(event) => update('first_name', event.target.value)} placeholder="First name" />
                            </div>
                            <div>
                                <label className="kiosk-field-label" htmlFor="guest-last-name">Last name</label>
                                <input id="guest-last-name" className="kiosk-input" {...kioskKeyboardField('alphanumeric')} value={form.last_name} onChange={(event) => update('last_name', event.target.value)} placeholder="Last name" />
                            </div>
                            <div>
                                <label className="kiosk-field-label" htmlFor="guest-email">Email</label>
                                <input id="guest-email" className="kiosk-input" {...kioskKeyboardField('email')} value={form.email} onChange={(event) => update('email', event.target.value)} placeholder="you@example.com" />
                            </div>
                            <div>
                                <label className="kiosk-field-label" htmlFor="guest-phone">Phone</label>
                                <input id="guest-phone" className="kiosk-input" {...kioskKeyboardField('phone')} value={form.phone} onChange={(event) => update('phone', event.target.value)} placeholder="Phone number" />
                            </div>
                            <div>
                                <label className="kiosk-field-label" htmlFor="guest-company">Company (optional)</label>
                                <input id="guest-company" className="kiosk-input" {...kioskKeyboardField('alphanumeric')} value={form.company_name} onChange={(event) => update('company_name', event.target.value)} placeholder="Company" />
                            </div>
                            <div>
                                <label className="kiosk-field-label" htmlFor="guest-reason">Reason for visit</label>
                                <select
                                    id="guest-reason"
                                    className="kiosk-select"
                                    value={form.reason_for_visit}
                                    onChange={(event) => update('reason_for_visit', event.target.value)}
                                >
                                    {[...GUEST_VISIT_REASONS, OTHER_VISIT_REASON].map((option) => (
                                        <option key={option} value={option}>{option}</option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        {form.reason_for_visit === OTHER_VISIT_REASON ? (
                            <div className="mt-4">
                                <label className="kiosk-field-label" htmlFor="guest-other-reason">Tell us the reason for your visit</label>
                                <input id="guest-other-reason" className="kiosk-input" {...kioskKeyboardField('alphanumeric')} maxLength={100} value={otherReason} onChange={(event) => setOtherReason(event.target.value)} placeholder="Reason for visit" />
                            </div>
                        ) : null}

                        <div className="kiosk-toolbar mt-5">
                            {waiverRequired ? (
                                <button
                                    type="button"
                                    className="kiosk-chip"
                                    aria-pressed={waiverAccepted}
                                    onClick={() => setWaiverAccepted((current) => !current)}
                                >
                                    {waiverAccepted ? <Check className="h-4 w-4" /> : <ShieldCheck className="h-4 w-4" />}
                                    I accept the gym waiver
                                </button>
                            ) : null}
                            <button
                                type="button"
                                className="kiosk-chip"
                                aria-pressed={marketingConsent}
                                onClick={() => setMarketingConsent((current) => !current)}
                            >
                                {marketingConsent ? <Check className="h-4 w-4" /> : <Mail className="h-4 w-4" />}
                                Email me about offers
                            </button>
                        </div>

                        <button
                            type="button"
                            className="kiosk-cta kiosk-cta--wide mt-4"
                            onClick={submit}
                            disabled={busy
                                || form.first_name.trim() === ''
                                || form.last_name.trim() === ''
                                || (waiverRequired && !waiverAccepted)}
                        >
                            {busy ? <Loader2 className="h-5 w-5 animate-spin" /> : <BadgeCheck className="h-5 w-5" />}
                            Complete guest check-in
                        </button>

                        {status ? (
                            <div className={`kiosk-note ${status.tone === 'success' ? 'kiosk-note--success' : status.tone === 'error' ? 'kiosk-note--error' : ''}`.trim()}>
                                {status.message}
                            </div>
                        ) : null}
                    </div>
                </div>
            </KioskShell>
        </>
    );
};

const ExistingMemberNotice = ({
    details,
    payload,
    onReset,
    onLeave,
}: {
    details: AnyRecord | null;
    payload: KioskPayload;
    onReset: () => void;
    /** Runs as they leave for the sign-in screen, before the link is followed. */
    onLeave?: () => void;
}) => {
    if (!details) {
        return null;
    }

    // A typed email proves nothing about who is at the screen, so the server
    // no longer says whose account it is, only that one exists. The name and
    // plan still come back when a fingerprint matched.
    const member = details.member && typeof details.member === 'object' ? details.member as AnyRecord : {};
    const knownName = typeof member.name === 'string' && member.name.trim() !== '' ? member.name.trim() : '';
    const plan = knownName
        ? (typeof member.plan === 'string' && member.plan.trim() !== '' ? member.plan.trim() : 'No active membership')
        : '';
    const signInUrl = String(details.sign_in_url || payload.routes?.checkIn || payload.routes?.home || payload.routes?.registration || '').trim();
    const message = extractMessage(details, 'This member already has an account at this gym.');
    const supportMessage = details.requires_renewal
        ? 'Their membership needs payment or staff attention before access can be granted.'
        : 'Use the existing member account at the sign-in screen or reception instead of creating a duplicate.';

    // Takes the place of the form rather than sitting under it: the screen has
    // no spare height, and the form is no use to someone who already has an
    // account.
    return (
        <div className="kreg-notice" role="status">
            <div className="kreg-notice-icon">
                <CircleUserRound />
            </div>
            {knownName ? (
                <>
                    <p className="kreg-notice-eyebrow">Already registered</p>
                    <h2 className="kreg-notice-title">{knownName}</h2>
                    <p className="kreg-notice-text"><strong>{plan}</strong></p>
                    <p className="kreg-notice-text">{message} {supportMessage}</p>
                </>
            ) : (
                <>
                    <h2 className="kreg-notice-title">This email is already registered</h2>
                    <p className="kreg-notice-text">Please sign in instead, or ask at reception for help.</p>
                </>
            )}
            <div className="kreg-notice-actions">
                <button className="kreg-btn" type="button" onClick={onReset}>
                    <X />
                    Try different details
                </button>
                {signInUrl ? (
                    <a className="kreg-btn is-primary" href={signInUrl} onClick={onLeave}>
                        <Home />
                        Go to sign in
                    </a>
                ) : null}
            </div>
        </div>
    );
};

/** Runs a callback that always sees the latest props and state, behind an
    identity that never changes — so it can be handed to a memoised child. */
const useLatestCallback = <Args extends unknown[], Result>(callback: (...args: Args) => Result): ((...args: Args) => Result) => {
    const latest = useRef(callback);
    useEffect(() => { latest.current = callback; });

    return useCallback((...args: Args) => latest.current(...args), []);
};

const DEFAULT_KIOSK_LOGO = '/images/logo-black.png';

/** A gym logo that fails to load falls back to the gyms.software mark, once. */
const fallBackToDefaultLogo = (event: React.SyntheticEvent<HTMLImageElement>): void => {
    const image = event.currentTarget;
    if (!image.src.endsWith(DEFAULT_KIOSK_LOGO)) {
        image.src = DEFAULT_KIOSK_LOGO;
    }
};

const REGISTRATION_STEP_LABELS = ['Your Details', 'Address', 'Emergency', 'Confirm'];

/**
 * Brand, the four steps, language and Home.
 *
 * The logo is the one the gym uploaded under Settings: the kiosk logo route
 * streams it, and streams the blue gyms.software mark when the gym has none.
 */
const RegistrationHeader = React.memo(({
    payload,
    step,
    homeUrl,
    onStep,
    onHome,
    locked = false,
}: {
    payload: KioskPayload;
    step: number;
    homeUrl: string;
    onStep?: (step: number) => void;
    /** Runs as they leave by Home, before the link is followed. */
    onHome?: () => void;
    /** Set once a card has been taken: the answers behind it must not change. */
    locked?: boolean;
}) => {
    const gymName = String(payload.gym?.name || 'Your Gym').trim() || 'Your Gym';
    const language = String(payload.locale || 'en').slice(0, 2).toUpperCase();

    return (
        <header className="kreg-header">
            <div className="kreg-brand">
                <img
                    className="kreg-brand-logo"
                    src={String(payload.gym?.logoUrl || DEFAULT_KIOSK_LOGO)}
                    alt=""
                    onError={fallBackToDefaultLogo}
                />
                <div className="kreg-brand-meta">
                    <p className="kreg-brand-name">{gymName}</p>
                    <p className="kreg-brand-sub">Member registration</p>
                </div>
            </div>

            <nav className="react-registration-stepper kreg-stepper" aria-label="Member registration progress">
                {REGISTRATION_STEP_LABELS.map((label, index) => {
                    const itemStep = index + 1;
                    const reached = itemStep <= step;
                    const current = itemStep === step;
                    return (
                        <React.Fragment key={label}>
                            {index > 0 ? <span className={`kreg-step-line ${reached ? 'is-reached' : ''}`.trim()} aria-hidden="true" /> : null}
                            <button
                                type="button"
                                onClick={() => (reached && onStep && !locked ? onStep(itemStep) : undefined)}
                                disabled={!reached || !onStep || locked}
                                className={`kreg-step ${current ? 'is-current' : reached ? 'is-reached' : ''}`.trim()}
                                aria-current={current ? 'step' : undefined}
                            >
                                <span className="kreg-step-dot">{itemStep}</span>
                                {label}
                            </button>
                        </React.Fragment>
                    );
                })}
            </nav>

            <div className="kreg-header-actions">
                <span className="kreg-chip" aria-label={`Language: ${language}`}>
                    <Globe2 />
                    {language}
                </span>
                <a href={homeUrl} className="kreg-chip" onClick={onHome}>
                    <Home />
                    Home
                </a>
            </div>
        </header>
    );
});

const RegistrationFooter = React.memo(({ payload }: { payload: KioskPayload }) => (
    <footer className="kreg-footer">
        <p className="kreg-footer-text">
            <strong>{String(payload.gym?.name || 'Your Gym').trim() || 'Your Gym'}</strong>
            <span className="kreg-footer-sep" aria-hidden="true">|</span>
            Need help? Ask a member of staff.
        </p>
        <KioskPoweredBy />
    </footer>
));

/**
 * Member registration's idle clock.
 *
 * The countdown ticks ten times a second and restarts on every pointer move.
 * Inside the form, each of those re-rendered all four steps, the camera panel
 * and every field. Here the only thing that re-renders is this component, and
 * it draws nothing until the warning is due.
 */
const RegistrationIdleGuard = React.memo(({ paused, onTimeout }: { paused: boolean; onTimeout: () => void }) => {
    const { remainingMs: idleRemainingMs, isWarning: idleIsWarning, resetTimer: resetIdleTimer } = useIdleCountdown(
        REGISTER_IDLE_REDIRECT_MS,
        onTimeout,
        paused,
        REGISTER_IDLE_WARNING_MS,
    );

    useEffect(() => {
        REGISTRATION_IDLE_EVENTS.forEach((evt) => window.addEventListener(evt, resetIdleTimer, { passive: true }));
        return () => {
            REGISTRATION_IDLE_EVENTS.forEach((evt) => window.removeEventListener(evt, resetIdleTimer));
        };
    }, [resetIdleTimer]);

    return idleIsWarning ? (
        <KioskIdleWarning
            remainingMs={idleRemainingMs}
            onDismiss={resetIdleTimer}
            warningSeconds={REGISTER_IDLE_WARNING_MS / 1000}
            fullPage
        />
    ) : null;
});

/**
 * Step 1's photo panel. It owns the camera, so the stream is taken when the
 * panel appears and let go of when the member moves on, and a key typed into
 * the form beside it never touches the video element.
 */
const RegistrationPhotoPanel = React.memo(({
    payload,
    photoData,
    onPhoto,
    onStatus,
}: {
    payload: KioskPayload;
    photoData: string;
    onPhoto: (photo: string) => void;
    onStatus: (status: { tone: string; message: string } | null) => void;
}) => {
    const videoRef = useRef<HTMLVideoElement | null>(null);
    const canvasRef = useRef<HTMLCanvasElement | null>(null);
    const previewStyle = useRotatedPreviewStyle(videoRef, cameraRotationFor(payload), photoData === '');
    const captured = photoData !== '';

    const startCamera = useCallback(async () => {
        try {
            await kioskCamera.show(videoRef.current);
        } catch {
            onStatus({ tone: 'error', message: 'Camera is unavailable.' });
        }
    }, [onStatus]);

    useEffect(() => {
        if (captured) {
            return undefined;
        }
        const video = videoRef.current;
        void startCamera();
        return () => {
            kioskCamera.detach(video);
        };
    }, [captured, startCamera]);

    const takePhoto = async () => {
        const video = videoRef.current;
        const canvas = canvasRef.current;
        if (!video || !canvas) {
            await startCamera();
            return;
        }
        if (!video.srcObject || !video.videoWidth || !video.videoHeight) {
            await startCamera();
            onStatus({ tone: 'info', message: 'Camera ready. Tap Capture Photo when centered.' });
            return;
        }
        drawRotatedFrame(video, canvas, cameraRotationFor(payload));
        onPhoto(canvas.toDataURL('image/jpeg', 0.86));
        onStatus({ tone: 'success', message: 'Photo captured.' });
    };

    return (
        <section className={`kreg-card is-grow ${captured ? 'is-done' : ''}`.trim()}>
            <div className="kreg-card-head">
                <span className="kreg-badge">{captured ? <Check /> : '1'}</span>
                <div>
                    <h2 className="kreg-card-title">Member photo</h2>
                    <p className="kreg-card-sub">Position your face within the frame</p>
                </div>
                {captured ? <span className="kreg-card-flag">Captured</span> : null}
            </div>
            <div className="kreg-camera">
                {captured ? (
                    <img src={photoData} alt="Your captured photo" />
                ) : (
                    <>
                        <div className="kreg-camera-ghost"><CircleUserRound /></div>
                        <video ref={videoRef} style={previewStyle} muted playsInline />
                    </>
                )}
                <span className="kreg-corner is-tl" />
                <span className="kreg-corner is-tr" />
                <span className="kreg-corner is-bl" />
                <span className="kreg-corner is-br" />
            </div>
            <canvas ref={canvasRef} className="hidden" />
            <div className="kreg-camera-actions">
                <button type="button" className="kreg-btn" onClick={() => onPhoto('')} disabled={!captured}>
                    <RotateCcw />
                    Retake
                </button>
                <button type="button" className="kreg-btn is-primary" onClick={takePhoto} disabled={captured}>
                    <Camera />
                    Capture Photo
                </button>
            </div>
        </section>
    );
});

const registrationScanLabel = (captured: boolean, active: boolean, phase: string): string => {
    if (captured) return 'Captured';
    if (!active) return 'Pending';
    if (phase === 'initializing') return 'Starting';
    if (phase === 'ready') return 'Place finger';
    if (phase === 'captured') return 'Raise finger';
    if (phase === 'checking') return 'Checking';

    return 'Pending';
};

const RegistrationFingerprintPanel = React.memo(({
    number,
    locked,
    busy,
    capturedCount,
    guide,
    onScan,
}: {
    number: string;
    locked: boolean;
    busy: boolean;
    capturedCount: number;
    guide: RegistrationFingerprintGuide;
    onScan: () => void;
}) => {
    const complete = capturedCount >= 3;
    // While a scan is running the line under the title is the scanner's own
    // prompt, so the member reads "Place finger" where they are already looking.
    const guiding = busy || guide.phase === 'error';
    const scanAction = busy ? 'Scanning fingerprint' : complete ? 'Retake guided fingerprint scan' : 'Start guided fingerprint scan';

    return (
        <section className={`kreg-card ${complete ? 'is-done' : ''} ${locked ? 'is-locked' : ''}`.trim()}>
            <div className="kreg-card-head">
                <span className="kreg-badge">{complete ? <Check /> : locked ? <LockKeyhole /> : number}</span>
                <div>
                    <h2 className="kreg-card-title">Fingerprint scan</h2>
                    <p className="kreg-card-sub" aria-live="polite">
                        {locked ? 'Take your photo first' : guiding ? guide.message : '3 scans required'}
                    </p>
                </div>
                {complete ? <span className="kreg-card-flag">Complete</span> : null}
            </div>
            <div className="kreg-scans">
                {[0, 1, 2].map((i) => {
                    const captured = i < capturedCount;
                    const active = busy && guide.activeIndex === i;
                    return (
                        <div key={i} className={`kreg-scan ${captured ? 'is-captured' : active ? 'is-active' : ''}`.trim()}>
                            <p className="kreg-scan-name">Scan {i + 1}</p>
                            <div className="kreg-scan-icon">
                                {active && guide.phase === 'initializing' ? <Loader2 className="animate-spin" /> : <Fingerprint />}
                            </div>
                            <p className="kreg-scan-state">{registrationScanLabel(captured, active, guide.phase)}</p>
                        </div>
                    );
                })}
            </div>
            <button
                type="button"
                onClick={onScan}
                disabled={busy || locked}
                aria-label={scanAction}
                title={scanAction}
                className="kreg-btn is-primary is-wide"
            >
                {busy ? <Loader2 className="animate-spin" /> : <Fingerprint />}
                {busy ? `Scanning ${(guide.activeIndex ?? 0) + 1}/3` : complete ? 'Retake guided scan' : 'Start guided scan'}
            </button>
        </section>
    );
});

// How long "Different finger" stays up before the three scans start again.
const FINGERPRINT_ENROLMENT_RESTART_MS = 2600;
// Long enough to read "Fingerprint saved", short enough not to hold the door.
const FINGERPRINT_ENROLMENT_SAVED_MS = 2500;
const FINGERPRINT_ENROLMENT_ERROR_MS = 6000;
const FINGERPRINT_ENROLMENT_REQUEST_TIMEOUT_MS = 15000;
// A reader that says it is already scanning is asked again this often. 40 tries
// is 20 s, longer than the 15 s a reader can spend on one capture.
const FINGERPRINT_ENROLMENT_BUSY_RETRY_MS = 500;
const FINGERPRINT_ENROLMENT_BUSY_MAX_RETRIES = 40;
const FINGERPRINT_ENROLMENT_WRONG_FINGER_MESSAGE = 'Different finger detected. Starting again: use the same finger for all 3 scans.';

type FingerprintEnrolmentOutcome = 'saved' | 'skipped' | 'unavailable' | 'failed';

/** The enrolment token a sign-in or sign-up response carries, if it offers one. */
const fingerprintEnrolmentTokenFrom = (data: AnyRecord | null | undefined): string => {
    const offer = data?.fingerprint_enrolment;

    return offer && typeof offer === 'object' ? String((offer as AnyRecord).token || '').trim() : '';
};

/**
 * Asks a member who has just signed in (or signed up) without a fingerprint
 * for one: the registration form's three scans, on their own.
 *
 * The reader is checked before anything is drawn (checkFingerprintReader). A
 * terminal with no reader plugged in, or no fingerprint service, fails that
 * check straight away, and the member never sees the question. Only a reader
 * that answers puts it on screen.
 *
 * The check keeps nothing and leaves the reader idle. Nothing is read until
 * the member taps "Add my fingerprint". The gate has already opened by the
 * time this is on screen, and a reader left listening saved the next person in
 * the queue's finger on the account of the member who had just walked through.
 *
 * A wrong finger throws away every scan so far and starts again from scan 1,
 * the same rule registration has. Nobody touching anything for 30 s brings up
 * "Are you still there?", and 15 s more of that sends the kiosk home.
 */
const KioskFingerprintEnrolment = ({
    payload,
    enrolmentToken,
    memberName = '',
    onFinished,
}: {
    payload: KioskPayload;
    enrolmentToken: string;
    memberName?: string;
    onFinished: (outcome: FingerprintEnrolmentOutcome) => void;
}) => {
    const [visible, setVisible] = useState(false);
    // Set by the member's own tap. No scan is taken before it.
    const [confirmed, setConfirmed] = useState(false);
    const [capturedCount, setCapturedCount] = useState(0);
    const [guide, setGuide] = useState<RegistrationFingerprintGuide>({
        phase: 'initializing',
        activeIndex: 0,
        message: 'Scan 1 of 3: scanner starting. Keep finger lifted.',
    });
    const [settled, setSettled] = useState<'saving' | 'saved' | 'failed' | null>(null);
    const abortRef = useRef<AbortController | null>(null);
    const finish = useLatestCallback((outcome: FingerprintEnrolmentOutcome) => {
        abortRef.current?.abort();
        onFinished(outcome);
    });

    useOwnsIdleTimeout();

    const { remainingMs, isWarning, resetTimer } = useIdleCountdown(
        REGISTER_IDLE_REDIRECT_MS,
        () => {
            abortRef.current?.abort();
            if (!redirectToKioskHome(payload)) {
                onFinished('skipped');
            }
        },
        !visible || settled !== null,
        REGISTER_IDLE_WARNING_MS,
    );

    useEffect(() => {
        REGISTRATION_IDLE_EVENTS.forEach((evt) => window.addEventListener(evt, resetTimer, { passive: true }));
        return () => {
            REGISTRATION_IDLE_EVENTS.forEach((evt) => window.removeEventListener(evt, resetTimer));
        };
    }, [resetTimer]);

    useEffect(() => {
        const controller = new AbortController();
        abortRef.current = controller;
        const { signal } = controller;
        const sounds = () => (window as any).KioskSounds;

        if (!confirmed) {
            const probe = new AbortController();
            const stopProbe = () => probe.abort();
            signal.addEventListener('abort', stopProbe, { once: true });

            new Promise<void>((resolve, reject) => {
                checkFingerprintReader(payload, probe.signal).then(resolve, reject);
                // A reader that never says it is ready still gets the question
                // put up once it has had time to fail and has not.
                wait(FINGERPRINT_READER_INITIALIZE_DELAY_MS, signal).then(resolve, () => undefined);
            }).then(() => {
                // A finger put down from here on is not read, and one that got
                // in first is thrown away: nobody has asked for a scan yet.
                stopProbe();
                if (!signal.aborted) {
                    setVisible(true);
                }
            }, () => {
                // No reader, no fingerprint service: nothing to ask for.
                if (!signal.aborted) {
                    finish('unavailable');
                }
            });

            return () => controller.abort();
        }

        const captureScan = async (scanIndex: number): Promise<string> => {
            const scanNumber = scanIndex + 1;
            let captured = false;
            let captureSettled = false;
            let readyNotified = false;
            const notifyReady = () => {
                if (readyNotified || captured || captureSettled || signal.aborted) {
                    return;
                }

                readyNotified = true;
                sounds()?.playFingerprintReady?.();
                setGuide({ phase: 'ready', activeIndex: scanIndex, message: `Scan ${scanNumber} of 3: Place finger on scanner.` });
            };

            setGuide({ phase: 'initializing', activeIndex: scanIndex, message: `Scan ${scanNumber} of 3: scanner starting. Keep finger lifted.` });

            const capture = captureFingerprint(payload, () => {
                captured = true;
                resetTimer();
                sounds()?.playFingerprintCaptured?.();
                setGuide({ phase: 'captured', activeIndex: scanIndex, message: `Scan ${scanNumber} captured. Raise finger.` });
            }, signal, notifyReady).finally(() => {
                captureSettled = true;
            });
            void capture.catch(() => undefined);

            // A reader that never says it is ready is taken to be ready once
            // it has had time to fail and has not.
            const readyDelay = wait(FINGERPRINT_READER_INITIALIZE_DELAY_MS, signal).then(notifyReady, () => undefined);
            await Promise.race([readyDelay, capture.then(() => undefined)]);

            return capture;
        };

        const ask = (path: string, templates: string[]) => requestJson(payload, path, {
            enrolment_token: enrolmentToken,
            fingerprint_data: templates,
        }, {
            allowFailurePayload: true,
            signal,
            // The token was issued by the gym's server, so only it can honour it.
            skipHub: true,
            timeoutMs: FINGERPRINT_ENROLMENT_REQUEST_TIMEOUT_MS,
            timeoutMessage: 'That took too long. Please ask a member of staff to add your fingerprint.',
        });

        const fail = async (message: string) => {
            sounds()?.playError?.();
            setSettled('failed');
            setGuide({ phase: 'error', activeIndex: null, message });
            await wait(FINGERPRINT_ENROLMENT_ERROR_MS, signal);
            finish('failed');
        };

        const startAgain = async () => {
            sounds()?.playError?.();
            setCapturedCount(0);
            setGuide({ phase: 'error', activeIndex: null, message: FINGERPRINT_ENROLMENT_WRONG_FINGER_MESSAGE });
            await wait(FINGERPRINT_ENROLMENT_RESTART_MS, signal);
        };

        const run = async () => {
            let collected: string[] = [];
            let busyRetries = 0;

            while (true) {
                while (collected.length < 3) {
                    const scanIndex = collected.length;
                    let template: string;
                    try {
                        template = await captureScan(scanIndex);
                    } catch (error) {
                        if (isAbortError(error)) {
                            throw error;
                        }
                        const message = error instanceof Error ? error.message : '';
                        // The reader has not finished letting go of the check
                        // made before the question went up. Ask again shortly.
                        if (/already scanning/i.test(message) && busyRetries < FINGERPRINT_ENROLMENT_BUSY_MAX_RETRIES) {
                            busyRetries += 1;
                            await wait(FINGERPRINT_ENROLMENT_BUSY_RETRY_MS, signal);
                            continue;
                        }
                        const outcome = fingerprintCaptureOutcome(error);
                        // The reader gave up waiting. Keep it listening; the
                        // idle clock decides when the member has walked away.
                        if (outcome === 'nobody_there' || /timed out/i.test(message)) {
                            continue;
                        }
                        if (outcome === 'unreadable') {
                            sounds()?.playError?.();
                            setGuide({ phase: 'error', activeIndex: scanIndex, message: FINGERPRINT_UNREADABLE_MESSAGE });
                            await wait(FINGERPRINT_UNREADABLE_RETRY_DELAY_MS, signal);
                            continue;
                        }
                        await fail(message || 'Fingerprint capture failed. Please ask a member of staff.');
                        return;
                    }

                    const next = [...collected, template];
                    setGuide({ phase: 'checking', activeIndex: scanIndex, message: `Scan ${scanIndex + 1} captured. Checking fingerprint...` });
                    const check = await ask('/fingerprint-enrolment/precheck', next);
                    if (check.mixed_finger === true) {
                        collected = [];
                        await startAgain();
                        continue;
                    }
                    if (check.success === false) {
                        await fail(extractMessage(check, 'We could not check your fingerprint. Please ask a member of staff.'));
                        return;
                    }

                    collected = next;
                    setCapturedCount(collected.length);
                    if (collected.length < 3) {
                        setGuide({ phase: 'saved', activeIndex: scanIndex, message: `Scan ${collected.length} of 3 saved. Raise finger for the next scan.` });
                        await wait(REGISTRATION_FINGERPRINT_RELEASE_DELAY_MS, signal);
                    }
                }

                setSettled('saving');
                setGuide({ phase: 'checking', activeIndex: null, message: 'Saving your fingerprint...' });
                const saved = await ask('/fingerprint-enrolment', collected);
                if (saved.mixed_finger === true) {
                    collected = [];
                    setSettled(null);
                    await startAgain();
                    continue;
                }
                if (saved.success === false) {
                    await fail(extractMessage(saved, 'We could not save your fingerprint. Please ask a member of staff.'));
                    return;
                }

                sounds()?.playFingerprintAllComplete?.();
                setSettled('saved');
                setGuide({ phase: 'saved', activeIndex: null, message: 'Fingerprint saved. Next time, just use your finger.' });
                await wait(FINGERPRINT_ENROLMENT_SAVED_MS, signal);
                finish('saved');
                return;
            }
        };

        run().catch((error) => {
            if (isAbortError(error) || signal.aborted) {
                return;
            }
            void fail(error instanceof Error ? error.message : 'Fingerprint setup failed. Please ask a member of staff.')
                .catch(() => undefined);
        });

        return () => controller.abort();
    }, [enrolmentToken, payload, confirmed]);

    if (!visible) {
        return null;
    }

    const complete = settled === 'saved';
    const firstName = memberName.trim().split(/\s+/)[0] || '';

    return (
        <>
            <OverlayPortal>
                <div className="kreg-enrol" data-kiosk-fingerprint-enrolment="true">
                    <section
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="kreg-enrol-title"
                        className={`kreg-card kreg-enrol-card ${complete ? 'is-done' : ''}`.trim()}
                    >
                        <div className="kreg-card-head">
                            <span className="kreg-badge">{complete ? <Check /> : <Fingerprint />}</span>
                            <div>
                                <h2 id="kreg-enrol-title" className="kreg-card-title">
                                    {firstName ? `${firstName}, add your fingerprint` : 'Add your fingerprint'}
                                </h2>
                                {confirmed ? (
                                    <p className={`kreg-card-sub ${guide.phase === 'error' ? 'is-error' : ''}`.trim()} aria-live="polite">
                                        {guide.message}
                                    </p>
                                ) : firstName ? (
                                    <p className="kreg-card-sub">Not {firstName}? Tap Not now.</p>
                                ) : null}
                            </div>
                            {complete ? <span className="kreg-card-flag">Complete</span> : null}
                        </div>
                        <p className="kreg-enrol-lead">
                            Next time you can sign in with just your finger. Use the same finger for all 3 scans.
                        </p>
                        {confirmed ? (
                            <div className="kreg-scans">
                                {[0, 1, 2].map((i) => {
                                    const captured = i < capturedCount;
                                    const active = settled === null && guide.activeIndex === i;
                                    return (
                                        <div key={i} className={`kreg-scan ${captured ? 'is-captured' : active ? 'is-active' : ''}`.trim()}>
                                            <p className="kreg-scan-name">Scan {i + 1}</p>
                                            <div className="kreg-scan-icon">
                                                {active && guide.phase === 'initializing' ? <Loader2 className="animate-spin" /> : <Fingerprint />}
                                            </div>
                                            <p className="kreg-scan-state">{registrationScanLabel(captured, active, guide.phase)}</p>
                                        </div>
                                    );
                                })}
                            </div>
                        ) : (
                            <button type="button" className="kreg-btn is-primary is-wide" onClick={() => setConfirmed(true)}>
                                <Fingerprint />
                                Add my fingerprint
                            </button>
                        )}
                        <button
                            type="button"
                            className="kreg-btn is-wide"
                            onClick={() => finish(settled === 'failed' ? 'failed' : 'skipped')}
                            disabled={settled === 'saving' || complete}
                        >
                            {settled === 'saving' ? <Loader2 className="animate-spin" /> : <X />}
                            {settled === 'failed' ? 'Close' : 'Not now'}
                        </button>
                    </section>
                </div>
            </OverlayPortal>
            {isWarning ? (
                <KioskIdleWarning
                    remainingMs={remainingMs}
                    onDismiss={resetTimer}
                    warningSeconds={REGISTER_IDLE_WARNING_MS / 1000}
                    fullPage
                />
            ) : null}
        </>
    );
};

/**
 * Registration survives a reload.
 *
 * A member half-way through sign-up who reloads — a deploy landing, the idle
 * reload firing, a stray gesture — used to come back to an empty form and start
 * over, including re-entering an address on an on-screen keyboard. The draft is
 * kept per terminal token in sessionStorage: it dies with the tab, so the next
 * member never inherits it, and it never reaches disk.
 *
 * The GoCardless handoff rides along with it. That session is minted once per
 * plan and shown as a QR the member scans on their phone; losing it to a reload
 * meant minting a second one against the same registration.
 *
 * Bump the version when an older draft would restore wrongly — a field that
 * moved between steps, or one whose meaning changed. Adding a field is not a
 * reason: the restore merges the draft over the current form, so a key the old
 * draft never had keeps its empty starting value.
 */
const REGISTRATION_DRAFT_VERSION = 2;

/*
 * How long a draft may sit untouched and still be restored.
 *
 * The tab on a kiosk never closes, so "dies with the tab" protected nobody: a
 * visitor who walked off left their name, email, phone and address for the
 * next person to open the form. Every way out of the form clears the draft
 * (see abandonDraft); this catches the ways out the form never hears about.
 * The idle clock sends a still screen home well inside this, so a reload in
 * the middle of typing is always younger.
 */
const REGISTRATION_DRAFT_MAX_AGE_MS = 2 * 60_000;

const registrationDraftKey = (token: string): string => `kiosk:member-register:draft:${token}`;

type RegistrationPayment = {
    provider: string;
    token: string;
    planId: string;
};

type RegistrationDraft = {
    version: number;
    /** When it was last written, for REGISTRATION_DRAFT_MAX_AGE_MS. */
    savedAt?: number;
    form: AnyRecord;
    step: number;
    /** Only a hint after a reload: the screen re-checks with the server. */
    emailVerified?: boolean;
    /** Their answer to "renew automatically?", which has to survive the trip
        out to Stripe's page and back or they get asked it twice. */
    autoRenew?: boolean | null;
    /** Ticked on step 1. Without it a reload on a later step would leave the
        member at a submit button that cannot be pressed. */
    waiverAccepted?: boolean;
    handoff: AnyRecord | null;
    payment: RegistrationPayment | null;
};

const readRegistrationDraft = (token: string, returningFromPayment = false): RegistrationDraft | null => {
    if (token === '') {
        return null;
    }
    try {
        const raw = window.sessionStorage.getItem(registrationDraftKey(token));
        if (!raw) {
            return null;
        }
        const draft = JSON.parse(raw) as RegistrationDraft;
        if (!draft || typeof draft !== 'object' || Number(draft.version) !== REGISTRATION_DRAFT_VERSION) {
            return null;
        }
        if (!draft.form || typeof draft.form !== 'object') {
            return null;
        }

        // Stripe's page can keep someone longer than this, and a draft that
        // holds a taken payment is the only record of it: neither goes stale.
        const age = Math.abs(Date.now() - Number(draft.savedAt));
        if (!returningFromPayment && !draft.payment && !(age <= REGISTRATION_DRAFT_MAX_AGE_MS)) {
            window.sessionStorage.removeItem(registrationDraftKey(token));

            return null;
        }

        return draft;
    } catch {
        // Private-mode or a quota error must never block registration itself.
        return null;
    }
};

const writeRegistrationDraft = (token: string, draft: Omit<RegistrationDraft, 'version' | 'savedAt'>): void => {
    if (token === '') {
        return;
    }
    try {
        window.sessionStorage.setItem(
            registrationDraftKey(token),
            JSON.stringify({ version: REGISTRATION_DRAFT_VERSION, savedAt: Date.now(), ...draft }),
        );
    } catch {
        // Same: a draft that cannot be saved is not worth failing over.
    }
};

const clearRegistrationDraft = (token: string): void => {
    if (token === '') {
        return;
    }
    try {
        window.sessionStorage.removeItem(registrationDraftKey(token));
    } catch {
        // Nothing to do — the draft dies with the tab regardless.
    }
};

const MemberRegistration = ({ payload }: { payload: KioskPayload }) => {
    const plans = Array.isArray(payload.data?.plans) ? payload.data?.plans : [];
    const flags = payload.data?.registrationFlowFlags || {};
    const firstPlan = plans[0]?.id ? String(plans[0].id) : '';
    const [form, setForm] = useState({
        first_name: '',
        last_name: '',
        email: '',
        phone: '',
        date_of_birth: '',
        gender: '',
        address_line_1: '',
        address_line_2: '',
        city: '',
        county: '',
        postcode: '',
        country: 'United Kingdom',
        emergency_contact_name: '',
        emergency_contact_phone: '',
        membership_plan_id: firstPlan,
    });
    const [emailVerified, setEmailVerified] = useState(false);
    const [verificationSent, setVerificationSent] = useState(false);
    const [photoData, setPhotoData] = useState('');
    const [fingerprints, setFingerprints] = useState<string[]>([]);
    const [fingerprintGuide, setFingerprintGuide] = useState<RegistrationFingerprintGuide>(initialRegistrationFingerprintGuide);
    const [status, setStatus] = useState<{ tone: string; message: string } | null>(null);
    const [handoff, setHandoff] = useState<AnyRecord | null>(null);
    const [existingMember, setExistingMember] = useState<AnyRecord | null>(null);
    const [fingerprintDuplicate, setFingerprintDuplicate] = useState<AnyRecord | null>(null);
    const [busy, setBusy] = useState(false);

    const [registrationResult, setRegistrationResult] = useState<AnyRecord | null>(null);
    // Set while a new member who gave no fingerprint at sign-up is asked for one.
    const [registrationEnrolmentToken, setRegistrationEnrolmentToken] = useState('');
    const [payment, setPayment] = useState<RegistrationPayment | null>(null);
    const cardReader = useCardReaderPayment(payload);
    const [marketingConsent, setMarketingConsent] = useState(false);
    const [waiverAccepted, setWaiverAccepted] = useState(false);
    /*
     * "Renew automatically?" — null until they answer.
     *
     * Kept apart from the form because it is not a field on the member: it
     * decides whether Stripe is asked to keep the card, which happens when the
     * payment is created, so it has to be answered before the pay button.
     */
    const [autoRenew, setAutoRenew] = useState<boolean | null>(null);
    // The payload flag, not payload.settings — getKioskSettings applies no
    // defaults, so the settings key is absent on a gym that never saved kiosk
    // settings while requireWaiverForGym() still returns true.
    const waiverRequired = payload.data?.requireWaiver !== false;
    const [paymentNotice, setPaymentNotice] = useState<{ tone: string; message: string } | null>(null);
    const [step, setStep] = useState(1);
    const registrationHomeUrl = String(payload.routes?.home || payload.routes?.checkIn || '/').trim() || '/';

    const resetRegistrationState = (clearRegistrationResult = true) => {
        setForm({
            first_name: '',
            last_name: '',
            email: '',
            phone: '',
            date_of_birth: '',
            gender: '',
            address_line_1: '',
            address_line_2: '',
            city: '',
            county: '',
            postcode: '',
            country: 'United Kingdom',
            emergency_contact_name: '',
            emergency_contact_phone: '',
            membership_plan_id: firstPlan,
        });
        setEmailVerified(false);
        setVerificationSent(false);
        setAutoRenew(null);
        setPhotoData('');
        setFingerprints([]);
        setFingerprintGuide(initialRegistrationFingerprintGuide());
        setStatus(null);
        setHandoff(null);
        setExistingMember(null);
        setFingerprintDuplicate(null);
        if (clearRegistrationResult) {
            setRegistrationResult(null);
        }
        setBusy(false);
        setStep(1);
        setPayment(null);
        setPaymentNotice(null);
        setMarketingConsent(false);
        setWaiverAccepted(false);
        clearRegistrationDraft(String(payload.token || ''));
    };

    // Restore a half-finished registration once, on mount. A reload — a deploy
    // landing, the idle reload, a stray gesture — must not cost the member the
    // address they just typed on an on-screen keyboard.
    const draftRestored = useRef(false);
    useEffect(() => {
        if (draftRestored.current) {
            return;
        }
        draftRestored.current = true;
        const params = new URLSearchParams(window.location.search);
        const paymentStatus = String(params.get('payment_status') || '');
        const draft = readRegistrationDraft(String(payload.token || ''), paymentStatus !== '');
        if (draft) {
            setForm((current) => ({ ...current, ...draft.form }));
            setStep(Math.max(1, Number(draft.step) || 1));
            setEmailVerified(Boolean(draft.emailVerified));
            if (typeof draft.autoRenew === 'boolean') {
                setAutoRenew(draft.autoRenew);
            }
            setWaiverAccepted(Boolean(draft.waiverAccepted));
            if (draft.handoff && typeof draft.handoff === 'object') {
                // The handoff QR is minted once per plan; re-minting it against
                // the same registration would leave a stale session behind.
                setHandoff(draft.handoff);
            }
            if (draft.payment) {
                setPayment(draft.payment);
            }
        }

        /*
         * Stripe returns the member here with the outcome in the query string.
         * Nothing read it, so a card that had already been charged was thrown
         * away and submit filed the member as owing at reception instead — the
         * gym takes the money twice. Read after the draft so a fresh return
         * always wins, and strip the params so a reload cannot replay them.
         */
        if (paymentStatus === '') {
            return;
        }

        const clean = new URL(window.location.href);
        for (const key of ['payment_status', 'payment_provider', 'payment_token', 'membership_plan_id']) {
            clean.searchParams.delete(key);
        }
        window.history.replaceState({}, '', clean.toString());

        const returnedPlanId = String(params.get('membership_plan_id') || '');
        if (returnedPlanId !== '') {
            setForm((current) => ({ ...current, membership_plan_id: returnedPlanId }));
        }

        const PAYMENT_STEP = 4;

        if (paymentStatus === 'cancelled') {
            setPayment(null);
            setStep(PAYMENT_STEP);
            setPaymentNotice({ tone: 'error', message: 'Payment cancelled. Nothing has been charged — you can try again, or pay at reception.' });

            return;
        }

        const token = String(params.get('payment_token') || '');
        if (paymentStatus === 'success' && token !== '') {
            setPayment({
                provider: String(params.get('payment_provider') || 'stripe'),
                token,
                planId: returnedPlanId,
            });
            setStep(PAYMENT_STEP);
            setPaymentNotice({ tone: 'success', message: 'Payment received. Finishing your registration…' });
        }
    }, [payload.token]);

    /*
     * Someone leaving the form takes their details with them.
     *
     * Home, "Go to sign in" and the fingerprint returns all went home with the
     * draft still in sessionStorage, so the next person to open Register got
     * the last visitor's name, email, phone and address back. The flag keeps a
     * late state change (the email poll, say) from writing the draft back
     * while the next screen is still loading.
     *
     * Not once a card has been charged. The draft is the only thing holding
     * that payment, and Home stays tappable when the automatic submit fails:
     * clearing it left the card charged and nobody registered. Kept, the next
     * time Register is opened it comes back and finishes the registration.
     *
     * Unless the server has answered that paid submit with "already
     * registered". That is what a retry gets when the first attempt timed out
     * here but went through there, and such a draft can never be finished: the
     * email cannot be changed once the card is taken. Kept, it came back for
     * every later visitor with the last person's name and email, and neither
     * Home nor "Go to sign in" could clear it. The ref outlives "Try different
     * details", which only hides the notice.
     */
    const draftAbandoned = useRef(false);
    const paidDraftAlreadyRegistered = useRef(false);
    const abandonDraft = useCallback(() => {
        if (payment && !paidDraftAlreadyRegistered.current) {
            return;
        }
        draftAbandoned.current = true;
        clearRegistrationDraft(String(payload.token || ''));
    }, [payload.token, payment]);

    // Photos and fingerprints are deliberately left out: they are large, and a
    // biometric template has no business outliving the page that captured it.
    useEffect(() => {
        if (!draftRestored.current || draftAbandoned.current || registrationResult) {
            return;
        }
        writeRegistrationDraft(String(payload.token || ''), {
            form,
            step,
            emailVerified,
            autoRenew,
            waiverAccepted,
            handoff,
            payment,
        });
    }, [form, step, emailVerified, autoRenew, waiverAccepted, handoff, payment, registrationResult, payload.token]);

    useEffect(() => {
        if (!fingerprintDuplicate) return;
        const homeUrl = String(payload.routes?.home || payload.routes?.checkIn || '').trim();
        if (!homeUrl) return;
        const timer = window.setTimeout(() => { abandonDraft(); kioskGo(homeUrl); }, 3500);
        return () => window.clearTimeout(timer);
    }, [fingerprintDuplicate]);

    useOwnsIdleTimeout();

    // The countdown itself runs in RegistrationIdleGuard, so its ticks do not
    // re-render this form.
    const returnHomeWhenIdle = useLatestCallback(() => {
        resetRegistrationState();
        kioskGo(registrationHomeUrl);
    });

    useEffect(() => {
        // The fingerprint scans keep their own clock; the countdown home
        // starts once they are done.
        if (!registrationResult || registrationEnrolmentToken !== '') {
            return;
        }

        const timer = window.setTimeout(() => {
            kioskGo(registrationHomeUrl);
        }, REGISTRATION_SUCCESS_RETURN_MS);

        return () => window.clearTimeout(timer);
    }, [registrationHomeUrl, registrationResult, registrationEnrolmentToken]);

    // Stable, so the memoised fields below only re-render when their own value
    // changes.
    const update = useCallback((key: string, value: string) => {
        setForm((current) => ({ ...current, [key]: value }));
        setHandoff(null);
        setExistingMember(null);
        setRegistrationResult(null);
        // A different address has not been proved, whatever the last one did.
        if (key === 'email') {
            setEmailVerified(false);
            setVerificationSent(false);
            paidDraftAlreadyRegistered.current = false;
        }
    }, []);
    // Every field carries its form key as `name`, so they all share this.
    const updateField = useCallback((event: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => {
        update(event.target.name, event.target.value);
    }, [update]);
    const updateDateOfBirth = useCallback((value: string) => update('date_of_birth', value), [update]);

    /*
     * A gym that prices women and men differently sells a plan for each, so
     * there the answer is required: it decides which plans step 4 offers. At
     * every other gym the question is still on the form but may be left blank.
     */
    const gymHasGenderedPlans = hasGenderedPlans(plans);
    const visiblePlans = useMemo(
        () => plansForAudience(plans, audienceForGender(form.gender)),
        [plans, form.gender],
    );

    /*
     * The form opens on the first plan in the list. Once the answer to the
     * gender question narrows that list, a plan picked before the answer can
     * end up hidden, so move the selection onto a plan that is still on screen.
     */
    useEffect(() => {
        const stillOffered = visiblePlans.some((plan: AnyRecord) => String(plan.id) === String(form.membership_plan_id));
        if (stillOffered) {
            return;
        }

        const replacement = visiblePlans[0]?.id ? String(visiblePlans[0].id) : '';
        if (replacement !== String(form.membership_plan_id)) {
            setForm((current) => ({ ...current, membership_plan_id: replacement }));
        }
    }, [visiblePlans, form.membership_plan_id]);

    const selectedPlan = visiblePlans.find((plan: AnyRecord) => String(plan.id) === String(form.membership_plan_id));
    const selectedPlanPrice = Number(selectedPlan?.price || 0);
    const registrationPaymentOptions = payload.paymentOptions?.registration || {};
    const cardPaymentEnabled = Boolean(registrationPaymentOptions.card_present_enabled || registrationPaymentOptions.stripe_enabled);
    const cardReaderEnabled = Boolean(registrationPaymentOptions.card_reader_enabled);
    const goCardlessHandoffEnabled = Boolean(registrationPaymentOptions.gocardless_handoff_enabled);
    const payAtReceptionEnabled = registrationPaymentOptions.pay_at_reception_enabled !== false;
    const hasPaidPlan = selectedPlanPrice > 0;
    const canSubmitRegistration = !hasPaidPlan || payAtReceptionEnabled;

    const showExistingMember = (details: AnyRecord | null, fallback: string) => {
        const message = extractMessage(details, fallback);
        setExistingMember({
            ...(details || {}),
            message,
            sign_in_url: details?.sign_in_url || payload.routes?.checkIn || payload.routes?.home || payload.routes?.registration || '',
        });
        setHandoff(null);
        setRegistrationResult(null);
        setStatus({ tone: 'info', message });
    };

    const resetExistingMember = () => {
        setExistingMember(null);
        setStatus(null);
    };

    /*
     * Email the member a link to tap.
     *
     * Sent as they leave step 1 rather than when they reach the plans: filling
     * in an address and an emergency contact takes a minute or two, which is
     * exactly the time the email needs to arrive and be opened. By the time
     * they are choosing a plan it has usually already been tapped.
     *
     * Quiet on purpose — `announce` is false for that automatic send, so a
     * member who is typing is not interrupted by a status line about an email
     * they have not looked at yet.
     */
    const sendVerificationLink = async (announce = true) => {
        const email = form.email.trim();
        if (!flags.email_otp_required || email === '') {
            return;
        }

        if (announce) {
            setBusy(true);
            setStatus(null);
        }

        try {
            const data = await requestJson(payload, '/register/member/email-verification', { email }, { skipHub: true });
            setVerificationSent(true);
            if (data.verified === true) {
                setEmailVerified(true);
            }
            if (announce) {
                setStatus({ tone: 'success', message: extractMessage(data, 'Email sent. Open it on your phone and tap the button.') });
            }
        } catch (error) {
            const details = existingMemberDetails(payloadFromError(error));
            if (details) {
                showExistingMember(details, error instanceof Error ? error.message : 'This email is already registered.');
                return;
            }
            if (announce) {
                setStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Unable to send the email.' });
            }
        } finally {
            if (announce) {
                setBusy(false);
            }
        }
    };

    /*
     * Watch for the tap.
     *
     * Nothing about the member's phone can reach this screen, so the screen
     * asks. Stops the moment it is verified, and never runs at a gym that does
     * not ask for verification at all.
     */
    useEffect(() => {
        const email = form.email.trim();
        if (!flags.email_otp_required || emailVerified || email === '' || step < 2 || !!registrationResult) {
            return undefined;
        }

        let cancelled = false;
        const check = async () => {
            try {
                const data = await requestJson(
                    payload,
                    `/register/member/email-verification?email=${encodeURIComponent(email)}`,
                    undefined,
                    { method: 'GET', allowFailurePayload: true, skipHub: true },
                );
                if (cancelled) {
                    return;
                }
                if (data.verified === true) {
                    setEmailVerified(true);
                }
                if (data.sent === false) {
                    // The window ran out while they were filling the form in.
                    setVerificationSent(false);
                }
            } catch {
                // A dropped poll is not worth showing anyone; the next one is
                // a few seconds away.
            }
        };

        void check();
        const timer = window.setInterval(check, EMAIL_VERIFICATION_POLL_MS);

        return () => {
            cancelled = true;
            window.clearInterval(timer);
        };
    }, [flags.email_otp_required, emailVerified, form.email, step, registrationResult, payload]);

    // The camera lives in RegistrationPhotoPanel, which is only on screen for
    // step 1 — mounting it takes the stream and leaving the step lets it go.

    const scanFingerprint = async () => {
        if (busy) {
            return;
        }

        setBusy(true);
        setFingerprintDuplicate(null);
        setStatus({ tone: 'info', message: 'Scanner starting. Keep finger lifted.' });
        try {
            let collected = fingerprints.length >= 3 ? [] : fingerprints.slice(0, 3);
            if (fingerprints.length >= 3) {
                setFingerprints([]);
            }

            while (collected.length < 3) {
                const scanIndex = collected.length;
                const scanNumber = scanIndex + 1;
                let fingerprintCaptured = false;
                let fingerprintCaptureSettled = false;
                let fingerprintReadyNotified = false;
                const startingMessage = `Scan ${scanNumber} of 3: scanner starting. Keep finger lifted.`;
                const notifyFingerprintReady = () => {
                    if (fingerprintReadyNotified || fingerprintCaptured || fingerprintCaptureSettled) {
                        return;
                    }

                    fingerprintReadyNotified = true;
                    (window as any).KioskSounds?.playFingerprintReady?.();
                    setFingerprintGuide({
                        phase: 'ready',
                        activeIndex: scanIndex,
                        message: `Scan ${scanNumber} of 3: Place finger on scanner.`,
                    });
                    setStatus({ tone: 'info', message: 'Place finger on scanner.' });
                };

                setFingerprintGuide({
                    phase: 'initializing',
                    activeIndex: scanIndex,
                    message: startingMessage,
                });
                setStatus({ tone: 'info', message: startingMessage });

                const fingerprintCapture = captureFingerprint(payload, () => {
                    fingerprintCaptured = true;
                    (window as any).KioskSounds?.playFingerprintCaptured?.();
                    setFingerprintGuide({
                        phase: 'captured',
                        activeIndex: scanIndex,
                        message: `Scan ${scanNumber} captured. Raise finger.`,
                    });
                    setStatus({ tone: 'success', message: `Scan ${scanNumber} captured. Raise finger.` });
                }, undefined, notifyFingerprintReady).finally(() => {
                    fingerprintCaptureSettled = true;
                });
                void fingerprintCapture.catch(() => undefined);

                const fingerprintReadyDelay = wait(FINGERPRINT_READER_INITIALIZE_DELAY_MS).then(() => {
                    notifyFingerprintReady();
                });

                await Promise.race([fingerprintReadyDelay, fingerprintCapture.then(() => undefined)]);
                const template = await fingerprintCapture;
                const next = [...collected, template].slice(-3);

                setFingerprintGuide({
                    phase: 'checking',
                    activeIndex: scanIndex,
                    message: `Scan ${scanNumber} captured. Checking fingerprint...`,
                });

                if (flags.duplicate_precheck_enabled || next.length >= 2) {
                    const data = await requestJson(payload, '/register/member/fingerprint-precheck', {
                        fingerprint_data: next,
                    }, { allowFailurePayload: true });
                    if (data.existing_member && data.can_register === false) {
                        setFingerprints([]);
                        setFingerprintGuide({
                            phase: 'error',
                            activeIndex: null,
                            message: 'This fingerprint already belongs to another member.',
                        });
                        setFingerprintDuplicate(data);
                        return;
                    }
                    if (data.mixed_finger === true) {
                        (window as any).KioskSounds?.playError?.();
                        setFingerprints([]);
                        setFingerprintGuide({
                            phase: 'error',
                            activeIndex: null,
                            message: extractMessage(data, 'Scans did not match — please use the same finger for all 3 scans and try again.'),
                        });
                        setStatus({ tone: 'error', message: 'Different finger detected. Please restart and use the same finger for all 3 scans.' });
                        return;
                    }
                    if (data.success === false) {
                        throw apiError(extractMessage(data, 'Fingerprint duplicate check failed.'), data, 422);
                    }
                }

                collected = next;
                setFingerprints(collected);
                if (collected.length >= 3) {
                    (window as any).KioskSounds?.playFingerprintAllComplete?.();
                }
                setFingerprintGuide({
                    phase: 'saved',
                    activeIndex: scanIndex,
                    message: collected.length < 3
                        ? `Scan ${scanNumber} of 3 saved. Raise finger for the next scan.`
                        : 'Fingerprint capture 3/3 saved.',
                });
                setStatus({
                    tone: 'success',
                    message: collected.length < 3
                        ? `Fingerprint capture ${collected.length}/3 saved. Raise finger for the next scan.`
                        : 'Fingerprint capture 3/3 saved.',
                });

                if (collected.length < 3) {
                    await wait(REGISTRATION_FINGERPRINT_RELEASE_DELAY_MS);
                }
            }
        } catch (error) {
            const details = existingMemberDetails(payloadFromError(error));
            if (details) {
                setFingerprints([]);
                setFingerprintGuide({
                    phase: 'error',
                    activeIndex: null,
                    message: 'This fingerprint already belongs to another member.',
                });
                setFingerprintDuplicate(details);
                return;
            }
            // Only an empty reader sends a half-filled registration home.
            // A finger the reader turned away keeps the form and says so:
            // this used to throw away the whole registration in silence.
            const captureOutcome = fingerprintCaptureOutcome(error);
            if (captureOutcome === 'nobody_there') {
                setFingerprintGuide(initialRegistrationFingerprintGuide());
                setStatus(null);
                if (redirectToKioskHome(payload)) {
                    abandonDraft();
                }
                return;
            }
            if (captureOutcome === 'unreadable') {
                (window as any).KioskSounds?.playError?.();
                setFingerprintGuide({
                    phase: 'error',
                    activeIndex: null,
                    message: FINGERPRINT_UNREADABLE_MESSAGE,
                });
                setStatus({ tone: 'error', message: FINGERPRINT_UNREADABLE_MESSAGE });
                return;
            }
            setFingerprintGuide({
                phase: 'error',
                activeIndex: null,
                message: error instanceof Error ? error.message : 'Fingerprint capture failed.',
            });
            setStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Fingerprint capture failed.' });
        } finally {
            setBusy(false);
        }
    };

    // What the registration checks at the end, sent with the payment request
    // so the server can turn the details down before the card is charged.
    const detailsCheckedBeforePayment = () => ({
        first_name: form.first_name,
        last_name: form.last_name,
        phone: form.phone,
        date_of_birth: form.date_of_birth,
        address_line_1: form.address_line_1,
        address_line_2: form.address_line_2,
        city: form.city,
        county: form.county,
        postcode: form.postcode,
        country: form.country,
        emergency_contact_name: form.emergency_contact_name,
        emergency_contact_phone: form.emergency_contact_phone,
    });

    const startPaymentSession = async () => {
        if (existingMember) {
            setStatus({ tone: 'info', message: 'This member already exists. Use the existing account instead of starting a new registration payment.' });
            return;
        }

        if (!cardPaymentEnabled) {
            setStatus({ tone: 'error', message: 'Card payment is not enabled for this gym.' });
            return;
        }

        setBusy(true);
        setStatus(null);
        try {
            const data = await requestJson(payload, '/register/member/payment-session', {
                ...detailsCheckedBeforePayment(),
                provider: 'card_present',
                membership_plan_id: form.membership_plan_id,
                auto_renew: autoRenew === true,
                // Lets the server refuse an email that is already a member
                // before the card is charged.
                email: form.email || undefined,
                // The gym asked for this on step 1 to split its pricing. Send
                // it so the server can refuse a mismatched plan before the
                // card is charged, not after.
                gender: form.gender || null,
            });
            if (data.checkout_url) {
                window.location.assign(String(data.checkout_url));
                return;
            }
            setStatus({ tone: 'success', message: extractMessage(data, 'Payment session created.') });
        } catch (error) {
            const details = existingMemberDetails(payloadFromError(error));
            if (details) {
                showExistingMember(details, error instanceof Error ? error.message : 'This email is already registered.');

                return;
            }
            setStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Unable to start payment.' });
        } finally {
            setBusy(false);
        }
    };

    /*
     * The reader path never leaves this page, so unlike the hosted checkout it
     * has no return trip to survive. A settled payment drops straight into the
     * same `payment` state the Stripe return fills, and the member finishes
     * their registration from where they were standing.
     */
    const startCardReaderRegistrationPayment = async () => {
        if (existingMember) {
            setStatus({ tone: 'info', message: 'This member already exists. Use the existing account instead of starting a new registration payment.' });

            return;
        }

        if (!cardReaderEnabled) {
            setStatus({ tone: 'error', message: 'There is no card reader at this terminal.' });

            return;
        }

        setStatus(null);
        await cardReader.start({
            ...detailsCheckedBeforePayment(),
            purpose: 'registration',
            membership_plan_id: form.membership_plan_id,
            gender: form.gender || null,
            // Decides whether Stripe keeps the card. There is no second chance
            // once the tap has happened.
            auto_renew: autoRenew === true,
            // Kept with the payment so the card can be charged again at the next
            // renewal without asking the member for it a second time. The form
            // holds the two halves of the name separately.
            name: [form.first_name, form.last_name].filter(Boolean).join(' ') || undefined,
            email: form.email || undefined,
        });
    };

    useEffect(() => {
        const readerPayment = cardReader.payment;
        if (!readerPayment?.succeeded) {
            return;
        }

        setPayment({
            provider: 'stripe_reader',
            token: readerPayment.reference,
            planId: String(form.membership_plan_id || ''),
        });
        setPaymentNotice({ tone: 'success', message: 'Payment received. Finishing your registration…' });
        cardReader.clear();
    }, [cardReader.payment?.succeeded, cardReader.payment?.reference]);

    useEffect(() => {
        if (cardReader.error) {
            setStatus({ tone: 'error', message: cardReader.error });
        }
    }, [cardReader.error]);

    const startGoCardlessHandoff = async () => {
        if (existingMember) {
            setStatus({ tone: 'info', message: 'This member already exists. Use the existing account instead of starting a new registration payment.' });
            return;
        }

        if (!goCardlessHandoffEnabled) {
            setStatus({ tone: 'error', message: 'GoCardless handoff is not enabled for this gym.' });
            return;
        }

        const name = `${form.first_name} ${form.last_name}`.trim();
        if (name === '' || !form.email) {
            setStatus({ tone: 'error', message: 'Enter member name and email before starting GoCardless.' });
            return;
        }

        setBusy(true);
        setStatus(null);
        try {
            const data = await requestJson(payload, '/register/member/payment-session', {
                provider: 'gocardless_handoff',
                membership_plan_id: form.membership_plan_id,
                name,
                first_name: form.first_name,
                last_name: form.last_name,
                email: form.email,
                phone: form.phone,
                date_of_birth: form.date_of_birth || null,
                // Direct Debit creates the member from this body. Without
                // gender the member is filed with none, and a gym that prices
                // women and men apart has just asked them for it.
                gender: form.gender || null,
                address_line_1: form.address_line_1,
                address_line_2: form.address_line_2,
                city: form.city,
                county: form.county,
                postcode: form.postcode,
                country: form.country,
                emergency_contact_name: form.emergency_contact_name,
                emergency_contact_phone: form.emergency_contact_phone,
                transactional_consent: true,
                marketing_consent: marketingConsent,
                waiver_accepted: !waiverRequired || waiverAccepted,
            });
            setHandoff(data);
            setStatus({ tone: 'success', message: extractMessage(data, 'GoCardless payment setup is ready.') });
        } catch (error) {
            const details = existingMemberDetails(payloadFromError(error));
            if (details) {
                showExistingMember(details, error instanceof Error ? error.message : 'This email is already registered.');

                return;
            }
            setStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Unable to start GoCardless handoff.' });
        } finally {
            setBusy(false);
        }
    };

    const submit = async () => {
        if (existingMember) {
            setStatus({ tone: 'info', message: 'This member already exists. Use the existing account instead of registering a duplicate.' });
            return;
        }

        // A card captured on the Stripe return settles the plan, so pay-at-
        // reception being switched off is irrelevant in that case.
        const cardPaid = hasPaidPlan
            && payment !== null
            && (payment.planId === '' || payment.planId === String(form.membership_plan_id));

        if (hasPaidPlan && !cardPaid && !payAtReceptionEnabled) {
            setStatus({ tone: 'error', message: 'Payment is not available at reception for this membership.' });
            return;
        }

        setBusy(true);
        setStatus(null);
        try {
            const body: AnyRecord = {
                ...form,
                transactional_consent: true,
                marketing_consent: marketingConsent,
                waiver_accepted: !waiverRequired || waiverAccepted,
                auto_renew: autoRenew === true,
                // Filing an already-charged card as "owes at reception" is what
                // let the gym take the money twice.
                pay_at_reception: hasPaidPlan && !cardPaid && payAtReceptionEnabled,
            };
            if (cardPaid && payment) {
                body.payment_provider = payment.provider;
                body.payment_token = payment.token;
            }
            if (flags.photo_capture_enabled && photoData) {
                body.photo_data = photoData;
            }
            if (flags.fingerprint_collection_enabled) {
                body.fingerprint_data = fingerprints;
            }

            // A gym that asks for email verification has to register against
            // the same place that holds the proof. Everything else may still go
            // to the PC in the gym.
            const data = await requestJson(payload, '/register/member', body, {
                skipHub: Boolean(flags.email_otp_required),
            });
            setRegistrationResult(data);
            setPayment(null);
            resetRegistrationState(false);
            setRegistrationEnrolmentToken(fingerprintEnrolmentTokenFrom(data));
        } catch (error) {
            const details = existingMemberDetails(payloadFromError(error));
            if (details) {
                // See abandonDraft: this draft is now safe to clear on the way out.
                paidDraftAlreadyRegistered.current = cardPaid;
                showExistingMember(details, error instanceof Error ? error.message : 'This member already has an account.');
                return;
            }
            setStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Registration failed.' });
        } finally {
            setBusy(false);
        }
    };

    const captureDetailsValid = (!flags.photo_capture_enabled || !!photoData)
        && (!flags.fingerprint_collection_enabled || fingerprints.length >= 3);
    const waiverOutstanding = waiverRequired && !waiverAccepted;
    const dobTooYoung = !!form.date_of_birth && !dobIsOldEnough(form.date_of_birth);
    const step1Valid = !!form.first_name && !!form.last_name && !!form.email && !!form.phone && !!form.date_of_birth
        && !dobTooYoung
        && (!gymHasGenderedPlans || !!form.gender)
        && !waiverOutstanding
        && captureDetailsValid;
    const step3Valid = !!form.emergency_contact_name && !!form.emergency_contact_phone;

    const goToStep = useLatestCallback((n: number) => { setStep(n); setStatus(null); });
    const step4PlanValid = !!form.membership_plan_id
        && visiblePlans.some((plan: AnyRecord) => String(plan.id) === String(form.membership_plan_id));
    const nextStepDisabled = (step === 1 && !step1Valid) || (step === 3 && !step3Valid);
    const addressCountryLabels = resolveAddressCountryLabels(form.country);
    const addressSummary = [form.address_line_1, form.address_line_2, form.city, form.county, form.postcode, form.country].filter(Boolean).join(', ') || 'Not provided';
    const selectedPlanLabel = selectedPlan?.name || (visiblePlans.length > 0 ? 'Select a plan' : 'No plan available');
    const hasCapturePanels = Boolean(flags.photo_capture_enabled || flags.fingerprint_collection_enabled);
    const showBiometricSidePanel = step === 1 && hasCapturePanels;
    const showAddressGuidancePanel = step === 2;
    const hasSidePanel = showBiometricSidePanel || showAddressGuidancePanel;
    const workspaceGridClass = `react-registration-workspace kreg-workspace ${hasSidePanel ? 'has-side' : ''}`.trim();
    const fpSectionLocked = Boolean(flags.photo_capture_enabled) && !photoData;
    const detailsSectionLocked = !captureDetailsValid;
    const lockedHint = flags.photo_capture_enabled && flags.fingerprint_collection_enabled
        ? 'Take your photo and scan your fingerprint first'
        : flags.photo_capture_enabled
            ? 'Take your photo first'
            : 'Scan your fingerprint first';
    // A card that has already been charged settles the plan, whether or not the
    // gym also lets people pay at reception.
    const cardPaid = hasPaidPlan
        && payment !== null
        && (payment.planId === '' || payment.planId === String(form.membership_plan_id));
    const canCompleteRegistration = canSubmitRegistration || cardPaid;

    /*
     * The renewal question, and whether it is still outstanding.
     *
     * Only asked where the answer is the member's to give: the plan has to
     * renew often enough to be worth asking about, and the gym has to be able
     * to collect automatically at all. The server decides both and sends
     * asks_renewal with the plan.
     */
    const cardIsBeingTaken = cardReaderEnabled || cardPaymentEnabled;
    const planAsksRenewal = Boolean(selectedPlan?.asks_renewal) && cardIsBeingTaken;
    const renewalOutstanding = planAsksRenewal && autoRenew === null;
    const planPeriodLabel = String(selectedPlan?.period_label || 'month');

    // Email verification still owed. The pay button waits for it: money must
    // not be taken for a registration the server will refuse.
    const verificationOutstanding = Boolean(flags.email_otp_required) && !emailVerified;

    /*
     * Step 4 asks the member to open the email on their phone. Finding it and
     * tapping the link takes longer than the countdown, and none of it touches
     * this screen. Hold the countdown off for a few minutes, then let it run,
     * so a kiosk someone walked away from still goes home.
     */
    const waitingForEmailTap = step === 4 && verificationOutstanding && !existingMember;
    const [emailTapWaitOver, setEmailTapWaitOver] = useState(false);
    useEffect(() => {
        setEmailTapWaitOver(false);
        if (!waitingForEmailTap) {
            return undefined;
        }
        const timer = window.setTimeout(() => setEmailTapWaitOver(true), EMAIL_LINK_IDLE_GRACE_MS);

        return () => window.clearTimeout(timer);
    }, [waitingForEmailTap]);

    /*
     * When the screen is allowed to give up and go home.
     *
     * A member standing at the reader with their card out is not idle, and
     * neither is one whose card has already been taken: going home runs
     * resetRegistrationState, which throws away the draft holding the only
     * reference to that payment. Money taken, nobody registered.
     */
    const idlePaused = busy || cardReader.waiting || cardPaid || !!registrationResult
        || (waitingForEmailTap && !emailTapWaitOver);

    /*
     * One way to pay, picked for them.
     *
     * The reader wins wherever there is one: it never leaves this page, so the
     * photo and fingerprints taken on step 1 are still in hand when the payment
     * lands and the registration can finish by itself. The on-screen card page
     * is a redirect to Stripe and loses them, so it is only used where no
     * reader is paired.
     */
    const payMethod: 'none' | 'reader' | 'card' | 'reception' = !hasPaidPlan
        ? 'none'
        : cardReaderEnabled
            ? 'reader'
            : cardPaymentEnabled
                ? 'card'
                : payAtReceptionEnabled
                    ? 'reception'
                    : 'none';
    /*
     * A card or reader payment takes the plan's joining fee as well (the
     * server adds it), so the button shows the whole amount the card is
     * charged. Pay at reception is not charged here, and the bill it leaves
     * at the till is for the plan alone.
     */
    const selectedPlanJoiningFee = Math.max(0, Number(selectedPlan?.joining_fee || 0));
    const cardTakesJoiningFee = payMethod === 'reader' || payMethod === 'card';
    const payLabel = hasPaidPlan && selectedPlan
        ? formatCurrency(
            selectedPlanPrice + (cardTakesJoiningFee ? selectedPlanJoiningFee : 0),
            selectedPlan.currency || 'GBP',
        )
        : '';
    const blockedReason = !step4PlanValid
        ? 'Choose a membership to continue.'
        : waiverOutstanding
            ? 'Go back to Your Details and accept the terms and conditions.'
            : verificationOutstanding
                ? 'Waiting for you to tap the link in your email.'
                : renewalOutstanding
                    ? 'Choose how you would like to renew.'
                    : '';
    const readyToPay = blockedReason === '' && !busy;

    /*
     * Finish by itself once the money is in.
     *
     * The member has already answered everything; making them press one more
     * button after the card is taken is the window in which the idle timer
     * fires and throws away a paid-for registration.
     */
    const autoSubmitted = useRef(false);
    useEffect(() => {
        if (!cardPaid || step !== 4 || busy || registrationResult || existingMember) {
            return;
        }
        if (blockedReason !== '' || autoSubmitted.current) {
            return;
        }
        autoSubmitted.current = true;
        void submit();
    }, [cardPaid, step, busy, registrationResult, existingMember, blockedReason]);

    // A fresh payment deserves a fresh attempt.
    useEffect(() => {
        if (!cardPaid) {
            autoSubmitted.current = false;
        }
    }, [cardPaid]);

    /*
     * Is this email already a member here? Asked as they leave step 1, at
     * every gym, so a duplicate is stopped before a plan is chosen and paid
     * for. The server asks again before any payment starts.
     */
    const emailBelongsToMember = async (): Promise<boolean> => {
        const email = form.email.trim();
        if (email === '') {
            return false;
        }

        try {
            await requestJson(payload, '/register/member/email-check', { email }, { skipHub: true });
        } catch (error) {
            const details = existingMemberDetails(payloadFromError(error));
            if (details) {
                showExistingMember(details, error instanceof Error ? error.message : 'This email is already registered.');

                return true;
            }
        }

        return false;
    };

    // Send the link as they leave step 1, so it is waiting by the time they
    // reach the plans.
    const leaveDetailsStep = async () => {
        setBusy(true);
        const duplicate = await emailBelongsToMember();
        setBusy(false);
        if (duplicate) {
            return;
        }

        if (flags.email_otp_required && !emailVerified && !verificationSent) {
            void sendVerificationLink(false);
        }
        continueForward();
    };

    const startChosenPayment = () => {
        if (payMethod === 'reader') {
            void startCardReaderRegistrationPayment();

            return;
        }
        if (payMethod === 'card') {
            void startPaymentSession();

            return;
        }
        void submit();
    };
    const scanFingerprintLatest = useLatestCallback(scanFingerprint);
    const focusAddressLineOne = () => {
        const target = document.getElementById('registration-address-line-1');
        if (target instanceof HTMLInputElement) {
            target.focus();
        }
    };
    const continueForward = () => {
        if (step < 4 && !nextStepDisabled) {
            goToStep(step + 1);
        }
    };

    const requiredNote = (
        <p className="kreg-note" aria-label="Fields marked with an asterisk are required">
            <RegRequiredMark /> = Required
        </p>
    );
    const statusLine = status ? (
        <p className={`kreg-status is-${status.tone}`} role="status">{status.message}</p>
    ) : null;

    if (fingerprintDuplicate) {
        const homeUrl = String(payload.routes?.home || payload.routes?.checkIn || '#').trim();
        const member = fingerprintDuplicate.member && typeof fingerprintDuplicate.member === 'object' ? fingerprintDuplicate.member as AnyRecord : {};
        const memberName = typeof member.name === 'string' && member.name.trim() ? member.name.trim() : null;
        return (
            <div className="kiosk-react-registration-shell kreg-shell overflow-x-hidden">
                <RegistrationHeader payload={payload} step={step} homeUrl={registrationHomeUrl} onHome={abandonDraft} />
                <main className="kreg-workspace">
                    <section className="kreg-card kreg-form">
                        <div className="kreg-notice" role="status">
                            <div className="kreg-notice-icon"><CircleUserRound /></div>
                            <p className="kreg-notice-eyebrow">Already registered</p>
                            <h2 className="kreg-notice-title">{memberName || 'This fingerprint is already in use'}</h2>
                            <p className="kreg-notice-text">This fingerprint is already linked to an existing account. Taking you to sign in…</p>
                            <div className="kreg-notice-actions">
                                <a href={homeUrl} className="kreg-btn is-primary" onClick={abandonDraft}>
                                    <Home />
                                    Go to sign in
                                </a>
                            </div>
                        </div>
                    </section>
                </main>
                <RegistrationFooter payload={payload} />
            </div>
        );
    }

    if (registrationResult) {
        const pinDelivery = registrationResult.pin_delivery && typeof registrationResult.pin_delivery === 'object'
            ? registrationResult.pin_delivery as AnyRecord
            : {};
        const pinEmailSent = String(pinDelivery.status || '') === 'sent';

        return (
            <div className="kiosk-react-registration-shell kreg-shell overflow-x-hidden">
                <RegistrationHeader payload={payload} step={4} homeUrl={registrationHomeUrl} />
                <main className="kreg-workspace">
                    <section className="kreg-card kreg-form">
                        <div className="kreg-notice" role="status">
                            <div className="kreg-notice-icon is-accent">
                                {pinEmailSent ? <Mail /> : <BadgeCheck />}
                            </div>
                            <p className="kreg-notice-eyebrow">Registration complete</p>
                            <h2 className="kreg-notice-title">
                                {pinEmailSent ? 'Check your email' : 'Please confirm your email address'}
                            </h2>
                            <p className="kreg-notice-text">
                                {pinEmailSent
                                    ? 'Your email is confirmed and your private kiosk PIN has been sent by email.'
                                    : 'Please confirm your email address and you will receive your PIN by email.'}
                            </p>
                            <p className="kreg-notice-text">
                                <strong>Your PIN is never shown on this screen.</strong> This screen will return home shortly.
                            </p>
                            <div className="kreg-notice-actions">
                                <button type="button" onClick={() => kioskGo(registrationHomeUrl)} className="kreg-btn">
                                    <Home /> Home
                                </button>
                                <button type="button" onClick={() => { setRegistrationResult(null); setStep(1); }} className="kreg-btn is-primary">
                                    <UserPlus /> Register another member
                                </button>
                            </div>
                        </div>
                    </section>
                </main>
                <RegistrationFooter payload={payload} />
                {registrationEnrolmentToken !== '' ? (
                    <KioskFingerprintEnrolment
                        key={registrationEnrolmentToken}
                        payload={payload}
                        enrolmentToken={registrationEnrolmentToken}
                        onFinished={() => setRegistrationEnrolmentToken('')}
                    />
                ) : null}
            </div>
        );
    }

    return (
        <div className="kiosk-react-registration-shell kreg-shell overflow-x-hidden">
            <RegistrationIdleGuard paused={idlePaused} onTimeout={returnHomeWhenIdle} />
            <RegistrationHeader payload={payload} step={step} homeUrl={registrationHomeUrl} onStep={goToStep} onHome={abandonDraft} locked={cardPaid} />

            <main className={workspaceGridClass}>
                {showBiometricSidePanel ? (
                    <aside className="kreg-side">
                        {flags.photo_capture_enabled ? (
                            <RegistrationPhotoPanel payload={payload} photoData={photoData} onPhoto={setPhotoData} onStatus={setStatus} />
                        ) : null}
                        {flags.fingerprint_collection_enabled ? (
                            <RegistrationFingerprintPanel
                                number={flags.photo_capture_enabled ? '2' : '1'}
                                locked={fpSectionLocked}
                                busy={busy}
                                capturedCount={fingerprints.length}
                                guide={fingerprintGuide}
                                onScan={scanFingerprintLatest}
                            />
                        ) : null}
                    </aside>
                ) : null}

                {showAddressGuidancePanel ? (
                    <aside className="kreg-side">
                        <section className="kreg-card is-grow">
                            <div className="kreg-card-head">
                                <span className="kreg-badge"><MapPin /></span>
                                <div>
                                    <h2 className="kreg-card-title">Address details</h2>
                                    <p className="kreg-card-sub">Used only for membership records, billing receipts and safety support.</p>
                                </div>
                            </div>
                            <ul className="kreg-info-list">
                                {['Membership records', 'Billing receipts', 'Emergency support'].map((item) => (
                                    <li key={item}><BadgeCheck />{item}</li>
                                ))}
                            </ul>
                        </section>
                    </aside>
                ) : null}

                <section className="kreg-card kreg-form">
                    {existingMember ? (
                        <ExistingMemberNotice details={existingMember} payload={payload} onReset={resetExistingMember} onLeave={abandonDraft} />
                    ) : null}

                    {step === 1 && !existingMember ? (
                        <>
                            <div className="kreg-form-head">
                                <div className="kreg-form-icon">{detailsSectionLocked ? <LockKeyhole /> : <CircleUserRound />}</div>
                                <div>
                                    <h1 className="kreg-form-title">Tell us about yourself</h1>
                                    <p className="kreg-form-sub">{detailsSectionLocked ? lockedHint : 'Complete your details to create your account'}</p>
                                </div>
                            </div>
                            <div className={`kreg-form-body ${detailsSectionLocked ? 'is-locked' : ''}`.trim()}>
                                <div className="kreg-grid">
                                    <RegField label="First name" name="first_name" required disabled={detailsSectionLocked} icon={User} placeholder="Enter your first name" value={form.first_name} onChange={updateField} />
                                    <RegField label="Last name" name="last_name" required disabled={detailsSectionLocked} icon={User} placeholder="Enter your last name" value={form.last_name} onChange={updateField} />
                                    <RegField label="Email address" name="email" required disabled={detailsSectionLocked} icon={Mail} type="email" keyboard="email" placeholder="Enter your email address" value={form.email} onChange={updateField} />
                                    <RegField label="Phone number" name="phone" required disabled={detailsSectionLocked} icon={Phone} type="tel" keyboard="phone" maxLength={20} placeholder="Enter your phone number" value={form.phone} onChange={updateField} />
                                    <DobPicker value={form.date_of_birth} onChange={updateDateOfBirth} className="kreg-span-2" required disabled={detailsSectionLocked} />
                                    <RegSelect className="kreg-span-2" label="Gender" name="gender" required={gymHasGenderedPlans} icon={User} disabled={detailsSectionLocked} value={form.gender} onChange={updateField}>
                                        <option value="">Select gender</option>
                                        <option value="Female">Female</option>
                                        <option value="Male">Male</option>
                                    </RegSelect>
                                </div>
                                {waiverRequired ? (
                                    <button
                                        type="button"
                                        role="checkbox"
                                        aria-checked={waiverAccepted}
                                        disabled={detailsSectionLocked}
                                        className="kreg-terms"
                                        onClick={() => setWaiverAccepted((current) => !current)}
                                    >
                                        <span className="kreg-check">{waiverAccepted ? <Check /> : null}</span>
                                        <span>
                                            I confirm that the information provided is accurate and I agree to the gym's <strong>terms and conditions</strong>.
                                            <RegRequiredMark />
                                        </span>
                                    </button>
                                ) : null}
                            </div>
                            <div className="kreg-actions">
                                <div className="kreg-actions-notes">
                                    {requiredNote}
                                    {dobTooYoung ? (
                                        <p className="kreg-status is-error" role="status">Minimum age to use the gym is {DOB_MINIMUM_AGE}.</p>
                                    ) : statusLine}
                                </div>
                                <button type="button" onClick={() => { void leaveDetailsStep(); }} disabled={!step1Valid || busy} className="kreg-btn is-primary is-continue">
                                    Continue
                                    <ArrowRight />
                                </button>
                            </div>
                        </>
                    ) : null}

                    {step === 2 && !existingMember ? (
                        <>
                            <div className="kreg-form-head">
                                <div className="kreg-form-icon"><MapPin /></div>
                                <div>
                                    <h1 className="kreg-form-title">Where are you located?</h1>
                                    <p className="kreg-form-sub">Add the address we should keep on your membership profile.</p>
                                </div>
                            </div>
                            <div className="kreg-form-body">
                                <div className="kreg-grid">
                                    <RegSelect label="Country / Region" name="country" icon={Globe2} value={form.country} onChange={updateField} aria-label="Country or region">
                                        {ADDRESS_COUNTRY_OPTIONS.map((country) => (
                                            <option key={country} value={country}>{country}</option>
                                        ))}
                                    </RegSelect>
                                    <RegField label={addressCountryLabels.postal} name="postcode" keyboard="alphanumeric" icon={Mail} placeholder={addressCountryLabels.postalPlaceholder} value={form.postcode} onChange={updateField} autoComplete="postal-code" />
                                    <RegField id="registration-address-line-1" className="kreg-span-2" label="Address Line 1" name="address_line_1" keyboard="alphanumeric" icon={Home} placeholder="Building and street" value={form.address_line_1} onChange={updateField} autoComplete="address-line1" />
                                    <RegField className="kreg-span-2" label="Address Line 2" name="address_line_2" keyboard="alphanumeric" icon={Home} placeholder="Apartment, suite, or area" value={form.address_line_2} onChange={updateField} autoComplete="address-line2" />
                                    <RegField label={addressCountryLabels.city} name="city" icon={Building2} placeholder={addressCountryLabels.city} value={form.city} onChange={updateField} autoComplete="address-level2" />
                                    <RegField label={addressCountryLabels.region} name="county" icon={MapPin} placeholder={addressCountryLabels.region} value={form.county} onChange={updateField} autoComplete="address-level1" />
                                </div>
                                <div className="kreg-links">
                                    {addressCountryLabels.findAddressSupported ? (
                                        <button
                                            type="button"
                                            onClick={() => setStatus({ tone: 'info', message: 'Address lookup is not available yet. Please type your address.' })}
                                            className="kreg-link"
                                        >
                                            <Search />
                                            Find Address
                                        </button>
                                    ) : null}
                                    <button type="button" onClick={focusAddressLineOne} className="kreg-link">
                                        Enter manually
                                    </button>
                                </div>
                            </div>
                            <div className="kreg-actions">
                                <button type="button" onClick={() => goToStep(1)} className="kreg-btn">
                                    <ArrowLeft />
                                    Back
                                </button>
                                <div className="kreg-actions-notes">
                                    <p className="kreg-note">Your address is optional.</p>
                                    {statusLine}
                                </div>
                                <button type="button" onClick={continueForward} className="kreg-btn is-primary is-continue">
                                    Continue
                                    <ArrowRight />
                                </button>
                            </div>
                        </>
                    ) : null}

                    {step === 3 && !existingMember ? (
                        <>
                            <div className="kreg-form-head">
                                <div className="kreg-form-icon"><Phone /></div>
                                <div>
                                    <h1 className="kreg-form-title">Emergency contact</h1>
                                    <p className="kreg-form-sub">Provide someone we can contact if you need support during a visit.</p>
                                </div>
                            </div>
                            <div className="kreg-form-body">
                                <div className="kreg-grid">
                                    <RegField label="Contact name" name="emergency_contact_name" required icon={User} placeholder="Full name" value={form.emergency_contact_name} onChange={updateField} />
                                    <RegField label="Contact phone" name="emergency_contact_phone" required icon={Phone} type="tel" keyboard="phone" maxLength={20} placeholder="Phone number" value={form.emergency_contact_phone} onChange={updateField} />
                                </div>
                            </div>
                            <div className="kreg-actions">
                                <button type="button" onClick={() => goToStep(2)} className="kreg-btn">
                                    <ArrowLeft />
                                    Back
                                </button>
                                <div className="kreg-actions-notes">
                                    {requiredNote}
                                    {statusLine}
                                </div>
                                <button type="button" onClick={continueForward} disabled={nextStepDisabled} className="kreg-btn is-primary is-continue">
                                    Continue
                                    <ArrowRight />
                                </button>
                            </div>
                        </>
                    ) : null}

                    {step === 4 && !existingMember ? (
                        <>
                            <div className="kreg-form-head">
                                <div className="kreg-form-icon"><BadgeCheck /></div>
                                <div>
                                    <h1 className="kreg-form-title">Choose your membership</h1>
                                    <p className="kreg-form-sub">Pick a plan and pay to finish signing up.</p>
                                </div>
                            </div>

                            <div className="kreg-confirm">
                                <div className="kreg-scroll">
                                    <p className="kreg-subhead">Membership plan<RegRequiredMark /></p>
                                    {visiblePlans.length > 0 ? visiblePlans.map((plan: AnyRecord) => {
                                        const selected = String(plan.id) === form.membership_plan_id;
                                        const free = Number(plan.price) === 0;
                                        // Only a card or reader payment here
                                        // takes the fee, and only a paid plan
                                        // takes a card. A kiosk with neither
                                        // sends everyone to reception with a
                                        // bill for the plan alone, so it must
                                        // not quote a fee that is never billed.
                                        const joiningFee = free || !cardIsBeingTaken
                                            ? 0
                                            : Math.max(0, Number(plan.joining_fee || 0));
                                        return (
                                            <button
                                                key={plan.id}
                                                type="button"
                                                aria-pressed={selected}
                                                onClick={() => update('membership_plan_id', String(plan.id))}
                                                disabled={cardPaid}
                                                className={`kreg-option ${selected ? 'is-selected' : ''}`.trim()}
                                            >
                                                <span className="kreg-radio" />
                                                <span className="kreg-option-main">
                                                    <span className="kreg-option-title">{plan.name}</span>
                                                    {plan.description ? <span className="kreg-option-sub">{plan.description}</span> : null}
                                                    {joiningFee > 0 ? (
                                                        <span className="kreg-option-sub">Plus a {formatCurrency(joiningFee, plan.currency || 'GBP')} joining fee, paid once</span>
                                                    ) : null}
                                                </span>
                                                <span className="kreg-option-price">
                                                    {free ? 'Free' : formatCurrency(plan.price, plan.currency || 'GBP')}
                                                    {!free && plan.period_label ? <span className="kreg-option-period"> a {String(plan.period_label)}</span> : null}
                                                </span>
                                            </button>
                                        );
                                    }) : (
                                        <div className="kreg-box is-warning">
                                            No membership plans are available. Please ask staff for help.
                                        </div>
                                    )}
                                </div>

                                <div className="kreg-scroll">
                                    {paymentNotice ? (
                                        <p className={`kreg-status is-${paymentNotice.tone}`} role="status">{paymentNotice.message}</p>
                                    ) : null}

                                    {verificationOutstanding ? (
                                        <div className="kreg-box is-waiting">
                                            <p className="kreg-subhead"><Mail /> Check your email</p>
                                            <p className="kreg-box-text">
                                                We sent a link to <strong>{form.email}</strong>. Open it on your phone and tap the button — this screen carries on by itself.
                                            </p>
                                            <button
                                                type="button"
                                                onClick={() => { void sendVerificationLink(); }}
                                                disabled={busy}
                                                className="kreg-link"
                                            >
                                                Send it again
                                            </button>
                                        </div>
                                    ) : null}

                                    {planAsksRenewal ? (
                                        <div className="kreg-box">
                                            <p className="kreg-subhead">Renew your membership automatically?<RegRequiredMark /></p>
                                            <div className="kreg-choice">
                                                <button
                                                    type="button"
                                                    aria-pressed={autoRenew === true}
                                                    onClick={() => setAutoRenew(true)}
                                                    disabled={cardPaid}
                                                    className={`kreg-option ${autoRenew === true ? 'is-selected' : ''}`.trim()}
                                                >
                                                    <span className="kreg-radio" />
                                                    <span className="kreg-option-main">
                                                        <span className="kreg-option-title">Yes, renew automatically</span>
                                                        <span className="kreg-option-sub">We take it from this card on the day it is due.</span>
                                                    </span>
                                                </button>
                                                <button
                                                    type="button"
                                                    aria-pressed={autoRenew === false}
                                                    onClick={() => setAutoRenew(false)}
                                                    disabled={cardPaid}
                                                    className={`kreg-option ${autoRenew === false ? 'is-selected' : ''}`.trim()}
                                                >
                                                    <span className="kreg-radio" />
                                                    <span className="kreg-option-main">
                                                        <span className="kreg-option-title">No, I will pay at the gym</span>
                                                        <span className="kreg-option-sub">Pay at the kiosk or reception when your {planPeriodLabel} is up.</span>
                                                    </span>
                                                </button>
                                            </div>
                                        </div>
                                    ) : null}

                                    {/* One line, not a table: they typed this two steps ago and
                                        the column has to leave room for the question above it. */}
                                    <p className="kreg-recap">
                                        <strong>{form.first_name} {form.last_name}</strong>
                                        <span>{form.email}</span>
                                        <span>{form.phone}</span>
                                    </p>

                                    {cardReader.payment && !cardReader.payment.succeeded ? (
                                        <CardReaderPrompt
                                            payment={cardReader.payment}
                                            busy={cardReader.busy || busy}
                                            onCancel={cardReader.cancel}
                                            onRetry={() => {
                                                cardReader.clear();
                                                void startCardReaderRegistrationPayment();
                                            }}
                                            onDismiss={cardReader.clear}
                                        />
                                    ) : null}

                                    {handoff ? (
                                        <div className="kreg-box is-success">
                                            <p className="kreg-subhead">Scan this to set up Direct Debit</p>
                                            {handoff.qr_svg ? (
                                                <div className="kreg-qr" dangerouslySetInnerHTML={{ __html: String(handoff.qr_svg) }} />
                                            ) : null}
                                        </div>
                                    ) : null}

                                    <button
                                        type="button"
                                        role="checkbox"
                                        aria-checked={marketingConsent}
                                        className="kreg-terms is-plain"
                                        onClick={() => setMarketingConsent((current) => !current)}
                                    >
                                        <span className="kreg-check">{marketingConsent ? <Check /> : null}</span>
                                        <span>Email me about offers</span>
                                    </button>
                                </div>
                            </div>

                            <div className="kreg-actions">
                                <button type="button" onClick={() => goToStep(3)} disabled={cardPaid} className="kreg-btn">
                                    <ArrowLeft />
                                    Back
                                </button>
                                <div className="kreg-actions-notes">
                                    {blockedReason !== '' ? (
                                        <p className="kreg-note">{blockedReason}</p>
                                    ) : requiredNote}
                                    {statusLine}
                                </div>
                                {hasPaidPlan && goCardlessHandoffEnabled && !handoff && !cardPaid ? (
                                    <button
                                        type="button"
                                        onClick={startGoCardlessHandoff}
                                        disabled={!readyToPay}
                                        className={payMethod === 'none' ? 'kreg-btn is-primary is-continue' : 'kreg-link'}
                                    >
                                        {payMethod === 'none' ? <QrCode /> : null}
                                        Set up Direct Debit
                                    </button>
                                ) : null}
                                {payMethod !== 'none' && !cardPaid ? (
                                    <>
                                        {payMethod !== 'reception' && payAtReceptionEnabled ? (
                                            <button
                                                type="button"
                                                onClick={submit}
                                                disabled={!readyToPay}
                                                className="kreg-link"
                                            >
                                                Pay at reception
                                            </button>
                                        ) : null}
                                        <button
                                            type="button"
                                            className="kreg-btn is-primary is-continue"
                                            onClick={startChosenPayment}
                                            disabled={!readyToPay || cardReader.busy}
                                        >
                                            {busy || cardReader.busy ? <Loader2 className="animate-spin" /> : <CreditCard />}
                                            {payMethod === 'reader'
                                                ? `Pay ${payLabel} on the reader`
                                                : payMethod === 'card'
                                                    ? `Pay ${payLabel} by card`
                                                    : 'Register - pay at reception'}
                                        </button>
                                    </>
                                ) : null}
                                {payMethod === 'none' && canCompleteRegistration ? (
                                    <button
                                        type="button"
                                        className="kreg-btn is-primary is-continue"
                                        onClick={submit}
                                        disabled={!readyToPay}
                                    >
                                        {busy ? <Loader2 className="animate-spin" /> : <BadgeCheck />}
                                        Complete registration
                                    </button>
                                ) : null}
                                {payMethod === 'none' && !canCompleteRegistration && !(hasPaidPlan && goCardlessHandoffEnabled) ? (
                                    <p className="kreg-note">This membership cannot be paid for at this terminal. Please ask a member of staff.</p>
                                ) : null}
                                {cardPaid ? (
                                    <button
                                        type="button"
                                        className="kreg-btn is-primary is-continue"
                                        onClick={submit}
                                        disabled={busy}
                                    >
                                        {busy ? <Loader2 className="animate-spin" /> : <BadgeCheck />}
                                        Finish
                                    </button>
                                ) : null}
                            </div>
                        </>
                    ) : null}
                </section>
            </main>

            <RegistrationFooter payload={payload} />
        </div>
    );

};

/* Money is summed and discounted in the browser before the server re-checks it,
   so keep every intermediate at 2dp rather than letting float drift reach the
   change calculation. */
const roundMoney = (value: number): number => Math.round((Number(value) || 0) * 100) / 100;

type PosCartLine = {
    key: string;
    product_id?: number;
    membership_plan_id?: number;
    item_type: 'product' | 'membership';
    name: string;
    quantity: number;
    unit_price: number;
};

const posLineKey = (line: Pick<PosCartLine, 'item_type' | 'product_id' | 'membership_plan_id'>): string =>
    `${line.item_type}:${line.product_id ?? line.membership_plan_id ?? 0}`;

const PosScreen = ({ payload }: { payload: KioskPayload }) => {
    const products: AnyRecord[] = Array.isArray(payload.data?.products) ? payload.data.products : [];
    const categories: AnyRecord[] = Array.isArray(payload.data?.categories) ? payload.data.categories : [];
    const plans: AnyRecord[] = Array.isArray(payload.data?.membershipPlans) ? payload.data.membershipPlans : [];
    // The gym's own currency. Every price on this screen was shown in pounds
    // whatever the gym traded in, while the sale was recorded in its currency.
    const currency = String(payload.gym?.currency || 'GBP').toUpperCase();

    const [tab, setTab] = useState<'products' | 'plans' | 'recalls'>('products');
    const [categoryId, setCategoryId] = useState<string>('');
    const [query, setQuery] = useState('');
    const [barcode, setBarcode] = useState('');
    const [cart, setCart] = useState<PosCartLine[]>([]);
    const [customer, setCustomer] = useState<AnyRecord | null>(null);
    const [memberQuery, setMemberQuery] = useState('');
    const [memberResults, setMemberResults] = useState<AnyRecord[]>([]);
    const [paymentMethod, setPaymentMethod] = useState<'cash' | 'card'>('cash');
    const [tendered, setTendered] = useState('');
    const [discountAmount, setDiscountAmount] = useState('');
    const [discountType, setDiscountType] = useState<'fixed' | 'percentage'>('fixed');
    const [recalls, setRecalls] = useState<AnyRecord[]>([]);
    const [recall, setRecall] = useState<AnyRecord | null>(null);
    const [renewMembershipId, setRenewMembershipId] = useState(0);
    const [status, setStatus] = useState<{ tone: string; message: string } | null>(null);
    const [busy, setBusy] = useState(false);
    const [lastSale, setLastSale] = useState<AnyRecord | null>(null);

    /*
     * Staff press "Pay & Renew" in the admin membership page and
     * MembershipController bounces them here with ?renew_membership_id=, because
     * access is only restored once the payment is recorded. Nothing read it, so
     * they landed on an empty basket — and worse, a sale without that id skips
     * posStoreTransaction's renewal branch and falls through to createMembership:
     * the member is charged, a DUPLICATE membership row is written, and the
     * expired one is never extended.
     */
    const renewalPrefilled = useRef(false);
    useEffect(() => {
        if (renewalPrefilled.current) {
            return;
        }
        renewalPrefilled.current = true;

        const requested = Number(new URLSearchParams(window.location.search).get('renew_membership_id') || 0);
        if (!Number.isFinite(requested) || requested <= 0) {
            return;
        }

        void (async () => {
            try {
                const data = await requestJson(
                    payload,
                    `/pos/renewal-context/${encodeURIComponent(String(requested))}`,
                    undefined,
                    { method: 'GET' },
                );
                const item = (data?.item && typeof data.item === 'object' ? data.item : null) as AnyRecord | null;
                if (!item) {
                    throw new Error('That membership cannot be renewed here.');
                }

                setRenewMembershipId(requested);
                setCustomer((data.customer && typeof data.customer === 'object' ? data.customer : null) as AnyRecord | null);
                setCart([{
                    key: `membership:${Number(item.membership_plan_id)}`,
                    membership_plan_id: Number(item.membership_plan_id),
                    item_type: 'membership',
                    name: String(item.name || 'Membership renewal'),
                    quantity: 1,
                    unit_price: Number(item.unit_price || 0),
                }]);
                setTab('products');
            } catch (error) {
                setStatus({
                    tone: 'error',
                    message: error instanceof Error ? error.message : 'Could not load that renewal.',
                });
            }
        })();
    }, [payload]);

    /*
     * Money already owed. A member who picks "pay at reception" — during kiosk
     * sign-in renewal or member registration — leaves behind a pending
     * transaction that only the POS can finalise. Without this list that money
     * is never collected: nothing else in the kiosk can reach those rows.
     */
    const loadRecalls = useCallback(async () => {
        try {
            const data = await requestJson(payload, '/pos/pending-recalls?limit=100', undefined, { method: 'GET' });
            setRecalls(Array.isArray(data?.transactions) ? data.transactions : []);
        } catch {
            // A POS that can still sell is more useful than one that refuses to
            // load because the recall list was unreachable.
        }
    }, [payload]);

    useEffect(() => { void loadRecalls(); }, [loadRecalls]);

    const filteredProducts = useMemo(() => {
        const normalized = query.trim().toLowerCase();

        return products.filter((product) => {
            if (categoryId !== '' && String(product.product_category_id ?? '') !== categoryId) {
                return false;
            }
            if (normalized === '') {
                return true;
            }

            return String(product.name || '').toLowerCase().includes(normalized)
                || String(product.sku || '').toLowerCase().includes(normalized)
                || String(product.barcode || '').toLowerCase().includes(normalized);
        });
    }, [products, query, categoryId]);

    /*
     * At a gym that prices women and men differently, staff see the plans the
     * member attached to the sale can actually buy. With nobody attached, or a
     * member whose gender the gym never recorded, the whole list stays on
     * screen — staff at the desk are never left without something to sell.
     */
    const customerAudience = audienceForGender(customer?.gender);
    const visiblePlans = useMemo(() => plansForAudience(plans, customerAudience), [plans, customerAudience]);

    const recallTotal = recall ? roundMoney(Number(recall.total_amount || 0)) : 0;
    const subtotal = recall
        ? recallTotal
        : roundMoney(cart.reduce((sum, line) => sum + (line.unit_price * line.quantity), 0));
    // Staff discretion at the desk: a fixed amount off, or a percentage of the
    // basket. Never below zero, and the server re-checks both.
    const discountEntered = recall ? 0 : Number(discountAmount || 0);
    const discountValue = !Number.isFinite(discountEntered) || discountEntered <= 0
        ? 0
        : discountType === 'percentage'
            ? roundMoney(subtotal * (Math.min(100, discountEntered) / 100))
            : roundMoney(Math.min(subtotal, discountEntered));
    // What goes to the server. For a percentage it reads discount_amount as
    // the percent, so sending the money above made 10% off 50.00 into 5% off.
    const discountSent = discountType === 'percentage' ? Math.min(100, discountEntered) : discountValue;
    const total = roundMoney(Math.max(0, subtotal - discountValue));
    const tenderedAmount = Number(tendered || 0);
    const change = paymentMethod === 'cash' && Number.isFinite(tenderedAmount) ? roundMoney(tenderedAmount - total) : 0;
    // Cash must cover the sale before it can be rung up; card is authorised by the reader.
    const sellsMembership = cart.some((line) => line.item_type === 'membership');
    const canComplete = (recall !== null || cart.length > 0) && !busy && (paymentMethod === 'card' || change >= 0) && (recall !== null || !sellsMembership || customer !== null);

    const addLine = (line: Omit<PosCartLine, 'key' | 'quantity'>) => {
        const key = posLineKey(line);
        setStatus(null);
        setCart((current) => {
            if (line.item_type === 'membership') {
                /*
                 * The server sells at most one plan per transaction, and it
                 * raises that AFTER the payment has been taken and committed —
                 * there is no outer transaction to roll back — so a second plan
                 * would charge the member and then fail. Swap, never stack.
                 */
                return [
                    ...current.filter((item) => item.item_type !== 'membership'),
                    { ...line, key, quantity: 1 },
                ];
            }

            const existing = current.find((item) => item.key === key);
            if (existing) {
                return current.map((item) => item.key === key ? { ...item, quantity: item.quantity + 1 } : item);
            }

            return [...current, { ...line, key, quantity: 1 }];
        });
    };

    const setQuantity = (key: string, delta: number) => {
        setCart((current) => current.flatMap((line) => {
            if (line.key !== key) {
                return [line];
            }
            const next = line.quantity + delta;
            if (next <= 0) {
                return [];
            }

            return [{ ...line, quantity: line.item_type === 'membership' ? 1 : next }];
        }));
    };

    const removeLine = (key: string) => setCart((current) => current.filter((line) => line.key !== key));

    const scanBarcode = async () => {
        const code = barcode.trim();
        if (code === '') {
            return;
        }
        setBusy(true);
        setStatus(null);
        try {
            const data = await requestJson(payload, `/pos/barcode?barcode=${encodeURIComponent(code)}`, undefined, { method: 'GET' });
            const product = (data?.product && typeof data.product === 'object' ? data.product : null) as AnyRecord | null;
            if (!product) {
                throw new Error('No product matched that barcode.');
            }
            addLine({
                item_type: 'product',
                product_id: Number(product.id),
                name: String(product.name || 'Product'),
                unit_price: Number(product.price || 0),
            });
            setBarcode('');
        } catch (error) {
            setStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Barcode lookup failed.' });
        } finally {
            setBusy(false);
        }
    };

    const searchMember = async () => {
        if (memberQuery.trim().length < 2) {
            return;
        }
        setBusy(true);
        try {
            const data = await requestJson(payload, `/pos/search-member?q=${encodeURIComponent(memberQuery.trim())}`, undefined, { method: 'GET' });
            setMemberResults(Array.isArray(data) ? data : []);
        } catch (error) {
            setStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Member search failed.' });
        } finally {
            setBusy(false);
        }
    };

    const assignCustomer = async (member: AnyRecord) => {
        setMemberResults([]);
        setMemberQuery('');
        setCustomer(member);
        // Pull the fuller record so the basket can show the membership the sale
        // is being put against, not just the name that matched the search.
        try {
            const data = await requestJson(payload, `/pos/customer/${encodeURIComponent(String(member.id))}`, undefined, { method: 'GET' });
            if (data?.customer && typeof data.customer === 'object') {
                setCustomer(data.customer as AnyRecord);
            }
        } catch {
            // The search result is enough to attach the sale; context is a bonus.
        }
    };

    const completeSale = async () => {
        if (!recall && sellsMembership && !customer) {
            // Belt and braces: the server takes the payment before it raises
            // this, so it must never be allowed to reach the server.
            setStatus({ tone: 'error', message: 'Attach the member before selling a membership.' });
            return;
        }
        setBusy(true);
        setStatus(null);
        try {
            const body: AnyRecord = recall
                ? {
                    // The server re-prices from the stored transaction; it only
                    // needs to know how the money arrived.
                    recall_transaction_id: Number(recall.id),
                    payment_method: paymentMethod,
                    amount_tendered: paymentMethod === 'cash' ? tenderedAmount : recallTotal,
                }
                : {
                customer_id: customer ? Number(customer.id) : null,
                renew_membership_id: renewMembershipId > 0 ? renewMembershipId : null,
                items: cart.map((line) => ({
                    product_id: line.product_id ?? null,
                    membership_plan_id: line.membership_plan_id ?? null,
                    item_type: line.item_type,
                    name: line.name,
                    quantity: line.quantity,
                    unit_price: line.unit_price,
                })),
                discount_amount: discountValue > 0 ? discountSent : null,
                discount_type: discountValue > 0 ? discountType : null,
                payment_method: paymentMethod,
                amount_tendered: paymentMethod === 'cash' ? tenderedAmount : total,
            };

            const data = await requestJson(payload, '/pos/transactions', body);
            setLastSale({
                transaction: data?.transaction ?? null,
                total: recall ? recallTotal : total,
                change: paymentMethod === 'cash' ? Math.max(0, change) : 0,
                paymentMethod,
                membershipCreated: Boolean(data?.membership_created),
                membershipRenewed: Boolean(data?.membership_renewed),
                membershipActivated: Boolean(data?.membership_activated),
            });
            setCart([]);
            setCustomer(null);
            setTendered('');
            setDiscountAmount('');
            setDiscountType('fixed');
            setRecall(null);
            setRenewMembershipId(0);
            void loadRecalls();
            setStatus({ tone: 'success', message: extractMessage(data, 'Transaction completed.') });
        } catch (error) {
            setStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Transaction failed.' });
        } finally {
            setBusy(false);
        }
    };

    return (
        <KioskShell
            payload={payload}
            variant="kiosk-shell--content"
            title="Point of sale"
            subtitle="Scan or pick items, attach a member, then take payment."
            footerHint={cart.length > 0 ? `${cart.length} ${cart.length === 1 ? 'line' : 'lines'} · ${formatCurrency(total, currency)}` : undefined}
        >
            <div className="kiosk-split">
                <div className="kiosk-panel">
                    <div className="kiosk-field-row">
                        <div>
                            <label className="kiosk-field-label" htmlFor="pos-barcode">Barcode</label>
                            <div className="flex gap-3">
                                <input
                                    id="pos-barcode"
                                    className="kiosk-input"
                                    {...kioskKeyboardField('scan')}
                                    value={barcode}
                                    onChange={(event) => setBarcode(event.target.value)}
                                    onKeyDown={(event) => { if (event.key === 'Enter') scanBarcode(); }}
                                    placeholder="Scan or type a barcode"
                                />
                                <button type="button" className="kiosk-cta" onClick={scanBarcode} disabled={busy || barcode.trim() === ''} aria-label="Look up barcode">
                                    <ScanBarcode className="h-5 w-5" />
                                </button>
                            </div>
                        </div>
                        <div>
                            <label className="kiosk-field-label" htmlFor="pos-search">Search</label>
                            <input
                                id="pos-search"
                                className="kiosk-input"
                                {...kioskKeyboardField('scan')}
                                value={query}
                                onChange={(event) => setQuery(event.target.value)}
                                placeholder="Search products"
                            />
                        </div>
                    </div>

                    <div className="kiosk-toolbar mt-5">
                        <button type="button" className="kiosk-chip" aria-pressed={tab === 'products'} onClick={() => setTab('products')}>
                            <ShoppingCart className="h-4 w-4" /> Products
                        </button>
                        {plans.length > 0 ? (
                            <button type="button" className="kiosk-chip" aria-pressed={tab === 'plans'} onClick={() => setTab('plans')}>
                                <BadgeCheck className="h-4 w-4" /> Memberships
                            </button>
                        ) : null}
                        {recalls.length > 0 ? (
                            <button type="button" className="kiosk-chip" aria-pressed={tab === 'recalls'} onClick={() => setTab('recalls')}>
                                <ReceiptText className="h-4 w-4" /> Awaiting payment ({recalls.length})
                            </button>
                        ) : null}
                    </div>

                    {tab === 'products' ? (
                        <>
                            {categories.length > 0 ? (
                                <div className="kiosk-toolbar">
                                    <button type="button" className="kiosk-chip" aria-pressed={categoryId === ''} onClick={() => setCategoryId('')}>
                                        All
                                    </button>
                                    {categories.map((category) => (
                                        <button
                                            key={String(category.id)}
                                            type="button"
                                            className="kiosk-chip"
                                            aria-pressed={categoryId === String(category.id)}
                                            onClick={() => setCategoryId(String(category.id))}
                                        >
                                            {String(category.name || 'Category')}
                                        </button>
                                    ))}
                                </div>
                            ) : null}

                            {filteredProducts.length === 0 ? (
                                <div className="kiosk-empty">No products match.</div>
                            ) : (
                                <div className="kiosk-card-grid">
                                    {filteredProducts.map((product) => {
                                        const tracked = Boolean(product.track_inventory);
                                        const stock = Number(product.stock_quantity ?? 0);
                                        const outOfStock = tracked && stock <= 0;

                                        return (
                                            <button
                                                key={String(product.id)}
                                                type="button"
                                                className="kiosk-card"
                                                disabled={outOfStock}
                                                onClick={() => addLine({
                                                    item_type: 'product',
                                                    product_id: Number(product.id),
                                                    name: String(product.name || 'Product'),
                                                    unit_price: Number(product.price || 0),
                                                })}
                                            >
                                                <span className="kiosk-card-title">{String(product.name || 'Product')}</span>
                                                <span className="kiosk-card-price">{formatCurrency(product.price, currency)}</span>
                                                {tracked ? (
                                                    <span className={outOfStock ? 'kiosk-badge kiosk-badge--full' : 'kiosk-badge kiosk-badge--ok'}>
                                                        {outOfStock ? 'Out of stock' : `${stock} in stock`}
                                                    </span>
                                                ) : null}
                                            </button>
                                        );
                                    })}
                                </div>
                            )}
                        </>
                    ) : tab === 'recalls' ? (
                        <div className="kiosk-card-grid">
                            {recalls.map((row) => {
                                const who = String(row.customer?.name || `${row.customer?.first_name || ''} ${row.customer?.last_name || ''}`).trim() || 'Member';

                                return (
                                    <button
                                        key={String(row.id)}
                                        type="button"
                                        className="kiosk-card"
                                        aria-pressed={recall !== null && Number(recall.id) === Number(row.id)}
                                        onClick={() => {
                                            // A recall is priced by the server, so it
                                            // replaces the basket rather than joining it.
                                            setRecall(row);
                                            setCart([]);
                                            setDiscountAmount('');
                                            setStatus(null);
                                        }}
                                    >
                                        <span className="kiosk-card-title">{who}</span>
                                        <span className="kiosk-card-meta">{String(row.transaction_number || '')}</span>
                                        <span className="kiosk-card-meta">{String(row.created_at_human || '')}</span>
                                        <span className="kiosk-card-price">{formatCurrency(row.total_amount, currency)}</span>
                                    </button>
                                );
                            })}
                        </div>
                    ) : (
                        <>
                        {customer === null ? (
                            <div className="kiosk-empty">
                                Find the member first — a membership has to be sold to somebody.
                            </div>
                        ) : null}
                        {customer !== null && visiblePlans.length === 0 && plans.length > 0 ? (
                            <div className="kiosk-empty">
                                No plan matches this member. Every plan here is for the other gender — check the gender on their member record.
                            </div>
                        ) : null}
                        <div className="kiosk-card-grid">
                            {visiblePlans.map((plan) => (
                                <button
                                    key={String(plan.id)}
                                    type="button"
                                    className="kiosk-card"
                                    disabled={customer === null}
                                    onClick={() => addLine({
                                        item_type: 'membership',
                                        membership_plan_id: Number(plan.id),
                                        name: String(plan.name || 'Membership'),
                                        unit_price: Number(plan.price || 0),
                                    })}
                                >
                                    <span className="kiosk-card-title">{String(plan.name || 'Membership')}</span>
                                    <span className="kiosk-card-price">{formatCurrency(plan.price, currency)}</span>
                                </button>
                            ))}
                        </div>
                        </>
                    )}
                </div>

                <div className="kiosk-panel">
                    <div className="kiosk-panel-title"><ReceiptText className="h-5 w-5" /> Basket</div>

                    <label className="kiosk-field-label" htmlFor="pos-member">Member (optional)</label>
                    <div className="flex gap-3">
                        <input
                            id="pos-member"
                            className="kiosk-input"
                            {...kioskKeyboardField('alphanumeric')}
                            value={memberQuery}
                            onChange={(event) => setMemberQuery(event.target.value)}
                            onKeyDown={(event) => { if (event.key === 'Enter') searchMember(); }}
                            placeholder="Find a member"
                        />
                        <button type="button" className="kiosk-cta kiosk-cta--ghost" onClick={searchMember} disabled={busy} aria-label="Search members">
                            <Search className="h-5 w-5" />
                        </button>
                    </div>

                    {memberResults.length > 0 ? (
                        <div className="kiosk-toolbar mt-3">
                            {memberResults.map((member) => (
                                <button key={String(member.id)} type="button" className="kiosk-chip" onClick={() => assignCustomer(member)}>
                                    {String(member.first_name || '')} {String(member.last_name || '')}
                                </button>
                            ))}
                        </div>
                    ) : null}

                    {customer ? (
                        <div className="kiosk-line mt-3">
                            <span>
                                <span className="kiosk-line-name">{String(customer.name || `${customer.first_name || ''} ${customer.last_name || ''}`).trim()}</span>
                                {customer.membership_plan ? <span className="kiosk-line-meta block">{String(customer.membership_plan)}</span> : null}
                            </span>
                            <span className="kiosk-stepper">
                                <button type="button" onClick={() => setCustomer(null)} aria-label="Remove member">
                                    <X className="h-4 w-4" />
                                </button>
                            </span>
                        </div>
                    ) : null}

                    {recall ? (
                        <div className="kiosk-note mt-3">
                            <div className="flex items-center justify-between gap-3">
                                <span>
                                    Collecting {String(recall.transaction_number || 'a pending payment')} for{' '}
                                    {String(recall.customer?.name || 'this member').trim()}
                                </span>
                                <button type="button" className="kiosk-chip" onClick={() => { setRecall(null); setStatus(null); }}>
                                    <X className="h-4 w-4" /> Cancel
                                </button>
                            </div>
                        </div>
                    ) : null}

                    <div className="mt-5 flex flex-col gap-3">
                        {recall ? (
                            (Array.isArray(recall.items) ? recall.items : []).map((item: AnyRecord, index: number) => (
                                <div key={index} className="kiosk-line">
                                    <span className="min-w-0">
                                        <span className="kiosk-line-name">{String(item.name || 'Item')}</span>
                                        <span className="kiosk-line-meta block">{formatCurrency(item.unit_price, currency)} each</span>
                                    </span>
                                    <span className="kiosk-line-meta">x{Number(item.quantity || 1)}</span>
                                    <span className="kiosk-line-amount">
                                        {formatCurrency(Number(item.unit_price || 0) * Number(item.quantity || 1), currency)}
                                    </span>
                                </div>
                            ))
                        ) : cart.length === 0 ? (
                            <div className="kiosk-empty">No items added.</div>
                        ) : cart.map((line) => (
                            <div key={line.key} className="kiosk-line">
                                <span className="min-w-0">
                                    <span className="kiosk-line-name">{line.name}</span>
                                    <span className="kiosk-line-meta block">{formatCurrency(line.unit_price, currency)} each</span>
                                </span>
                                <span className="kiosk-stepper">
                                    <button type="button" onClick={() => setQuantity(line.key, -1)} aria-label={`One fewer ${line.name}`}>
                                        <Minus className="h-4 w-4" />
                                    </button>
                                    <span className="kiosk-stepper-value">{line.quantity}</span>
                                    <button type="button" onClick={() => setQuantity(line.key, 1)} aria-label={`One more ${line.name}`}>
                                        <Plus className="h-4 w-4" />
                                    </button>
                                    <button type="button" onClick={() => removeLine(line.key)} aria-label={`Remove ${line.name}`}>
                                        <Trash2 className="h-4 w-4" />
                                    </button>
                                </span>
                                <span className="kiosk-line-amount">{formatCurrency(line.unit_price * line.quantity, currency)}</span>
                            </div>
                        ))}
                    </div>

                    <div className={recall ? 'hidden' : 'mt-5'}>
                        <label className="kiosk-field-label" htmlFor="pos-discount">Discount (optional)</label>
                        <div className="flex gap-3">
                            <input
                                id="pos-discount"
                                className="kiosk-input"
                                {...kioskKeyboardField('numeric')}
                                value={discountAmount}
                                onChange={(event) => setDiscountAmount(event.target.value)}
                                placeholder={discountType === 'percentage' ? '0%' : formatCurrency(0, currency)}
                            />
                            <div className="kiosk-toolbar mb-0">
                                <button type="button" className="kiosk-chip" aria-pressed={discountType === 'fixed'} onClick={() => setDiscountType('fixed')}>
                                    &pound;
                                </button>
                                <button type="button" className="kiosk-chip" aria-pressed={discountType === 'percentage'} onClick={() => setDiscountType('percentage')}>
                                    %
                                </button>
                            </div>
                        </div>
                    </div>

                    {discountValue > 0 ? (
                        <>
                            <div className="kiosk-line mt-4">
                                <span className="kiosk-line-name">Subtotal</span>
                                <span className="kiosk-line-amount">{formatCurrency(subtotal, currency)}</span>
                            </div>
                            <div className="kiosk-line mt-2">
                                <span className="kiosk-line-name">Discount</span>
                                <span className="kiosk-line-amount">-{formatCurrency(discountValue, currency)}</span>
                            </div>
                        </>
                    ) : null}

                    <div className="kiosk-total">
                        <span>Total</span>
                        <span>{formatCurrency(total, currency)}</span>
                    </div>

                    <div className="kiosk-toolbar mt-5">
                        <button type="button" className="kiosk-chip" aria-pressed={paymentMethod === 'cash'} onClick={() => setPaymentMethod('cash')}>
                            <Wallet className="h-4 w-4" /> Cash
                        </button>
                        <button type="button" className="kiosk-chip" aria-pressed={paymentMethod === 'card'} onClick={() => setPaymentMethod('card')}>
                            <CreditCard className="h-4 w-4" /> Card
                        </button>
                    </div>

                    {paymentMethod === 'cash' ? (
                        <>
                            <label className="kiosk-field-label" htmlFor="pos-tendered">Cash tendered</label>
                            <input
                                id="pos-tendered"
                                className="kiosk-input"
                                {...kioskKeyboardField('numeric')}
                                value={tendered}
                                onChange={(event) => setTendered(event.target.value)}
                                placeholder={formatCurrency(total, currency)}
                            />
                            {tendered.trim() !== '' ? (
                                <div className="kiosk-line mt-3">
                                    <span className="kiosk-line-name">{change >= 0 ? 'Change' : 'Still owed'}</span>
                                    <span className="kiosk-line-amount">{formatCurrency(Math.abs(change), currency)}</span>
                                </div>
                            ) : null}
                        </>
                    ) : null}

                    <button type="button" className="kiosk-cta kiosk-cta--wide mt-5" onClick={completeSale} disabled={!canComplete}>
                        {busy ? <Loader2 className="h-5 w-5 animate-spin" /> : <BadgeCheck className="h-5 w-5" />}
                        Complete sale
                    </button>

                    {lastSale ? (
                        <div className="kiosk-note kiosk-note--success">
                            <div className="flex items-center justify-between gap-3">
                                <span>Paid {formatCurrency(lastSale.total, currency)} by {String(lastSale.paymentMethod)}</span>
                                <button type="button" className="kiosk-chip" onClick={() => setLastSale(null)} aria-label="Dismiss sale summary">
                                    <X className="h-4 w-4" />
                                </button>
                            </div>
                            {lastSale.paymentMethod === 'cash' && Number(lastSale.change) > 0 ? (
                                <div className="mt-2">Change due {formatCurrency(lastSale.change, currency)}</div>
                            ) : null}
                            {lastSale.membershipCreated ? <div className="mt-2">Membership created.</div> : null}
                            {lastSale.membershipRenewed ? <div className="mt-2">Membership renewed.</div> : null}
                            {lastSale.membershipActivated ? <div className="mt-2">Membership activated.</div> : null}
                            {lastSale.transaction?.id ? (
                                <a
                                    className="kiosk-chip mt-3"
                                    href={`/kiosk/${payload.token}/pos/transactions/${Number(lastSale.transaction.id)}/receipt`}
                                    target="_blank"
                                    rel="noopener"
                                >
                                    <ReceiptText className="h-4 w-4" />
                                    Print receipt
                                </a>
                            ) : null}
                        </div>
                    ) : null}

                    {status ? (
                        <div className={`kiosk-note ${status.tone === 'success' ? 'kiosk-note--success' : status.tone === 'error' ? 'kiosk-note--error' : ''}`.trim()}>
                            {status.message}
                        </div>
                    ) : null}
                </div>
            </div>
        </KioskShell>
    );
};

/* Long enough to read the thank-you, short enough that the terminal is
   ready for the next member. */
/**
 * Who just signed out, handed to the feedback screen.
 *
 * Feedback is a separate page load, so it has no idea who the member was — the
 * API accepts member_id and validates it against the gym, but nothing ever sent
 * one, which left "send with my name" promising attribution it could not
 * deliver. Passed through sessionStorage rather than the URL: a member id is
 * personal data and has no business in a query string or a server log, and this
 * way it dies with the tab.
 */
const checkOutMemberKey = (token: string): string => `kiosk:check-out:member:${token}`;

/* The kiosk tab never closes, so a remembered member must not outlive the
   receipt that offered feedback: the receipt counts down 12 s and the form
   takes a minute or two. Anything older belongs to someone who has left. */
const CHECK_OUT_MEMBER_MAX_AGE_MS = 5 * 60 * 1000;

const rememberCheckOutMember = (token: string, member: AnyRecord | null): void => {
    if (token === '') {
        return;
    }
    // Always replace what the last sign-out left. A sign-out without a member
    // id must clear it, not leave the previous member's name in place.
    forgetCheckOutMember(token);
    const id = Number(member?.id ?? 0);
    if (!Number.isFinite(id) || id <= 0) {
        return;
    }
    try {
        window.sessionStorage.setItem(checkOutMemberKey(token), JSON.stringify({
            id,
            name: String(member?.name || '').trim(),
            at: Date.now(),
        }));
    } catch {
        // Attribution is a bonus; never let it break the sign-out itself.
    }
};

const readCheckOutMember = (token: string): AnyRecord | null => {
    if (token === '') {
        return null;
    }
    try {
        const raw = window.sessionStorage.getItem(checkOutMemberKey(token));
        if (!raw) {
            return null;
        }
        const value = JSON.parse(raw) as AnyRecord;
        const age = Date.now() - Number(value?.at ?? 0);
        if (!Number.isFinite(age) || age < 0 || age > CHECK_OUT_MEMBER_MAX_AGE_MS) {
            return null;
        }

        return Number(value?.id) > 0 ? value : null;
    } catch {
        return null;
    }
};

const forgetCheckOutMember = (token: string): void => {
    try {
        window.sessionStorage.removeItem(checkOutMemberKey(token));
    } catch {
        // Nothing to do; it dies with the tab regardless.
    }
};

const FEEDBACK_RETURN_MS = 2500;

const FEEDBACK_CATEGORIES = ['facilities', 'cleanliness', 'staff', 'equipment', 'classes', 'general'];

const FeedbackScreen = ({ payload }: { payload: KioskPayload }) => {
    const [category, setCategory] = useState('');
    const [rating, setRating] = useState(0);
    const [comment, setComment] = useState('');
    const [anonymous, setAnonymous] = useState(true);
    // Read once, then forget: the member belongs to this one visit of the
    // form. Leaving without sending must not hand them to the next person.
    const [signedOutMember] = useState(() => readCheckOutMember(String(payload.token || '')));
    useEffect(() => {
        forgetCheckOutMember(String(payload.token || ''));
    }, [payload.token]);
    const [status, setStatus] = useState<{ tone: string; message: string } | null>(null);
    const [busy, setBusy] = useState(false);
    const [done, setDone] = useState(false);

    const checkOutUrl = String(payload.routes?.checkOut || payload.routes?.home || '');

    const submit = async () => {
        setBusy(true);
        setStatus(null);
        try {
            const data = await requestJson(payload, '/feedback', {
                category,
                rating,
                comment: comment.trim() || null,
                anonymous,
                member_id: anonymous ? null : (signedOutMember?.id ?? null),
            });
            forgetCheckOutMember(String(payload.token || ''));
            setDone(true);
            setStatus({ tone: 'success', message: extractMessage(data, 'Thank you for the feedback.') });
            window.setTimeout(() => {
                if (checkOutUrl !== '') {
                    kioskGo(checkOutUrl);
                }
            }, FEEDBACK_RETURN_MS);
        } catch (error) {
            setStatus({ tone: 'error', message: error instanceof Error ? error.message : 'Feedback failed.' });
        } finally {
            setBusy(false);
        }
    };

    if (done) {
        return (
            <KioskShell
                payload={payload}
                variant="kiosk-shell--content"
                title="Thank you."
                subtitle="Your feedback goes straight to the gym team."
                footerHint="Returning to the sign-out screen"
            >
                <div className="kiosk-stack">
                    <div className="kiosk-panel text-center">
                        <BadgeCheck className="mx-auto h-16 w-16 text-[#006bff]" />
                        <p className="kiosk-card-meta mt-4">{status?.message}</p>
                    </div>
                </div>
            </KioskShell>
        );
    }

    return (
        <KioskShell
            payload={payload}
            variant="kiosk-shell--content"
            title="How was your visit?"
            subtitle="Pick what your feedback is about, rate it, and add anything you would like the team to know."
            footerHint={category === '' ? 'Choose a topic to begin' : undefined}
        >
            <div className="kiosk-stack">
                <div className="kiosk-panel">
                    <div className="kiosk-panel-title"><MessageSquare className="h-5 w-5" /> What is it about?</div>
                    <div className="kiosk-card-grid">
                        {FEEDBACK_CATEGORIES.map((item) => (
                            <button
                                key={item}
                                type="button"
                                className="kiosk-card"
                                aria-pressed={category === item}
                                onClick={() => setCategory(item)}
                            >
                                <span className="kiosk-card-title capitalize">{item.replace('_', ' ')}</span>
                            </button>
                        ))}
                    </div>
                </div>

                <div className="kiosk-panel">
                    <div className="kiosk-panel-title"><Star className="h-5 w-5" /> How would you rate it?</div>
                    <div className="kiosk-stars">
                        {[1, 2, 3, 4, 5].map((value) => (
                            <button
                                key={value}
                                type="button"
                                className="kiosk-star"
                                aria-pressed={rating >= value}
                                aria-label={`${value} out of 5`}
                                onClick={() => setRating(value)}
                            >
                                <Star className="h-12 w-12" fill={rating >= value ? 'currentColor' : 'none'} />
                            </button>
                        ))}
                    </div>

                    <label className="kiosk-field-label mt-6" htmlFor="kiosk-feedback-comment">Anything else? (optional)</label>
                    <textarea
                        id="kiosk-feedback-comment"
                        className="kiosk-input"
                        {...kioskKeyboardField('alphanumeric')}
                        rows={3}
                        value={comment}
                        onChange={(event) => setComment(event.target.value)}
                        placeholder="Tell us more"
                    />

                    {signedOutMember ? (
                        <button
                            type="button"
                            className="kiosk-chip mt-4"
                            aria-pressed={!anonymous}
                            onClick={() => setAnonymous((current) => !current)}
                        >
                            <CircleUserRound className="h-4 w-4" />
                            {anonymous
                                ? 'Sending anonymously'
                                : `Sending as ${String(signedOutMember.name || 'me')}`}
                        </button>
                    ) : null}

                    <button type="button" className="kiosk-cta kiosk-cta--wide mt-5" onClick={submit} disabled={busy || category === '' || rating < 1}>
                        {busy ? <Loader2 className="h-5 w-5 animate-spin" /> : <BadgeCheck className="h-5 w-5" />}
                        Submit feedback
                    </button>

                    {status ? (
                        <div className={`kiosk-note ${status.tone === 'success' ? 'kiosk-note--success' : status.tone === 'error' ? 'kiosk-note--error' : ''}`.trim()}>
                            {status.message}
                        </div>
                    ) : null}
                </div>
            </div>
        </KioskShell>
    );
};

/* Screens the terminal can switch to in place. Anything not listed here —
   POS and classes — stays a real page load. */
const SPA_ROUTE_SCREENS: Record<string, string> = {
    '': 'check-in',
    '/registration': 'registration',
    '/register': 'member-registration',
    '/register/guest': 'guest-registration',
    '/checkout': 'check-out',
    '/feedback': 'feedback',
};

/**
 * A screen fetch that stalls must reject rather than hold the terminal: taps
 * are swallowed while a switch is in flight, so without a deadline a hung
 * request would leave the kiosk under the pending overlay until the browser
 * gave up on its own — minutes, on a dropped connection.
 */
const SCREEN_FETCH_TIMEOUT_MS = 10_000;

/**
 * Set while a terminal is running client-side navigation. Screens that move the
 * member on with window.location.assign go through kioskGo() instead, so they
 * switch in place when they can and navigate for real when they cannot.
 */
let spaNavigate: ((href: string) => boolean) | null = null;

const kioskGo = (href: string): void => {
    if (spaNavigate?.(href)) {
        return;
    }

    window.location.assign(href);
};

const spaTargetFor = (href: string, token: string): { screen: string; url: URL } | null => {
    if (!token) {
        return null;
    }

    let url: URL;
    try {
        url = new URL(href, window.location.href);
    } catch {
        return null;
    }

    if (url.origin !== window.location.origin) {
        return null;
    }

    const base = `/kiosk/${token}`;
    if (!url.pathname.startsWith(base)) {
        return null;
    }

    const screen = SPA_ROUTE_SCREENS[url.pathname.slice(base.length).replace(/\/+$/, '')];

    return screen ? { screen, url } : null;
};

/**
 * The register-flow hrefs the tiles actually emit, built with the same route
 * preferences the tiles use. The payload cache is keyed by screen + query
 * string and every register entry point navigates WITH a query string
 * (?from=checkin, &type=guest), so warming a bare screen name fills a cache
 * key no tap will ever look up.
 */
const kioskWarmTargets = (payload: KioskPayload, token: string): { screen: string; url: URL }[] => {
    const routes = payload.routes ?? {};
    const fromCheckIn = payload.screen === 'check-in' || Boolean(payload.data?.fromCheckIn);
    const registration = fromCheckIn ? routes.registrationFromCheckIn || routes.registration : routes.registration;
    const member = fromCheckIn ? routes.memberRegistrationFromCheckIn || routes.memberRegistration : routes.memberRegistration;
    const guest = fromCheckIn ? routes.guestRegistrationFromCheckIn || routes.guestRegistration : routes.guestRegistration;

    // A sign-out terminal reaches exactly two screens — its own home and the
    // feedback page the receipt offers — so those are what its first tap
    // should find already paid for. The register targets below belong to
    // sign-in and registration terminals, whose links would 404 here anyway.
    const hrefs = payload.screen === 'check-out' || payload.screen === 'feedback'
        ? [
            routes.home || routes.checkOut,
            (payload.settings as AnyRecord | undefined)?.show_feedback_prompt === false ? undefined : routes.feedback,
        ]
        : [
        // Home first: a terminal that booted on a register screen sends its
        // next member back to sign-in, and that switch should already be paid
        // for. On a sign-in boot the key is seeded and the filter skips it.
        routes.home || routes.checkIn,
        registration,
        member,
        guest,
        withQueryParam(guest, 'type', 'guest'),
        withQueryParam(guest, 'type', 'visitor'),
    ];

    const seen = new Set<string>();

    return hrefs.flatMap((href) => {
        const target = href ? spaTargetFor(href, token) : null;
        if (!target) {
            return [];
        }

        const key = `${target.screen}${target.url.search}`;
        if (seen.has(key)) {
            return [];
        }
        seen.add(key);

        return [target];
    });
};

/**
 * Every screen change used to tear the whole application down and build it
 * again: measured on the terminal at 565ms of server time, then 780ms of React
 * starting up before the first pixel. The screens all live in this one bundle
 * already, so switching between them only needs the payload for the next one.
 *
 * Off unless the terminal opts in (Settings → Terminals), and any failure falls
 * back to the ordinary page load rather than stranding the member.
 */
const useKioskScreenRouting = (initial: KioskPayload): { payload: KioskPayload; pending: boolean; navId: number } => {
    const [payload, setPayload] = useState(initial);
    // True only while a switch is waiting on the server (a cache miss), so the
    // member gets immediate feedback instead of a screen that looks dead. A
    // counter underneath: a back press can overlap a tap's fetch, and the
    // first to finish must not drop the overlay while the other is in flight.
    const [pending, setPending] = useState(false);
    const pendingCountRef = useRef(0);
    const enabled = Boolean((initial.settings as AnyRecord | undefined)?.spa_navigation);
    const token = initial.token;
    const busyRef = useRef(false);
    // Payloads already in hand, so a tap paints without waiting on the server.
    // The screen we booted on is seeded, or going Back to it would fetch a copy
    // of what the page already delivered. Sign-in is cached like the rest:
    // painting the member a screen now and the checked-in count a beat later
    // (the quiet revalidation below) beats holding them on an overlay for it.
    const initialKey = `${initial.screen}${typeof window === 'undefined' ? '' : window.location.search}`;
    const cacheRef = useRef(new Map<string, KioskPayload>([[initialKey, initial]]));
    // The cache key currently on screen, so a quiet revalidation that resolves
    // after the member has already moved on repaints nothing.
    const liveKeyRef = useRef(initialKey);
    // Bumped once per navigation, never by a revalidation. The screen is keyed
    // on it, so switching in place still remounts the screen component — the
    // same clean slate a real page load gave timers, overlays and half-typed
    // forms — while a revalidation only freshens props under the member.
    const [navId, setNavId] = useState(0);

    const fetchScreen = useCallback(async (screen: string, search: string): Promise<KioskPayload> => {
        const response = await fetch(`/kiosk/${token}/screen/${screen}${search}`, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            // Rejecting on the deadline hands a stalled switch to the caller's
            // catch — a real page load — instead of a frozen terminal.
            signal: typeof AbortSignal.timeout === 'function' ? AbortSignal.timeout(SCREEN_FETCH_TIMEOUT_MS) : undefined,
        });

        if (!response.ok) {
            throw new Error(`screen payload ${response.status}`);
        }

        const next = normalizePayload(await response.json());
        cacheRef.current.set(`${screen}${search}`, next);

        return next;
    }, [token]);

    const paint = useCallback((next: KioskPayload, target: { screen: string; url: URL }, push: boolean) => {
        if (push) {
            // Self-navigations are routine on a kiosk — every idle return
            // fired while already home is one — and must not stack an
            // identical history entry each time, all day long.
            const method = window.location.href === target.url.href ? 'replaceState' : 'pushState';
            window.history[method]({ kioskScreen: target.screen }, '', target.url.href);
        }

        setPayload(next);
        setNavId((id) => id + 1);
        // The stage is the scroll container; a new screen starts at the top.
        const stage = document.getElementById('kiosk-react-root');
        if (stage) {
            stage.scrollTop = 0;
        }
    }, []);

    const show = useCallback(async (target: { screen: string; url: URL }, push: boolean) => {
        const key = `${target.screen}${target.url.search}`;
        const cached = cacheRef.current.get(key);
        liveKeyRef.current = key;

        if (cached) {
            // Paint from memory, then quietly bring it up to date — the
            // checked-in count and plan prices should not be a screen behind.
            // Keyed on the navigation, not the screen name: two variants of
            // one screen differ only by query string, and a slow revalidation
            // of one must not repaint the other.
            paint(cached, target, push);
            fetchScreen(target.screen, target.url.search)
                .then((fresh) => setPayload((live) => (liveKeyRef.current === key ? fresh : live)))
                .catch(() => undefined);
            return;
        }

        pendingCountRef.current += 1;
        setPending(true);
        try {
            paint(await fetchScreen(target.screen, target.url.search), target, push);
        } finally {
            pendingCountRef.current -= 1;
            if (pendingCountRef.current === 0) {
                setPending(false);
            }
        }
    }, [fetchScreen, paint]);

    /* Warm the screens this terminal can reach, once, just after it settles.
       The exact tile hrefs, not bare screen names: the cache key includes the
       query string, so warming 'registration' while the tile navigates to
       'registration?from=checkin' painted nothing and the first tap always
       paid a full server round trip. Sequential, first hop first, so a member
       who taps straight away is not queueing behind concurrent warm fetches. */
    useEffect(() => {
        if (!enabled) {
            return;
        }

        const warm = window.setTimeout(() => {
            const targets = kioskWarmTargets(initial, token).filter(
                (target) => !cacheRef.current.has(`${target.screen}${target.url.search}`)
            );

            void targets.reduce<Promise<unknown>>(
                (chain, target) => chain.then(() => fetchScreen(target.screen, target.url.search)).catch(() => undefined),
                Promise.resolve()
            );
        }, 400);

        return () => window.clearTimeout(warm);
    }, [enabled, fetchScreen, initial, token]);

    useEffect(() => {
        if (!enabled) {
            return undefined;
        }

        // A navigation requested while another is in flight. Dropping these
        // was right for an impatient double-tap but wrong for the idle timers
        // that HAVE to deliver the member home — the blade layout's backstop
        // reload is suppressed while a React screen owns idling, so a
        // swallowed timer parked the terminal on a register form for good.
        // The latest request wins and runs once the in-flight switch settles.
        let queuedHref: string | null = null;
        // Set once a failed switch has handed the browser a real page load.
        // From then on nothing may paint or navigate in place: pushState does
        // not cancel a provisional load, so painting the queued screen under
        // one would let the FAILED target commit right over it seconds later.
        let fallingBack = false;

        const drainQueued = () => {
            const next = queuedHref;
            queuedHref = null;
            if (next !== null && !fallingBack) {
                navigateTo(next);
            }
        };

        // The failure fallback is a real page load; give it the latest
        // request — the queue's contract must survive the failure too.
        const fallBackTo = (href: string) => {
            fallingBack = true;
            window.location.assign(queuedHref ?? href);
        };

        const navigateTo = (href: string): boolean => {
            const target = spaTargetFor(href, token);
            if (!target) {
                return false;
            }

            if (busyRef.current) {
                queuedHref = href;
                return true;
            }

            busyRef.current = true;
            show(target, true)
                .catch(() => { fallBackTo(href); })
                .finally(() => { busyRef.current = false; drainQueued(); });

            return true;
        };

        const onClick = (event: MouseEvent) => {
            if (event.defaultPrevented || event.button > 0 || event.metaKey || event.ctrlKey) {
                return;
            }

            const link = (event.target instanceof Element) ? event.target.closest('a[href]') : null;
            if (!(link instanceof HTMLAnchorElement) || link.target === '_blank') {
                return;
            }

            if (!spaTargetFor(link.href, token)) {
                return;
            }

            // Handled or queued either way — falling through here turned an
            // impatient second tap into the very full-page reload this hook
            // exists to avoid.
            event.preventDefault();
            navigateTo(link.href);
        };

        const onPopState = () => {
            const target = spaTargetFor(window.location.href, token);
            if (!target) {
                window.location.reload();
                return;
            }

            // The history entry has already changed, so this cannot be
            // queued like a tap — but it holds the busy flag so taps
            // during its fetch are.
            busyRef.current = true;
            show(target, false)
                .catch(() => {
                    if (queuedHref !== null) {
                        fallBackTo(queuedHref);
                    } else {
                        fallingBack = true;
                        window.location.reload();
                    }
                })
                .finally(() => { busyRef.current = false; drainQueued(); });
        };

        spaNavigate = navigateTo;

        document.addEventListener('click', onClick);
        window.addEventListener('popstate', onPopState);

        return () => {
            spaNavigate = null;
            queuedHref = null;
            document.removeEventListener('click', onClick);
            window.removeEventListener('popstate', onPopState);
        };
    }, [enabled, show, token]);

    return { payload, pending, navId };
};

const KioskScreen = ({ payload }: { payload: KioskPayload }) => {
    switch (payload.screen) {
        case 'check-out':
            return <AccessScreen payload={payload} mode="check-out" />;
        case 'registration':
            return <RegistrationLanding payload={payload} />;
        case 'member-registration':
            return <MemberRegistration payload={payload} />;
        case 'guest-registration':
            return <GuestRegistration payload={payload} />;
        case 'classes':
            return <AccessScreen payload={payload} mode="classes" />;
        case 'pos':
            return <PosScreen payload={payload} />;
        case 'feedback':
            return <FeedbackScreen payload={payload} />;
        case 'check-in':
        default:
            return <AccessScreen payload={payload} mode="check-in" />;
    }
};

/* Covers the terminal while the next screen's payload is on the wire: the tap
   gets immediate feedback and the impatient second tap lands here instead of
   escalating anything. Invisible for the first 150ms (see .kiosk-switch-pending)
   so a fast response never flashes a spinner. */
const ScreenSwitchOverlay = () => (
    <OverlayPortal>
        <div className="kiosk-switch-pending fixed inset-0 z-[94] flex items-center justify-center bg-slate-950/45">
            <Loader2 className="h-14 w-14 animate-spin text-white/85" />
        </div>
    </OverlayPortal>
);

const KIOSK_HEARTBEAT_MS = 30000;

/**
 * Tell the gym's server that this terminal is open and showing its options,
 * for the YES/NO on the Terminals page.
 *
 * Only while the page is actually on screen: the Android app going to the
 * background, the tablet sleeping or another app in front all hide the page,
 * and a kiosk nobody can see is not one members can use. Straight to the
 * cloud, never the PC in the gym, because the cloud is what the Terminals
 * page reads.
 */
function useKioskHeartbeat(payload: KioskPayload): void {
    useEffect(() => {
        if (!payload.token || !payload.apiBase) {
            return;
        }

        const beat = (): void => {
            if (document.visibilityState !== 'visible') {
                return;
            }
            requestJson(payload, '/heartbeat', {}, { skipHub: true, timeoutMs: 10000 }).catch(() => {
                // Missing a beat is exactly what the Terminals page is meant
                // to notice; nothing to do about it here.
            });
        };

        const onVisibility = (): void => {
            if (document.visibilityState === 'visible') {
                beat();
            }
        };

        beat();
        const timer = window.setInterval(beat, KIOSK_HEARTBEAT_MS);
        document.addEventListener('visibilitychange', onVisibility);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', onVisibility);
        };
    }, [payload.token, payload.apiBase]);
}

// One keyboard for the whole terminal: it stays out of the way until a field
// that wants it is tapped, so screens without typing never see it.
const KioskApp = ({ payload }: { payload: KioskPayload }) => {
    useKioskTapRescue();
    useKioskCardReaderBridge(payload);
    useKioskHeartbeat(payload);
    const { payload: current, pending, navId } = useKioskScreenRouting(payload);

    // Warm the QR decode path once the boot has settled, so a member's first
    // scan starts decoding immediately instead of hitching on a chunk fetch.
    useEffect(() => {
        if (!payload.methods?.qr_code) {
            return;
        }
        if (typeof window.requestIdleCallback === 'function') {
            const idleId = window.requestIdleCallback(warmQrFrameDecoder, { timeout: 5000 });
            return () => window.cancelIdleCallback(idleId);
        }
        const timer = window.setTimeout(warmQrFrameDecoder, 3000);
        return () => window.clearTimeout(timer);
    }, [payload]);

    return (
        <>
            {/* Keyed per navigation so an in-place switch still mounts the
                screen fresh, exactly as the page load it replaced did. */}
            <KioskScreen key={navId} payload={current} />
            {pending ? <ScreenSwitchOverlay /> : null}
            <KioskKeyboard />
        </>
    );
};

export const mountKioskReact = (mountNode: HTMLElement): void => {
    const payload = parsePayload();
    startCloudWatch(payload.offline);
    const rootNode = mountNode as MountableNode;
    if (!rootNode._kioskReactRoot) {
        rootNode._kioskReactRoot = createRoot(mountNode);
    }

    rootNode._kioskReactRoot.render(<KioskApp payload={payload} />);
};

const mountCurrentKioskReact = (): void => {
    const mountNode = document.getElementById('kiosk-react-root');
    if (mountNode instanceof HTMLElement) {
        mountKioskReact(mountNode);
    }
};

if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mountCurrentKioskReact, { once: true });
    } else {
        mountCurrentKioskReact();
    }
}
