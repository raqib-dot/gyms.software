// @ts-check
import { postJson } from '../../services/api.js';
import { readCsrfToken } from '../../bootstrap.js';
import { ensureSessionInstanceId } from '../../util/ids.js';

/**
 * posSession slice — multi-tab presence + takeover.
 *
 * Problem: when a cashier has the legacy POS open in one tab and
 * opens the React POS in another (or two React POSes), they race on
 * the shared Laravel session — CSRF tokens get regenerated, cart
 * state forks, payment intents collide. Until now the only mitigation
 * was "switch the toggle off in Settings → Registers".
 *
 * This slice detects the race on boot, surfaces the conflicting
 * terminal (user / IP / browser / last activity), and lets the new
 * tab take over if the existing session is stale or unwanted.
 *
 * Lifecycle:
 *  1. `claim()` runs once after bootstrap. The server either accepts
 *     (status: 'active') or returns 409 with the conflicting session
 *     (status: 'conflict').
 *  2. `heartbeat()` fires every 30s while status is 'active'. The
 *     server's reply carries any conflict that's appeared since, so
 *     we can demote to 'conflict' if a manager takes us over.
 *  3. `takeover()` is invoked from the conflict screen. Terminates
 *     the other session(s) server-side and re-claims for this tab.
 *  4. `release()` fires on pagehide via sendBeacon so the audit trail
 *     shows a clean exit instead of "tab crashed".
 *
 * Status state machine:
 *   idle → checking → active                          (happy path)
 *                  ↘ conflict (other tab is live)
 *                  ↘ terminated (this tab was taken over)
 *                  ↘ error (network — retried on heartbeat)
 *   conflict → active                                 (after takeover)
 */
export function createPosSessionSlice(set, get, _store) {
    let heartbeatTimer = null;
    let releaseBeaconArmed = false;
    const sessionInstanceId = ensureSessionInstanceId();

    return {
        // 'idle' before claim runs; only state the UI keys off of.
        status: 'idle',
        // The OTHER session that's blocking us (when status==='conflict')
        // OR the one that took us over (when status==='terminated').
        conflict: null,
        // Our own session row after a successful claim — used to render
        // "you're signed in from <device>" in the topbar.
        session: null,
        // Server-reported threshold; cached so the takeover UI can say
        // "considered stale after Ns" without hardcoding.
        staleThresholdSeconds: 90,
        // Surface to the conflict UI when network blips happen.
        error: null,
        // Set when we get a 410 telling us we were taken over. UI shows
        // a sticky "you were taken over" banner + sign-out CTA.
        terminationReason: null,
        terminatedAt: null,

        sessionInstanceId() { return sessionInstanceId; },

        async claim() {
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId) return;
            set((s) => { s.posSession.status = 'checking'; s.posSession.error = null; });
            try {
                const res = await postJson(`/pos/register/${registerId}/session/claim`, {
                    session_instance_id: sessionInstanceId,
                    device_id: get().bootstrap?.config?.deviceId || null,
                    mode: get().bootstrap?.config?.mode || 'owner',
                });
                if (res?.ok) {
                    set((s) => {
                        s.posSession.status = 'active';
                        s.posSession.conflict = null;
                        s.posSession.session = res.session || null;
                        s.posSession.staleThresholdSeconds = Number(res.stale_threshold_seconds || 90);
                    });
                    get().posSession.startHeartbeat();
                    get().posSession.armReleaseBeacon();
                }
            } catch (err) {
                // api.js throws an Error with `status` and `payload`
                // on non-2xx responses — `payload` is the parsed JSON
                // body, which carries the conflict/termination details.
                // A NETWORK failure (offline) rejects fetch with no
                // `status` at all.
                const body = err?.payload;
                if (err?.status === 409 && body?.conflict) {
                    // Server-CONFIRMED conflict — another live terminal
                    // holds this register. This is the only failure that
                    // blocks the shell.
                    set((s) => {
                        s.posSession.status = 'conflict';
                        s.posSession.conflict = body.conflict;
                        s.posSession.session = null;
                    });
                    // Even in conflict we ride a slow heartbeat so the
                    // conflict refreshes (e.g., other side closes — we
                    // can transition straight to active).
                    get().posSession.startHeartbeat({ slow: true });
                    return;
                }
                // ANY other failure — offline (no status) or a server
                // hiccup (5xx) — means we simply COULDN'T verify who
                // holds the register. The presence check is an
                // online-only convenience; it must never stop the
                // cashier working. Drop into a benign 'offline' state
                // (which renders no blocking screen) and keep retrying
                // the claim so the moment the connection returns we go
                // active — or surface a real conflict then.
                set((s) => {
                    s.posSession.status = 'offline';
                    s.posSession.error = err?.message || null;
                });
                get().posSession.startClaimRetry();
            }
        },

        async heartbeat() {
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId) return;
            try {
                const res = await postJson(`/pos/register/${registerId}/session/heartbeat`, {
                    session_instance_id: sessionInstanceId,
                    // Piggyback reader-assignment discovery on the heartbeat: the
                    // server replies "unchanged" when this still matches, else
                    // sends the fresh reader binding (no separate poll, no Stripe).
                    terminal_version: get().terminal?.version || null,
                });
                if (res?.ok) {
                    set((s) => {
                        if (s.posSession.status === 'conflict' || s.posSession.status === 'error') {
                            // The blocking session went away on its own —
                            // promote us to active without waiting for a
                            // manual retry.
                            s.posSession.status = 'active';
                        }
                        s.posSession.conflict = res.conflict || null;
                        // If a NEW conflict appeared mid-session (rare —
                        // someone forced a takeover then their tab
                        // crashed before we saw the 410), surface it.
                        if (res.conflict) s.posSession.status = 'conflict';
                        s.posSession.error = null;
                    });
                    // Apply the reader binding the heartbeat carried (present
                    // only when it changed; updates assigned ↔ unassigned live).
                    if (res.terminal) get().terminal?.applyHeartbeat?.(res.terminal);
                }
            } catch (err) {
                // api.js throws an Error with `status` and `payload`
                // on non-2xx responses — `payload` is the parsed JSON
                // body, which carries the conflict/termination details.
                const body = err?.payload;
                if (err?.status === 410) {
                    // A 410 means our row isn't pingable — but only a GENUINE
                    // takeover by ANOTHER terminal ('takeover'/'kiosk_reclaim')
                    // should sign the cashier out. Two benign cases must
                    // instead self-heal by re-claiming, or the till gets
                    // booted for no reason:
                    //   • not_registered — our row is gone (expired, or never
                    //     created for this instance).
                    //   • reason 'release' — OUR OWN pagehide beacon set it.
                    //     On a kiosk/phone `pagehide` fires when the app is
                    //     merely backgrounded or the screen locks, so without
                    //     this every resume showed a false "taken over".
                    const reason = body?.termination_reason || '';
                    if (body?.error === 'not_registered' || reason === 'release') {
                        get().posSession.stopHeartbeat();
                        get().posSession.claim();
                        return;
                    }
                    // Genuine takeover by another terminal — bubble up so the
                    // shell renders the "you were taken over" screen.
                    set((s) => {
                        s.posSession.status = 'terminated';
                        s.posSession.terminationReason = reason || 'takeover';
                        s.posSession.terminatedAt = body?.terminated_at || new Date().toISOString();
                    });
                    get().posSession.stopHeartbeat();
                    return;
                }
                if (err?.status === 409 && body?.conflict) {
                    set((s) => {
                        s.posSession.status = 'conflict';
                        s.posSession.conflict = body.conflict;
                    });
                    return;
                }
                set((s) => { s.posSession.error = err?.message || 'Heartbeat failed.'; });
            }
        },

        async takeover() {
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId) return;
            set((s) => { s.posSession.error = null; });
            try {
                const res = await postJson(`/pos/register/${registerId}/session/takeover`, {
                    session_instance_id: sessionInstanceId,
                    device_id: get().bootstrap?.config?.deviceId || null,
                    mode: get().bootstrap?.config?.mode || 'owner',
                });
                if (res?.ok) {
                    set((s) => {
                        s.posSession.status = 'active';
                        s.posSession.conflict = null;
                        s.posSession.session = res.session || null;
                    });
                    try {
                        const terminated = Number(res.terminated_other_sessions || 0);
                        const msg = terminated > 1
                            ? `Took over from ${terminated} other terminals.`
                            : 'Took over the previous terminal.';
                        get().ui?.toast?.('success', msg, 5000);
                    } catch (_e) {}
                    get().posSession.startHeartbeat();
                    get().posSession.armReleaseBeacon();
                }
            } catch (err) {
                set((s) => {
                    s.posSession.status = 'error';
                    s.posSession.error = err?.message || 'Could not take over the session.';
                });
            }
        },

        startHeartbeat({ slow = false } = {}) {
            get().posSession.stopHeartbeat();
            const intervalMs = slow ? 60_000 : 30_000;
            heartbeatTimer = window.setInterval(() => {
                if (typeof document !== 'undefined' && document.hidden) return;
                get().posSession.heartbeat();
            }, intervalMs);
        },

        /**
         * While we're in the benign 'offline' state (claim couldn't
         * reach the server), keep re-attempting the CLAIM — not the
         * heartbeat, since we never established a session. Re-uses the
         * single timer slot (claim() re-arms the right timer on its
         * next outcome: heartbeat on success, this on another failure).
         * Visibility-gated so a backgrounded kiosk tab doesn't spin.
         */
        startClaimRetry() {
            get().posSession.stopHeartbeat();
            heartbeatTimer = window.setInterval(() => {
                if (typeof document !== 'undefined' && document.hidden) return;
                const st = get().posSession.status;
                if (st === 'offline') {
                    get().posSession.claim();
                }
            }, 60_000);
        },

        /**
         * Nudge an immediate claim retry — wired to the browser's
         * `online` event so reconnecting recovers instantly instead of
         * waiting for the 60s poll. No-op unless we're actually in the
         * unverified 'offline' state.
         */
        retryNow() {
            if (get().posSession.status === 'offline') {
                get().posSession.claim();
            }
        },

        stopHeartbeat() {
            if (heartbeatTimer !== null) {
                window.clearInterval(heartbeatTimer);
                heartbeatTimer = null;
            }
        },

        /**
         * Wire a `pagehide` handler that fires a sendBeacon release on
         * tab close. sendBeacon survives the unload window where a
         * regular fetch would be cancelled. Idempotent — repeated
         * calls don't stack listeners.
         */
        armReleaseBeacon() {
            if (releaseBeaconArmed) return;
            releaseBeaconArmed = true;
            const handler = () => {
                try {
                    const registerId = get().bootstrap?.config?.registerId;
                    if (!registerId) return;
                    if (typeof navigator === 'undefined' || !navigator.sendBeacon) return;
                    const url = `/pos/register/${registerId}/session/release`;
                    // Use a FormData blob so Laravel's CSRF middleware
                    // and Request::input both see the field.
                    const fd = new FormData();
                    fd.append('session_instance_id', sessionInstanceId);
                    // CSRF — read fresh each time so a long-lived tab
                    // that's already rotated tokens still releases.
                    try {
                        const csrf = readCsrfToken();
                        if (csrf) fd.append('_token', csrf);
                    } catch (_e) {}
                    navigator.sendBeacon(url, fd);
                } catch (_e) { /* swallow — best effort */ }
            };
            window.addEventListener('pagehide', handler);
            // Kiosks/phones fire `pagehide` when merely backgrounded (screen
            // lock, app switch), which releases our session row. When we come
            // back to the foreground, ping immediately instead of waiting up
            // to 30s for the next heartbeat — so a backgrounded-then-released
            // session re-claims right away rather than lingering, and we never
            // briefly act on a row the server already marked released.
            window.addEventListener('visibilitychange', () => {
                if (typeof document === 'undefined' || document.hidden) return;
                const st = get().posSession.status;
                if (st === 'active') get().posSession.heartbeat();
                else if (st === 'offline') get().posSession.claim();
            });
        },
    };
}
