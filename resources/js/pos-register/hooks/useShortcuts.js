// @ts-check
import { useEffect } from 'react';
import { useStore } from './useStore.js';

/**
 * Global keyboard shortcuts for the React POS.
 *
 * Discoverable via the "?" shortcuts hint in the topbar overflow menu.
 * All shortcuts are no-ops when the user is typing in an input — the
 * only exception is Escape, which always closes the topmost modal.
 *
 *   ?         Open shortcuts cheatsheet
 *   /         Focus the catalog search bar
 *   0-9       Bulk-add buffer — next product tap uses this as the
 *             quantity (e.g. "5" + tap Water 500ml = 5 × Water 500ml)
 *   F2        Open the customer modal
 *   F4        Open the Order Hub
 *   F5        Refresh the Order Hub list (when open)
 *   F9        Open the checkout (cash)
 *   F10       Open the checkout (card terminal if assigned, else web)
 *   Ctrl+H    Hold the cart
 *   Ctrl+L    Open print queue (L for "list")
 *   Ctrl+M    Open stock alerts (M for "merchandise")
 *   Ctrl+E    Open recent transactions
 *   Ctrl+B    Open cash drawer ledger (B for "balance")
 *   Ctrl+Y    Open shift activity (Y for "yesterday-ish")
 *   Escape    Close topmost modal (also clears the bulk-add buffer)
 */
export function useKeyboardShortcuts() {
    const openOrderHub = useStore((s) => s.orderHub.openDrawer);
    const refreshHub = useStore((s) => s.orderHub.loadTab);
    const orderHubActiveTab = useStore((s) => s.orderHub.activeTab);
    const orderHubOpen = useStore((s) => s.orderHub.open);
    const openCustomer = useStore((s) => s.customer.openModal);
    const openCheckout = useStore((s) => s.checkout.openForMethod);
    const openModal = useStore((s) => s.ui.openModal);
    const closeAllTopmost = useStore((s) => s.ui.closeAllTopmost);
    const terminalAssigned = useStore((s) => s.bootstrap?.config?.stripe?.terminal?.assigned);
    const openPrintJobs = useStore((s) => s.printJobs?.openModal);
    const openStockAlerts = useStore((s) => s.stockAlerts?.openModal);
    const openRecent = useStore((s) => s.recentTransactions?.openModal);
    const openCashDrawer = useStore((s) => s.cashDrawer?.openModal);
    const openShiftActivity = useStore((s) => s.shiftActivity?.openModal);
    const appendPendingQuantityDigit = useStore((s) => s.cart?.appendPendingQuantityDigit);
    const clearPendingQuantity = useStore((s) => s.cart?.clearPendingQuantity);
    const requestSearchFocus = useStore((s) => s.ui?.requestSearchFocus);

    useEffect(() => {
        // Auto-clear the bulk-add buffer after 3 seconds of no digit input
        // so the cashier never adds 1 of something but ends up with 5 because
        // they typed "5" four minutes ago and forgot.
        let pendingClearTimer = null;
        const armAutoClear = () => {
            if (pendingClearTimer) clearTimeout(pendingClearTimer);
            pendingClearTimer = setTimeout(() => {
                clearPendingQuantity?.();
                pendingClearTimer = null;
            }, 3000);
        };

        const handler = (e) => {
            const tag = (e.target?.tagName || '').toLowerCase();
            const editing = tag === 'input' || tag === 'textarea' || tag === 'select' || e.target?.isContentEditable;

            // Escape always works — close topmost modal / clear search +
            // also clear the bulk-add buffer so the cashier has a single
            // "abort" key.
            if (e.key === 'Escape') {
                clearPendingQuantity?.();
                if (typeof closeAllTopmost === 'function') {
                    closeAllTopmost();
                    e.preventDefault();
                }
                return;
            }
            if (editing) return;

            // Bulk-add quantity entry — digits 0-9 outside an input
            // append to cart.pendingQuantity. The next addProduct /
            // addConfigured will use it as the line quantity and clear
            // the buffer. Modifier keys disqualify so Ctrl+1 etc still
            // work as future hotkeys without false positives here.
            if (/^[0-9]$/.test(e.key) && !e.ctrlKey && !e.metaKey && !e.altKey) {
                appendPendingQuantityDigit?.(e.key);
                armAutoClear();
                e.preventDefault();
                return;
            }

            switch (e.key) {
                case '?':
                    openModal?.('shortcuts');
                    e.preventDefault();
                    return;
                case '/': {
                    // Show the search bar if it's hidden, then focus it
                    // (requestSearchFocus bumps the nonce the SearchBar
                    // effect watches). Falls back to direct DOM focus.
                    if (typeof requestSearchFocus === 'function') {
                        requestSearchFocus();
                    } else {
                        const el = document.querySelector('.pos-react-search__input');
                        if (el) el.focus();
                    }
                    e.preventDefault();
                    return;
                }
                case 'F2':
                    openCustomer?.();
                    e.preventDefault();
                    return;
                case 'F4':
                    openOrderHub?.();
                    e.preventDefault();
                    return;
                case 'F5':
                    if (orderHubOpen) {
                        refreshHub?.(orderHubActiveTab);
                        e.preventDefault();
                    }
                    return;
                case 'F9':
                    openCheckout?.('cash');
                    e.preventDefault();
                    return;
                case 'F10':
                    openCheckout?.(terminalAssigned ? 'card_terminal' : 'card');
                    e.preventDefault();
                    return;
                default:
                    if (e.ctrlKey || e.metaKey) {
                        const key = e.key.toLowerCase();
                        switch (key) {
                            case 'h': {
                                // Trigger Hold — find the button and click it so all the
                                // existing prompts + offline guards run.
                                const holdBtn = document.querySelector('.pos-react-cart__action[title*="Hold" i], .pos-react-cart__action[aria-label*="Hold" i]');
                                if (holdBtn) { holdBtn.click(); e.preventDefault(); }
                                return;
                            }
                            case 'l':
                                openPrintJobs?.();
                                e.preventDefault();
                                return;
                            case 'm':
                                openStockAlerts?.();
                                e.preventDefault();
                                return;
                            case 'e':
                                openRecent?.();
                                e.preventDefault();
                                return;
                            case 'b':
                                openCashDrawer?.();
                                e.preventDefault();
                                return;
                            case 'y':
                                openShiftActivity?.();
                                e.preventDefault();
                                return;
                            default:
                                return;
                        }
                    }
            }
        };
        window.addEventListener('keydown', handler);
        return () => {
            window.removeEventListener('keydown', handler);
            if (pendingClearTimer) clearTimeout(pendingClearTimer);
        };
    }, [
        openOrderHub, openCustomer, openCheckout, openModal, refreshHub,
        orderHubActiveTab, orderHubOpen, terminalAssigned, closeAllTopmost,
        openPrintJobs, openStockAlerts, openRecent,
        openCashDrawer, openShiftActivity,
        appendPendingQuantityDigit, clearPendingQuantity, requestSearchFocus,
    ]);
}
