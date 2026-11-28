// @ts-check

export function createUiSlice(set, get, _store) {
    return {
        theme: 'light',
        imageMode: 'on',
        // Fixed layout. The product search bar is the barcode-scan target,
        // so it is always shown. The recent-products strip stays off. The
        // menu switches for both were removed, so a till that once saved
        // "off" for the search bar must not be stuck without it.
        showSearchBar: true,
        showRecentProducts: false,
        openModals: [],
        activeToast: null,
        idleActive: false,
        perfOverlayVisible: false,
        lastInteractionAt: 0,
        lineDiscountTarget: null,
        refundTargetSaleId: null,
        voidTargetSaleId: null,
        // Persistent banner across the top — stays until dismissed,
        // unlike `activeToast` which auto-clears. Matches the Livewire
        // register's $alert variable (screen.blade.php:253-274).
        alert: null,
        // PWA install — set true when the browser fired beforeinstallprompt.
        installAvailable: false,

        setTheme(theme) {
            set((state) => {
                state.ui.theme = theme;
            });
            if (typeof document !== 'undefined' && document.body) {
                // Suppress global CSS transitions for the instant of the switch.
                // data-theme restyles the entire page; animating hundreds of
                // elements at once stalled slow terminals for 100ms+. Paint the
                // new theme in a single frame, then re-enable transitions for
                // normal interactions.
                const root = document.documentElement;
                if (root && root.classList) {
                    // Adding the suppress class and flipping data-theme in the SAME
                    // task means the next style recalc already sees transition:none,
                    // so none of the ~350 theme-dependent transitions fire (verified
                    // on-device with document.getAnimations(): 353 -> 0). No forced
                    // reflow needed — reading offsetWidth here only blocked the click
                    // handler synchronously; the recalc happens off the critical path.
                    root.classList.add('pos-theme-switching');
                    document.body.setAttribute('data-theme', theme);
                    const clear = () => root.classList.remove('pos-theme-switching');
                    if (typeof requestAnimationFrame === 'function') {
                        requestAnimationFrame(() => requestAnimationFrame(clear));
                    } else {
                        setTimeout(clear, 60);
                    }
                } else {
                    document.body.setAttribute('data-theme', theme);
                }
            }
            try {
                if (typeof localStorage !== 'undefined') {
                    localStorage.setItem('pos.register.theme', theme);
                }
            } catch (_e) {
                // localStorage unavailable (kiosk privacy mode) — fine to ignore.
            }
        },

        toggleImageMode() {
            set((state) => {
                state.ui.imageMode = state.ui.imageMode === 'on' ? 'off' : 'on';
            });
        },

        // Bumped whenever the search bar should grab focus (the `/`
        // shortcut). The SearchBar effect watches this so focus works
        // even on an already-mounted input.
        searchFocusNonce: 0,
        requestSearchFocus() {
            set((state) => {
                state.ui.searchFocusNonce = (state.ui.searchFocusNonce || 0) + 1;
            });
        },

        openModal(name) {
            set((state) => {
                if (!state.ui.openModals.includes(name)) {
                    state.ui.openModals.push(name);
                }
            });
        },

        closeModal(name) {
            set((state) => {
                state.ui.openModals = state.ui.openModals.filter((m) => m !== name);
            });
        },

        /**
         * Show a transient toast. The optional `action` lets a caller offer
         * a single tap-target inline with the toast (e.g. {label:'Undo',
         * onAction: () => cart.undoLastRemove()}). The toast still
         * auto-dismisses on its own ttl; clicking the toast body still
         * dismisses; clicking the action button dismisses + invokes.
         *
         * Callers that don't pass `action` get the original behaviour —
         * tap-anywhere-to-dismiss. Existing usages don't need to change.
         */
        toast(kind, message, ttl = 4000, action = null) {
            const normalizedAction = action && typeof action === 'object'
                && typeof action.onAction === 'function'
                && typeof action.label === 'string' && action.label.trim() !== ''
                ? { label: action.label.trim(), onAction: action.onAction }
                : null;
            set((state) => {
                state.ui.activeToast = {
                    id: `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`,
                    kind,
                    message,
                    ttl,
                    action: normalizedAction,
                };
            });
        },

        dismissToast() {
            set((state) => {
                state.ui.activeToast = null;
            });
        },

        setInstallAvailable(available) {
            set((state) => {
                state.ui.installAvailable = !!available;
            });
        },

        closeAllTopmost() {
            const stack = get().ui.openModals || [];
            const topmost = stack.length > 0 ? stack[stack.length - 1] : null;

            // Each slice owns its own open flag — pop the topmost entry
            // and delegate to that slice's closeModal so the visible
            // modal actually disappears. Falls back to a plain pop for
            // ui-owned modals (line-discount, refund, etc.) which don't
            // have a separate slice.
            const delegates = {
                customer: () => get().customer?.closeModal?.(),
                'print-jobs': () => get().printJobs?.closeModal?.(),
                'stock-alerts': () => get().stockAlerts?.closeModal?.(),
                'device-hub': () => get().deviceHub?.closeModal?.(),
                'recent-transactions': () => get().recentTransactions?.closeModal?.(),
                'quick-keys': () => get().quickKeys?.closeModal?.(),
                'cash-drawer': () => get().cashDrawer?.closeModal?.(),
                'shift-activity': () => get().shiftActivity?.closeModal?.(),
            };

            if (topmost && delegates[topmost]) {
                delegates[topmost]();
            } else {
                // Plain pop for legacy ui-only modals.
                set((state) => {
                    if (state.ui.openModals.length > 0) {
                        state.ui.openModals = state.ui.openModals.slice(0, -1);
                    }
                });
            }

            // If nothing was on the stack, fall through to the Order Hub
            // drawer — Escape on an empty stack should close the drawer
            // if one is open.
            if (!topmost) {
                const orderHub = get().orderHub;
                if (orderHub.open) orderHub.closeDrawer();
            }
        },

        async requestInstall() {
            const event = typeof window !== 'undefined' ? window.__POS_REGISTER_INSTALL_EVENT__ : null;
            if (!event) {
                get().ui.toast('info', 'Install is only offered while the browser hasn\'t already cached this prompt.', 5000);
                return;
            }
            try {
                event.prompt();
                const choice = await event.userChoice;
                if (choice?.outcome === 'accepted') {
                    get().ui.toast('success', 'Installing… launch from your home screen next time.');
                }
            } catch (_e) {
                get().ui.toast('error', 'Install was cancelled or unsupported on this browser.');
            } finally {
                if (typeof window !== 'undefined') window.__POS_REGISTER_INSTALL_EVENT__ = null;
                set((state) => { state.ui.installAvailable = false; });
            }
        },

        showAlert(kind, message) {
            set((state) => {
                state.ui.alert = message ? { kind: kind || 'warning', message: String(message) } : null;
            });
        },
        dismissAlert() {
            set((state) => {
                state.ui.alert = null;
            });
        },

        markActivity() {
            set((state) => {
                state.ui.lastInteractionAt = Date.now();
                state.ui.idleActive = false;
            });
        },

        setIdle(active) {
            set((state) => {
                state.ui.idleActive = !!active;
            });
        },

        openLineDiscount(localLineId) {
            set((state) => {
                state.ui.lineDiscountTarget = localLineId;
                if (!state.ui.openModals.includes('line-discount')) {
                    state.ui.openModals.push('line-discount');
                }
            });
        },
        closeLineDiscount() {
            set((state) => {
                state.ui.lineDiscountTarget = null;
                state.ui.openModals = state.ui.openModals.filter((m) => m !== 'line-discount');
            });
        },

        openRefundModal(saleId) {
            set((state) => {
                state.ui.refundTargetSaleId = saleId;
                if (!state.ui.openModals.includes('refund')) {
                    state.ui.openModals.push('refund');
                }
            });
        },
        closeRefundModal() {
            set((state) => {
                state.ui.refundTargetSaleId = null;
                state.ui.openModals = state.ui.openModals.filter((m) => m !== 'refund');
            });
        },

        openVoidModal(saleId) {
            set((state) => {
                state.ui.voidTargetSaleId = saleId;
                if (!state.ui.openModals.includes('void')) {
                    state.ui.openModals.push('void');
                }
            });
        },
        closeVoidModal() {
            set((state) => {
                state.ui.voidTargetSaleId = null;
                state.ui.openModals = state.ui.openModals.filter((m) => m !== 'void');
            });
        },

        openSyncLog() {
            set((state) => {
                if (!state.ui.openModals.includes('sync-log')) {
                    state.ui.openModals.push('sync-log');
                }
            });
            // Opening the log is the user's "I've seen these" gesture.
            get().offline?.acknowledgeConflicts?.();
        },
        closeSyncLog() {
            set((state) => {
                state.ui.openModals = state.ui.openModals.filter((m) => m !== 'sync-log');
            });
        },
    };
}
