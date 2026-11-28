// @ts-check
import { getJson, postJson } from '../../services/api.js';
import { playPayAtCounterChime } from '../../services/chime.js';
import { formatMoney } from '../../util/money.js';
import { orderRefLabel } from '../../util/orderRef.js';
import { nudgePrintNow } from '../../util/nativeBridge.js';
import { todayInTimeZone } from '../../util/time.js';

/**
 * Turn the /orders/{sale} detail into the held-bill shape cart.loadHeldSale
 * reads.
 *
 * Every line goes across whole. The server says on each line whether
 * unit_price already has the tax inside it, which membership plan it sells
 * and what it costs a member, and it sends the member on the sale with their
 * member pricing. Picking a few fields by hand here left all of that behind:
 * the till added 20% tax on top of a price that already had it, the card was
 * charged that figure, and the server then refused the sale because it priced
 * the basket at the real figure. The money was taken with no sale to show
 * for it.
 *
 * The discounts are not carried over. The server only lets staff with
 * discount rights send one, so bringing them back could lock a cashier out of
 * finishing the bill. The cashier sees the full price before taking payment,
 * is told what had been taken off (heldDiscountNotice), and can add it again.
 */
export function heldSaleFromDetail(sale) {
    return {
        sale_id: sale.id,
        hold_id: `held-${sale.id}`,
        customer: sale.customer ?? null,
        cart_discount_type: 'none',
        cart_discount_value: '',
        note: sale.note || '',
        source_type: sale.source_type || null,
        external_order_reference: sale.external_order_reference || null,
        payment_status: sale.payment_status || null,
        // What the server settles a kiosk order at, whatever the cart says.
        total: sale.total ?? null,
        // The membership a parked "renew on the till" bill renews.
        renew_membership_id: sale.renew_membership_id ?? null,
        // Stays on the cart above Pay until the sale is done (CartPanel).
        held_discount_notice: heldDiscountNotice(sale),
        items: (sale.items || []).map((item) => ({
            ...item,
            name: item.product_name ?? item.name,
            product_name: item.product_name ?? item.name,
            catalog_item_id: item.catalog_item_id ?? null,
            catalog_variant_id: item.catalog_variant_id ?? null,
            membership_plan_id: item.membership_plan_id ?? null,
        })),
    };
}

/**
 * What to tell the cashier about the discounts on a bill they recall, or
 * null when it had none.
 *
 * The bill comes back at full price (see heldSaleFromDetail). Without this
 * nobody was told, and a customer promised 10% off paid the full price. The
 * server sends the discounts as the cashier typed them (held_discounts), not
 * the money-off figures on the lines, which also count a member's own price.
 *
 * @param {{ held_discounts?: Array<{ scope?: string, type?: string, value?: number|string, name?: string }> }} sale
 * @returns {string|null}
 */
export function heldDiscountNotice(sale) {
    const discounts = Array.isArray(sale?.held_discounts) ? sale.held_discounts : [];
    const parts = discounts
        .filter((d) => Number(d?.value) > 0)
        .map((d) => {
            const value = Number(d.value);
            const figure = d.type === 'percent' ? `${value}%` : formatMoney(value);
            const what = d.scope === 'line' ? (String(d.name || '').trim() || 'one item') : 'the whole bill';
            return `${figure} off ${what}`;
        });

    if (parts.length === 0) return null;

    const shown = parts.length > 3 ? [...parts.slice(0, 3), `${parts.length - 3} more`] : parts;
    const list = shown.length === 1
        ? shown[0]
        : `${shown.slice(0, -1).join(', ')} and ${shown[shown.length - 1]}`;
    const again = parts.length === 1
        ? 'add it again if it still applies'
        : 'add them again if they still apply';

    return `This bill was held with ${list}. Discounts do not come back with a held bill, so ${again}.`;
}

/**
 * The cart lines as POST /orders/hold takes them.
 *
 * A parked bill comes back through heldSaleFromDetail, so it can only come
 * back with what was sent here. Each line says which membership plan it
 * sells and whether its price already has the tax inside it. Without the
 * plan, a parked membership came back as a custom amount: the member paid
 * and got no membership time. Without the tax flag, a price with the tax
 * inside it came back with the tax added again.
 *
 * @param {Array<Object>} lines  cart.lines
 */
export function heldBillItems(lines) {
    return (lines || []).map((l) => ({
        product_id: l.productId,
        membership_plan_id: l.membershipPlanId ?? null,
        product_name: l.productName,
        sku: l.sku,
        unit_price: l.unitPrice,
        tax_rate_percent: l.taxRatePercent,
        price_includes_tax: !!l.priceIncludesTax,
        quantity: l.quantity,
        discount_percent: l.lineDiscount?.type === 'percent' ? Number(l.lineDiscount.value) || 0 : 0,
        discount_amount: l.lineDiscount?.type === 'amount' ? Number(l.lineDiscount.value) || 0 : 0,
        note: l.note,
    }));
}

/**
 * A membership has to belong to someone. A bill parked with a membership on
 * it and no member could never be finished: the server refuses it only after
 * the card has been charged.
 *
 * @param {Array<Object>} lines  cart.lines
 * @param {number|null} customerId
 */
export function holdNeedsMember(lines, customerId) {
    return !customerId && (lines || []).some((l) => l.membershipPlanId != null);
}

export function createOrderHubSlice(set, get, _store) {
    return {
        open: false,
        loaded: false,
        activeTab: 'held',                  // held | unsettled | completed | voided
        sales: { held: [], unsettled: [], completed: [], voided: [] },
        counts: { held: 0, unsettled: 0, completed: 0, voided: 0, pay_at_counter: 0 },
        // Raw totals returned alongside `counts` so the nav cards can
        // show "12 of 47" when a filter is active. When no filter is
        // applied, this mirrors `counts` and the UI hides the secondary
        // number — same visual as before filters existed.
        unfilteredCounts: { held: 0, unsettled: 0, completed: 0, voided: 0, pay_at_counter: 0 },
        dashboard: null,                    // { channel_mix }
        dashboardOpen: false,
        dashboardError: null,
        // Track whether we've seen at least one counts payload so the first
        // load doesn't trigger a chime for every pay-at-counter order
        // already on the books when the cashier opens the POS.
        _countsSeeded: false,
        selectedSaleId: null,
        selectedSaleDetail: null,
        selectedSaleCustomer: null,                         // { id, name, phone, email, order_count, total_spent, last_order_at, recent_orders[] }
        detailLoading: false,
        // Hover-prefetch cache. Keyed by sale id → { detail, fetchedAt }.
        // SaleRow primes this on mouseenter / focus so the click→detail
        // round-trip feels instant. selectSale paints from here first if
        // the cache is < 8s old, then refetches in the background so the
        // user never sees truly stale data.
        prefetchedSaleDetails: {},
        loading: false,
        error: null,
        tabSeenTopId: {},                                   // { [tab]: highest-seen sale id } — drives the new-sale dot on Refresh
        lastRefreshedAt: 0,                                 // epoch ms — drives the "Updated Ns ago" text on the recap strip

        // UX preferences — persisted in localStorage so they survive
        // reloads. The drawer reads these and applies them on top of the
        // tab's sale list. Initialized from storage in init.persist().
        filters: { channel: '', payment: '', window: '' },  // channel: pos|web|kiosk; payment: paid|unpaid|partial; window: '1h'|'today'
        sortBy: 'newest',                                   // newest|oldest|value_desc|value_asc
        density: 'comfortable',                             // comfortable|compact
        savedViews: [],                                     // [{ id, name, filters, sortBy, tab }] — cashier-named filter presets
        selectedSaleIds: [],                                // multi-select set on completed tab for bulk actions
        pinnedSaleIds: [],                                  // cashier-pinned sales sticky to the top of any tab
        activityEvents: [],                                 // [{ id, event, description, at, actor_name }] — loaded on detail open
        activityLoading: false,
        compare: { today: { count: 0, revenue: 0 }, yesterday: { count: 0, revenue: 0 } },
        audioMuted: false,                                  // mute the pay-at-counter chime locally
        pollPausedUntil: 0,                                 // epoch ms — drawer poll skipped while now() < this
        mineOnly: false,                                    // restrict the hub to sales the signed-in cashier opened
        customerSearchResults: null,                        // { term, sales[] } — tab-agnostic search result set, null when not active
        customerSearchLoading: false,
        zReport: null,                                      // { date, totals, hourly[], channel_mix[], payment_mix[] }
        zReportOpen: false,
        zReportLoading: false,
        zReportDate: '',
        tagsBySaleId: {},                                   // { [saleId]: ['VIP','Complaint',...] } — local triage labels
        tagFilter: '',                                      // active tag-filter chip (matches sales tagged with this value)

        openDrawer() {
            get().orderHub.hydratePreferences();
            set((s) => {
                s.orderHub.open = true;
                // Reset stale detail from a previous session so the user always
                // re-opens to the list, not to whatever was last selected.
                s.orderHub.selectedSaleId = null;
                s.orderHub.selectedSaleDetail = null;
                s.orderHub.detailLoading = false;
                s.ui.openModals = Array.from(new Set([...s.ui.openModals, 'order-hub']));
            });
            get().orderHub.refreshCounts();
            const tab = get().orderHub.activeTab;
            get().orderHub.loadTab(tab);
            // Warm the completed tab in the background so the recap strip
            // (Sales today / Revenue / Avg sale) has data even before
            // the cashier clicks into Completed. Best-effort — failure
            // just leaves the strip hidden until they navigate over.
            if (tab !== 'completed') {
                Promise.resolve().then(() => get().orderHub.loadTab('completed')).catch(() => {});
            }
        },

        closeDrawer() {
            set((s) => {
                s.orderHub.open = false;
                s.orderHub.selectedSaleId = null;
                s.orderHub.selectedSaleDetail = null;
                s.orderHub.detailLoading = false;
                s.ui.openModals = s.ui.openModals.filter((m) => m !== 'order-hub');
            });
        },

        setTab(tab) {
            set((s) => {
                s.orderHub.activeTab = tab;
                // Clearing detail when switching tabs avoids showing a detail
                // from a tab the user just left.
                s.orderHub.selectedSaleId = null;
                s.orderHub.selectedSaleDetail = null;
            });
            get().orderHub.loadTab(tab);
        },

        async refreshCounts() {
            const registerId = get().bootstrap.config?.registerId;
            if (!registerId) return;
            // Pass the active filters so the server returns counts that
            // match what the cashier sees inside each tab — no more
            // confusing "Held 12" alongside a 3-row filtered list.
            // Server still ships the unfiltered totals so the UI can
            // render "filtered / total" hints.
            const filters = get().orderHub.filters || {};
            const mineOnly = get().orderHub.mineOnly;
            const params = new URLSearchParams();
            if (filters.channel) params.set('channel', filters.channel);
            if (filters.payment) params.set('payment', filters.payment);
            if (filters.window) params.set('window', filters.window);
            if (mineOnly) params.set('mine', '1');
            const qs = params.toString();
            try {
                const res = await getJson(`/pos/register/${registerId}/orders/hub/counts${qs ? `?${qs}` : ''}`);
                if (res?.counts) {
                    const before = get().orderHub.counts?.pay_at_counter ?? 0;
                    const after = Number(res.counts.pay_at_counter ?? 0);
                    const seeded = get().orderHub._countsSeeded;
                    set((s) => {
                        s.orderHub.counts = res.counts;
                        // Raw totals come back as `unfiltered`; when no
                        // filter is active server mirrors counts so the
                        // UI can use a single equality check to decide
                        // whether to show the "of N" hint.
                        s.orderHub.unfilteredCounts = res.unfiltered || res.counts;
                        // Yesterday/today comparison — server batched both into
                        // the counts query so we get the delta without a
                        // second round-trip.
                        if (res.today && res.yesterday) {
                            s.orderHub.compare = {
                                // revenue is after refunds, the same figure
                                // as the today chip in the top bar.
                                today: {
                                    count: Number(res.today.count || 0),
                                    revenue: Number(res.today.revenue || 0),
                                    // Before refunds, for the average sale.
                                    salesTotal: Number(res.today.sales_total || 0),
                                    fromServer: true,
                                },
                                yesterday: {
                                    count: Number(res.yesterday.count || 0),
                                    revenue: Number(res.yesterday.revenue || 0),
                                },
                            };
                        }
                        s.orderHub._countsSeeded = true;
                    });
                    // Only chime on a genuine increase after the first
                    // seed — otherwise opening the POS during a busy day
                    // would replay the chime for every existing order.
                    // Respect the local audio-mute toggle too.
                    if (seeded && after > before && !get().orderHub.audioMuted) {
                        playPayAtCounterChime();
                    }
                }
            } catch (_e) { /* ignore */ }
        },

        toggleDashboard() {
            set((s) => { s.orderHub.dashboardOpen = !s.orderHub.dashboardOpen; });
            if (get().orderHub.dashboardOpen) get().orderHub.loadDashboard();
        },

        async loadDashboard() {
            const registerId = get().bootstrap.config?.registerId;
            if (!registerId) return;
            try {
                const res = await getJson(`/pos/register/${registerId}/hub/dashboard`);
                set((s) => { s.orderHub.dashboard = res || null; s.orderHub.dashboardError = null; });
            } catch (err) {
                // Record the failure so the UI can show a clear message
                // instead of stalling on "Loading dashboard…" forever. The
                // kiosk-mode call hits the owner-auth route and 401s — that
                // surfaces here so the cashier sees what happened.
                const isAuth = err?.status === 401 || err?.status === 403;
                set((s) => {
                    s.orderHub.dashboard = null;
                    s.orderHub.dashboardError = isAuth
                        ? 'Stats are only available when signed in as the register owner.'
                        : (err?.message || 'Could not load dashboard right now.');
                });
            }
        },

        setFilter(key, value) {
            const allowed = ['channel', 'payment', 'window'];
            if (!allowed.includes(key)) return;
            set((s) => { s.orderHub.filters[key] = String(value ?? ''); });
            try {
                const cur = get().orderHub.filters;
                localStorage.setItem('pos.react.orderHub.filters', JSON.stringify(cur));
            } catch (_e) { /* private mode */ }
            // Re-pull the active tab so the filter narrows the full
            // dataset, not just whatever 50 rows are already cached.
            const tab = get().orderHub.activeTab;
            if (tab) get().orderHub.loadTab(tab);
            // Refresh nav-card counts too — they're filter-aware now so
            // the badge on each card matches the list inside the tab.
            get().orderHub.refreshCounts();
        },

        clearFilters() {
            set((s) => { s.orderHub.filters = { channel: '', payment: '', window: '' }; });
            try { localStorage.removeItem('pos.react.orderHub.filters'); } catch (_e) {}
            const tab = get().orderHub.activeTab;
            if (tab) get().orderHub.loadTab(tab);
            get().orderHub.refreshCounts();
        },

        setSortBy(sortBy) {
            const allowed = ['newest', 'oldest', 'value_desc', 'value_asc'];
            const next = allowed.includes(String(sortBy)) ? String(sortBy) : 'newest';
            set((s) => { s.orderHub.sortBy = next; });
            try { localStorage.setItem('pos.react.orderHub.sortBy', next); } catch (_e) {}
            const tab = get().orderHub.activeTab;
            if (tab) get().orderHub.loadTab(tab);
        },

        toggleDensity() {
            set((s) => {
                s.orderHub.density = s.orderHub.density === 'compact' ? 'comfortable' : 'compact';
            });
            try { localStorage.setItem('pos.react.orderHub.density', get().orderHub.density); } catch (_e) {}
        },

        /**
         * Saved views — named bundles of (tab + filters + sort). Lets
         * cashiers stash "Today's unpaid web orders" or "Kiosk orders
         * this hour" and recall them with one click. Persisted in
         * localStorage so they survive reloads. Capped at 8 to avoid
         * the dropdown becoming a graveyard.
         */
        saveCurrentView(name) {
            const trimmed = String(name ?? '').trim().slice(0, 32);
            if (!trimmed) return;
            const state = get().orderHub;
            const next = {
                id: `view-${Date.now()}-${Math.floor(Math.random() * 1000)}`,
                name: trimmed,
                tab: state.activeTab,
                filters: { ...(state.filters || {}) },
                sortBy: state.sortBy,
            };
            set((s) => {
                const existing = Array.isArray(s.orderHub.savedViews) ? s.orderHub.savedViews : [];
                const without = existing.filter((v) => String(v.name).toLowerCase() !== trimmed.toLowerCase());
                s.orderHub.savedViews = [next, ...without].slice(0, 8);
            });
            try { localStorage.setItem('pos.react.orderHub.savedViews', JSON.stringify(get().orderHub.savedViews)); } catch (_e) {}
            get().ui?.toast?.('success', `Saved view "${trimmed}".`);
        },

        applyView(viewId) {
            const view = (get().orderHub.savedViews || []).find((v) => v.id === viewId);
            if (!view) return;
            set((s) => {
                s.orderHub.activeTab = view.tab || 'held';
                s.orderHub.filters = { ...(view.filters || { channel: '', payment: '', window: '' }) };
                s.orderHub.sortBy = view.sortBy || 'newest';
                s.orderHub.selectedSaleId = null;
                s.orderHub.selectedSaleDetail = null;
                s.orderHub.selectedSaleCustomer = null;
            });
            try {
                localStorage.setItem('pos.react.orderHub.filters', JSON.stringify(get().orderHub.filters));
                localStorage.setItem('pos.react.orderHub.sortBy', get().orderHub.sortBy);
            } catch (_e) {}
            get().orderHub.loadTab(view.tab || 'held');
        },

        deleteView(viewId) {
            set((s) => {
                s.orderHub.savedViews = (s.orderHub.savedViews || []).filter((v) => v.id !== viewId);
            });
            try { localStorage.setItem('pos.react.orderHub.savedViews', JSON.stringify(get().orderHub.savedViews)); } catch (_e) {}
        },

        /**
         * Multi-select — toggle a sale's selection, clear all, or
         * select-all-visible. Used on the Completed tab to bulk-reprint
         * receipts. The drawer hides the select column on other tabs.
         */
        toggleSaleSelection(saleId) {
            const id = Number(saleId);
            if (!id) return;
            set((s) => {
                const cur = new Set((s.orderHub.selectedSaleIds || []).map((n) => Number(n)));
                if (cur.has(id)) cur.delete(id);
                else cur.add(id);
                s.orderHub.selectedSaleIds = Array.from(cur);
            });
        },

        selectAllVisible(rows) {
            const ids = Array.isArray(rows)
                ? rows.map((r) => Number(r?.id)).filter((n) => n > 0)
                : [];
            set((s) => { s.orderHub.selectedSaleIds = ids; });
        },

        clearSelection() {
            set((s) => { s.orderHub.selectedSaleIds = []; });
        },

        async bulkReprintReceipts() {
            const ids = (get().orderHub.selectedSaleIds || []).slice();
            if (ids.length === 0) {
                get().ui?.toast?.('warning', 'Select at least one completed sale first.');
                return;
            }
            // Fire sequentially so the print queue stays in order — a
            // burst of parallel POSTs would interleave receipts on a
            // shared printer. The endpoint is cheap (just enqueues a
            // print job) so sequential is fine for typical batch sizes.
            let ok = 0;
            let failed = 0;
            for (const id of ids) {
                try {
                    await get().orderHub.reprintReceipt(id);
                    ok += 1;
                } catch (_e) {
                    failed += 1;
                }
            }
            set((s) => { s.orderHub.selectedSaleIds = []; });
            const msg = failed === 0
                ? `Queued ${ok} receipt${ok === 1 ? '' : 's'} for reprint.`
                : `Queued ${ok}, ${failed} failed.`;
            get().ui?.toast?.(failed === 0 ? 'success' : 'warning', msg);
        },

        /**
         * Download the currently-visible sale list as CSV. The drawer
         * passes its filtered + sorted rows so the export matches what
         * the cashier sees. Useful for end-of-day reconciliation when
         * an owner wants a flat list to drop into Excel / Xero.
         */
        exportCsv(rows, tab) {
            if (!Array.isArray(rows) || rows.length === 0) {
                get().ui?.toast?.('warning', 'Nothing to export — apply a filter or open another tab.');
                return;
            }
            const header = [
                'id', 'status', 'payment_status', 'reference', 'customer',
                'item_count', 'subtotal', 'tax', 'discount', 'total',
                'held_at', 'completed_at', 'voided_at', 'created_at', 'note',
            ];
            const esc = (v) => {
                if (v == null) return '';
                const str = String(v).replace(/"/g, '""');
                return /[",\n\r]/.test(str) ? `"${str}"` : str;
            };
            const lines = [header.join(',')];
            for (const r of rows) {
                lines.push([
                    r.id, r.status, r.payment_status,
                    r.external_order_reference, r.customer?.name,
                    r.item_count, r.subtotal, r.tax_total, r.discount_total, r.total,
                    r.held_at, r.completed_at, r.voided_at, r.created_at,
                    r.note,
                ].map(esc).join(','));
            }
            const blob = new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            const stamp = new Date().toISOString().replace(/[:.]/g, '-').slice(0, 19);
            a.href = url;
            a.download = `pos-orders-${tab || 'export'}-${stamp}.csv`;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
            get().ui?.toast?.('success', `Exported ${rows.length} ${rows.length === 1 ? 'order' : 'orders'} to CSV.`);
        },

        /**
         * Mark the cashier as having "seen" the current sale list. The
         * drawer uses this to know whether to flag NEW sales that arrived
         * since the last visible refresh — the refresh button shows a
         * dot whenever the active tab's row count grows past this mark.
         */
        markTabSeen(tab) {
            if (!tab) return;
            const list = get().orderHub.sales?.[tab] || [];
            const topId = Number(list[0]?.id || 0);
            set((s) => {
                s.orderHub.tabSeenTopId = s.orderHub.tabSeenTopId || {};
                s.orderHub.tabSeenTopId[tab] = topId;
            });
        },

        hydratePreferences() {
            try {
                const filtersRaw = localStorage.getItem('pos.react.orderHub.filters');
                const sortBy = localStorage.getItem('pos.react.orderHub.sortBy');
                const density = localStorage.getItem('pos.react.orderHub.density');
                const viewsRaw = localStorage.getItem('pos.react.orderHub.savedViews');
                set((s) => {
                    if (filtersRaw) {
                        const parsed = JSON.parse(filtersRaw);
                        if (parsed && typeof parsed === 'object') {
                            s.orderHub.filters = {
                                channel: String(parsed.channel || ''),
                                payment: String(parsed.payment || ''),
                                window: String(parsed.window || ''),
                            };
                        }
                    }
                    if (sortBy) s.orderHub.sortBy = sortBy;
                    if (density === 'compact' || density === 'comfortable') s.orderHub.density = density;
                    if (viewsRaw) {
                        const parsed = JSON.parse(viewsRaw);
                        if (Array.isArray(parsed)) {
                            s.orderHub.savedViews = parsed.filter((v) => v && v.id && v.name).slice(0, 8);
                        }
                    }
                    const pinnedRaw = localStorage.getItem('pos.react.orderHub.pinnedSaleIds');
                    if (pinnedRaw) {
                        const parsed = JSON.parse(pinnedRaw);
                        if (Array.isArray(parsed)) {
                            s.orderHub.pinnedSaleIds = parsed.map((n) => Number(n)).filter((n) => n > 0);
                        }
                    }
                    const audioMuted = localStorage.getItem('pos.react.orderHub.audioMuted');
                    if (audioMuted === '1') s.orderHub.audioMuted = true;
                    const mineOnly = localStorage.getItem('pos.react.orderHub.mineOnly');
                    if (mineOnly === '1') s.orderHub.mineOnly = true;
                    const tagsRaw = localStorage.getItem('pos.react.orderHub.tagsBySaleId');
                    if (tagsRaw) {
                        const parsed = JSON.parse(tagsRaw);
                        if (parsed && typeof parsed === 'object') s.orderHub.tagsBySaleId = parsed;
                    }
                    const tagFilter = localStorage.getItem('pos.react.orderHub.tagFilter');
                    if (tagFilter) s.orderHub.tagFilter = tagFilter;
                });
            } catch (_e) { /* ignore */ }
        },

        async loadTab(tab) {
            const registerId = get().bootstrap.config?.registerId;
            if (!registerId) return;
            // Only flip the visible loading flag when we're fetching the
            // tab the cashier is actually looking at. Background warmups
            // (e.g. completed for the recap strip) shouldn't show a
            // spinner over the active tab.
            const isActive = get().orderHub.activeTab === tab;
            // Push the current filters / sort to the server so "Today" /
            // "Last hour" / channel narrowing applies against the full
            // dataset, not just whatever 50 rows the previous fetch
            // happened to pull back. The drawer also still runs the same
            // filter pass locally on the returned rows so toggling a
            // chip feels instant before the network round-trip finishes.
            const filters = get().orderHub.filters || {};
            const sortBy = get().orderHub.sortBy || 'newest';
            const mineOnly = get().orderHub.mineOnly;
            const params = new URLSearchParams();
            params.set('status', tab);
            if (filters.channel) params.set('channel', filters.channel);
            if (filters.payment) params.set('payment', filters.payment);
            if (filters.window) params.set('window', filters.window);
            if (sortBy && sortBy !== 'newest') params.set('sort', sortBy);
            if (mineOnly) params.set('mine', '1');

            if (isActive) set((s) => { s.orderHub.loading = true; s.orderHub.error = null; });
            try {
                const res = await getJson(`/pos/register/${registerId}/orders/hub?${params.toString()}`);
                set((s) => {
                    s.orderHub.sales[tab] = Array.isArray(res?.sales) ? res.sales : [];
                    if (isActive) {
                        s.orderHub.loading = false;
                        s.orderHub.loaded = true;
                        s.orderHub.lastRefreshedAt = Date.now();
                    }
                });
            } catch (err) {
                if (isActive) {
                    set((s) => {
                        s.orderHub.loading = false;
                        s.orderHub.error = err?.message || 'Failed to load orders.';
                    });
                }
            }
        },

        closeDetail() {
            set((s) => {
                s.orderHub.selectedSaleId = null;
                s.orderHub.selectedSaleDetail = null;
                s.orderHub.selectedSaleCustomer = null;
                s.orderHub.detailLoading = false;
            });
        },

        /**
         * Warm the prefetch cache for a sale id. Hits the same /orders/{id}
         * endpoint selectSale uses but stores the result in
         * prefetchedSaleDetails without touching `selectedSaleId`. Fires
         * from SaleRow on mouse-enter / focus so the click→detail paint
         * feels instant for any row the cashier passes over.
         *
         * Cheap: caps to ~8s freshness, skips if already cached, skips if
         * the sale is currently selected (selectSale handles refresh).
         */
        prefetchSale(saleId) {
            const registerId = get().bootstrap.config?.registerId;
            const id = Number(saleId);
            if (!registerId || !id) return;
            if (Number(get().orderHub.selectedSaleId) === id) return;
            const existing = get().orderHub.prefetchedSaleDetails?.[id];
            if (existing && (Date.now() - existing.fetchedAt) < 8000) return;
            // Fire and forget — never throws because the cache is purely
            // a "make clicks feel instant" optimisation. If the prefetch
            // fails, selectSale falls back to its own fetch with the
            // normal loading state.
            getJson(`/pos/register/${registerId}/orders/${id}`)
                .then((res) => {
                    const sale = res?.sale || null;
                    if (!sale) return;
                    set((s) => {
                        if (!s.orderHub.prefetchedSaleDetails) s.orderHub.prefetchedSaleDetails = {};
                        s.orderHub.prefetchedSaleDetails[id] = {
                            detail: sale,
                            fetchedAt: Date.now(),
                        };
                    });
                })
                .catch(() => { /* silent — non-critical */ });
        },

        async selectSale(saleId) {
            const registerId = get().bootstrap.config?.registerId;
            if (!registerId || !saleId) return;
            // Toggle: clicking the same selected row closes the detail.
            if (Number(get().orderHub.selectedSaleId) === Number(saleId)) {
                get().orderHub.closeDetail();
                return;
            }

            // Stale-while-revalidate: if hover-prefetch warmed the cache
            // recently, paint instantly from there. We still refetch
            // below so the cashier never sees more than ~8s old data.
            const cached = get().orderHub.prefetchedSaleDetails?.[saleId];
            const cacheFresh = cached && (Date.now() - cached.fetchedAt) < 8000;

            set((s) => {
                s.orderHub.selectedSaleId = saleId;
                s.orderHub.detailLoading = !cacheFresh;
                s.orderHub.selectedSaleDetail = cacheFresh ? cached.detail : null;
                s.orderHub.selectedSaleCustomer = null;
            });
            try {
                const res = await getJson(`/pos/register/${registerId}/orders/${saleId}`);
                const sale = res?.sale || null;
                set((s) => {
                    // Race protection: if the user clicked another sale before
                    // this promise resolved, don't overwrite with stale data.
                    if (Number(s.orderHub.selectedSaleId) !== Number(saleId)) return;
                    s.orderHub.selectedSaleDetail = sale;
                    s.orderHub.detailLoading = false;
                });
                // Customer touchpoint side-load — fire-and-forget so the
                // detail pane paints immediately; the customer card
                // appears once the lifetime stats land. Skipped silently
                // if there's no customer attached.
                const customerId = sale?.customer?.id || sale?.customer_id;
                if (customerId) {
                    try {
                        const cr = await getJson(`/pos/register/${registerId}/customers/${customerId}/detail`);
                        set((s) => {
                            if (Number(s.orderHub.selectedSaleId) !== Number(saleId)) return;
                            s.orderHub.selectedSaleCustomer = cr?.customer || null;
                        });
                    } catch (_e) { /* non-fatal */ }
                }
                // Activity feed side-load — non-fatal if it fails. Lets
                // the detail pane render "no activity yet" instead of
                // stalling.
                get().orderHub.loadActivity(saleId);
            } catch (err) {
                set((s) => {
                    if (Number(s.orderHub.selectedSaleId) !== Number(saleId)) return;
                    s.orderHub.detailLoading = false;
                    s.orderHub.error = err?.message || 'Failed to load order detail.';
                });
            }
        },

        async recall(saleId) {
            const registerId = get().bootstrap.config?.registerId;
            if (!registerId) return;
            try {
                const res = await getJson(`/pos/register/${registerId}/orders/${saleId}`);
                const sale = res?.sale;
                if (!sale || sale.status !== 'held') {
                    get().ui.toast('error', 'This bill is no longer held.');
                    get().orderHub.refreshCounts();
                    get().orderHub.loadTab(get().orderHub.activeTab);
                    return;
                }
                // Kiosk / web orders the customer placed and then pays
                // for at the desk — recalling one opens the checkout sheet.
                const isPayAtCounter = (sale.source_type === 'kiosk' || sale.source_type === 'web')
                    && (sale.payment_status === 'unpaid' || sale.payment_status === '');

                get().cart.loadHeldSale(heldSaleFromDetail(sale));

                // Only one toast shows at a time, so the discount notice goes
                // in the same one, and stays up longer: the cashier has to
                // read it before taking payment.
                const discountNotice = heldDiscountNotice(sale);

                if (isPayAtCounter) {
                    // Show the daily order number (receipt_number) the customer was
                    // quoted, not the raw sale id behind external_order_reference.
                    const ref = orderRefLabel(sale, { payAtCounter: true });
                    // The customer is at the counter waiting to pay — opening
                    // the checkout modal automatically removes the extra "click
                    // Pay" step. Opens on the register's default tender; the
                    // cashier can switch method inside the modal. Not when a
                    // discount has dropped off: the cashier puts it back first.
                    if (!discountNotice) get().checkout?.openForMethod?.();
                    get().ui.toast(
                        discountNotice ? 'warning' : 'info',
                        discountNotice
                            ? `Customer order ${ref} is waiting. ${discountNotice}`
                            : `Customer order ${ref} is waiting — take payment to finish it.`,
                        discountNotice ? 10000 : 5000,
                    );
                } else if (discountNotice) {
                    get().ui.toast('warning', `Recalled bill #${saleId}. ${discountNotice}`, 10000);
                } else {
                    get().ui.toast('info', `Recalled bill #${saleId}.`);
                }
                get().orderHub.closeDrawer();
            } catch (err) {
                get().ui.toast('error', err?.message || 'Recall failed.');
            }
        },

        async clearHeld(saleId) {
            const registerId = get().bootstrap.config?.registerId;
            if (!registerId) return;
            try {
                await postJson(`/pos/register/${registerId}/orders/${saleId}/clear-held`, {});
                get().ui.toast('success', `Discarded held bill #${saleId}.`);
                // If the discarded sale was open in the detail pane, close it.
                if (Number(get().orderHub.selectedSaleId) === Number(saleId)) {
                    get().orderHub.closeDetail();
                }
                get().orderHub.refreshCounts();
                get().orderHub.loadTab(get().orderHub.activeTab);
            } catch (err) {
                get().ui.toast('error', err?.message || 'Failed to discard held bill.');
            }
        },

        async confirmVoid(saleId) {
            const registerId = get().bootstrap.config?.registerId;
            if (!registerId) return;
            try {
                await postJson(`/pos/register/${registerId}/orders/${saleId}/void`, {});
                get().ui.toast('success', `Voided order #${saleId}.`);
                get().ui.closeVoidModal();
                // Drop the now-stale detail; user clicked Void on a sale that
                // shouldn't exist in this tab anymore.
                if (Number(get().orderHub.selectedSaleId) === Number(saleId)) {
                    get().orderHub.closeDetail();
                }
                get().orderHub.refreshCounts();
                get().orderHub.loadTab(get().orderHub.activeTab);
            } catch (err) {
                get().ui.toast('error', err?.message || 'Void failed.');
            }
        },

        async reprintReceipt(saleId) {
            const registerId = get().bootstrap.config?.registerId;
            if (!registerId) return;
            try {
                const res = await postJson(`/pos/register/${registerId}/orders/${saleId}/reprint-receipt`, {});
                nudgePrintNow();
                get().ui.toast('success', res?.message || 'Receipt reprint queued.');
            } catch (err) {
                get().ui.toast('error', err?.message || 'Reprint failed.');
            }
        },

        /**
         * Save a free-form note against a sale. The server appends the
         * new text with a timestamped attribution so the trail stays
         * intact; we patch the open detail with the returned string so
         * the cashier sees the addition without a full refetch.
         */
        async addSaleNote(saleId, body) {
            const registerId = get().bootstrap.config?.registerId;
            const trimmed = String(body ?? '').trim();
            if (!registerId || !trimmed) {
                get().ui?.toast?.('warning', 'Note text required.');
                return false;
            }
            try {
                const res = await postJson(`/pos/register/${registerId}/orders/${saleId}/note`, { note: trimmed });
                if (!res?.ok) {
                    get().ui?.toast?.('error', res?.message || 'Could not save note.');
                    return false;
                }
                set((s) => {
                    if (Number(s.orderHub.selectedSaleId) === Number(saleId) && s.orderHub.selectedSaleDetail) {
                        s.orderHub.selectedSaleDetail.notes = res.note;
                        s.orderHub.selectedSaleDetail.note = res.note;
                    }
                });
                get().ui?.toast?.('success', 'Note saved.');
                return true;
            } catch (err) {
                get().ui?.toast?.('error', err?.payload?.message || err?.message || 'Could not save note.');
                return false;
            }
        },

        async loadActivity(saleId) {
            const registerId = get().bootstrap.config?.registerId;
            if (!registerId) return;
            set((s) => { s.orderHub.activityLoading = true; s.orderHub.activityEvents = []; });
            try {
                const res = await getJson(`/pos/register/${registerId}/orders/${saleId}/activity`);
                set((s) => {
                    s.orderHub.activityEvents = Array.isArray(res?.events) ? res.events : [];
                    s.orderHub.activityLoading = false;
                });
            } catch (_e) {
                set((s) => { s.orderHub.activityEvents = []; s.orderHub.activityLoading = false; });
            }
        },

        /**
         * Audio toggle — silences the pay-at-counter chime locally so
         * a cashier on a quiet shift can keep the visual cues but skip
         * the noise. Persisted so it sticks across reloads. The nav-card
         * counts still update either way.
         */
        toggleAudio() {
            set((s) => { s.orderHub.audioMuted = !s.orderHub.audioMuted; });
            try { localStorage.setItem('pos.react.orderHub.audioMuted', get().orderHub.audioMuted ? '1' : '0'); } catch (_e) {}
        },

        /**
         * Pause the drawer's poll for N seconds. Useful when a cashier
         * is mid-handover or running an end-of-day report and the 5s
         * adaptive poll keeps stealing focus. The poll loop checks
         * pollPausedUntil on each tick and skips if it's in the future.
         */
        snoozePolling(seconds = 180) {
            const ms = Math.max(15, Math.min(1800, Number(seconds) || 180)) * 1000;
            set((s) => { s.orderHub.pollPausedUntil = Date.now() + ms; });
        },

        resumePolling() {
            set((s) => { s.orderHub.pollPausedUntil = 0; });
            const tab = get().orderHub.activeTab;
            if (tab) {
                get().orderHub.refreshCounts();
                get().orderHub.loadTab(tab);
            }
        },

        /**
         * "Mine only" — toggle the server-scoped cashier filter. The
         * controller restricts hubList rows to pos_sales.cashier_user_id
         * matching the signed-in user. Persists in localStorage so a
         * cashier on a shared register stays scoped after a reload.
         */
        toggleMineOnly() {
            set((s) => { s.orderHub.mineOnly = !s.orderHub.mineOnly; });
            try { localStorage.setItem('pos.react.orderHub.mineOnly', get().orderHub.mineOnly ? '1' : '0'); } catch (_e) {}
            const tab = get().orderHub.activeTab;
            if (tab) get().orderHub.loadTab(tab);
            // Nav-card counts respect mineOnly too — re-fetch so the
            // cashier doesn't see a 50-bill badge with their 3 in view.
            get().orderHub.refreshCounts();
        },

        /**
         * Hub-level customer search — finds sales attached to a customer
         * (by name / phone / email substring) across every tab. The
         * drawer renders the result set as a separate view when the
         * in-tab search returns nothing and the term is >= 2 chars.
         */
        async searchByCustomer(term) {
            const registerId = get().bootstrap.config?.registerId;
            const clean = String(term ?? '').trim();
            if (!registerId || clean.length < 2) return;
            set((s) => { s.orderHub.customerSearchLoading = true; });
            try {
                const params = new URLSearchParams({ q: clean });
                const res = await getJson(`/pos/register/${registerId}/orders/by-customer?${params.toString()}`);
                set((s) => {
                    s.orderHub.customerSearchResults = { term: clean, sales: Array.isArray(res?.sales) ? res.sales : [] };
                    s.orderHub.customerSearchLoading = false;
                });
            } catch (err) {
                set((s) => {
                    s.orderHub.customerSearchResults = { term: clean, sales: [] };
                    s.orderHub.customerSearchLoading = false;
                });
                get().ui?.toast?.('error', err?.payload?.message || 'Customer search failed.');
            }
        },

        clearCustomerSearch() {
            set((s) => { s.orderHub.customerSearchResults = null; });
        },

        /**
         * Z-report — load + open the end-of-day breakdown modal. Date
         * defaults to today; the modal lets the cashier change it.
         */
        async openZReport(date) {
            const registerId = get().bootstrap.config?.registerId;
            if (!registerId) return;
            // Today at the gym, not today in UTC. The server reads the date as
            // a day in the gym's own time zone, so the UTC date opened a US
            // gym's report on tomorrow every evening at closing time.
            const timeZone = get().bootstrap.config?.timezone
                || get().catalog?.snapshot?.gym?.timezone
                || '';
            const today = todayInTimeZone(timeZone);
            const target = (date && /^\d{4}-\d{2}-\d{2}$/.test(date)) ? date : today;
            set((s) => {
                s.orderHub.zReportOpen = true;
                s.orderHub.zReportLoading = true;
                s.orderHub.zReportDate = target;
                s.ui.openModals = Array.from(new Set([...(s.ui.openModals || []), 'z-report']));
            });
            try {
                const res = await getJson(`/pos/register/${registerId}/reports/z-report?date=${encodeURIComponent(target)}`);
                set((s) => {
                    s.orderHub.zReport = res || null;
                    s.orderHub.zReportLoading = false;
                });
            } catch (err) {
                set((s) => {
                    s.orderHub.zReport = null;
                    s.orderHub.zReportLoading = false;
                });
                get().ui?.toast?.('error', err?.payload?.message || 'Could not load Z-report.');
            }
        },

        closeZReport() {
            set((s) => {
                s.orderHub.zReportOpen = false;
                s.ui.openModals = (s.ui.openModals || []).filter((m) => m !== 'z-report');
            });
        },

        /**
         * Sale tags — quick triage labels per sale (VIP, Complaint,
         * Follow-up, Pending callback). Stored client-side in
         * localStorage so different cashiers can keep their own
         * triage state without polluting the shared DB. Future server-
         * side promotion can replace this without changing the UI.
         */
        toggleSaleTag(saleId, tag) {
            const id = Number(saleId);
            const label = String(tag ?? '').trim();
            if (!id || !label) return;
            set((s) => {
                const map = { ...(s.orderHub.tagsBySaleId || {}) };
                const current = new Set(Array.isArray(map[id]) ? map[id] : []);
                if (current.has(label)) current.delete(label);
                else current.add(label);
                if (current.size === 0) delete map[id];
                else map[id] = Array.from(current);
                s.orderHub.tagsBySaleId = map;
            });
            try { localStorage.setItem('pos.react.orderHub.tagsBySaleId', JSON.stringify(get().orderHub.tagsBySaleId)); } catch (_e) {}
        },

        setTagFilter(tag) {
            set((s) => { s.orderHub.tagFilter = String(tag ?? ''); });
            try { localStorage.setItem('pos.react.orderHub.tagFilter', get().orderHub.tagFilter); } catch (_e) {}
        },

        /**
         * Pin / unpin a sale to the top of the visible list. Pure
         * client-side — persisted in localStorage so a cashier's pinned
         * rows survive reloads. The drawer reads pinnedSaleIds and
         * sorts them above the rest of the visible set on render.
         */
        togglePinSale(saleId) {
            const id = Number(saleId);
            if (!id) return;
            set((s) => {
                const cur = new Set((s.orderHub.pinnedSaleIds || []).map((n) => Number(n)));
                if (cur.has(id)) cur.delete(id);
                else cur.add(id);
                s.orderHub.pinnedSaleIds = Array.from(cur);
            });
            try { localStorage.setItem('pos.react.orderHub.pinnedSaleIds', JSON.stringify(get().orderHub.pinnedSaleIds)); } catch (_e) {}
        },

        async refundPayment(paymentId, amount, reason) {
            const registerId = get().bootstrap.config?.registerId;
            if (!registerId) return;
            // Read the open sale again in place. selectSale() on the sale
            // already open closes it instead, so it cannot be used here.
            const reloadOpenSale = async () => {
                const saleId = get().orderHub.selectedSaleId;
                if (!saleId) return;
                try {
                    const fresh = await getJson(`/pos/register/${registerId}/orders/${saleId}`);
                    set((s) => {
                        if (Number(s.orderHub.selectedSaleId) !== Number(saleId) || !fresh?.sale) return;
                        s.orderHub.selectedSaleDetail = fresh.sale;
                    });
                } catch (_e) { /* the detail stays as it was */ }
            };
            try {
                const res = await postJson(`/pos/register/${registerId}/payments/${paymentId}/refund`, {
                    amount: Number(amount),
                    reason: reason || 'requested_by_customer',
                });
                // A sale that paid for a membership: say what happened to the
                // membership, and warn when the cashier still has to check it.
                // One toast shows at a time, so it goes in the same one.
                const membership = res?.membership;
                if (membership?.message) {
                    get().ui.toast(
                        membership.outcome === 'kept' ? 'warning' : 'success',
                        `Refund #${res?.refund?.id} recorded. ${membership.message}`,
                        9000,
                    );
                } else {
                    get().ui.toast('success', `Refund #${res?.refund?.id} recorded.`);
                }
                get().ui.closeRefundModal();
                // Refresh BOTH the list (refund flag/total may change) and
                // the open detail so the new refund row shows immediately.
                get().orderHub.refreshCounts();
                get().orderHub.loadTab(get().orderHub.activeTab);
                reloadOpenSale();
            } catch (err) {
                // A card refund can fail with a message to check Stripe first,
                // which takes longer to read than the usual toast allows.
                get().ui.toast('error', err?.message || 'Refund failed.', 10000);
                // So what is left to refund is not a figure from before a
                // refund that was recorded meanwhile.
                reloadOpenSale();
            }
        },
    };
}
