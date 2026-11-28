// @ts-check
import React, { useEffect, useState } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';

/**
 * SessionConflictScreen — full-screen blocker shown when another tab
 * has already claimed this register. Two flavours:
 *
 *  1) "Active elsewhere" — the other session has heartbeated recently.
 *     Cashier sees who's using it (name + browser + IP + age) and can
 *     either Cancel out of the register or Take over (which terminates
 *     the other session). A 5-second confirm guard is applied to the
 *     Take over action to prevent accidental kicks.
 *
 *  2) "You were taken over" — this tab's heartbeat returned 410 because
 *     someone else used Take over against us. The screen shifts to a
 *     read-only "Signed out" state with a Sign in link, since
 *     continuing to use this tab would race against the new owner.
 */
export default function SessionConflictScreen() {
    const status = useStore((s) => s.posSession.status);
    const conflict = useStore(useShallow((s) => s.posSession.conflict));
    const error = useStore((s) => s.posSession.error);
    const staleThreshold = useStore((s) => s.posSession.staleThresholdSeconds);
    const terminationReason = useStore((s) => s.posSession.terminationReason);
    const takeover = useStore((s) => s.posSession.takeover);
    const heartbeat = useStore((s) => s.posSession.heartbeat);
    const kioskMode = useStore((s) => !!s.bootstrap.config?.kioskMode || s.bootstrap.config?.mode === 'kiosk');

    // 5s confirm guard for the takeover button — protects against an
    // accidental tap-and-run when the cashier's just learning the
    // screen. Resets if the cashier changes their mind.
    const [confirming, setConfirming] = useState(false);
    useEffect(() => {
        if (!confirming) return undefined;
        const id = setTimeout(() => setConfirming(false), 5000);
        return () => clearTimeout(id);
    }, [confirming]);

    // Tick once per second so the "5s ago" / "12s ago" age recomputes
    // without spamming the slice. Only runs while the conflict screen
    // is visible.
    const [, setTick] = useState(0);
    useEffect(() => {
        if (status !== 'conflict') return undefined;
        const id = window.setInterval(() => setTick((n) => n + 1), 1000);
        return () => window.clearInterval(id);
    }, [status]);

    // Only a server-CONFIRMED conflict (another live terminal) or a
    // termination (we were taken over) ever blocks the shell. Every
    // other state — idle, checking, active, and crucially 'offline'
    // (we simply couldn't verify) — renders nothing, so a register
    // with no internet boots straight into offline mode instead of a
    // dead-end "couldn't check this register" wall with a take-over
    // button that can't reach the network either.
    if (status !== 'conflict' && status !== 'terminated') return null;

    // Terminated branch: our heartbeat got a 410. Don't show the other
    // session's details (it's the one that kicked us — they don't need
    // to be advertised). Just a clear sign-out CTA.
    if (status === 'terminated') {
        return (
            <div className="pos-react-session-conflict" role="dialog" aria-modal="true" aria-label="Session ended">
                <div className="pos-react-session-conflict__card pos-react-session-conflict__card--terminated">
                    <div className="pos-react-session-conflict__icon" aria-hidden="true">⏹</div>
                    <h1>Signed out elsewhere</h1>
                    <p>
                        Another terminal took over this register
                        {terminationReason === 'takeover' ? ' a moment ago' : ''}.
                        This tab is no longer the active POS — keep ringing
                        sales here and the totals will fall out of sync.
                    </p>
                    <div className="pos-react-session-conflict__actions">
                        <a
                            href={typeof location !== 'undefined' ? location.pathname : '/'}
                            className="pos-react-btn pos-react-btn--primary"
                        >
                            Reload &amp; sign in again
                        </a>
                    </div>
                </div>
            </div>
        );
    }

    // Conflict branch — render the offender's details + the takeover
    // CTA. `error` state piggybacks on the same UI so a transient
    // network blip during claim doesn't drop the cashier into a blank
    // screen.
    const showError = status === 'error';
    const heartbeatAge = conflict?.heartbeat_age_seconds;
    const claimedAge = conflict?.claimed_age_seconds;
    const isStale = !!conflict?.is_stale || (heartbeatAge != null && heartbeatAge >= staleThreshold);

    return (
        <div className="pos-react-session-conflict" role="dialog" aria-modal="true" aria-label="Register in use">
            <div className="pos-react-session-conflict__card">
                <div className="pos-react-session-conflict__icon" aria-hidden="true">🖥️</div>
                <h1>
                    {showError ? 'Couldn\'t check this register' : 'Register is open on another terminal'}
                </h1>

                {showError ? (
                    <p>{error || 'Network problem while checking who has this register. The retry below tries again.'}</p>
                ) : (
                    <p>
                        Two cashiers using the same register at once will race on
                        sales, payments, and CSRF tokens. Take over only if you're
                        sure the other terminal is no longer in use.
                    </p>
                )}

                {!showError && conflict && (
                    <dl className="pos-react-session-conflict__meta">
                        <div>
                            <dt>Signed in as</dt>
                            <dd><strong>{conflict.user_name || 'Unknown cashier'}</strong></dd>
                        </div>
                        <div>
                            <dt>Browser</dt>
                            <dd>{conflict.user_agent || 'Unknown browser'}</dd>
                        </div>
                        {conflict.ip_address && (
                            <div>
                                <dt>IP address</dt>
                                <dd>{conflict.ip_address}</dd>
                            </div>
                        )}
                        <div>
                            <dt>Opened</dt>
                            <dd>{formatAgo(claimedAge)} ago</dd>
                        </div>
                        <div>
                            <dt>Last activity</dt>
                            <dd className={isStale ? 'is-stale' : ''}>
                                {formatAgo(heartbeatAge)} ago
                                {isStale && <span className="pos-react-session-conflict__stale-pill">looks stale</span>}
                            </dd>
                        </div>
                    </dl>
                )}

                <div className="pos-react-session-conflict__actions">
                    {!kioskMode && (
                        <a
                            href="/pos"
                            className="pos-react-btn"
                        >
                            Back to register chooser
                        </a>
                    )}
                    <button
                        type="button"
                        className={`pos-react-btn ${isStale ? 'pos-react-btn--primary' : 'pos-react-btn--danger'}`}
                        onClick={() => {
                            if (confirming) {
                                setConfirming(false);
                                takeover();
                            } else {
                                setConfirming(true);
                            }
                        }}
                    >
                        {confirming
                            ? 'Tap again to confirm takeover'
                            : (isStale ? 'Take over stale session' : 'Take over')}
                    </button>
                </div>

                {showError && (
                    <button
                        type="button"
                        className="pos-react-session-conflict__retry"
                        onClick={() => heartbeat()}
                    >
                        Retry check
                    </button>
                )}

                {kioskMode ? (
                    <p className="pos-react-session-conflict__footnote">
                        Close and reopen the kiosk app if this keeps appearing.
                        This screen is locked to the current register.
                    </p>
                ) : (
                    <p className="pos-react-session-conflict__footnote">
                        Or close this tab and return to the original terminal —
                        you can also disable the React POS in
                        {' '}<a href="/pos/settings/registers">Settings → Registers</a>{' '}
                        to fall back to the classic register.
                    </p>
                )}
            </div>
        </div>
    );
}

function formatAgo(seconds) {
    if (seconds == null) return 'a moment';
    const n = Math.max(0, Number(seconds || 0));
    if (n < 5) return 'just now';
    if (n < 60) return `${n} sec`;
    const m = Math.floor(n / 60);
    if (m < 60) return `${m} min`;
    const h = Math.floor(m / 60);
    return `${h} hr`;
}
