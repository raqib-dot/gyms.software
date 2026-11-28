// @ts-check
import React, { useEffect, useRef } from 'react';
import { StoreContext, useStore } from '../hooks/useStore.js';
import { createSyncClient } from '../services/sync.js';
import { recordObservedOrderNumber } from '../services/orderNumber.js';
import { configureCsrfRefresh, scheduleCsrfRefresh } from '../services/api.js';
import { refreshOperationsSummary } from '../services/operationsSummary.js';
import { checkCatalogVersion, CATALOG_WATCH_INTERVAL_MS } from '../services/catalogWatch.js';
import { readSnapshotCache, writeSnapshotCache, clearSnapshotCache } from '../services/snapshotCache.js';
import { attachCartPersistence, loadPersistedCart } from '../services/persistCart.js';
import {
    nativeUpdateBrandingCache,
    onNativePrinterAdopt,
    onNativePrinterScan,
    onNativePrinterStatus,
    onNativePrintEvent,
    onPrintNudge,
} from '../util/nativeBridge.js';
import RegisterShell from './RegisterShell.jsx';
import SessionConflictScreen from './SessionConflictScreen.jsx';

/**
 * Do what the link that opened the till asked for.
 *
 * Staff arrive here from two places that already know what is about to be
 * rung up: the dashboard's low-stock tiles (`?open=products`) and the
 * memberships page's "renew on the till" button
 * (`?renew_membership_id=`). The server resolved both into this object —
 * see App\Services\Pos\PosTillDeepLink — because only it can say whether
 * that membership is this gym's and what its plan costs.
 *
 * Runs once, after the parked cart is restored, and then clears the query
 * string: a renewal must not be added to the basket a second time because
 * someone reloaded the page.
 *
 * @param {{open?: string|null, renewal?: Object|null, problem?: string|null}|null} deepLink
 */
function applyDeepLink(deepLink) {
    if (!deepLink) return;

    const state = window.__POS_REGISTER_STORE__?.getState?.();
    if (!state) return;

    try {
        // The server could not do what the link asked — the membership is not
        // this gym's, or it has no plan on it. Say so; the cashier can still
        // ring the sale up by hand.
        if (deepLink.problem) {
            state.ui?.toast?.('error', String(deepLink.problem), 8000);
        }

        if (deepLink.renewal) {
            state.cart?.startRenewal?.(deepLink.renewal);
            const name = deepLink.renewal?.customer?.name || 'this member';
            state.ui?.toast?.(
                'info',
                `${name}'s renewal is on the sale. Take the payment to restore their access.`,
                7000,
            );
        }

        // "Show me the shop." The catalogue is always on screen, so the useful
        // thing is to clear whatever filter the last cashier left on it.
        if (deepLink.open === 'products') {
            state.catalog?.setSearch?.('');
            state.catalog?.setCategory?.('');
        }
    } catch (_e) { /* a deep link is a convenience; never block the boot */ }

    // Strip the parameters so a reload is an ordinary visit.
    try {
        if (typeof window !== 'undefined' && window.history?.replaceState) {
            window.history.replaceState({}, '', window.location.pathname);
        }
    } catch (_e) { /* ignore */ }
}

export default function RegisterApp({ store, bootstrap }) {
    return (
        <StoreContext.Provider value={store}>
            <BootstrapInit bootstrap={bootstrap}>
                <RegisterShell />
            </BootstrapInit>
        </StoreContext.Provider>
    );
}

function BootstrapInit({ bootstrap, children }) {
    const init = useStore((s) => s.bootstrap.init);
    const ready = useStore((s) => s.bootstrap.ready);
    const setTheme = useStore((s) => s.ui.setTheme);
    const attachSyncClient = useStore((s) => s.offline.attachSyncClient);
    const applySnapshot = useStore((s) => s.catalog.applySnapshot);
    const setLoading = useStore((s) => s.catalog.setLoading);
    const setError = useStore((s) => s.catalog.setError);
    const applyShiftFromSnapshot = useStore((s) => s.shift.applyFromSnapshot);

    const catalogReady = useStore((s) => s.catalog.ready);
    const catalogLoading = useStore((s) => s.catalog.loading);
    const catalogError = useStore((s) => s.catalog.error);
    const pairingRejection = useStore((s) => s.offline.pairingRejection);
    const startedRef = useRef(false);
    // Session-conflict gate — when another terminal has the register
    // or our heartbeat just returned 410 (someone took us over), we
    // must suppress the shell to stop background polls racing against
    // the new owner. 'error' falls through to the shell because the
    // SessionConflictScreen renders its own retry UI for that state.
    const sessionStatus = useStore((s) => s.posSession.status);
    const shouldBlockShellForSession = sessionStatus === 'conflict' || sessionStatus === 'terminated';

    useEffect(() => {
        configureCsrfRefresh(bootstrap?.offlineUrls?.csrfRefresh || '');
        scheduleCsrfRefresh(250);

        const queueRefresh = () => scheduleCsrfRefresh(25);
        const queueVisibleRefresh = () => {
            if (typeof document === 'undefined' || !document.hidden) {
                queueRefresh();
            }
        };

        window.addEventListener('focus', queueRefresh);
        window.addEventListener('pageshow', queueRefresh);
        document.addEventListener('visibilitychange', queueVisibleRefresh);
        const interval = window.setInterval(queueVisibleRefresh, 600000);

        return () => {
            window.removeEventListener('focus', queueRefresh);
            window.removeEventListener('pageshow', queueRefresh);
            document.removeEventListener('visibilitychange', queueVisibleRefresh);
            window.clearInterval(interval);
        };
    }, [bootstrap]);

    useEffect(() => {
        if (!ready) {
            init(bootstrap);
            // Persist theme preference if available
            try {
                if (typeof localStorage !== 'undefined') {
                    const stored = localStorage.getItem('pos.register.theme');
                    if (stored === 'light' || stored === 'dark') {
                        setTheme(stored);
                    }
                }
            } catch (_e) { /* ignore */ }
            // Seed terminal slice from the bootstrap dataset so the topbar
            // shows the assigned reader's label before the first status poll.
            try {
                const seedTerminal = window.__POS_REGISTER_STORE__?.getState?.()?.terminal?.applyFromBootstrap;
                if (seedTerminal) seedTerminal(bootstrap?.stripe);
            } catch (_e) { /* ignore */ }
            // Seed the canonical printer so the topbar printer-status chip
            // shows its name before the first heartbeat refresh.
            try {
                const seedPrinter = window.__POS_REGISTER_STORE__?.getState?.()?.deviceHub?.applyFromBootstrap;
                if (seedPrinter) seedPrinter(bootstrap?.printer);
            } catch (_e) { /* ignore */ }
            // Hear how the native till's own print jobs went, so a receipt
            // that did not print is said on screen.
            try {
                onNativePrintEvent((detail) => {
                    const state = window.__POS_REGISTER_STORE__?.getState?.();
                    state?.deviceHub?.handleNativePrintEvent?.(detail);
                    // A job the server queued has a row there to bring up to date.
                    state?.printJobs?.handleNativePrintEvent?.(detail);
                });
            } catch (_e) { /* ignore */ }
            // What the till app found when asked to look for printers.
            try {
                onNativePrinterScan((detail) => {
                    window.__POS_REGISTER_STORE__?.getState?.()?.deviceHub?.handlePrinterScan?.(detail);
                });
                // How moving a found printer onto this network went, and
                // whether each saved printer answered a connectivity check.
                onNativePrinterAdopt((detail) => {
                    window.__POS_REGISTER_STORE__?.getState?.()?.deviceHub?.handlePrinterAdopt?.(detail);
                });
                onNativePrinterStatus((detail) => {
                    window.__POS_REGISTER_STORE__?.getState?.()?.deviceHub?.handlePrinterStatus?.(detail);
                });
            } catch (_e) { /* ignore */ }
            // The till app does not fetch the server's queued print jobs, so
            // a nudge to print them now is answered by the page.
            try {
                onPrintNudge(() => {
                    window.__POS_REGISTER_STORE__?.getState?.()?.printJobs?.drainServerJobs?.();
                });
            } catch (_e) { /* ignore */ }
            // Attach the F1-F8 quick-keys listener — once. The slice
            // makes attachListener idempotent so StrictMode re-runs are
            // safe; cleanup happens via the closure on unmount.
            try {
                window.__POS_REGISTER_STORE__?.getState?.()?.quickKeys?.attachListener?.();
            } catch (_e) { /* ignore */ }
        }
    }, [bootstrap, init, ready, setTheme]);

    // Detach the quick-keys listener if RegisterApp unmounts (rare —
    // usually the tab closes, but in StrictMode dev it can happen).
    useEffect(() => {
        return () => {
            try {
                window.__POS_REGISTER_STORE__?.getState?.()?.quickKeys?.detachListener?.();
            } catch (_e) { /* ignore */ }
        };
    }, []);

    // Claim the register's active-session slot the moment bootstrap is
    // ready. The slice handles the 409 conflict path internally; this
    // effect is just the kick-off. Runs once per tab — the slice's
    // own status check guards against StrictMode double-mount.
    useEffect(() => {
        if (!ready) return;
        try {
            const state = window.__POS_REGISTER_STORE__?.getState?.();
            if (state?.posSession?.status === 'idle') {
                state.posSession.claim();
            }
        } catch (_e) { /* ignore */ }
    }, [ready]);

    // Stripe Terminal ONLINE/OFFLINE refresh — slow background tick (every 3
    // min) plus on resume and on-demand (modal open / before a payment).
    // Reader ASSIGNMENT now rides the 30s session heartbeat (cheap, no Stripe),
    // so this no longer needs the old 30s Stripe poll. refreshStatus() self-
    // gates on the LIVE assignment, so this runs regardless of whether a reader
    // was assigned at page load (a reader assigned later is still refreshed).
    // Pauses when the tab is hidden.
    useEffect(() => {
        if (!ready) return undefined;
        let handle = null;
        const refresh = () => {
            window.__POS_REGISTER_STORE__?.getState?.()?.terminal?.refreshStatus?.();
        };
        const start = () => {
            if (handle === null) {
                refresh();
                handle = setInterval(refresh, 180000);
            }
        };
        const stop = () => {
            if (handle !== null) { clearInterval(handle); handle = null; }
        };
        const onVisibility = () => {
            if (typeof document === 'undefined') return;
            if (document.hidden) stop(); else start();
        };
        if (typeof document === 'undefined' || !document.hidden) start();
        if (typeof document !== 'undefined') document.addEventListener('visibilitychange', onVisibility);
        return () => {
            stop();
            if (typeof document !== 'undefined') document.removeEventListener('visibilitychange', onVisibility);
        };
    }, [ready]);

    useEffect(() => {
        if (!ready) return undefined;
        if (startedRef.current) return undefined;
        startedRef.current = true;

        const { offlineUrls } = bootstrap;
        if (!offlineUrls?.bootstrap || !offlineUrls?.sync || !offlineUrls?.pull) {
            setError('Register sync URLs missing from bootstrap.');
            return undefined;
        }

        // Seed the offline order-number tracker with the business's latest
        // sale number (server-rendered into the page) so a register that
        // goes offline can continue the sequence from the right place even
        // on a fresh device. Acks below keep it moving as sales sync.
        recordObservedOrderNumber(bootstrap?.registerId, bootstrap?.latestSaleId);

        const sync = createSyncClient({
            bootstrapUrl: offlineUrls.bootstrap,
            syncUrl: offlineUrls.sync,
            pullUrl: offlineUrls.pull,
            onAcks: (acks) => {
                for (const ack of acks) {
                    // Prefer the customer-facing order number (daily "#100" when
                    // enabled) over the raw sale id so the offline tracker
                    // continues the day's sequence, not the all-time row id.
                    const observed = ack?.order_number || ack?.sale_id;
                    if (ack && observed) {
                        recordObservedOrderNumber(bootstrap?.registerId, observed);
                    }
                }
            },
            onConflicts: (conflicts) => {
                const state = window.__POS_REGISTER_STORE__?.getState?.();
                if (!state) return;
                state.offline?.recordConflicts?.(conflicts);
                const toast = state.ui?.toast;
                if (toast) {
                    const count = conflicts.length;
                    const lead = count === 1
                        ? `Sync conflict: ${conflicts[0]?.error || conflicts[0]?.conflict_type || 'event rejected'}`
                        : `${count} sync conflicts — open the sync log to review`;
                    toast('warning', lead, 6500);
                }
            },
            // Most flushes run in the background (coming back online, the
            // heartbeat, the tab returning), so the pending and stuck chips
            // are brought up to date from here rather than by each caller.
            onFlushed: (pending) => {
                const state = window.__POS_REGISTER_STORE__?.getState?.();
                state?.offline?.applyRuntimeState?.({ pending });
                state?.offline?.refreshStuckEvents?.();
            },
        });
        attachSyncClient(sync);

        // Stale-while-revalidate: paint immediately from the last known
        // snapshot so the product grid + cart appear without a network wait
        // on repeat visits. The fresh snapshot below replaces it once it lands.
        const registerId = bootstrap?.registerId;
        const cached = readSnapshotCache(registerId);
        if (cached) {
            applySnapshot(cached, { fromCache: true });
            applyShiftFromSnapshot(cached);
            // Seed the native till's on-disk branding cache from the cached
            // snapshot so a fully OFFLINE boot still prints branded receipts.
            try { nativeUpdateBrandingCache(cached?.receipt || null); } catch (_e) { /* noop */ }
        }

        // Offline-first hydration: pull the persisted outbox (events that were
        // enqueued before the last reload) and the persisted cart blob
        // (in-progress sale UI). Outbox flush below carries the queued events
        // up to the server; cart restoration is purely a UI state recovery.
        const hydratePromise = sync.hydrate?.().catch(() => null) ?? Promise.resolve();
        const hydrateCartPromise = loadPersistedCart(registerId)
            .then((snap) => {
                // A non-empty restored cart implies the cashier was in the
                // middle of a sale when the tab closed / crashed / was
                // evicted. Telling them explicitly avoids the silent-magic
                // feel of items "just appearing" and lets them clear if it's
                // not what they expected.
                if (snap && Array.isArray(snap.lines) && snap.lines.length > 0) {
                    const state = window.__POS_REGISTER_STORE__?.getState?.();
                    state?.cart?.hydrateFromPersisted?.(snap);
                    const lineCount = snap.lines.length;
                    state?.ui?.toast?.(
                        'info',
                        `Restored ${lineCount} item${lineCount === 1 ? '' : 's'} from your previous session.`,
                        6000,
                    );
                }
            })
            .catch(() => null);
        Promise.all([hydratePromise, hydrateCartPromise]).then(() => {
            // Do what the link that opened this page asked for, now that any
            // parked cart is back. Ordered after the restore on purpose: the
            // renewal is ADDED to whatever the cashier already had, and
            // applying it first would let the restore overwrite it.
            applyDeepLink(bootstrap?.deepLink);
            // Once both the outbox and cart are back from IDB, try a flush
            // so any pre-reload events that never reached the server go now.
            const pendingCount = typeof sync.pendingCount === 'function' ? sync.pendingCount() : 0;
            if (pendingCount > 0) {
                const state = window.__POS_REGISTER_STORE__?.getState?.();
                state?.offline?.applyRuntimeState?.({ pending: pendingCount });
            }
            // Parked events go too: one parked while the staff session had
            // expired sends fine now that someone has signed in again.
            if (typeof navigator === 'undefined' || navigator.onLine) {
                sync.flush({ retryParked: true }).catch(() => { /* surfaced via offline slice */ });
            }
        });

        // Persist the cart on every mutation. Returned disposer is cached on
        // the bootstrap singleton (effect's `startedRef` already prevents
        // double-attach in StrictMode).
        const cartUnsubscribe = attachCartPersistence(
            window.__POS_REGISTER_STORE__,
            registerId,
        );

        // Only show the loading state if we DIDN'T paint from cache —
        // otherwise the cache hydration already covers the user.
        setLoading(!cached);
        const deviceLabel = (typeof localStorage !== 'undefined' && localStorage.getItem('pos.register.device_label')) || '';
        // Bootstrap waits for the IDB cursor to hydrate so the server can
        // return a delta snapshot instead of a full one on repeat visits.
        const bootstrapPromise = hydratePromise.then(() => {
            const lastCursor = typeof sync.getCursor === 'function' ? sync.getCursor() : 0;
            return sync.bootstrap(lastCursor, deviceLabel);
        });
        bootstrapPromise
            .then((res) => {
                const snapshot = res?.snapshot || {};
                applySnapshot(snapshot);
                applyShiftFromSnapshot(snapshot);
                // Refresh the native till's branding cache (logo data: URL,
                // company block, paper size) for device-local receipts.
                try { nativeUpdateBrandingCache(snapshot?.receipt || null); } catch (_e) { /* noop */ }
                writeSnapshotCache(registerId, snapshot);
                try {
                    const setPairing = window.__POS_REGISTER_STORE__?.getState?.()?.offline?.setPairing;
                    if (setPairing) setPairing(res?.pairing || null);
                } catch (_e) { /* ignore */ }
            })
            .catch((err) => {
                if (err?.status === 423 && err?.payload?.error === 'device_not_paired') {
                    // Don't show stale cached data behind a pairing-rejection
                    // screen — the user shouldn't see another device's bills.
                    clearSnapshotCache(registerId);
                    try {
                        const setPairingRejection = (window.__POS_REGISTER_STORE__?.getState?.()?.offline?.setPairingRejection);
                        if (setPairingRejection) setPairingRejection({
                            label: err.payload.paired_device_label || '',
                            pairedAt: err.payload.paired_at || '',
                            message: err.payload.message || '',
                        });
                    } catch (_e) { /* ignore */ }
                    setError(null);
                    return;
                }
                // Network error with cached data → keep showing the cache,
                // surface a quieter error so the cashier can keep working.
                if (cached) {
                    try {
                        const toast = window.__POS_REGISTER_STORE__?.getState?.()?.ui?.toast;
                        if (toast) toast('warning', 'Working from cached catalog — couldn\'t refresh.', 5000);
                    } catch (_e) { /* ignore */ }
                    return;
                }
                setError(err?.message || 'Failed to load register data.');
            });

        return () => {
            if (typeof cartUnsubscribe === 'function') cartUnsubscribe();
        };
    }, [ready, bootstrap, attachSyncClient, applySnapshot, applyShiftFromSnapshot, setLoading, setError]);

    // Heartbeat: every 45s, ping /sync with an empty event batch so the
    // server bumps `pos_offline_devices.last_seen_at`. Pauses entirely when
    // the tab is hidden — no point keeping a background tab "warm" — and
    // fires once on resume so the device row reactivates quickly. Flushes
    // any pending outbox events on resume too (a cart that synced offline
    // gets uploaded the moment the cashier returns to the tab).
    //
    // Hub counts ride the same interval (1 query on the server, sub-100ms)
    // so the TopBar's Orders badge updates without the cashier opening the
    // drawer — a bill held on another till shows up within ~45s.
    useEffect(() => {
        if (!ready) return undefined;
        let handle = null;
        const ping = () => {
            const state = window.__POS_REGISTER_STORE__?.getState?.();
            const sync = state?.offline?.syncClient;
            if (sync?.heartbeat) sync.heartbeat();
            // Anything still queued goes now. Without this a till that came
            // back online kept its queue until the cashier next touched the
            // cart, which at closing time is never.
            if (sync?.flush && state?.offline?.online !== false && sync.pendingCount?.() > 0) {
                sync.flush().catch(() => { /* best effort */ });
            }
            if (state?.orderHub?.refreshCounts) state.orderHub.refreshCounts();
            // Recompute stuck-event list from the IDB-backed outbox so the
            // TopBar's "X stuck" chip reflects current state without forcing
            // a separate timer.
            if (state?.offline?.refreshStuckEvents) state.offline.refreshStuckEvents();
            // Operations summary — feeds the TopBar's print-fails and
            // stock-out badges. Single round trip; silently no-ops on
            // failure since badges are advisory.
            refreshOperationsSummary(() => window.__POS_REGISTER_STORE__?.getState?.());
        };
        const startInterval = () => {
            if (handle === null) {
                // Phase-jitter the first tick by a random 0-45s so multiple tills
                // / devices on the SAME node don't fire their heartbeat + hub-counts
                // + operations-summary burst in lockstep — that synchronized herd
                // saturates a small (1GB) node. Subsequent ticks hold the 45s
                // cadence at this jittered phase. clearInterval/clearTimeout share an
                // id space, so stopInterval() cancels either form.
                handle = window.setTimeout(() => {
                    ping();
                    handle = window.setInterval(ping, 45000);
                }, Math.floor(Math.random() * 45000));
            }
        };
        const stopInterval = () => {
            if (handle !== null) {
                clearInterval(handle);
                handle = null;
            }
        };
        const onVisibility = () => {
            if (typeof document === 'undefined') return;
            if (document.hidden) {
                stopInterval();
            } else {
                // Tab is back — refresh the row immediately and flush any
                // outbox events that piled up while we were away.
                ping();
                const sync = window.__POS_REGISTER_STORE__?.getState?.()?.offline?.syncClient;
                if (sync?.flush) {
                    sync.flush().catch(() => { /* best effort */ });
                }
                startInterval();
            }
        };

        // Fire once immediately so the row is warm before the first interval.
        if (typeof document === 'undefined' || !document.hidden) {
            ping();
            startInterval();
        }
        if (typeof document !== 'undefined') {
            document.addEventListener('visibilitychange', onVisibility);
        }
        return () => {
            stopInterval();
            if (typeof document !== 'undefined') {
                document.removeEventListener('visibilitychange', onVisibility);
            }
        };
    }, [ready]);

    // Catalogue watch: a price, a product or a membership plan the owner has
    // just changed reaches this till within a few seconds, without a reload.
    // Its own, shorter interval rather than a ride on the heartbeat — 45s is a
    // long time to keep selling a plan that was taken off sale. The check is
    // one tiny GET; the snapshot is only fetched when the stamp has moved.
    // Paused while the tab is hidden, and asked at once when the tab or the
    // network comes back, since that is when the till is most likely behind.
    useEffect(() => {
        if (!ready) return undefined;
        const getState = () => window.__POS_REGISTER_STORE__?.getState?.();
        const check = () => {
            if (typeof document !== 'undefined' && document.hidden) return;
            checkCatalogVersion(getState);
        };
        const handle = window.setInterval(check, CATALOG_WATCH_INTERVAL_MS);
        if (typeof document !== 'undefined') document.addEventListener('visibilitychange', check);
        window.addEventListener('online', check);
        return () => {
            clearInterval(handle);
            if (typeof document !== 'undefined') document.removeEventListener('visibilitychange', check);
            window.removeEventListener('online', check);
        };
    }, [ready]);

    if (pairingRejection) {
        return (
            <div className="pos-react-boot pos-react-boot--error">
                <div className="pos-react-pairing-block">
                    <strong>This device isn't paired with this register.</strong>
                    {pairingRejection.label && (
                        <p>Paired with: <strong>{pairingRejection.label}</strong></p>
                    )}
                    {pairingRejection.pairedAt && (
                        <p className="pos-react-pairing-block__meta">Since {pairingRejection.pairedAt}</p>
                    )}
                    <p>{pairingRejection.message || 'Ask an owner to release the pairing in POS Settings → Registers.'}</p>
                </div>
            </div>
        );
    }
    if (!ready || (catalogLoading && !catalogReady)) {
        return <div className="pos-react-boot">Loading register…</div>;
    }
    if (catalogError && !catalogReady) {
        return (
            <div className="pos-react-boot pos-react-boot--error">
                <div>
                    <strong>Could not load the React register.</strong>
                    <p>{catalogError}</p>
                    <p>Switch the toggle off in POS Settings → Registers to return to the classic register.</p>
                </div>
            </div>
        );
    }
    // The active-session presence check runs in parallel with the rest
    // of boot. When the server reports another tab is using this
    // register (or that we were just taken over), block the shell so
    // we don't fire CSRF-rotating POSTs while the conflict screen is
    // up. The screen is always mounted but renders null in the happy
    // path; the children get suppressed only when the cashier needs to
    // make a decision (take over / step away).
    return (
        <>
            {!shouldBlockShellForSession ? children : null}
            <SessionConflictScreen />
        </>
    );
}
