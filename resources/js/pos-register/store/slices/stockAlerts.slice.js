// @ts-check
import { getJson } from '../../services/api.js';

/**
 * stockAlerts slice — surfaces POS-visible products that are out of
 * stock, below reorder level, or stock-tracked but missing a reorder
 * level (unconfigured). The cashier opens it from the topbar overflow
 * to see what needs attention before sales start failing.
 *
 * Buckets returned by the backend:
 *   out            — stock_on_hand <= 0 AND track_stock = true
 *   low            — stock_on_hand <= reorder_level AND > 0
 *   unconfigured   — track_stock=true but no reorder level set
 *
 * State:
 *   open           — modal visible
 *   alerts         — { out: Product[], low: Product[], unconfigured: Product[] }
 *   loading        — first fetch
 *   refreshing     — background refresh
 *   activeBucket   — 'out' | 'low' | 'unconfigured' (which list is shown)
 */
export function createStockAlertsSlice(set, get, _store) {
    return {
        open: false,
        alerts: { out: [], low: [], unconfigured: [] },
        // summary mirrors the bucket counts; populated by the 45s
        // heartbeat so the TopBar badge stays warm even when the modal
        // has never been opened.
        summary: { out: 0, low: 0 },
        loading: false,
        refreshing: false,
        error: null,
        activeBucket: 'out',
        lastPolledAt: 0,

        applySummary(part) {
            if (!part || typeof part !== 'object') return;
            set((s) => {
                s.stockAlerts.summary = {
                    out: Number(part.out || 0),
                    low: Number(part.low || 0),
                };
            });
        },

        openModal() {
            set((s) => {
                s.stockAlerts.open = true;
                s.ui.openModals = Array.from(new Set([...s.ui.openModals, 'stock-alerts']));
            });
            get().stockAlerts.refresh();
        },

        closeModal() {
            set((s) => {
                s.stockAlerts.open = false;
                s.ui.openModals = s.ui.openModals.filter((m) => m !== 'stock-alerts');
            });
        },

        setActiveBucket(bucket) {
            const next = ['out', 'low', 'unconfigured'].includes(bucket) ? bucket : 'out';
            set((s) => { s.stockAlerts.activeBucket = next; });
        },

        async refresh() {
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId) return;
            const had = (
                (get().stockAlerts.alerts?.out?.length || 0)
                + (get().stockAlerts.alerts?.low?.length || 0)
                + (get().stockAlerts.alerts?.unconfigured?.length || 0)
            ) > 0;
            set((s) => {
                if (had) s.stockAlerts.refreshing = true;
                else s.stockAlerts.loading = true;
                s.stockAlerts.error = null;
            });
            try {
                const res = await getJson(`/pos/register/${registerId}/stock-alerts`);
                set((s) => {
                    s.stockAlerts.alerts = res?.alerts || { out: [], low: [], unconfigured: [] };
                    s.stockAlerts.loading = false;
                    s.stockAlerts.refreshing = false;
                    s.stockAlerts.lastPolledAt = Date.now();
                });
            } catch (err) {
                set((s) => {
                    s.stockAlerts.loading = false;
                    s.stockAlerts.refreshing = false;
                    s.stockAlerts.error = err?.message || 'Could not load stock alerts.';
                });
            }
        },
    };
}
