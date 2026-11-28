// @ts-check
import React from 'react';
import { createRoot } from 'react-dom/client';
import { readBootstrap } from './bootstrap.js';
import { createPosRegisterStore } from './store/createStore.js';
import RegisterApp from './app/RegisterApp.jsx';
import { installCardReaderBridge, keepCardReaderPaired } from '../card-reader/native.js';
import { getJson, postJson, refreshCsrfToken } from './services/api.js';

/**
 * Wire up the Bluetooth card reader, on a till that has one.
 *
 * Two errands the Android app cannot run for itself: fetching the Stripe
 * connection token its Terminal SDK needs, which takes a signed-in session
 * this page has and the app does not; and telling the server which reader got
 * paired, because Stripe issues no id for a handheld until the SDK attaches it
 * to a location. A no-op in a browser and on a build with no SDK in it.
 */
function installTillCardReader(bootstrap) {
    const terminal = bootstrap?.stripe?.terminal;
    const tokenUrl = String(terminal?.connectionTokenUrl || '');
    const registerUrl = String(terminal?.mobileReadersUrl || '');

    if (!tokenUrl) {
        return;
    }

    installCardReaderBridge({
        fetchToken: async () => {
            const res = await getJson(tokenUrl);

            return {
                secret: res?.secret || '',
                location_id: res?.location_id || '',
                error: res?.location_error || res?.message || '',
            };
        },
        registerReader: async (detail) => {
            if (!registerUrl) return;

            await refreshCsrfToken({ force: true });
            await postJson(registerUrl, {
                serial_number: String(detail.serial_number || ''),
                device_type: String(detail.device_type || ''),
                stripe_reader_id: String(detail.stripe_reader_id || ''),
                stripe_location_id: String(detail.location_id || ''),
                label: String(detail.label || ''),
                pos_register_id: Number(bootstrap?.registerId || 0) || undefined,
            });
        },
    });

    const stateUrl = String(terminal?.readerStateUrl || '');

    // The handheld this till was given in POS settings. The tablet looks for
    // that serial and pairs with it, and keeps looking until it is switched on.
    keepCardReaderPaired({
        serialNumber: String(terminal?.serialNumber || ''),
        label: String(terminal?.label || ''),
        // Stripe reports every Bluetooth reader as offline, so the Terminals
        // page in Gym Settings can only show what this tablet tells it —
        // including how far through its firmware update a new reader is.
        reportState: stateUrl === '' ? undefined : (report) => {
            postJson(stateUrl, report).catch(() => {
                // Nothing here affects taking a payment. The next tick tries
                // again, and the page treats silence as "nothing happening".
            });
        },
    });
}

function mount() {
    const root = document.getElementById('pos-register-root');
    if (!root) {
        return;
    }

    if (root.dataset.posReactMounted === '1') {
        return;
    }
    root.dataset.posReactMounted = '1';

    const bootstrap = readBootstrap(root);
    const store = createPosRegisterStore();

    if (typeof window !== 'undefined') {
        window.__POS_REGISTER_STORE__ = store;
    }

    const reactRoot = createRoot(root);
    reactRoot.render(<RegisterApp store={store} bootstrap={bootstrap} />);

    installTillCardReader(bootstrap);

    // Register a service worker so the shell installs as a PWA and
    // survives offline reloads (critical for the Android kiosk: it lets
    // the WebView serve the cached POS shell + the OFFLINE page when the
    // network is down at launch, instead of a raw DNS / 404 error).
    //
    // Two SW flavours:
    //   • Owner mode  → data-pos-react-sw (per-register SW)
    //   • Kiosk mode  → data-pos-kiosk-sw (the robust kiosk SW with
    //                   install-time shell precache + 419/offline
    //                   navigation fallback). The Blade deliberately
    //                   blanks data-pos-react-sw in kiosk mode, so we
    //                   fall through to the kiosk SW here — WITHOUT this
    //                   the React kiosk registered NO service worker at
    //                   all and had zero offline resilience.
    try {
        if ('serviceWorker' in navigator) {
            const reactSwUrl = root.dataset.posReactSw;
            const reactSwScope = root.dataset.posReactSwScope;
            const kioskSwUrl = document.body?.dataset?.posKioskSw;
            const kioskSwScope = document.body?.dataset?.posKioskSwScope;

            const swUrl = reactSwUrl || kioskSwUrl || '';
            const swScope = reactSwUrl ? reactSwScope : kioskSwScope;

            if (swUrl) {
                navigator.serviceWorker
                    .register(swUrl, swScope ? { scope: swScope } : undefined)
                    .catch(() => { /* SW is best-effort; the POS works without it */ });
            }
        }
    } catch (_e) { /* never block the boot */ }

    // PWA install-prompt capture. Stashes the event so the cashier can
    // trigger install on demand via ui.requestInstall().
    if (typeof window !== 'undefined') {
        window.__POS_REGISTER_INSTALL_EVENT__ = null;
        window.addEventListener('beforeinstallprompt', (event) => {
            event.preventDefault();
            window.__POS_REGISTER_INSTALL_EVENT__ = event;
            try {
                const ui = store.getState()?.ui;
                if (ui?.setInstallAvailable) ui.setInstallAvailable(true);
            } catch (_e) { /* ignore */ }
        });
        window.addEventListener('appinstalled', () => {
            try {
                const state = store.getState();
                state.ui?.setInstallAvailable?.(false);
                state.ui?.toast?.('success', 'POS installed — launch it from your home screen next time.', 6000);
            } catch (_e) { /* ignore */ }
        });
    }

    window.addEventListener('online', () => {
        store.getState().offline.setOnline(true);
        // The browser came back. Flush whatever piled up in the persisted
        // outbox so a held → paid transition (or any cart event) reaches the
        // server before the cashier's next action, then pull so the cashier
        // sees any SSK pay-at-counter orders / refunds / voids that landed
        // while they were offline. Hub badge counts refresh too.
        const state = store.getState();
        const sync = state.offline.syncClient;
        if (sync?.flush) sync.flush({ retryParked: true }).catch(() => {});
        if (sync?.pull) sync.pull().catch(() => {});
        const refreshCounts = state.orderHub?.refreshCounts;
        if (refreshCounts) refreshCounts();
        // If the register-presence claim couldn't reach the server at
        // boot (started offline), retry it now we're back — so we go
        // active or surface a genuine conflict immediately.
        try { state.posSession?.retryNow?.(); } catch (_e) { /* noop */ }
    });
    window.addEventListener('offline', () => store.getState().offline.setOnline(false));
}

if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mount, { once: true });
    } else {
        mount();
    }
}
