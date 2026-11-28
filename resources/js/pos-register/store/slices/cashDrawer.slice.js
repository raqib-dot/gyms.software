// @ts-check
import { getJson, postJson } from '../../services/api.js';

/**
 * cashDrawer slice — cashier-facing ledger of "what happened to the
 * cash in this drawer today". The previous register exposed only a
 * single hardware action (kick the drawer open via the receipt
 * printer); this slice adds the missing audit layer that every modern
 * POS treats as required:
 *
 *   • drop      — owner / manager pulled excess cash for safekeeping
 *   • pickup    — float added mid-shift (e.g. small change in)
 *   • no_sale   — drawer opened without a sale (change for a customer)
 *   • paid_out  — petty cash spent (e.g. cleaning supplies)
 *   • paid_in   — cash deposited back into the drawer
 *
 * Each event lives in pos_offline_events with event_type='cash_drawer.<op>',
 * so they replicate through the existing sync/pull infrastructure for
 * free and surface in the audit feed alongside the rest of register
 * activity. The slice maintains an expected-balance projection
 * (opening_float + cash sales − drops + pickups − paid_out + paid_in)
 * so the cashier can spot a discrepancy before close-of-day.
 *
 * State:
 *   open            — modal visibility
 *   events          — recent events for the active shift, newest first
 *   summary         — { opening_float, cash_sales, drops, pickups, paid_out, paid_in, expected }
 *   loading         — first fetch
 *   refreshing      — background reload
 *   submitting      — record-event POST in flight
 *   draft           — { type, amount, reason } for the inline form
 */
export function createCashDrawerSlice(set, get, _store) {
    return {
        open: false,
        events: [],
        summary: {
            opening_float: 0,
            cash_sales: 0,
            drops: 0,
            pickups: 0,
            paid_out: 0,
            paid_in: 0,
            no_sale_count: 0,
            expected: 0,
        },
        loading: false,
        refreshing: false,
        submitting: false,
        error: null,
        draft: { type: 'drop', amount: '', reason: '' },
        lastPolledAt: 0,

        openModal() {
            set((s) => {
                s.cashDrawer.open = true;
                s.ui.openModals = Array.from(new Set([...s.ui.openModals, 'cash-drawer']));
            });
            get().cashDrawer.refresh();
        },

        closeModal() {
            set((s) => {
                s.cashDrawer.open = false;
                s.ui.openModals = s.ui.openModals.filter((m) => m !== 'cash-drawer');
            });
        },

        setDraft(patch) {
            set((s) => { s.cashDrawer.draft = { ...s.cashDrawer.draft, ...patch }; });
        },

        async refresh() {
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId) return;
            const had = (get().cashDrawer.events?.length || 0) > 0;
            set((s) => {
                if (had) s.cashDrawer.refreshing = true;
                else s.cashDrawer.loading = true;
                s.cashDrawer.error = null;
            });
            try {
                const res = await getJson(`/pos/register/${registerId}/cash-drawer/summary`);
                set((s) => {
                    s.cashDrawer.events = Array.isArray(res?.events) ? res.events : [];
                    s.cashDrawer.summary = res?.summary || s.cashDrawer.summary;
                    s.cashDrawer.loading = false;
                    s.cashDrawer.refreshing = false;
                    s.cashDrawer.lastPolledAt = Date.now();
                });
            } catch (err) {
                set((s) => {
                    s.cashDrawer.loading = false;
                    s.cashDrawer.refreshing = false;
                    s.cashDrawer.error = err?.message || 'Could not load cash drawer summary.';
                });
            }
        },

        /**
         * Submit the draft as a new cash-drawer event. no_sale ignores
         * amount/reason and just records the open. Optimistically clears
         * the draft on success and re-fetches the summary so the
         * expected-balance row updates immediately.
         */
        async submitEvent() {
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId) return;
            const draft = get().cashDrawer.draft || {};
            const type = String(draft.type || '').trim();
            const VALID = ['drop', 'pickup', 'no_sale', 'paid_out', 'paid_in'];
            if (!VALID.includes(type)) return;
            const amount = type === 'no_sale' ? 0 : parseFloat(draft.amount);
            if (type !== 'no_sale' && (!isFinite(amount) || amount <= 0)) {
                set((s) => { s.cashDrawer.error = 'Amount must be a positive number.'; });
                return;
            }
            set((s) => { s.cashDrawer.submitting = true; s.cashDrawer.error = null; });
            try {
                await postJson(`/pos/register/${registerId}/cash-drawer/event`, {
                    type,
                    amount: Number(amount || 0).toFixed(2),
                    reason: String(draft.reason || '').trim().slice(0, 240),
                });
                // Also kick the physical drawer for drop / no_sale / paid_out
                // so the cashier doesn't have to remember a separate action.
                // The event above is the record, so the kick must not add a
                // no-sale of its own.
                if (['drop', 'no_sale', 'paid_out'].includes(type)) {
                    try { get().deviceHub?.openCashDrawer?.({ source: 'cash_event' }); } catch (_e) {}
                }
                set((s) => {
                    s.cashDrawer.submitting = false;
                    s.cashDrawer.draft = { type: 'drop', amount: '', reason: '' };
                });
                get().cashDrawer.refresh();
                try { get().ui.toast('success', 'Cash drawer event recorded.', 3500); } catch (_e) {}
            } catch (err) {
                set((s) => {
                    s.cashDrawer.submitting = false;
                    s.cashDrawer.error = err?.message || 'Could not record cash drawer event.';
                });
            }
        },
    };
}
