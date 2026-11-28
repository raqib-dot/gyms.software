// @ts-check
import { getJson } from '../../services/api.js';

/**
 * shiftActivity slice — combined "what's happened on this shift"
 * feed for handover. Pulls from the existing sources every modern
 * POS already tracks — sales, voids, refunds, cash-drawer events,
 * holds, recalls, customer attaches — and merges them into a single
 * chronological list. Each row is colour-coded by type so a manager
 * coming in for the night shift can skim and catch unusual patterns
 * (lots of voids in a row, mid-shift drops without a corresponding
 * pickup, etc).
 *
 * Why a slice instead of inlining: the same feed is reused inside
 * the End-of-Day wizard's "shift summary" step. Having it as a
 * standalone slice keeps the read path testable and lets the two
 * surfaces share the cache.
 *
 * State:
 *   open       — modal visibility
 *   events     — Array of { id, type, occurred_at, actor_name, amount?,
 *                            label, tone }, newest first
 *   counts     — { sales, voids, refunds, drops, pickups, paid_out,
 *                  no_sale, holds, recalls } headline tiles
 *   loading    — first fetch
 *   refreshing — background reload
 *   filter     — 'all' | 'cash' | 'sales' | 'mods'
 */
export function createShiftActivitySlice(set, get, _store) {
    return {
        open: false,
        events: [],
        counts: { sales: 0, voids: 0, refunds: 0, drops: 0, pickups: 0, paid_out: 0, no_sale: 0, holds: 0, recalls: 0 },
        shift: null,                                       // { id, opened_at, opened_by, opening_float }
        loading: false,
        refreshing: false,
        error: null,
        filter: 'all',
        lastPolledAt: 0,

        openModal() {
            set((s) => {
                s.shiftActivity.open = true;
                s.ui.openModals = Array.from(new Set([...s.ui.openModals, 'shift-activity']));
            });
            get().shiftActivity.refresh();
        },

        closeModal() {
            set((s) => {
                s.shiftActivity.open = false;
                s.ui.openModals = s.ui.openModals.filter((m) => m !== 'shift-activity');
            });
        },

        setFilter(filter) {
            const next = ['all', 'cash', 'sales', 'mods'].includes(filter) ? filter : 'all';
            set((s) => { s.shiftActivity.filter = next; });
        },

        async refresh() {
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId) return;
            const had = (get().shiftActivity.events?.length || 0) > 0;
            set((s) => {
                if (had) s.shiftActivity.refreshing = true;
                else s.shiftActivity.loading = true;
                s.shiftActivity.error = null;
            });
            try {
                const res = await getJson(`/pos/register/${registerId}/shift/activity`);
                set((s) => {
                    s.shiftActivity.events = Array.isArray(res?.events) ? res.events : [];
                    s.shiftActivity.counts = res?.counts || s.shiftActivity.counts;
                    s.shiftActivity.shift = res?.shift || null;
                    s.shiftActivity.loading = false;
                    s.shiftActivity.refreshing = false;
                    s.shiftActivity.lastPolledAt = Date.now();
                });
            } catch (err) {
                set((s) => {
                    s.shiftActivity.loading = false;
                    s.shiftActivity.refreshing = false;
                    s.shiftActivity.error = err?.message || 'Could not load shift activity.';
                });
            }
        },
    };
}
