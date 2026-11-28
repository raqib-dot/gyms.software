// @ts-check
import { ensureClientId, newUuid } from './util/ids.js';

/**
 * Reads the mount node's data-pos-* attributes (and body-level fallbacks for
 * kiosk/offline config) into a frozen `Bootstrap` object handed to the Zustand
 * store on init. The React app does not re-read the DOM after this — runtime
 * state lives in the store, and CSRF is re-read lazily by api.js per request.
 *
 * @typedef {Object} Bootstrap
 * @property {string} mode           'kiosk' | 'owner'
 * @property {number} registerId
 * @property {number} businessId
 * @property {string} registerName
 * @property {string} businessName
 * @property {string} registerCode
 * @property {number|null} cashierUserId
 * @property {string} currency       gym currency code, e.g. 'GBP'
 * @property {string} timezone       gym time zone, e.g. 'Europe/London'
 * @property {string} deviceId
 * @property {boolean} kioskMode
 * @property {string} kioskSecret
 * @property {Object} kioskUrls
 * @property {string} kioskUrls.session
 * @property {string} kioskUrls.release
 * @property {string} kioskUrls.serviceWorker
 * @property {string} kioskUrls.manifest
 * @property {string} kioskUrls.tokenStorageKey
 * @property {string} kioskUrls.clientStorageKey
 * @property {string} kioskUrls.offlineTestModeKey
 * @property {Object} offlineUrls
 * @property {string} offlineUrls.bootstrap
 * @property {string} offlineUrls.sync
 * @property {string} offlineUrls.pull
 * @property {boolean} offlineEnabled
 * @property {string} csrf
 * @property {Object} theme
 * @property {string} theme.key
 * @property {string} theme.workflowEmphasis
 * @property {string} theme.posMode
 * @property {Object} screensaver
 * @property {boolean} screensaver.enabled
 * @property {number} screensaver.timeoutSeconds
 * @property {string} screensaver.logoUrl
 * @property {Object} stripe
 * @property {string} stripe.publishableKey
 * @property {string} stripe.intentUrl
 * @property {Object} stripe.terminal
 * @property {boolean} stripe.terminal.assigned
 * @property {string} stripe.terminal.label
 * @property {string} stripe.terminal.readerId
 * @property {string} stripe.terminal.locationId
 * @property {string} stripe.terminal.intentUrl
 * @property {string} stripe.terminal.statusUrlTemplate
 * @property {string} stripe.terminal.cancelUrl
 * @property {Object} permissions
 * @property {Array<{label: string, emoji: string}>|null} lineNotePresets
 * @property {Object|null} deepLink  what the link that opened the till asked for
 */

function readDataset(node, key, fallback = '') {
    if (!node) return fallback;
    const raw = node.dataset ? node.dataset[key] : undefined;
    return typeof raw === 'string' ? raw : fallback;
}

function readBodyAttr(name, fallback = '') {
    if (typeof document === 'undefined' || !document.body) return fallback;
    const raw = document.body.getAttribute(name);
    return raw == null ? fallback : raw;
}

function parseJsonAttr(value, fallback) {
    if (!value) return fallback;
    try {
        return JSON.parse(value);
    } catch (_e) {
        return fallback;
    }
}

function ensureKioskDeviceId(kioskMode) {
    if (!kioskMode) return ensureClientId();

    const storageKey = readBodyAttr('data-pos-kiosk-client-key');
    if (!storageKey) return ensureClientId();

    try {
        const storage = (typeof window !== 'undefined' && window.localStorage)
            ? window.localStorage
            : (typeof localStorage !== 'undefined' ? localStorage : null);
        if (!storage) return ensureClientId();

        let id = (storage.getItem(storageKey) || '').toString().trim();
        if (!id) {
            id = `kiosk-${newUuid()}`;
            storage.setItem(storageKey, id);
        }
        return id;
    } catch (_e) {
        return ensureClientId();
    }
}

/**
 * @param {HTMLElement} root
 * @returns {Bootstrap}
 */
export function readBootstrap(root) {
    const mode = readDataset(root, 'posMode', 'owner') === 'kiosk' ? 'kiosk' : 'owner';
    const kioskMode = readBodyAttr('data-pos-kiosk-mode', '0') === '1' || mode === 'kiosk';

    const bootstrap = Object.freeze({
        mode,
        registerId: Number(readDataset(root, 'posRegisterId', '0')) || 0,
        businessId: Number(readDataset(root, 'posBusinessId', '0')) || 0,
        registerName: readDataset(root, 'posRegisterName'),
        businessName: readDataset(root, 'posBusinessName'),
        registerCode: readDataset(root, 'posRegisterCode'),
        cashierUserId: Number(readDataset(root, 'posCashierUserId', '0')) || null,
        // The gym's currency code and time zone. Prices are shown in the
        // first, and "today" on the Z-report is the gym's day in the second.
        currency: readDataset(root, 'posCurrency'),
        timezone: readDataset(root, 'posTimezone'),
        // The business's highest order number at page render — seeds the
        // offline order-number tracker so offline sales continue the server
        // sequence instead of starting from nothing on a fresh device.
        latestSaleId: Number(readDataset(root, 'posLatestSaleId', '0')) || 0,
        deviceId: ensureKioskDeviceId(kioskMode),
        kioskMode,
        kioskSecret: readBodyAttr('data-pos-kiosk-url').split('/').filter(Boolean).pop() || '',
        kioskUrls: Object.freeze({
            session: readBodyAttr('data-pos-kiosk-session'),
            release: readBodyAttr('data-pos-kiosk-release'),
            serviceWorker: readBodyAttr('data-pos-kiosk-sw'),
            manifest: '',
            tokenStorageKey: readBodyAttr('data-pos-kiosk-token-key'),
            clientStorageKey: readBodyAttr('data-pos-kiosk-client-key'),
            offlineTestModeKey: readBodyAttr('data-pos-offline-test-key'),
        }),
        offlineUrls: Object.freeze({
            bootstrap: readDataset(root, 'posBootstrapUrl') || readBodyAttr('data-pos-offline-bootstrap'),
            sync: readDataset(root, 'posSyncUrl') || readBodyAttr('data-pos-offline-sync'),
            pull: readDataset(root, 'posPullUrl') || readBodyAttr('data-pos-offline-pull'),
            csrfRefresh: readDataset(root, 'posCsrfUrl'),
        }),
        offlineEnabled: readBodyAttr('data-pos-offline-enabled', '0') === '1',
        csrf: readDataset(root, 'posCsrf') || readBodyAttr('data-pos-csrf'),
        theme: Object.freeze({
            key: readBodyAttr('data-workspace-theme', 'hospitality'),
            workflowEmphasis: readBodyAttr('data-workspace-emphasis', 'service'),
            posMode: readBodyAttr('data-pos-workflow-mode', 'service'),
        }),
        screensaver: Object.freeze({
            enabled: readBodyAttr('data-pos-screensaver-enabled', '0') === '1',
            timeoutSeconds: Math.max(5, Math.min(3600, Number(readBodyAttr('data-pos-screensaver-timeout', '60')) || 60)),
            logoUrl: readBodyAttr('data-pos-screensaver-logo'),
        }),
        stripe: Object.freeze({
            publishableKey: readDataset(root, 'posStripePublishableKey'),
            intentUrl: readDataset(root, 'posStripeIntentUrl'),
            terminal: Object.freeze({
                assigned: readDataset(root, 'posStripeTerminalAssigned', '0') === '1',
                label: readDataset(root, 'posStripeTerminalLabel'),
                readerId: readDataset(root, 'posStripeTerminalReaderId'),
                readerDbId: Number(readDataset(root, 'posStripeTerminalReaderDbId', '') || 0) || 0,
                locationId: readDataset(root, 'posStripeTerminalLocationId'),
                // Set only for a Bluetooth reader: the one this till's tablet
                // should find and pair with.
                serialNumber: readDataset(root, 'posStripeTerminalSerialNumber'),
                intentUrl: readDataset(root, 'posStripeTerminalIntentUrl'),
                statusUrl: readDataset(root, 'posStripeTerminalStatusUrl'),
                cancelUrl: readDataset(root, 'posStripeTerminalCancelUrl'),
                registerStatusUrl: readDataset(root, 'posStripeTerminalRegisterStatusUrl'),
                availableUrl: readDataset(root, 'posStripeTerminalAvailableUrl'),
                takeOverUrl: readDataset(root, 'posStripeTerminalTakeOverUrl'),
                // Bluetooth readers only. The till gets a Stripe token for the
                // Terminal SDK, and tells the server which reader it paired
                // with — a handheld has no pairing code for an owner to type.
                connectionTokenUrl: readDataset(root, 'posStripeTerminalConnectionTokenUrl'),
                mobileReadersUrl: readDataset(root, 'posStripeTerminalMobileReadersUrl'),
                readerStateUrl: readDataset(root, 'posStripeTerminalReaderStateUrl'),
            }),
        }),
        // Canonical receipt printer for this register, seeded so the topbar
        // printer-status chip shows the printer name on first paint before the
        // 45s heartbeat refreshes its live status. null id = none selected.
        printer: Object.freeze({
            assigned: readDataset(root, 'posPrinterAssigned', '0') === '1',
            id: Number(readDataset(root, 'posPrinterId', '') || 0) || null,
            name: readDataset(root, 'posPrinterName'),
            connectionType: readDataset(root, 'posPrinterConnection'),
        }),
        permissions: Object.freeze(parseJsonAttr(readDataset(root, 'posPermissions'), {})),
        // A paired POS tablet signed itself in (SignInPosTerminal), usually as
        // the owner's account. The shift keypad asks for that account's own
        // till PIN, which for an owner or manager is also the PIN that
        // approves discounts and refunds, so it must not be handed to cashiers.
        terminalSession: readDataset(root, 'posTerminalSession', '0') === '1',
        // Per-register payment-method allowlist. null = no override
        // saved (legacy registers + clean installs) so the checkout
        // falls back to showing every method. Empty array = owner
        // explicitly disabled all methods (cashier can't take payment).
        enabledPaymentMethods: parseJsonAttr(readDataset(root, 'posEnabledPaymentMethods'), null),
        // Per-register "confirm cash sales" guard. '1' (the default) pops a
        // final confirmation dialog before a CASH sale is rung up so a stray
        // tap on "Complete sale" can't book a cash payment by accident. '0'
        // when the owner switched it off for a high-volume cash till.
        cashConfirmRequired: readDataset(root, 'posCashConfirmRequired', '1') !== '0',
        // Tax display mode for the cart. true (default) = show net prices
        // with a separate tax/VAT line ("exclusive"); false = show
        // tax-inclusive (gross) prices with no tax line ("inclusive",
        // fast-food style). Resolved server-side from the register's
        // tax_display override falling back to business pos_show_tax.
        showTax: readDataset(root, 'posShowTax', '1') !== '0',
        // Owner toggle: kcal reference on product tiles. Default off — the
        // attribute is absent on stale caches and pre-toggle servers.
        showCalories: readDataset(root, 'posShowCalories', '0') === '1',
        // Owner-customised quick-note presets for the cart-line "+ Note" chip
        // strip (edited on POS & receipt global settings). null = attribute
        // absent (offline / stale cache) → CartLine falls back to its baked-in
        // defaults; [] = owner deliberately cleared the strip (no chips).
        lineNotePresets: parseJsonAttr(readDataset(root, 'posLineNotePresets'), null),
        // Receipt branding for device-local receipt composition (first-paint
        // copy, no logo — the bootstrap snapshot's `receipt` block carries the
        // logo data: URL and supersedes this once loaded).
        receiptBranding: parseJsonAttr(readDataset(root, 'posReceiptBranding'), null),
        // What the link that opened this page asked the till to do — the
        // products catalogue, a membership renewal, or a reason neither could
        // be done. Resolved server-side (App\Services\Pos\PosTillDeepLink),
        // because only the server can say whether that membership is this
        // gym's and what its plan costs. null on an ordinary visit.
        deepLink: parseJsonAttr(readDataset(root, 'posDeepLink'), null),
    });

    return bootstrap;
}

/**
 * Re-reads the CSRF token on every call. Long-lived kiosk sessions rotate the
 * token server-side; the React app reads lazily so the next POST picks up the
 * refreshed value. Owner-mode tabs prefer Laravel's cookie because it is
 * refreshed on normal responses while the Blade-rendered tokens can go stale.
 * Kiosk-mode tabs prefer the page token because the XSRF-TOKEN cookie is
 * host-wide and can be overwritten by a dashboard tab on the same subdomain.
 *
 *   Owner: XSRF-TOKEN cookie -> <meta name="csrf-token"> -> body[data-pos-csrf]
 *   Kiosk: body[data-pos-csrf] -> <meta name="csrf-token"> -> XSRF-TOKEN cookie
 *
 * @returns {string}
 */
export function readCsrfToken() {
    if (typeof document === 'undefined') return '';

    const kioskMode = readBodyAttr('data-pos-kiosk-mode', '0') === '1';
    if (kioskMode) {
        const bodyValue = readBodyAttr('data-pos-csrf');
        if (bodyValue) return bodyValue.trim();

        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) {
            const val = meta.getAttribute('content');
            if (val) return val.trim();
        }

        return readXsrfTokenCookie();
    }

    // The page token first, NOT the cookie. Laravel's XSRF-TOKEN cookie is
    // encrypted, and it only satisfies the server when it arrives as
    // X-XSRF-TOKEN, which the server decrypts. api.js sends whatever this
    // returns as BOTH X-CSRF-TOKEN and X-XSRF-TOKEN, and Laravel reads
    // X-CSRF-TOKEN first and compares it raw - so handing back the encrypted
    // cookie made every first POST fail 419, refresh the token, and retry.
    // The till still worked, at two extra round trips per write. The meta tag
    // and the data attribute are the raw token, so they match on the first
    // try; going stale is already handled by the refresh-and-retry in api.js.
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) {
        const val = meta.getAttribute('content');
        if (val) return val.trim();
    }
    const bodyValue = readBodyAttr('data-pos-csrf');
    if (bodyValue) return bodyValue.trim();
    return readXsrfTokenCookie();
}

function readXsrfTokenCookie() {
    if (typeof document === 'undefined' || !document.cookie) return '';
    const match = document.cookie.split(';')
        .map((p) => p.trim())
        .find((p) => p.startsWith('XSRF-TOKEN='));
    if (!match) return '';
    try {
        return decodeURIComponent(match.slice('XSRF-TOKEN='.length)).trim();
    } catch (_e) {
        return '';
    }
}
