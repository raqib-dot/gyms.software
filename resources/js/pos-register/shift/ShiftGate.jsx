// @ts-check
import React, { useEffect, useState } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import ShiftPinKeypad from './ShiftPinKeypad.jsx';
import { currencySymbol } from '../util/money.js';

/**
 * Shift gate — full-screen sign-in that blocks the register shell when
 * no shift is open or the current shift hasn't been unlocked yet.
 * Mirrors the Livewire register's open/resume/takeover keypad screens
 * (screen.blade.php:114-237) but with all interactions client-side
 * (instant key feedback, no Livewire round-trip per digit).
 *
 * PIN entry goes to shift.submitPin() which posts to the server. The
 * shell ONLY unlocks when the server returns ok:true. Any PIN that
 * doesn't match a registered cashier is rejected.
 *
 * Layout: a premium two-pane terminal sign-in (the pattern Square
 * Register / Toast / Lightspeed use) — a branded gradient pane carrying
 * the wordmark, a live clock, the business + register identity and the
 * connection status, beside a focused keypad pane. The two-pane grid
 * only kicks in on wide landscape screens (the kiosk tablets + owner
 * desktop); narrow / portrait stacks into a single column with the brand
 * collapsed into a compact header.
 */
export default function ShiftGate({ children }) {
    const sessionId = useStore((s) => s.shift?.sessionId);
    const resumeUnlocked = useStore((s) => s.shift?.resumeUnlocked);
    const requiresTakeover = useStore((s) => s.shift?.requiresTakeover);
    const openedByName = useStore((s) => s.shift?.openedByName);
    const gateRequested = useStore((s) => !!s.shift?.gateRequested);

    const config = useStore(useShallow((s) => s.bootstrap?.config));
    // Takeover wins: when the backend returns 409 takeover_required, sessionId
    // on this kiosk is still null (we never had a session) but the gate must
    // switch to the takeover keypad so the cashier can re-submit with
    // mode=takeover. Without this priority the takeover branch is unreachable.
    const mode = requiresTakeover ? 'takeover' : (!sessionId ? 'open' : 'resume');

    // Always gate kiosk-mode shells that haven't been unlocked yet, plus
    // any owner-mode shells that opted in via bootstrap.config.shiftGate.
    const kioskMode = config?.mode === 'kiosk';
    const allowReactGate = !!config?.shiftGate?.enabled || kioskMode;

    // An owner-mode till is not gated on load; "Open shift" in the menu asks
    // for the keypad, and that request can be cancelled.
    const shouldGate = (!resumeUnlocked && !!allowReactGate) || gateRequested;
    if (!shouldGate) return children;

    const cancellable = gateRequested && !(!resumeUnlocked && !!allowReactGate);

    return <ShiftGateOverlay mode={mode} openedByName={openedByName} config={config} cancellable={cancellable} />;
}

/**
 * Live wall-clock. `new Date()` is fine in the app runtime (the Date.now /
 * new Date restriction only applies to Workflow orchestration scripts).
 */
function useNow() {
    const [now, setNow] = useState(() => new Date());
    useEffect(() => {
        const id = window.setInterval(() => setNow(new Date()), 1000);
        return () => window.clearInterval(id);
    }, []);
    return now;
}

/** Reflects browser connectivity so the brand pane can show online/offline. */
function useOnline() {
    const [online, setOnline] = useState(() => (typeof navigator === 'undefined' ? true : navigator.onLine !== false));
    useEffect(() => {
        const up = () => setOnline(true);
        const down = () => setOnline(false);
        window.addEventListener('online', up);
        window.addEventListener('offline', down);
        return () => {
            window.removeEventListener('online', up);
            window.removeEventListener('offline', down);
        };
    }, []);
    return online;
}

function greetingFor(hour) {
    if (hour < 12) return 'Good morning';
    if (hour < 18) return 'Good afternoon';
    return 'Good evening';
}

function BrandPane({ config, online }) {
    const now = useNow();
    const logoUrl = config?.screensaver?.logoUrl || '';
    const businessName = config?.businessName || config?.registerName || 'Point of sale';
    const registerName = config?.registerName || 'Register';
    const registerCode = config?.registerCode || '';

    const time = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    const date = now.toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long' });
    const greeting = greetingFor(now.getHours());

    return (
        <aside className="pos-react-shift-gate__brand" aria-hidden="true">
            <div className="pos-react-shift-gate__brand-top">
                {logoUrl
                    ? <img className="pos-react-shift-gate__logo" src={logoUrl} alt="" draggable="false" decoding="async" />
                    : <span className="pos-react-shift-gate__logo-fallback">{businessName}</span>}
            </div>

            <div className="pos-react-shift-gate__welcome">
                <span className="pos-react-shift-gate__greeting">{greeting}</span>
                <span className="pos-react-shift-gate__clock">{time}</span>
                <span className="pos-react-shift-gate__date">{date}</span>
            </div>

            <div className="pos-react-shift-gate__identity">
                <span className="pos-react-shift-gate__biz">{businessName}</span>
                <span className="pos-react-shift-gate__reg">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                        <rect x="3" y="4" width="18" height="14" rx="2" /><path d="M7 20h10" /><path d="M9 16h6" />
                    </svg>
                    {registerName}
                </span>
                <span className={`pos-react-shift-gate__status${online ? '' : ' pos-react-shift-gate__status--offline'}`}>
                    <span className="pos-react-shift-gate__status-dot" />
                    {online ? 'Online' : 'Offline'}
                    {registerCode && <><span className="pos-react-shift-gate__status-sep">·</span>{registerCode}</>}
                    <span className="pos-react-shift-gate__status-sep">·</span>
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                        <rect x="5" y="11" width="14" height="10" rx="2" /><path d="M8 11V7a4 4 0 0 1 8 0v4" />
                    </svg>
                    Secure sign-in
                </span>
            </div>
        </aside>
    );
}

function ShiftGateOverlay({ mode, openedByName, config, cancellable = false }) {
    const cancelGate = useStore((s) => s.shift?.cancelGate);
    const [pin, setPin] = useState('');
    const [floatAmount, setFloatAmount] = useState('');
    const [note, setNote] = useState('');
    // Bumped on every failed submit so the error banner remounts and replays
    // its shake animation even when the message text is identical.
    const [shakeNonce, setShakeNonce] = useState(0);
    const busy = useStore((s) => s.shift?.busy);
    const error = useStore((s) => s.shift?.error);
    const submitPin = useStore((s) => s.shift?.submitPin);
    const online = useOnline();

    const titles = {
        open: { eyebrow: 'Start of shift', heading: 'Open the register', cta: 'Open shift', sub: 'Count your float and enter your cashier PIN to begin.' },
        resume: { eyebrow: 'Welcome back', heading: 'Sign in to continue', cta: 'Sign in', sub: 'Enter your cashier PIN to pick up where you left off.' },
        takeover: { eyebrow: 'Shift handover', heading: openedByName ? `Take over from ${openedByName}` : 'Take over this shift', cta: 'Take over', sub: 'Enter your PIN to take this register over for your shift.' },
    };
    const t = titles[mode] || titles.open;

    const onSubmit = async () => {
        if (busy) return;
        const ok = await submitPin(mode, { pin, floatAmount, note });
        // On failure the slice sets `error`; clear the PIN field for retry
        // and bump the shake nonce so the banner replays its animation.
        if (!ok) {
            setPin('');
            setShakeNonce((n) => n + 1);
        }
    };

    return (
        <div className="pos-react-shift-gate" role="dialog" aria-modal="true" aria-label={t.heading}>
            <BrandPane config={config} online={online} />

            <div className="pos-react-shift-gate__auth">
                <div className="pos-react-shift-gate__auth-inner">
                    <div className="pos-react-shift-gate__lede">
                        <span className="pos-react-shift-gate__eyebrow">{t.eyebrow}</span>
                        <h1>{t.heading}</h1>
                        <p>{t.sub}</p>
                    </div>

                    {mode === 'takeover' && openedByName && (
                        <div className="pos-react-shift-gate__handover">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                                <circle cx="12" cy="12" r="9" /><path d="M12 8v4" /><path d="M12 16h.01" />
                            </svg>
                            <span>Currently open by <strong>{openedByName}</strong>. Taking over closes their session.</span>
                        </div>
                    )}

                    {mode === 'open' && (
                        <label className="pos-react-shift-gate__field">
                            <span>Opening float</span>
                            <div className="pos-react-shift-gate__field-money">
                                <span className="pos-react-shift-gate__field-prefix">{currencySymbol()}</span>
                                <input
                                    type="number"
                                    inputMode="decimal"
                                    min={0}
                                    step="0.01"
                                    placeholder="0.00"
                                    value={floatAmount}
                                    onChange={(e) => setFloatAmount(e.target.value)}
                                />
                            </div>
                        </label>
                    )}

                    {mode !== 'open' && (
                        <label className="pos-react-shift-gate__field">
                            <span>Session note <span className="pos-react-shift-gate__field-opt">optional</span></span>
                            <input
                                type="text"
                                placeholder="e.g. lunch shift"
                                value={note}
                                onChange={(e) => setNote(e.target.value.slice(0, 80))}
                                maxLength={80}
                            />
                        </label>
                    )}

                    {error && (
                        <div key={shakeNonce} className="pos-react-shift-gate__error" role="alert">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                                <circle cx="12" cy="12" r="9" /><path d="M12 8v4" /><path d="M12 16h.01" />
                            </svg>
                            <span>{error}</span>
                        </div>
                    )}

                    <ShiftPinKeypad
                        value={pin}
                        onChange={setPin}
                        onSubmit={onSubmit}
                        length={6}
                        busy={busy}
                        submitLabel={t.cta}
                    />

                    <div className="pos-react-shift-gate__forgot">
                        {/* Till PINs are set by the person themselves on
                            their profile page. There is no reset by email. */}
                        <a
                            href="/profile#till-pin"
                            target="_blank"
                            rel="noopener noreferrer"
                            className="pos-react-shift-gate__forgot-link"
                        >
                            No till PIN, or forgotten it? Set one on your profile page
                        </a>
                    </div>

                    {cancellable && (
                        <div className="pos-react-shift-gate__forgot">
                            <button
                                type="button"
                                className="pos-react-shift-gate__forgot-link"
                                onClick={() => cancelGate?.()}
                                disabled={busy}
                            >
                                Cancel
                            </button>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
