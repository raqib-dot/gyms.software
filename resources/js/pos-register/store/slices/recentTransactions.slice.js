// @ts-check
import { getJson, postJson } from '../../services/api.js';
import { nudgePrintNow } from '../../util/nativeBridge.js';

/**
 * recentTransactions slice — quick-recall list of the last 20 sales
 * this cashier rang up on this device. Auto-populated from the
 * checkout-success path so the cashier doesn't have to dig through
 * the Order Hub for the receipt they just printed, or to issue a
 * fast refund/email when the customer turns around at the door.
 *
 * Behaviours that justify a dedicated slice:
 *
 *  • Persists across reloads (localStorage) — survives a browser
 *    refresh / kiosk SW activation. Order Hub is server-state and
 *    can be slow to refresh; this is a zero-cost local cache.
 *  • Per-device. Each tablet keeps its own list; a busy register
 *    with two cashiers gets two distinct "what I just sold" panels.
 *  • Capped at 20. Older entries fall off — this is for muscle
 *    memory, not historical search (the Z-report has that covered).
 *
 * State:
 *   open       — modal visibility
 *   recent     — Array of { sale_id, public_id, total, payment_method,
 *                            completed_at, line_count, customer_name? }
 *                newest first.
 */
const STORAGE_KEY = 'pos.react.recentTransactions.v1';
const MAX_ITEMS = 20;

function loadFromStorage() {
    try {
        const raw = localStorage.getItem(STORAGE_KEY);
        if (!raw) return [];
        const parsed = JSON.parse(raw);
        if (!Array.isArray(parsed)) return [];
        return parsed.filter((r) => r && typeof r === 'object' && r.sale_id);
    } catch (_e) { return []; }
}

function saveToStorage(list) {
    try { localStorage.setItem(STORAGE_KEY, JSON.stringify(list)); } catch (_e) {}
}

export function createRecentTransactionsSlice(set, get, _store) {
    return {
        open: false,
        recent: loadFromStorage(),

        openModal() {
            set((s) => {
                s.recentTransactions.open = true;
                s.ui.openModals = Array.from(new Set([...s.ui.openModals, 'recent-transactions']));
            });
        },

        closeModal() {
            set((s) => {
                s.recentTransactions.open = false;
                s.ui.openModals = s.ui.openModals.filter((m) => m !== 'recent-transactions');
            });
        },

        /**
         * Push a freshly completed sale to the front. Called from the
         * checkout slice after each successful completion. De-duplicates
         * on sale_id so a retry never produces a duplicate row.
         */
        record(sale) {
            if (!sale || !sale.sale_id) return;
            const entry = {
                sale_id: Number(sale.sale_id),
                public_id: String(sale.public_id || sale.sale_id),
                total: Number(sale.total || 0),
                payment_method: String(sale.payment_method || ''),
                completed_at: sale.completed_at || new Date().toISOString(),
                line_count: Number(sale.line_count || 0),
                customer_name: sale.customer_name ? String(sale.customer_name) : '',
                customer_id: sale.customer_id ? Number(sale.customer_id) : null,
            };
            set((s) => {
                const next = [entry, ...(s.recentTransactions.recent || [])
                    .filter((r) => Number(r.sale_id) !== entry.sale_id)];
                s.recentTransactions.recent = next.slice(0, MAX_ITEMS);
            });
            saveToStorage(get().recentTransactions.recent);
        },

        /**
         * Hide a single entry from the panel without removing the
         * underlying sale. Useful when the cashier wants the panel
         * trimmed down without nuking history.
         */
        dismiss(saleId) {
            const id = Number(saleId);
            set((s) => {
                s.recentTransactions.recent = (s.recentTransactions.recent || [])
                    .filter((r) => Number(r.sale_id) !== id);
            });
            saveToStorage(get().recentTransactions.recent);
        },

        clear() {
            set((s) => { s.recentTransactions.recent = []; });
            saveToStorage([]);
        },

        /**
         * Open the receipt URL in a new window for the given sale.
         * Mirrors the existing CheckoutModal "View receipt" handler so
         * the cashier reaches the same printable artefact.
         */
        viewReceipt(saleId) {
            const id = Number(saleId);
            if (!id) return;
            try {
                window.open(`/pos/sales/${id}/receipt`, 'pos-receipt', 'noopener,popup,width=420,height=720');
            } catch (_e) {}
        },

        // Per-sale "currently reprinting" flag so the button can show
        // an inline spinner without us needing a global UI lock. Keyed
        // by sale id; values are 'receipt' | 'refund' | null.
        reprintingId: null,
        reprintingKind: null,

        /**
         * Re-queue a receipt print on the configured receipt printer for
         * this business. Optimistic on the UX side — we toast "Queued"
         * the moment the server acknowledges, and surface the "no printer
         * configured" caveat via the message field. Use this when the
         * customer comes back asking for a receipt copy.
         */
        async reprintReceipt(saleId) {
            const id = Number(saleId);
            const registerId = get().bootstrap?.config?.registerId;
            if (!id || !registerId) return;
            if (get().recentTransactions.reprintingId === id) return;
            set((s) => {
                s.recentTransactions.reprintingId = id;
                s.recentTransactions.reprintingKind = 'receipt';
            });
            try {
                const res = await postJson(`/pos/register/${registerId}/orders/${id}/reprint-receipt`, {});
                nudgePrintNow();
                get().ui?.toast?.(res?.ok ? 'success' : 'warning', res?.message || 'Receipt reprint queued.', 3500);
            } catch (err) {
                get().ui?.toast?.('error', err?.message || 'Could not queue receipt.', 4000);
            } finally {
                set((s) => {
                    s.recentTransactions.reprintingId = null;
                    s.recentTransactions.reprintingKind = null;
                });
            }
        },

        /**
         * Quick-refund flow — fetches the sale detail directly into the
         * orderHub.selectedSaleDetail slot the existing RefundModal
         * reads from, then opens the refund modal. Lets the cashier
         * refund a recent sale in 2 taps from this panel instead of
         * "close → open hub → search → click → refund".
         *
         * Per-sale loading flag so the row's button can spinner while
         * the detail fetch is in flight. Failures toast and abort —
         * no half-loaded modal.
         */
        async openRefundFor(saleId) {
            const registerId = get().bootstrap?.config?.registerId;
            const id = Number(saleId);
            if (!registerId || !id) return;
            if (get().recentTransactions.reprintingId === id) return;
            set((s) => {
                s.recentTransactions.reprintingId = id;
                s.recentTransactions.reprintingKind = 'refund';
            });
            try {
                const res = await getJson(`/pos/register/${registerId}/orders/${id}`);
                const sale = res?.sale || null;
                if (!sale) throw new Error('Could not load this sale.');
                set((s) => {
                    // Stash the sale into the orderHub slot the modal reads.
                    s.orderHub.selectedSaleDetail = sale;
                    s.orderHub.selectedSaleId = id;
                    // Open the refund modal pointed at this sale id.
                    s.ui.refundTargetSaleId = id;
                    if (!s.ui.openModals.includes('refund')) {
                        s.ui.openModals.push('refund');
                    }
                    s.recentTransactions.reprintingId = null;
                    s.recentTransactions.reprintingKind = null;
                });
            } catch (err) {
                set((s) => {
                    s.recentTransactions.reprintingId = null;
                    s.recentTransactions.reprintingKind = null;
                });
                get().ui?.toast?.('error', err?.message || 'Could not open refund.', 4000);
            }
        },
    };
}
