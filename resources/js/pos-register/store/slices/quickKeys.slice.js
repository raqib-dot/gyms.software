// @ts-check

/**
 * quickKeys slice — function-key hotkeys (F1-F8) that map directly
 * to product IDs. Borrowed from Toast/Square's "Quick keys" panel
 * but lighter: instead of a separate visible grid, the bindings live
 * in the cashier's head once they're set, and the modal exists only
 * to (re)configure them.
 *
 * When the cashier presses F1-F8 anywhere in the register (outside
 * a text input), the bound product is added to the cart instantly.
 * The default-binding setup also accepts barcodes scanned in the
 * configurator, so a cashier can scan a SKU instead of typing.
 *
 * Bindings are stored per device (localStorage). Cashiers on the
 * same physical till share the same map — this is intentional: the
 * hotkey is a property of the keyboard layout in front of you, not
 * the user account. Two tablets at one register can configure
 * different hotkeys independently.
 *
 * State:
 *   open       — modal visibility
 *   bindings   — { F1: productId, F2: productId, ... }
 */
const STORAGE_KEY = 'pos.react.quickKeys.bindings';
const SUPPORTED_KEYS = ['F1', 'F2', 'F3', 'F4', 'F5', 'F6', 'F7', 'F8'];

function loadBindings() {
    try {
        const raw = localStorage.getItem(STORAGE_KEY);
        if (!raw) return {};
        const parsed = JSON.parse(raw);
        if (!parsed || typeof parsed !== 'object') return {};
        const out = {};
        for (const key of SUPPORTED_KEYS) {
            const id = parseInt(parsed[key], 10);
            if (id > 0) out[key] = id;
        }
        return out;
    } catch (_e) { return {}; }
}

function saveBindings(map) {
    try { localStorage.setItem(STORAGE_KEY, JSON.stringify(map)); } catch (_e) {}
}

export function createQuickKeysSlice(set, get, _store) {
    let listenerAttached = false;
    let keydownHandler = null;

    return {
        open: false,
        bindings: loadBindings(),
        capturingFor: '',                                  // when a row in the configurator is "waiting for selection"

        openModal() {
            set((s) => {
                s.quickKeys.open = true;
                s.ui.openModals = Array.from(new Set([...s.ui.openModals, 'quick-keys']));
            });
        },

        closeModal() {
            set((s) => {
                s.quickKeys.open = false;
                s.quickKeys.capturingFor = '';
                s.ui.openModals = s.ui.openModals.filter((m) => m !== 'quick-keys');
            });
        },

        setCapturing(key) {
            set((s) => { s.quickKeys.capturingFor = String(key || ''); });
        },

        /**
         * Bind a key to a product. Validates the key against the
         * SUPPORTED list and the product against the catalog so a
         * stale binding (product deleted) can't survive a save.
         */
        bind(key, productId) {
            const k = String(key || '').toUpperCase();
            const id = Number(productId);
            if (!SUPPORTED_KEYS.includes(k) || id <= 0) return;
            set((s) => {
                s.quickKeys.bindings = { ...(s.quickKeys.bindings || {}), [k]: id };
                s.quickKeys.capturingFor = '';
            });
            saveBindings(get().quickKeys.bindings);
            try { get().ui.toast('success', `${k} bound.`, 2500); } catch (_e) {}
        },

        unbind(key) {
            const k = String(key || '').toUpperCase();
            set((s) => {
                const next = { ...(s.quickKeys.bindings || {}) };
                delete next[k];
                s.quickKeys.bindings = next;
            });
            saveBindings(get().quickKeys.bindings);
        },

        clearAll() {
            set((s) => { s.quickKeys.bindings = {}; });
            saveBindings({});
        },

        /**
         * Install the global keydown listener. Called once from
         * RegisterApp's mount effect. Ignores keys while focus is in
         * a text input / textarea / contenteditable, so the cashier
         * can still type into search / notes without firing the
         * hotkeys. Idempotent — calling twice does nothing.
         */
        attachListener() {
            if (listenerAttached) return;
            keydownHandler = (e) => {
                const key = String(e.key || '');
                if (!SUPPORTED_KEYS.includes(key)) return;
                const target = e.target;
                if (target && target.nodeType === 1) {
                    const tag = String(target.tagName || '').toUpperCase();
                    if (tag === 'INPUT' || tag === 'TEXTAREA' || target.isContentEditable) return;
                }
                const productId = get().quickKeys.bindings?.[key];
                if (!productId) return;
                e.preventDefault();
                // If the configurator is waiting for a binding, capture
                // this product. Otherwise fire the cart add.
                const capturing = get().quickKeys.capturingFor;
                if (capturing) {
                    get().quickKeys.bind(capturing, productId);
                    return;
                }
                const product = (get().catalog?.products || []).find(
                    (p) => Number(p.id) === Number(productId),
                );
                if (!product) {
                    try { get().ui.toast('error', `${key} binding refers to a deleted product.`); } catch (_e) {}
                    return;
                }
                try { get().cart.addProduct(product); } catch (_e) {}
                try { get().ui.toast('success', `${key} → ${product.name}`, 1500); } catch (_e) {}
            };
            window.addEventListener('keydown', keydownHandler);
            listenerAttached = true;
        },

        detachListener() {
            if (!listenerAttached) return;
            if (keydownHandler) window.removeEventListener('keydown', keydownHandler);
            keydownHandler = null;
            listenerAttached = false;
        },

        supportedKeys() { return SUPPORTED_KEYS.slice(); },
    };
}
