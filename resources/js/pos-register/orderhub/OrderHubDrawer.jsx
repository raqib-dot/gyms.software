// @ts-check
import React, { memo, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { useShallow } from 'zustand/react/shallow';

// Provides a stable `requestConfirm(opts)` to every row + the detail pane so
// they open the ONE centrally-mounted HubConfirm dialog (see OrderHubDrawer).
// The value is a stable callback, so consuming it never re-renders the rows.
const HubConfirmContext = React.createContext(null);
import { useStore } from '../hooks/useStore.js';
import { useWorkspaceLabels } from '../hooks/useWorkspaceLabel.js';
import { formatMoney } from '../util/money.js';
import { relativeTime } from '../util/time.js';
import { orderRefLabel } from '../util/orderRef.js';

// Tab id list — order + status keys. Display labels are looked up per
// workspace inside the component (see `navItems` below) so a gym can
// re-word them without touching the JSX.
const TAB_IDS = ['held', 'unsettled', 'completed', 'voided'];

export default function OrderHubDrawer() {
    const open = useStore((s) => s.orderHub.open);
    const activeTab = useStore((s) => s.orderHub.activeTab);
    const sales = useStore(useShallow((s) => s.orderHub.sales[s.orderHub.activeTab] || []));
    const counts = useStore(useShallow((s) => s.orderHub.counts));
    // Raw totals — used to render "X of Y" on the nav cards when a
    // filter narrows the visible bucket. The server returns this in
    // the same response as `counts` so no extra round-trip is needed.
    const unfilteredCounts = useStore(useShallow((s) => s.orderHub.unfilteredCounts || {}));
    const loading = useStore((s) => s.orderHub.loading);
    const error = useStore((s) => s.orderHub.error);
    const selectedSaleId = useStore((s) => s.orderHub.selectedSaleId);
    const hasDetail = useStore((s) => Boolean(s.orderHub.selectedSaleDetail || s.orderHub.detailLoading));

    const closeDrawer = useStore((s) => s.orderHub.closeDrawer);
    const setTab = useStore((s) => s.orderHub.setTab);
    const selectSale = useStore((s) => s.orderHub.selectSale);
    const refreshCounts = useStore((s) => s.orderHub.refreshCounts);
    const loadTab = useStore((s) => s.orderHub.loadTab);
    const closeDetail = useStore((s) => s.orderHub.closeDetail);

    // Persisted UX preferences from the slice — filters, sort order,
    // density. The drawer reads + applies on top of the tab's list.
    const filters = useStore(useShallow((s) => s.orderHub.filters));
    const sortBy = useStore((s) => s.orderHub.sortBy);
    const density = useStore((s) => s.orderHub.density);
    const setFilter = useStore((s) => s.orderHub.setFilter);
    const clearFilters = useStore((s) => s.orderHub.clearFilters);
    const setSortBy = useStore((s) => s.orderHub.setSortBy);
    const toggleDensity = useStore((s) => s.orderHub.toggleDensity);
    const savedViews = useStore(useShallow((s) => s.orderHub.savedViews));
    const saveCurrentView = useStore((s) => s.orderHub.saveCurrentView);
    const applyView = useStore((s) => s.orderHub.applyView);
    const deleteView = useStore((s) => s.orderHub.deleteView);
    // Multi-select state for bulk operations on the Completed tab.
    const selectedSaleIds = useStore(useShallow((s) => s.orderHub.selectedSaleIds));
    const toggleSaleSelection = useStore((s) => s.orderHub.toggleSaleSelection);
    const selectAllVisible = useStore((s) => s.orderHub.selectAllVisible);
    const clearSelection = useStore((s) => s.orderHub.clearSelection);
    const bulkReprintReceipts = useStore((s) => s.orderHub.bulkReprintReceipts);
    // Pinned sale set — pure-client favourites that float above the
    // sort. Stored as an array in the slice, projected into a Set
    // here so the filter+sort memo can do O(1) membership tests.
    const pinnedIds = useStore(useShallow((s) => s.orderHub.pinnedSaleIds));
    const pinnedSet = useMemo(() => new Set((pinnedIds || []).map((n) => Number(n))), [pinnedIds]);

    // Today's recap — uses useStore so the count + revenue stay live
    // as the 10s poll refreshes the completed tab.
    const todayCount = useStore((s) => (s.orderHub.sales.completed || []).length);
    const todayRevenue = useStore((s) => (s.orderHub.sales.completed || []).reduce((sum, sale) => sum + Number(sale.total || 0), 0));
    // Yesterday comparison — populated by hubCounts in a single query
    // alongside the live counts. Lets the recap show "Today: 84 (+12)
    // vs yesterday" without a separate round-trip.
    const compare = useStore(useShallow((s) => s.orderHub.compare));
    // The server's figure is after refunds, like the today chip and like
    // yesterday's figure it is compared with. Adding up the completed list
    // here counted a refunded sale at full value, so it is only a fallback
    // until the first counts poll lands. The average sale stays on what was
    // rung up.
    const fromServer = !!compare?.today?.fromServer;
    const todayTakings = fromServer ? Number(compare.today.revenue || 0) : todayRevenue;
    // Count and average come from the same server figures as the revenue, so
    // all three describe the same sales. The completed list is only a
    // fallback until the first counts poll lands.
    const recapCount = fromServer ? Number(compare.today.count || 0) : todayCount;
    const recapAverage = fromServer
        ? (recapCount > 0 ? Number(compare.today.salesTotal || 0) / recapCount : 0)
        : (todayCount > 0 ? todayRevenue / todayCount : 0);
    // A refund today of an earlier day's sale is money out of today's
    // drawer, so the strip shows even before today's first sale.
    const showRecap = recapCount > 0 || (fromServer && todayTakings !== 0);
    const audioMuted = useStore((s) => s.orderHub.audioMuted);
    const toggleAudio = useStore((s) => s.orderHub.toggleAudio);
    const pollPausedUntil = useStore((s) => s.orderHub.pollPausedUntil);
    const snoozePolling = useStore((s) => s.orderHub.snoozePolling);
    const resumePolling = useStore((s) => s.orderHub.resumePolling);
    const mineOnly = useStore((s) => s.orderHub.mineOnly);
    const toggleMineOnly = useStore((s) => s.orderHub.toggleMineOnly);
    const customerSearchResults = useStore(useShallow((s) => s.orderHub.customerSearchResults));
    const customerSearchLoading = useStore((s) => s.orderHub.customerSearchLoading);
    const searchByCustomer = useStore((s) => s.orderHub.searchByCustomer);
    const clearCustomerSearch = useStore((s) => s.orderHub.clearCustomerSearch);
    const openZReport = useStore((s) => s.orderHub.openZReport);
    const zReportOpen = useStore((s) => s.orderHub.zReportOpen);
    const tagsBySaleId = useStore(useShallow((s) => s.orderHub.tagsBySaleId));
    const tagFilter = useStore((s) => s.orderHub.tagFilter);
    const setTagFilter = useStore((s) => s.orderHub.setTagFilter);

    // Cashier-facing copy comes from the workspace label map, pulled
    // here once and threaded down, so a gym can re-word the tab labels
    // and empty states without editing this file.
    const wsLabels = useWorkspaceLabels();
    const wsLabel = (key, fallback) => {
        const v = wsLabels[key];
        return (typeof v === 'string' && v) ? v : fallback;
    };
    const exportCsv = useStore((s) => s.orderHub.exportCsv);
    const markTabSeen = useStore((s) => s.orderHub.markTabSeen);
    // Note: the live "Updated Ns ago" tick used to live here and ticked
    // the entire drawer once per second. Extracted into <LiveUpdatedAgo />
    // below so only that small label re-renders — the drawer body, the
    // sale rows, the detail pane were all uselessly re-rendering at 1Hz,
    // which compounded into a React #185 ("Maximum update depth") loop
    // when combined with the detail-pane mount cascade.
    // New-sale dot on Refresh: compares the active tab's top sale id
    // against the last "seen" mark. Clears the moment the cashier hits
    // Refresh or switches tabs.
    const seenTopId = useStore((s) => s.orderHub.tabSeenTopId?.[activeTab] ?? 0);
    const currentTopId = Number(sales[0]?.id || 0);
    const hasNewSinceSeen = currentTopId > 0 && currentTopId > seenTopId;
    // Mark the tab as seen the first time the cashier lands on it (or
    // re-lands after a switch). This stops the dot from showing every
    // initial paint.
    useEffect(() => {
        if (sales.length > 0) markTabSeen(activeTab);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [activeTab]);

    // Clear bulk selection when the cashier switches tabs — selections
    // are tied to the visible list and shouldn't carry across.
    useEffect(() => {
        clearSelection();
    }, [activeTab, clearSelection]);

    const [query, setQuery] = useState('');
    // Pay-at-counter filter only makes sense on the Held tab — the chip
    // hides itself otherwise (see filterChipVisible below).
    const [payAtCounterOnly, setPayAtCounterOnly] = useState(false);

    const filteredSales = useMemo(() => {
        let rows = sales;
        if (payAtCounterOnly && activeTab === 'held') {
            rows = rows.filter((sale) =>
                (sale.source_type === 'kiosk' || sale.source_type === 'web')
                && (sale.payment_status === 'unpaid' || sale.payment_status === '' || !sale.payment_status)
            );
        }
        // Channel filter — Counter / Web / Kiosk.
        if (filters.channel) {
            const want = filters.channel;
            rows = rows.filter((sale) => {
                const code = (sale.sales_channel_code || sale.source_type || 'pos').toLowerCase();
                if (want === 'pos') return code === 'pos' || code === '';
                return code === want;
            });
        }
        // Payment filter — paid / unpaid / partial.
        if (filters.payment) {
            rows = rows.filter((sale) => {
                const status = String(sale.payment_status ?? '').toLowerCase();
                if (filters.payment === 'paid') return status === 'paid';
                if (filters.payment === 'unpaid') return status === 'unpaid' || status === '';
                if (filters.payment === 'partial') return status === 'partial';
                return true;
            });
        }
        // Time window filter — last hour / today.
        if (filters.window) {
            const now = Date.now();
            const cutoff = filters.window === '1h'
                ? now - 60 * 60 * 1000
                : new Date(new Date().setHours(0, 0, 0, 0)).getTime();
            rows = rows.filter((sale) => {
                const stamp = sale.held_at || sale.completed_at || sale.voided_at || sale.created_at;
                if (!stamp) return true;
                const t = new Date(stamp).getTime();
                return Number.isFinite(t) && t >= cutoff;
            });
        }
        const q = query.trim().toLowerCase();
        if (q) {
            rows = rows.filter((sale) => {
                if (String(sale.id).includes(q)) return true;
                // The register-allocated order number ("2-047") — the number
                // printed on the customer's receipt, so it must be findable.
                if (sale.receipt_number && String(sale.receipt_number).toLowerCase().includes(q)) return true;
                // Pickup reference (e.g. "ABCD1234") — let the cashier paste
                // what the customer reads off the kiosk and find it instantly.
                if (sale.external_order_reference && sale.external_order_reference.toLowerCase().includes(q)) return true;
                if (sale.customer?.name && sale.customer.name.toLowerCase().includes(q)) return true;
                if (sale.customer?.phone && sale.customer.phone.toLowerCase().includes(q)) return true;
                if (sale.note && sale.note.toLowerCase().includes(q)) return true;
                return false;
            });
        }
        // Sort — newest is the default; the others let cashiers triage by
        // value (e.g. "biggest unpaid bill first") or oldest-first (FIFO).
        if (sortBy && sortBy !== 'newest') {
            const stampOf = (sale) => {
                const t = sale.held_at || sale.completed_at || sale.voided_at || sale.created_at;
                return t ? new Date(t).getTime() : 0;
            };
            const valueOf = (sale) => Number(sale.total ?? 0);
            const sorted = [...rows];
            switch (sortBy) {
                case 'oldest':     sorted.sort((a, b) => stampOf(a) - stampOf(b)); break;
                case 'value_desc': sorted.sort((a, b) => valueOf(b) - valueOf(a)); break;
                case 'value_asc':  sorted.sort((a, b) => valueOf(a) - valueOf(b)); break;
            }
            rows = sorted;
        }
        // Tag filter — narrows the visible set to sales the cashier
        // has tagged with the selected label. Pure client-side since
        // tags themselves live in localStorage.
        if (tagFilter) {
            rows = rows.filter((r) => {
                const tags = tagsBySaleId?.[r.id] || tagsBySaleId?.[String(r.id)] || [];
                return Array.isArray(tags) && tags.includes(tagFilter);
            });
        }
        // Pin-to-top — any cashier-pinned sales float above the rest,
        // keeping their relative order (newest pinned first). Applied
        // after the main sort so pinned rows sit at the top regardless
        // of how the cashier sorted the list.
        if (pinnedSet.size > 0) {
            const pinned = rows.filter((r) => pinnedSet.has(Number(r.id)));
            const unpinned = rows.filter((r) => !pinnedSet.has(Number(r.id)));
            rows = [...pinned, ...unpinned];
        }
        return rows;
    }, [sales, query, payAtCounterOnly, activeTab, filters, sortBy, pinnedSet, tagFilter, tagsBySaleId]);

    // Reset the filter when the cashier switches off the Held tab so they
    // don't return to a hidden, surprising filter state.
    useEffect(() => {
        if (activeTab !== 'held' && payAtCounterOnly) setPayAtCounterOnly(false);
    }, [activeTab, payAtCounterOnly]);

    // While the drawer is open the cashier is actively triaging — poll
    // adaptively: 5s when someone is waiting to pay at the counter, 10s
    // on a quiet hub.
    // Pause when the tab is hidden to avoid burning battery on a
    // background register, OR when the cashier has snoozed the poll.
    // The 10s baseline also kicks in when the counts haven't loaded
    // yet so the first poll arrives quickly.
    const hotWork = (counts?.pay_at_counter ?? 0) > 0;
    useEffect(() => {
        if (!open) return undefined;
        const interval = hotWork ? 5000 : 10000;
        const tick = () => {
            if (typeof document !== 'undefined' && document.hidden) return;
            if (Date.now() < pollPausedUntil) return;
            refreshCounts();
            // Don't reload the active tab if a detail is open — that would
            // make the detail flicker and reset scroll on the list.
            loadTab(activeTab);
        };
        const id = window.setInterval(tick, interval);
        return () => window.clearInterval(id);
    }, [open, activeTab, refreshCounts, loadTab, hotWork, pollPausedUntil]);

    // ── Styled confirm dialog (replaces native window.confirm) ──────────
    // ONE dialog instance lives here at the drawer root; rows + the detail
    // pane open it via the stable `requestConfirm` callback below. Keeping it
    // centralised guarantees a single dialog (and a single keydown owner) at a
    // time, lets the keyboard-nav handler bail while it's open, and gives one
    // place to restore focus to the trigger on close.
    const [confirmDialog, setConfirmDialog] = useState(null);
    const confirmOpenRef = useRef(false);
    const confirmTriggerRef = useRef(null);
    // Mirror open-state into a ref in an effect (not during render — render
    // stays pure) so the drawer's keydown handler can cheaply read whether a
    // dialog is open without being re-subscribed each time it toggles.
    useEffect(() => { confirmOpenRef.current = confirmDialog != null; }, [confirmDialog]);
    const requestConfirm = useCallback((opts) => {
        confirmTriggerRef.current = (typeof document !== 'undefined') ? document.activeElement : null;
        setConfirmDialog(opts);
    }, []);
    const closeConfirm = useCallback(() => {
        setConfirmDialog(null);
        const el = confirmTriggerRef.current;
        confirmTriggerRef.current = null;
        // Restore focus to whatever opened the dialog (WCAG 2.4.3).
        if (el && typeof el.focus === 'function' && typeof requestAnimationFrame === 'function') {
            requestAnimationFrame(() => { try { el.focus(); } catch (_e) { /* trigger unmounted */ } });
        }
    }, []);

    // Keyboard navigation — power-users on a busy day need to triage with
    // their hands on the keyboard. j/k or arrow keys step through visible
    // sales, Enter opens the focused row's detail, Esc steps back out, R
    // forces refresh, / focuses search. Numbers 1-4 jump straight to the
    // matching tab. Skipped while typing in inputs / textareas so it
    // doesn't hijack normal data entry.
    useEffect(() => {
        if (!open) return undefined;
        const handler = (e) => {
            // A confirm dialog owns the keyboard while open — don't let j/k/Esc
            // navigate or close the drawer behind it (the dialog handles Esc).
            if (confirmOpenRef.current) return;
            const t = e.target;
            const tag = t && t.tagName;
            const typing = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (t && t.isContentEditable);
            if (typing && e.key !== 'Escape') return;
            const visible = filteredSales;
            if (!visible || visible.length === 0) return;
            const idx = visible.findIndex((sale) => Number(sale.id) === Number(selectedSaleId));
            const move = (delta) => {
                const next = visible[Math.max(0, Math.min(visible.length - 1, (idx < 0 ? 0 : idx + delta)))];
                if (next) selectSale(next.id);
                e.preventDefault();
            };
            if (e.key === 'j' || e.key === 'ArrowDown') return move(1);
            if (e.key === 'k' || e.key === 'ArrowUp')   return move(-1);
            if (e.key === 'Escape') {
                if (selectedSaleId) { closeDetail(); e.preventDefault(); }
                else { closeDrawer(); e.preventDefault(); }
                return;
            }
            if (e.key === 'r' || e.key === 'R') {
                refreshCounts(); loadTab(activeTab); e.preventDefault(); return;
            }
            if (e.key === '/') {
                const input = document.querySelector('.pos-react-drawer__search input');
                if (input) { input.focus(); e.preventDefault(); }
                return;
            }
            if (e.key >= '1' && e.key <= '4') {
                const i = Number(e.key) - 1;
                if (TAB_IDS[i]) { setTab(TAB_IDS[i]); e.preventDefault(); }
            }
        };
        window.addEventListener('keydown', handler);
        return () => window.removeEventListener('keydown', handler);
    }, [open, filteredSales, selectedSaleId, selectSale, closeDetail, closeDrawer, refreshCounts, loadTab, activeTab, setTab]);

    if (!open) return null;

    const refresh = () => {
        refreshCounts();
        loadTab(activeTab);
        // Mark this tab as seen up to its current top so the new-sale
        // dot resets. Counts that the next poll brings in re-light it.
        markTabSeen(activeTab);
    };
    const handleExport = () => {
        // Export the filtered+sorted rows currently visible to the
        // cashier so the CSV matches the UI state, not the raw cache.
        exportCsv(filteredSales, activeTab);
    };

    // Per-tab empty state — icon + concise title + helper line + an
    // optional action that points the cashier somewhere useful. Title
    // + body go through wsLabel() so a gym can re-word them without
    // touching the JSX.
    const heldNoun = wsLabel('pos_held_bill_plural', 'held bills');
    const emptyState = (() => {
        switch (activeTab) {
            case 'held': return {
                icon: '🅷',
                title: `No ${heldNoun.toLowerCase()}`,
                body: wsLabel('pos_empty_held', 'No held bills. Hold an order from the cart to park it for later — or pick up a recent one from another cashier.'),
            };
            case 'unsettled': return {
                icon: '💷',
                title: 'All settled',
                body: 'No payment-due orders. Every completed sale today has been paid in full.',
            };
            case 'completed': return {
                icon: '✅',
                title: 'No sales yet today',
                body: "Today's completed orders appear here as you take payment.",
            };
            case 'voided': return {
                icon: '🗑',
                title: 'No voids today',
                body: "Voided orders from today's session will appear here.",
            };
            default: return { icon: '📋', title: 'Nothing here yet', body: 'Orders will appear here as they happen.' };
        }
    })();

    // Nav cards on the left rail. Every label goes through wsLabel() so a
    // gym can re-word them from the workspace label map. The tone classes
    // (held/unsettled/completed/voided) stay stable so the existing colour
    // CSS continues to apply.
    const navItems = [
        { id: 'held',          label: wsLabel('pos_tab_held', 'Open bills'),                   sublabel: wsLabel('pos_tab_held_sublabel', 'Parked + unpaid'),         tone: 'held',
          desc: 'Not rung through yet: bills a cashier parked for later, plus customer kiosk/web orders waiting to pay at the counter.' },
        { id: 'unsettled',     label: wsLabel('pos_tab_unsettled', 'Payment due'),             sublabel: 'Completed, unpaid',                                         tone: 'unsettled',
          desc: 'Already rung through but still owing money — unpaid or part-paid. Differs from Open bills, which have not been rung through yet.' },
        { id: 'completed',     label: wsLabel('pos_tab_completed', 'Completed'),               sublabel: 'Today',                                                     tone: 'completed',
          desc: 'Fully paid and finished orders from today.' },
        { id: 'voided',        label: wsLabel('pos_tab_voided', 'Voided'),                     sublabel: 'Today',                                                     tone: 'voided',
          desc: 'Cancelled / voided orders from today.' },
    ];

    return (
        <HubConfirmContext.Provider value={requestConfirm}>
        <div className="pos-react-drawer" role="dialog" aria-modal="true" aria-label="Order Hub">
            <div className="pos-react-drawer__backdrop" onClick={closeDrawer} />
            <aside
                className={`pos-react-drawer__panel ${hasDetail ? 'pos-react-drawer__panel--with-detail' : ''}`}
            >
                <header className="pos-react-drawer__topbar">
                    <div className="pos-react-drawer__topbar-title">
                        <h2>Order Hub</h2>
                        <span className="pos-react-drawer__topbar-sub">
                            {sales.length} {sales.length === 1 ? 'order' : 'orders'} in {activeTab}
                        </span>
                    </div>
                    <div className="pos-react-drawer__header-actions">
                        <button
                            type="button"
                            className="pos-react-drawer__refresh"
                            onClick={() => openZReport()}
                            aria-label="Open Z-report"
                            title="End-of-day Z-report"
                        >
                            📊
                        </button>
                        <HubDashboardToggle />
                        <button
                            type="button"
                            className={`pos-react-drawer__refresh ${audioMuted ? 'is-muted' : ''}`}
                            onClick={() => toggleAudio()}
                            aria-label={audioMuted ? 'Unmute new-order chime' : 'Mute new-order chime'}
                            title={audioMuted ? 'Chime muted — click to unmute' : 'Mute new-order chime'}
                        >
                            {audioMuted ? '🔇' : '🔔'}
                        </button>
                        <SnoozeControl
                            pausedUntil={pollPausedUntil}
                            onSnooze={(secs) => snoozePolling(secs)}
                            onResume={() => resumePolling()}
                        />
                        {filteredSales.length > 0 && (
                            <button
                                type="button"
                                className="pos-react-drawer__refresh"
                                onClick={handleExport}
                                aria-label="Export visible orders to CSV"
                                title="Export visible orders to CSV"
                            >
                                ⤓
                            </button>
                        )}
                        <button
                            type="button"
                            className={`pos-react-drawer__refresh ${hasNewSinceSeen ? 'has-new' : ''}`}
                            onClick={refresh}
                            aria-label="Refresh"
                            title={hasNewSinceSeen ? 'New orders available — refresh (R)' : 'Refresh (R)'}
                        >
                            ↻
                        </button>
                        <button type="button" className="pos-react-drawer__close" onClick={closeDrawer} aria-label="Close">✕</button>
                    </div>
                </header>

                {/* Today's recap strip — once the server figures land, the
                    same sales the today chip counts (PosRefundTotals::soldSales:
                    not parked, not voided, refunded ones included) less
                    today's refunds. That is by sale status, not by payment, so
                    a sold order still waiting to be paid, which sits on the
                    unsettled tab, is in it too. Hides when there is nothing
                    to show so the drawer isn't cluttered on a slow morning. */}
                {showRecap && (
                    <div className="pos-react-drawer__recap" role="status" aria-label="Today's takings">
                        <div className="pos-react-drawer__recap-cell">
                            <span className="pos-react-drawer__recap-label">Sales today</span>
                            <span className="pos-react-drawer__recap-value">
                                {recapCount}
                                <CompareDelta now={recapCount} prev={compare?.yesterday?.count ?? 0} />
                            </span>
                        </div>
                        <div className="pos-react-drawer__recap-cell">
                            <span className="pos-react-drawer__recap-label" title="After refunds">Revenue</span>
                            <span className="pos-react-drawer__recap-value">
                                {formatMoney(todayTakings)}
                                <CompareDelta now={todayTakings} prev={compare?.yesterday?.revenue ?? 0} money />
                            </span>
                        </div>
                        <div className="pos-react-drawer__recap-cell">
                            <span className="pos-react-drawer__recap-label">Avg sale</span>
                            <span className="pos-react-drawer__recap-value">{formatMoney(recapAverage)}</span>
                        </div>
                        <LiveUpdatedAgo />

                    </div>
                )}

                <HubDashboard />

                <div className="pos-react-drawer__layout">
                    <nav className="pos-react-drawer__rail" aria-label="Order categories">
                        {/* Active-filters summary — appears above the nav cards
                            whenever any narrowing is in effect (channel, payment,
                            window, mine-only). Each active filter is a small
                            removable chip + a "clear all" affordance. Pairs with
                            the per-card "of N" hint so the cashier instantly
                            understands why some buckets look smaller than the
                            global total. */}
                        <ActiveFiltersSummary
                            filters={filters}
                            mineOnly={mineOnly}
                            setFilter={setFilter}
                            clearFilters={clearFilters}
                            toggleMineOnly={toggleMineOnly}
                        />
                        {(counts.pay_at_counter ?? 0) > 0 && (
                            <button
                                type="button"
                                className={`pos-react-drawer__hero ${activeTab === 'held' && payAtCounterOnly ? 'is-engaged' : ''}`}
                                onClick={() => {
                                    if (activeTab !== 'held') setTab('held');
                                    setPayAtCounterOnly((v) => !v);
                                }}
                                aria-pressed={activeTab === 'held' && payAtCounterOnly}
                                title="Show only customer orders awaiting payment"
                            >
                                <span className="pos-react-drawer__hero-icon">$</span>
                                <span className="pos-react-drawer__hero-body">
                                    <span className="pos-react-drawer__hero-count">{counts.pay_at_counter}</span>
                                    <span className="pos-react-drawer__hero-label">pay at counter</span>
                                    <span className="pos-react-drawer__hero-sub">
                                        {activeTab === 'held' && payAtCounterOnly ? 'showing only these' : 'tap to focus'}
                                    </span>
                                </span>
                            </button>
                        )}

                        <div className="pos-react-drawer__nav">
                            {navItems.map((item) => {
                                // Filter-aware count display: when the user has
                                // narrowed the hub (channel / payment / window /
                                // mine), the primary number reflects what they'll
                                // actually see when they click in — and a small
                                // "of N" subtitle shows the unfiltered total so
                                // they know rows are hidden, not missing.
                                const filteredCount = counts[item.id] ?? 0;
                                const totalCount = unfilteredCounts[item.id] ?? filteredCount;
                                const isNarrowed = totalCount > filteredCount;
                                return (
                                    <button
                                        key={item.id}
                                        type="button"
                                        role="tab"
                                        aria-selected={activeTab === item.id}
                                        className={`pos-react-drawer__nav-card pos-react-drawer__nav-card--${item.tone} ${activeTab === item.id ? 'is-active' : ''} ${isNarrowed ? 'is-filtered' : ''}`}
                                        onClick={() => setTab(item.id)}
                                        title={isNarrowed
                                            ? `${item.desc}\n\n${filteredCount} match the active filters · ${totalCount} total`
                                            : item.desc}
                                    >
                                        <span className="pos-react-drawer__nav-card-top">
                                            <span className="pos-react-drawer__nav-card-label">{item.label}</span>
                                            <span className="pos-react-drawer__nav-card-count">{filteredCount}</span>
                                        </span>
                                        <span className="pos-react-drawer__nav-card-sub">
                                            {isNarrowed ? `of ${totalCount} · ${item.sublabel}` : item.sublabel}
                                        </span>
                                    </button>
                                );
                            })}
                        </div>

                        {activeTab === 'held' && payAtCounterOnly && (
                            <button
                                type="button"
                                className="pos-react-drawer__rail-clear"
                                onClick={() => setPayAtCounterOnly(false)}
                            >
                                Clear filter ✕
                            </button>
                        )}
                    </nav>

                    <section className="pos-react-drawer__main">
                        <div className="pos-react-drawer__search">
                            <span className="pos-react-drawer__search-icon" aria-hidden="true">⌕</span>
                            <input
                                type="search"
                                placeholder="Search by #, reference, customer, or note…"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                aria-label="Search orders"
                            />
                            {query && (
                                <button
                                    type="button"
                                    className="pos-react-drawer__search-clear"
                                    onClick={() => setQuery('')}
                                    aria-label="Clear search"
                                >
                                    ✕
                                </button>
                            )}
                        </div>

                        <HubToolbar
                            filters={filters}
                            setFilter={setFilter}
                            clearFilters={clearFilters}
                            sortBy={sortBy}
                            setSortBy={setSortBy}
                            density={density}
                            toggleDensity={toggleDensity}
                            visibleCount={filteredSales.length}
                            totalCount={sales.length}
                            savedViews={savedViews}
                            saveCurrentView={saveCurrentView}
                            applyView={applyView}
                            deleteView={deleteView}
                            mineOnly={mineOnly}
                            toggleMineOnly={toggleMineOnly}
                            tagsBySaleId={tagsBySaleId}
                            tagFilter={tagFilter}
                            setTagFilter={setTagFilter}
                        />
                        {activeTab === 'completed' && selectedSaleIds.length > 0 && (
                            <BulkActionBar
                                tab={activeTab}
                                count={selectedSaleIds.length}
                                visibleCount={filteredSales.length}
                                onSelectAll={() => selectAllVisible(filteredSales)}
                                onClear={() => clearSelection()}
                                onReprint={() => bulkReprintReceipts()}
                            />
                        )}

                        <div className={`pos-react-drawer__body ${density === 'compact' ? 'is-compact' : ''}`}>
                            {error && <div className="pos-react-drawer__error" role="alert">{error}</div>}
                            {loading && sales.length === 0 && (
                                <div className="pos-react-drawer__skeleton" aria-busy="true">
                                    {Array.from({ length: 5 }).map((_, i) => <div key={i} className="pos-react-drawer__skeleton-row" />)}
                                </div>
                            )}
                            {customerSearchResults && (
                                <CustomerSearchPanel
                                    results={customerSearchResults}
                                    loading={customerSearchLoading}
                                    onClear={() => clearCustomerSearch()}
                                />
                            )}
                            {!customerSearchResults && !loading && filteredSales.length === 0 && query.trim().length >= 2 && (
                                <div className="pos-react-drawer__empty">
                                    No matches in {activeTab}.{' '}
                                    <button
                                        type="button"
                                        className="pos-react-drawer__bulkbar-link"
                                        onClick={() => searchByCustomer(query)}
                                    >
                                        Search all customers for "{query}"
                                    </button>
                                </div>
                            )}
                            {!customerSearchResults ? (
                                <>
                                    {!loading && filteredSales.length === 0 && !error && query.trim().length < 2 && (
                                        sales.length === 0 ? (
                                            <EmptyState icon={emptyState.icon} title={emptyState.title} body={emptyState.body} />
                                        ) : (
                                            <div className="pos-react-drawer__empty">No orders match your search.</div>
                                        )
                                    )}
                                    {filteredSales.map((sale) => (
                                        <SaleRow
                                            key={sale.id}
                                            sale={sale}
                                            tab={activeTab}
                                            isSelected={Number(selectedSaleId) === Number(sale.id)}
                                        />
                                    ))}
                                </>
                            ) : null}
                        </div>
                    </section>

                    {hasDetail && (
                        <section className="pos-react-drawer__detail-col" aria-label="Order detail">
                            <OrderHubDetailPane onClose={closeDetail} />
                        </section>
                    )}
                </div>
            </aside>
            {zReportOpen && <ZReportModal />}
            {confirmDialog && (
                <HubConfirm
                    open
                    tone={confirmDialog.tone}
                    icon={confirmDialog.icon}
                    title={confirmDialog.title}
                    body={confirmDialog.body}
                    confirmLabel={confirmDialog.confirmLabel}
                    onCancel={closeConfirm}
                    onConfirm={() => { const run = confirmDialog.onConfirm; closeConfirm(); run?.(); }}
                />
            )}
        </div>
        </HubConfirmContext.Provider>
    );
}

/**
 * Each row only re-renders when its own props change. Click handlers are
 * stable per row, so React.memo skips the tree on parent re-renders.
 */
/**
 * In-app confirmation dialog for Order Hub actions (take payment, recall,
 * discard) — replaces the jarring native window.confirm(). Icon + title +
 * body, a ghost Cancel and a bold primary, presented as a centred dialog.
 *
 * Portalled into the .pos-react-app root (not document.body): that escapes the
 * drawer's slide `transform` so `position: fixed` resolves against the viewport
 * — while staying inside the app scope so it inherits the POS font, focus
 * rings, and the prefers-reduced-motion guard. Esc cancels, Enter confirms,
 * a backdrop click cancels, and the primary action is auto-focused.
 */
function HubConfirm({ open, title = 'Confirm action', body, confirmLabel = 'Confirm', tone = 'accent', icon, onConfirm, onCancel }) {
    const cardRef = useRef(null);
    useEffect(() => {
        if (!open) return undefined;
        // Capture phase: this runs BEFORE the drawer's / app's bubble-phase
        // window keydown listeners, so stopPropagation on the keys we own keeps
        // the dialog modal (Esc closes only the dialog, never the drawer behind
        // it). Enter is deliberately NOT handled here — the auto-focused primary
        // button fires it natively as a single click (no double-action) — and
        // other keys fall through (the drawer's handler bails while open).
        const onKey = (e) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                onCancel?.();
            } else if (e.key === 'Tab') {
                const focusables = cardRef.current
                    ? cardRef.current.querySelectorAll('button:not([disabled])')
                    : [];
                if (focusables.length) {
                    const first = focusables[0];
                    const last = focusables[focusables.length - 1];
                    const active = document.activeElement;
                    const outside = !cardRef.current.contains(active);
                    if (e.shiftKey && (active === first || outside)) { e.preventDefault(); last.focus(); }
                    else if (!e.shiftKey && (active === last || outside)) { e.preventDefault(); first.focus(); }
                }
            }
        };
        window.addEventListener('keydown', onKey, true);
        return () => window.removeEventListener('keydown', onKey, true);
    }, [open, onCancel]);

    if (!open || typeof document === 'undefined') return null;
    const host = document.querySelector('.pos-react-app') || document.body;
    if (!host) return null;

    return createPortal(
        <div className="pos-react-confirm" role="dialog" aria-modal="true" aria-label={title}>
            <div className="pos-react-confirm__backdrop" onClick={(e) => { e.stopPropagation(); onCancel?.(); }} />
            <div className={`pos-react-confirm__card pos-react-confirm__card--${tone}`} ref={cardRef}>
                <div className="pos-react-confirm__title">
                    {icon && <span className="pos-react-confirm__title-icon" aria-hidden="true">{icon}</span>}
                    <span>{title}</span>
                </div>
                {body && <p className="pos-react-confirm__body">{body}</p>}
                <div className="pos-react-confirm__actions">
                    <button type="button" className="pos-react-btn pos-react-btn--ghost" onClick={onCancel}>
                        Cancel
                    </button>
                    <button
                        type="button"
                        className={`pos-react-confirm__go pos-react-confirm__go--${tone}`}
                        onClick={onConfirm}
                        autoFocus
                    >
                        {confirmLabel}
                    </button>
                </div>
            </div>
        </div>,
        host,
    );
}

const SaleRow = memo(function SaleRow({ sale, tab, isSelected }) {
    const recall = useStore((s) => s.orderHub.recall);
    const clearHeld = useStore((s) => s.orderHub.clearHeld);
    const selectSale = useStore((s) => s.orderHub.selectSale);
    const prefetchSale = useStore((s) => s.orderHub.prefetchSale);
    // Hover / focus prefetch — fires after 140ms of dwell so brushing past
    // rows with a mouse doesn't burn requests. The slice caches the result
    // for ~8s so the eventual click feels instant. Cancelled on leave/blur.
    const hoverTimerRef = React.useRef(null);
    const armPrefetch = React.useCallback(() => {
        if (hoverTimerRef.current) return;
        hoverTimerRef.current = window.setTimeout(() => {
            hoverTimerRef.current = null;
            try { prefetchSale?.(sale.id); } catch (_e) { /* noop */ }
        }, 140);
    }, [prefetchSale, sale.id]);
    const cancelPrefetch = React.useCallback(() => {
        if (hoverTimerRef.current) {
            clearTimeout(hoverTimerRef.current);
            hoverTimerRef.current = null;
        }
    }, []);
    React.useEffect(() => () => cancelPrefetch(), [cancelPrefetch]);
    const openVoid = useStore((s) => s.ui.openVoidModal);
    const openRefund = useStore((s) => s.ui.openRefundModal);
    const reprintReceipt = useStore((s) => s.orderHub.reprintReceipt);
    const cartHasLines = useStore((s) => (s.cart.lines || []).length > 0);
    // Bulk-select state — narrow selector so a tick in another row
    // doesn't re-render every row, only the row that gained or lost
    // its selection.
    const isChecked = useStore((s) => (s.orderHub.selectedSaleIds || []).includes(Number(sale.id)));
    const toggleSaleSelection = useStore((s) => s.orderHub.toggleSaleSelection);
    const isPinned = useStore((s) => (s.orderHub.pinnedSaleIds || []).includes(Number(sale.id)));
    const togglePinSale = useStore((s) => s.orderHub.togglePinSale);

    const stamp = sale.held_at || sale.completed_at || sale.voided_at || sale.created_at;
    const canVoidQuick = sale.status === 'completed' || sale.status === 'held';

    // Held bills come from two places:
    //  - cashier holds → source_type empty/null, just "Hold for later"
    //  - kiosk/web "pay at counter" → source_type='kiosk'|'web', payment_status='unpaid'
    // Both are waiting on the cashier to take payment; recalling either
    // one auto-opens the checkout sheet.
    const isPayAtCounter = (tab === 'held' || tab === 'unsettled')
        && (sale.source_type === 'kiosk' || sale.source_type === 'web')
        && (sale.payment_status === 'unpaid' || sale.payment_status === '');

    // Age tint: held bills waiting >5 min get an amber tint, >15 min red.
    // Pay-at-counter rows escalate faster (>3 / >10) because a customer is
    // literally standing at the counter — that's a louder time pressure
    // than a cashier-held bill that's just parked for later.
    const ageMinutes = useAgeMinutes(stamp);
    const ageTint = ageTintFor(ageMinutes, tab, isPayAtCounter);

    // Open the shared styled confirm dialog (centralised at the drawer root).
    const requestConfirm = useContext(HubConfirmContext);
    const handleRecall = (e) => {
        e.stopPropagation();
        // Replacing a non-empty cart is the only destructive part — confirm it.
        // An empty cart recalls straight through with no interruption.
        if (!cartHasLines) { recall(sale.id); return; }
        requestConfirm?.(isPayAtCounter
            ? { tone: 'accent', icon: '💳', title: 'Take payment now?', confirmLabel: 'Take payment', onConfirm: () => recall(sale.id), body: 'This loads the order into the till, replacing the current cart so you can take payment. Items already in the cart will be cleared.' }
            : { tone: 'accent', icon: '↩', title: 'Recall this bill?', confirmLabel: 'Recall bill', onConfirm: () => recall(sale.id), body: 'This replaces the current cart with the held bill. Items already in the cart will be cleared.' });
    };
    const handleDiscard = (e) => {
        e.stopPropagation();
        requestConfirm?.(isPayAtCounter
            ? { tone: 'danger', icon: '⚠', title: 'Cancel this order?', confirmLabel: 'Cancel order', onConfirm: () => clearHeld(sale.id), body: `${displayRef} will be removed and the customer would need to re-order.` }
            : { tone: 'danger', icon: '⚠', title: 'Discard held bill?', confirmLabel: 'Discard bill', onConfirm: () => clearHeld(sale.id), body: `Held bill #${sale.id} will be permanently removed. This can’t be undone.` });
    };

    const sourceBadge = sourceBadgeFor(sale);

    // Prefer the receipt_number (the daily order number) so the till shows the
    // SAME "#100" printed on the customer's receipt — not the raw sale id.
    const displayRef = orderRefLabel(sale, { payAtCounter: isPayAtCounter });
    const ageLabel = ageTint && ageMinutes != null
        ? `${ageMinutes >= 60 ? `${Math.floor(ageMinutes / 60)}h ` : ''}${ageMinutes % 60}m`
        : (stamp ? relativeTime(stamp) : '');

    // Map (tab, sale.status) → status colour token. Stripe colour reads
    // the same whether the row is on its native tab or surfaced inside
    // a tab-agnostic customer search result panel.
    const statusToken = (() => {
        if (sale.status === 'voided') return 'voided';
        if (tab === 'held' || sale.status === 'held') return 'held';
        if (tab === 'unsettled') return 'unsettled';
        return 'completed';
    })();

    const canBulkSelect = tab === 'completed';

    return (
        <article
            className={`pos-react-drawer__item ${isSelected ? 'is-selected' : ''} ${isChecked ? 'is-checked' : ''} ${isPinned ? 'is-pinned' : ''} ${isPayAtCounter ? 'is-pay-at-counter' : ''} ${ageTint ? `is-aging-${ageTint}` : ''}`}
            data-status={statusToken}
        >
            {/* Left rail — pin star + bulk-select checkbox stacked
                vertically. Both lock to a fixed 28px column so every
                row's body starts at the same x position regardless of
                whether the checkbox is rendered. */}
            <div className="pos-react-drawer__item-aside">
                <button
                    type="button"
                    className={`pos-react-drawer__item-pin ${isPinned ? 'is-active' : ''}`}
                    onClick={(e) => { e.stopPropagation(); togglePinSale(sale.id); }}
                    aria-pressed={isPinned}
                    title={isPinned ? 'Unpin from top' : 'Pin to top'}
                    aria-label={isPinned ? 'Unpin order from top' : 'Pin order to top'}
                >
                    {isPinned ? '★' : '☆'}
                </button>
                {canBulkSelect && (
                    <label
                        className="pos-react-drawer__item-check"
                        onClick={(e) => e.stopPropagation()}
                        title={isChecked ? 'Deselect' : 'Select for bulk action'}
                    >
                        <input
                            type="checkbox"
                            checked={isChecked}
                            onChange={() => toggleSaleSelection(sale.id)}
                            aria-label={`Select order #${sale.id}`}
                        />
                    </label>
                )}
            </div>

            {/* Body — title row + meta row + note. Predictable
                left-aligned content with the total locked top-right
                so the cashier's eye lands on the same place on every
                row, every tab. */}
            <button
                type="button"
                className="pos-react-drawer__item-body"
                onClick={() => selectSale(sale.id)}
                onMouseEnter={armPrefetch}
                onMouseLeave={cancelPrefetch}
                onFocus={armPrefetch}
                onBlur={cancelPrefetch}
                aria-pressed={isSelected}
            >
                <div className="pos-react-drawer__item-head">
                    <div className="pos-react-drawer__item-title">
                        <span className="pos-react-drawer__item-ref">{displayRef}</span>
                        {sale.customer?.name && (
                            <span className="pos-react-drawer__item-cust">{sale.customer.name}</span>
                        )}
                        {sale.pickup_label && (
                            <span className="pos-react-drawer__item-pickup">{sale.pickup_label}</span>
                        )}
                    </div>
                    <div className="pos-react-drawer__item-amount">{formatMoney(sale.total)}</div>
                </div>
                <div className="pos-react-drawer__item-meta">
                    {sourceBadge && (
                        <span className={`pos-react-drawer__item-source pos-react-drawer__item-source--${sourceBadge.tone}`}>
                            <span aria-hidden="true">{sourceBadge.icon}</span> {sourceBadge.label}
                        </span>
                    )}
                    {Number(sale.item_count) > 0 && (
                        <span className="pos-react-drawer__item-count">
                            {sale.item_count} {sale.item_count === 1 ? 'item' : 'items'}
                        </span>
                    )}
                    {sale.payment_status === 'unpaid' && (
                        <span className="pos-react-drawer__item-source pos-react-drawer__item-source--unpaid">Unpaid</span>
                    )}
                    {sale.payment_status === 'partial' && (
                        <span className="pos-react-drawer__item-source pos-react-drawer__item-source--unpaid">Part paid</span>
                    )}
                    {Number(sale.refunds_total) > 0 && (
                        <span className="pos-react-drawer__item-source pos-react-drawer__item-source--refund">
                            Refunded {formatMoney(sale.refunds_total)}
                        </span>
                    )}
                    {sale.status === 'voided' && (
                        <span className="pos-react-drawer__item-source pos-react-drawer__item-source--voided">Voided</span>
                    )}
                    {ageLabel && (
                        <span
                            className={`pos-react-drawer__item-age ${ageTint ? `pos-react-drawer__item-age--${ageTint}` : ''}`}
                            title={ageTint === 'extreme'
                                ? 'Abandoned for a long time — call the customer or discard.'
                                : ageTint === 'critical'
                                    ? 'Held a while — worth chasing.'
                                    : ageTint === 'warning'
                                        ? 'Held for a few minutes.'
                                        : `Held ${ageLabel} ago`}
                        >
                            {ageTint && AGE_TINT_ICON[ageTint] && (
                                <span aria-hidden="true" className="pos-react-drawer__item-age-icon">
                                    {AGE_TINT_ICON[ageTint]}
                                </span>
                            )}
                            {ageLabel}
                        </span>
                    )}
                </div>
                {sale.note && <div className="pos-react-drawer__item-note">{sale.note}</div>}
            </button>

            {/* Actions — locked to the right edge. Primary CTA sits
                at the top; ancillary verbs cluster below. Discard /
                void buttons render as compact icon-only chips. */}
            <div className="pos-react-drawer__item-actions">
                {tab === 'held' && (
                    <>
                        <button
                            type="button"
                            onClick={handleRecall}
                            className={`pos-react-drawer__item-action ${isPayAtCounter ? 'is-primary' : ''}`}
                        >
                            {isPayAtCounter ? 'Take payment' : 'Recall'}
                        </button>
                        {/* Cancel — for a customer pay-at-counter order this is
                            the "they walked off / won't pay" escape, so it's a
                            clearly-labelled red button rather than a cryptic ✕.
                            Plain cashier holds keep the compact ✕ discard. */}
                        {isPayAtCounter ? (
                            <button
                                type="button"
                                onClick={handleDiscard}
                                className="pos-react-drawer__item-action pos-react-drawer__item-action--danger"
                                title="Cancel this customer order — it will be removed and the customer would need to re-order"
                            >
                                Cancel
                            </button>
                        ) : (
                            <button
                                type="button"
                                onClick={handleDiscard}
                                className="pos-react-drawer__item-iconbtn pos-react-drawer__item-iconbtn--danger"
                                aria-label="Discard held bill"
                                title="Discard"
                            >
                                ✕
                            </button>
                        )}
                    </>
                )}
                {tab === 'unsettled' && (
                    <>
                        {/* Payment-due rows are completed-but-unpaid. Give the
                            cashier a way to reprint the bill and to cancel
                            (void) an order the customer never settled — the
                            tab was previously a dead end with no actions. */}
                        <button
                            type="button"
                            className="pos-react-drawer__item-action"
                            onClick={(e) => { e.stopPropagation(); reprintReceipt(sale.id); }}
                            title="Reprint the bill"
                        >
                            Reprint
                        </button>
                        {canVoidQuick && (
                            <button
                                type="button"
                                className="pos-react-drawer__item-action pos-react-drawer__item-action--danger"
                                onClick={(e) => { e.stopPropagation(); openVoid(sale.id); }}
                                title="Cancel (void) this unpaid order"
                            >
                                Cancel
                            </button>
                        )}
                    </>
                )}
                {tab === 'completed' && (
                    <>
                        <button
                            type="button"
                            className="pos-react-drawer__item-action"
                            onClick={(e) => { e.stopPropagation(); reprintReceipt(sale.id); }}
                            title="Reprint receipt"
                        >
                            Reprint
                        </button>
                        <button
                            type="button"
                            className="pos-react-drawer__item-action"
                            onClick={(e) => { e.stopPropagation(); openRefund(sale.id); }}
                        >
                            Refund
                        </button>
                        {canVoidQuick && (
                            <button
                                type="button"
                                onClick={(e) => { e.stopPropagation(); openVoid(sale.id); }}
                                className="pos-react-drawer__item-iconbtn pos-react-drawer__item-iconbtn--danger"
                                aria-label="Void order"
                                title="Void"
                            >
                                ✕
                            </button>
                        )}
                    </>
                )}
            </div>
        </article>
    );
});

/**
 * Recompute age once per minute so the tint progresses without needing to
 * re-render the whole drawer. The minute granularity is plenty for triage
 * thresholds — a held bill that crosses the 5-minute mark while the
 * cashier is looking elsewhere doesn't need second-level precision.
 */
function useAgeMinutes(stamp) {
    const [, force] = useState(0);
    useEffect(() => {
        if (!stamp) return undefined;
        const id = setInterval(() => force((n) => n + 1), 60000);
        return () => clearInterval(id);
    }, [stamp]);
    if (!stamp) return null;
    const then = new Date(stamp).getTime();
    if (Number.isNaN(then)) return null;
    return Math.max(0, Math.floor((Date.now() - then) / 60000));
}

/**
 * "Updated Ns ago" label for the live recap dot. Caps at 1s minimum so
 * the dot never reads "Updated 0s ago" on a fresh fetch.
 */
function refreshedAgoLabel(stamp) {
    const delta = Math.max(1, Math.floor((Date.now() - Number(stamp || 0)) / 1000));
    if (delta < 60) return `${delta}s ago`;
    const m = Math.floor(delta / 60);
    if (m < 60) return `${m}m ago`;
    const h = Math.floor(m / 60);
    return `${h}h ago`;
}

function ageTintFor(minutes, tab, isPayAtCounter) {
    if (tab !== 'held' || minutes == null) return null;
    // Three escalating tiers — warning / critical / extreme — so the
    // cashier visually distinguishes "fresh but parked", "should chase"
    // and "abandoned basket" without reading the minutes.
    //
    // Pay-at-counter rows escalate faster because a customer is
    // literally standing at the counter waiting.
    if (isPayAtCounter) {
        if (minutes >= 30) return 'extreme';
        if (minutes >= 10) return 'critical';
        if (minutes >= 3) return 'warning';
        return null;
    }
    if (minutes >= 45) return 'extreme';
    if (minutes >= 15) return 'critical';
    if (minutes >= 5) return 'warning';
    return null;
}

// Icon prefix per tier — small clock for "noticing", warning triangle
// for "should chase", alarm for "do something about it". Kept here so
// the badge render in the row stays declarative.
const AGE_TINT_ICON = {
    warning: '⏱',
    critical: '⚠',
    extreme: '🚨',
};

/**
 * ActiveFiltersSummary — a compact strip above the nav rail that
 * names every active hub-wide filter (channel / payment / window /
 * mine) as a removable chip, with a "Clear all" affordance. Solves
 * the cashier-confusion case where saved filters mean the nav cards
 * show small numbers and the cashier can't see why at a glance.
 *
 * Pairs with the per-card "of N" hint:
 *   - This banner answers "what's being filtered?"
 *   - The "of N" hint answers "how much is being hidden?"
 *
 * Returns null when no filter is active so the rail stays compact.
 */
function ActiveFiltersSummary({ filters, mineOnly, setFilter, clearFilters, toggleMineOnly }) {
    const chips = [];
    if (filters?.channel) {
        const LABELS = { pos: 'Counter', web: 'Web', kiosk: 'Kiosk' };
        chips.push({
            id: 'channel',
            label: LABELS[filters.channel] || filters.channel,
            kind: 'Channel',
            onRemove: () => setFilter('channel', ''),
        });
    }
    if (filters?.payment) {
        chips.push({
            id: 'payment',
            label: filters.payment[0].toUpperCase() + filters.payment.slice(1),
            kind: 'Payment',
            onRemove: () => setFilter('payment', ''),
        });
    }
    if (filters?.window) {
        const LABELS = { '1h': 'Last hour', today: 'Today', yesterday: 'Yesterday', '7d': 'Last 7 days' };
        chips.push({
            id: 'window',
            label: LABELS[filters.window] || filters.window,
            kind: 'When',
            onRemove: () => setFilter('window', ''),
        });
    }
    if (mineOnly) {
        chips.push({
            id: 'mine',
            label: 'Only mine',
            kind: 'Cashier',
            onRemove: () => toggleMineOnly(),
        });
    }
    if (chips.length === 0) return null;

    return (
        <div className="pos-react-drawer__active-filters" role="status" aria-live="polite">
            {/* Header row: label on left, Clear-all on right. Kept on its own
                row so wide chips can't shove into the label or push the link
                off-screen in a narrow sidebar — the previous flat flex layout
                let chips overflow and visually overlap both. */}
            <div className="pos-react-drawer__active-filters-header">
                <span className="pos-react-drawer__active-filters-label" aria-hidden="true">⛏ Filtered</span>
                <button
                    type="button"
                    className="pos-react-drawer__active-filters-clear"
                    onClick={() => {
                        clearFilters();
                        if (mineOnly) toggleMineOnly();
                    }}
                    title="Remove all hub filters"
                >
                    Clear all
                </button>
            </div>
            <div className="pos-react-drawer__active-filters-chips">
                {chips.map((chip) => (
                    <button
                        key={chip.id}
                        type="button"
                        className="pos-react-drawer__active-filter-chip"
                        onClick={chip.onRemove}
                        title={`${chip.kind}: ${chip.label} — click to remove`}
                    >
                        <span className="pos-react-drawer__active-filter-chip-kind">{chip.kind}</span>
                        <span className="pos-react-drawer__active-filter-chip-value">{chip.label}</span>
                        <span className="pos-react-drawer__active-filter-chip-x" aria-hidden="true">✕</span>
                    </button>
                ))}
            </div>
        </div>
    );
}

/**
 * HubToolbar — filter chips (channel / payment / time window), sort
 * dropdown, density toggle. Sits between the search bar and the sale
 * list.
 */
function HubToolbar({ filters, setFilter, clearFilters, sortBy, setSortBy, density, toggleDensity, visibleCount, totalCount, savedViews, saveCurrentView, applyView, deleteView, mineOnly, toggleMineOnly, tagsBySaleId, tagFilter, setTagFilter }) {
    // Tag chips — show only labels the cashier has actually applied to
    // visible sales so the row doesn't get cluttered with options
    // they've never used. The "Clear" chip wipes the filter.
    const knownTags = useMemo(() => {
        const out = new Set();
        for (const arr of Object.values(tagsBySaleId || {})) {
            if (Array.isArray(arr)) for (const t of arr) if (t) out.add(t);
        }
        return Array.from(out).sort();
    }, [tagsBySaleId]);
    const channelChips = [
        { id: 'pos', label: 'Counter' },
        { id: 'web', label: 'Web' },
        { id: 'kiosk', label: 'Kiosk' },
    ];
    const paymentChips = [
        { id: 'paid', label: 'Paid' },
        { id: 'unpaid', label: 'Unpaid' },
        { id: 'partial', label: 'Partial' },
    ];
    const windowChips = [
        { id: '1h', label: 'Last hour' },
        { id: 'today', label: 'Today' },
        { id: 'yesterday', label: 'Yesterday' },
        { id: '7d', label: 'Last 7 days' },
    ];
    const hasFilters = !!(filters.channel || filters.payment || filters.window);

    return (
        <div className="pos-react-drawer__toolbar" role="toolbar" aria-label="Order Hub filters">
            <div className="pos-react-drawer__filter-row">
                <span className="pos-react-drawer__filter-label">Channel</span>
                {channelChips.map((c) => (
                    <button
                        key={c.id}
                        type="button"
                        className={`pos-react-drawer__filter-chip ${filters.channel === c.id ? 'is-active' : ''}`}
                        onClick={() => setFilter('channel', filters.channel === c.id ? '' : c.id)}
                    >
                        {c.label}
                    </button>
                ))}
            </div>
            <div className="pos-react-drawer__filter-row">
                <span className="pos-react-drawer__filter-label">Payment</span>
                {paymentChips.map((c) => (
                    <button
                        key={c.id}
                        type="button"
                        className={`pos-react-drawer__filter-chip ${filters.payment === c.id ? 'is-active' : ''}`}
                        onClick={() => setFilter('payment', filters.payment === c.id ? '' : c.id)}
                    >
                        {c.label}
                    </button>
                ))}
                <span className="pos-react-drawer__filter-label pos-react-drawer__filter-label--gap">When</span>
                {windowChips.map((c) => (
                    <button
                        key={c.id}
                        type="button"
                        className={`pos-react-drawer__filter-chip ${filters.window === c.id ? 'is-active' : ''}`}
                        onClick={() => setFilter('window', filters.window === c.id ? '' : c.id)}
                    >
                        {c.label}
                    </button>
                ))}
                {hasFilters && (
                    <button
                        type="button"
                        className="pos-react-drawer__filter-chip pos-react-drawer__filter-chip--reset"
                        onClick={() => clearFilters()}
                        title="Clear all filters"
                    >
                        Clear
                    </button>
                )}
                <button
                    type="button"
                    className={`pos-react-drawer__filter-chip ${mineOnly ? 'is-active' : ''}`}
                    onClick={() => toggleMineOnly()}
                    title="Show only sales I opened on this register"
                >
                    👤 Mine only
                </button>
            </div>
            {knownTags.length > 0 && (
                <div className="pos-react-drawer__filter-row">
                    <span className="pos-react-drawer__filter-label">Tags</span>
                    {knownTags.map((tag) => (
                        <button
                            key={tag}
                            type="button"
                            className={`pos-react-drawer__filter-chip ${tagFilter === tag ? 'is-active' : ''}`}
                            onClick={() => setTagFilter(tagFilter === tag ? '' : tag)}
                        >
                            🏷 {tag}
                        </button>
                    ))}
                    {tagFilter && (
                        <button
                            type="button"
                            className="pos-react-drawer__filter-chip pos-react-drawer__filter-chip--reset"
                            onClick={() => setTagFilter('')}
                        >
                            Clear
                        </button>
                    )}
                </div>
            )}
            <div className="pos-react-drawer__toolbar-meta">
                <span className="pos-react-drawer__toolbar-count">
                    {visibleCount === totalCount
                        ? `${totalCount} ${totalCount === 1 ? 'order' : 'orders'}`
                        : `${visibleCount} of ${totalCount}`}
                </span>
                <SavedViewsMenu
                    savedViews={savedViews}
                    saveCurrentView={saveCurrentView}
                    applyView={applyView}
                    deleteView={deleteView}
                    hasFilters={hasFilters}
                />
                <label className="pos-react-drawer__sort">
                    Sort
                    <select value={sortBy} onChange={(e) => setSortBy(e.target.value)}>
                        <option value="newest">Newest</option>
                        <option value="oldest">Oldest</option>
                        <option value="value_desc">Highest value</option>
                        <option value="value_asc">Lowest value</option>
                    </select>
                </label>
                <button
                    type="button"
                    className={`pos-react-drawer__density ${density === 'compact' ? 'is-active' : ''}`}
                    onClick={() => toggleDensity()}
                    title={density === 'compact' ? 'Switch to comfortable rows' : 'Switch to compact rows'}
                >
                    {density === 'compact' ? '☰ Compact' : '≡ Comfy'}
                </button>
            </div>
        </div>
    );
}

/**
 * SavedViewsMenu — small dropdown for stashing + recalling filter
 * presets. Caps at 8 entries; the slice handles persistence + clip.
 */
function SavedViewsMenu({ savedViews, saveCurrentView, applyView, deleteView, hasFilters }) {
    const [open, setOpen] = useState(false);
    const [name, setName] = useState('');
    const handleSave = (e) => {
        e?.preventDefault?.();
        const trimmed = name.trim();
        if (!trimmed) return;
        saveCurrentView(trimmed);
        setName('');
        setOpen(false);
    };
    // Outside-click handler that ignores clicks inside the dropdown.
    const ref = React.useRef(null);
    useEffect(() => {
        if (!open) return undefined;
        const handler = (e) => {
            if (ref.current && !ref.current.contains(e.target)) setOpen(false);
        };
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, [open]);

    const list = Array.isArray(savedViews) ? savedViews : [];

    return (
        <div className="pos-react-drawer__views" ref={ref}>
            <button
                type="button"
                className={`pos-react-drawer__density ${open ? 'is-active' : ''}`}
                onClick={() => setOpen((v) => !v)}
                aria-expanded={open}
                title="Saved views"
            >
                ★ Views{list.length > 0 ? ` (${list.length})` : ''}
            </button>
            {open && (
                <div className="pos-react-drawer__views-menu" role="menu">
                    <form onSubmit={handleSave} className="pos-react-drawer__views-save">
                        <input
                            type="text"
                            placeholder={hasFilters ? 'Name this view…' : 'Set a filter first…'}
                            value={name}
                            onChange={(e) => setName(e.target.value.slice(0, 32))}
                            maxLength={32}
                            disabled={!hasFilters}
                        />
                        <button type="submit" disabled={!hasFilters || !name.trim()}>Save</button>
                    </form>
                    {list.length === 0 ? (
                        <div className="pos-react-drawer__views-empty">
                            No saved views yet. Apply filters then name + save.
                        </div>
                    ) : (
                        <ul className="pos-react-drawer__views-list">
                            {list.map((v) => (
                                <li key={v.id}>
                                    <button
                                        type="button"
                                        className="pos-react-drawer__views-item"
                                        onClick={() => { applyView(v.id); setOpen(false); }}
                                    >
                                        <span className="pos-react-drawer__views-item-name">{v.name}</span>
                                        <span className="pos-react-drawer__views-item-meta">
                                            {[v.tab, v.filters?.channel, v.filters?.payment, v.filters?.window].filter(Boolean).join(' · ')}
                                        </span>
                                    </button>
                                    <button
                                        type="button"
                                        className="pos-react-drawer__views-delete"
                                        onClick={() => deleteView(v.id)}
                                        aria-label={`Delete view ${v.name}`}
                                        title="Delete"
                                    >
                                        ✕
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}

/**
 * BulkActionBar — appears above the list when the cashier has selected
 * at least one row. Bulk reprint on the Completed tab; the structure is
 * ready for more bulk verbs when those actions land.
 */
function BulkActionBar({ tab, count, visibleCount, onSelectAll, onClear, onReprint }) {
    return (
        <div className="pos-react-drawer__bulkbar" role="region" aria-label={`${count} selected`}>
            <div className="pos-react-drawer__bulkbar-info">
                <strong>{count}</strong>
                <span>{count === 1 ? 'order' : 'orders'} selected</span>
                {count < visibleCount && (
                    <button type="button" className="pos-react-drawer__bulkbar-link" onClick={onSelectAll}>
                        Select all {visibleCount}
                    </button>
                )}
                <button type="button" className="pos-react-drawer__bulkbar-link" onClick={onClear}>
                    Clear
                </button>
            </div>
            <div className="pos-react-drawer__bulkbar-actions">
                {tab === 'completed' && (
                    <button type="button" className="pos-react-btn pos-react-btn--primary" onClick={onReprint}>
                        🖨 Reprint {count}
                    </button>
                )}
            </div>
        </div>
    );
}

/**
 * LiveUpdatedAgo — isolated 1Hz tick for the "Updated Ns ago" label
 * on the recap strip. Lives in its own component so the setNow
 * counter only re-renders this tiny label, not the entire drawer +
 * sale list + detail pane. Previously sat in OrderHubDrawer and
 * dragged everything else through a re-render every second, which
 * compounded into a React #185 loop when the detail pane mount
 * cascade (selectSale → loadActivity → loadCustomer) overlapped
 * with one of the tick re-renders.
 */
function LiveUpdatedAgo() {
    const lastRefreshedAt = useStore((s) => s.orderHub.lastRefreshedAt);
    const [, setNow] = useState(0);
    useEffect(() => {
        if (!lastRefreshedAt) return undefined;
        const id = window.setInterval(() => setNow((n) => (n + 1) % 1000000), 1000);
        return () => window.clearInterval(id);
    }, [lastRefreshedAt]);
    if (!lastRefreshedAt) return null;
    return (
        <div className="pos-react-drawer__recap-cell pos-react-drawer__recap-cell--meta" aria-live="polite">
            <span className="pos-react-drawer__recap-label">Updated</span>
            <span className="pos-react-drawer__recap-value pos-react-drawer__recap-value--meta">
                <span className="pos-react-drawer__live-dot" aria-hidden="true" />
                {refreshedAgoLabel(lastRefreshedAt)}
            </span>
        </div>
    );
}

/**
 * EmptyState — illustrated per-tab "nothing here yet" card. Replaces
 * the plain text "No orders." line so a quiet morning still feels
 * intentional rather than broken. Optionally takes an action prompt
 * that hooks the cashier into the next useful step.
 */
function EmptyState({ icon, title, body, actionLabel, onAction }) {
    return (
        <div className="pos-react-drawer__empty-state" role="status">
            <span className="pos-react-drawer__empty-state-icon" aria-hidden="true">{icon || '📋'}</span>
            <span className="pos-react-drawer__empty-state-title">{title}</span>
            <span className="pos-react-drawer__empty-state-body">{body}</span>
            {actionLabel && onAction && (
                <button type="button" className="pos-react-drawer__empty-state-action" onClick={onAction}>
                    {actionLabel}
                </button>
            )}
        </div>
    );
}

/**
 * CustomerSearchPanel — tab-agnostic result set surfaced when the
 * in-tab search returns nothing. Renders sales as standard SaleRow
 * widgets but tagged with their actual status so the cashier can
 * tell at a glance which tab each row "lives" in.
 */
function CustomerSearchPanel({ results, loading, onClear }) {
    const term = String(results?.term ?? '');
    const rows = Array.isArray(results?.sales) ? results.sales : [];
    return (
        <div className="pos-react-drawer__search-panel">
            <header className="pos-react-drawer__search-panel-head">
                <span>
                    {loading ? 'Searching all customers…' : `${rows.length} result${rows.length === 1 ? '' : 's'} matching "${term}"`}
                </span>
                <button type="button" className="pos-react-drawer__bulkbar-link" onClick={onClear}>
                    Back to tab view
                </button>
            </header>
            {!loading && rows.length === 0 && (
                <div className="pos-react-drawer__empty">No sales linked to a customer match "{term}".</div>
            )}
            {rows.map((sale) => (
                <SaleRow key={sale.id} sale={sale} tab={(sale.status || '').toLowerCase()} isSelected={false} />
            ))}
        </div>
    );
}

/**
 * ZReportModal — end-of-day summary for the active register. Pulls
 * aggregates from /reports/z-report and renders a printable layout:
 * headline totals, hourly volume sparkline, channel mix, payment
 * method mix. window.print() emits a clean printable version via
 * the @media print styles in pos-register-react.css.
 */
function ZReportModal() {
    const report = useStore(useShallow((s) => s.orderHub.zReport));
    const loading = useStore((s) => s.orderHub.zReportLoading);
    const date = useStore((s) => s.orderHub.zReportDate);
    const openZReport = useStore((s) => s.orderHub.openZReport);
    const closeZReport = useStore((s) => s.orderHub.closeZReport);

    const handlePrint = () => {
        try { window.print(); } catch (_e) {}
    };

    // Build the hourly sparkline scale: peak revenue across the
    // returned hours, used to size each bar's height proportionally.
    const hourly = Array.isArray(report?.hourly) ? report.hourly : [];
    const peak = hourly.reduce((m, h) => Math.max(m, Number(h.revenue || 0)), 0);

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Z-report">
            <div className="pos-react-modal__backdrop" onClick={closeZReport} />
            <div className="pos-react-modal__panel pos-react-zreport">
                <header className="pos-react-modal__header">
                    <h2>End-of-day Z-report</h2>
                    <div className="pos-react-zreport__actions">
                        <input
                            type="date"
                            value={date || ''}
                            onChange={(e) => openZReport(e.target.value)}
                            className="pos-react-zreport__date"
                            aria-label="Report date"
                        />
                        <button type="button" className="pos-react-btn" onClick={handlePrint} disabled={loading || !report}>
                            🖨 Print
                        </button>
                        <button type="button" className="pos-react-modal__close" onClick={closeZReport} aria-label="Close">✕</button>
                    </div>
                </header>
                <div className="pos-react-zreport__body">
                    {loading && <div className="pos-react-drawer__empty">Loading…</div>}
                    {!loading && report && (
                        <>
                            <div className="pos-react-zreport__head">
                                <div>
                                    <strong>{report.business?.name || ''}</strong>
                                    <span> · {report.register?.name || ''}</span>
                                </div>
                                <div className="pos-react-zreport__date-label">{report.date}</div>
                            </div>

                            <section className="pos-react-zreport__kpis">
                                <ZReportKpi tone="count"    icon="🧾" label="Sales"    value={report.totals?.count ?? 0} />
                                <ZReportKpi tone="gross"    icon="💷" label="Gross"    value={formatMoney(report.totals?.gross ?? 0)} />
                                <ZReportKpi tone="tax"      icon="📐" label="Tax"      value={formatMoney(report.totals?.tax ?? 0)} />
                                <ZReportKpi tone="discount" icon="🎟" label="Discounts" value={`−${formatMoney(report.totals?.discount ?? 0)}`} />
                                <ZReportKpi tone="refunds"  icon="↩️" label="Refunds"   value={`−${formatMoney(report.totals?.refunds ?? 0)}`} />
                                <ZReportKpi tone="voids"    icon="🗑" label="Voids"    value={report.totals?.voids ?? 0} />
                                <ZReportKpi tone="net"      icon="📈" label="Net"      value={formatMoney(report.totals?.net ?? 0)} primary />
                            </section>

                            <section>
                                <h3>Hourly volume</h3>
                                <ol className="pos-react-zreport__hourly">
                                    {hourly.map((h) => {
                                        const pct = peak > 0 ? Math.round((Number(h.revenue || 0) / peak) * 100) : 0;
                                        return (
                                            <li key={h.hour} title={`${String(h.hour).padStart(2, '0')}:00 — ${h.count} sales · ${formatMoney(h.revenue)}`}>
                                                <span
                                                    className="pos-react-zreport__hourly-bar"
                                                    style={{ height: `${Math.max(2, pct)}%` }}
                                                    aria-hidden="true"
                                                />
                                                <span className="pos-react-zreport__hourly-tick">
                                                    {h.hour % 3 === 0 ? String(h.hour).padStart(2, '0') : ''}
                                                </span>
                                            </li>
                                        );
                                    })}
                                </ol>
                            </section>

                            <div className="pos-react-zreport__split">
                                <section>
                                    <h3>Channel mix</h3>
                                    <ZReportBars
                                        items={(report.channel_mix || []).map((c) => ({
                                            key: c.code,
                                            label: labelForChannel(c.code),
                                            value: c.revenue,
                                            count: c.count,
                                        }))}
                                        emptyText="No completed channel data for this day."
                                    />
                                </section>
                                <section>
                                    <h3>Payment methods</h3>
                                    <ZReportBars
                                        items={(report.payment_mix || []).map((p) => ({
                                            key: p.method,
                                            label: p.method.replace(/_/g, ' '),
                                            value: p.amount,
                                            count: p.count,
                                        }))}
                                        emptyText="No completed payment data for this day."
                                    />
                                </section>
                            </div>

                            <section>
                                <h3>Top sellers</h3>
                                <ZReportTopItems items={report.top_items || []} />
                            </section>
                        </>
                    )}
                </div>
            </div>
        </div>
    );
}

/**
 * ZReportKpi — one card in the Z-report KPI strip. Icon + label +
 * value, with a `tone` colour stripe along the bottom mapped to the
 * status palette so cashiers / owners pick up "gross is good, voids
 * are bad" by colour without reading every label.
 */
function ZReportKpi({ tone, icon, label, value, primary = false }) {
    return (
        <div className="pos-react-zreport__kpi" data-tone={tone}>
            <span className="pos-react-zreport__kpi-icon" aria-hidden="true">{icon}</span>
            <span className="pos-react-zreport__kpi-label">{label}</span>
            <span
                className="pos-react-zreport__kpi-value"
                style={primary ? { color: 'var(--pos-state-ready)' } : undefined}
            >
                {value}
            </span>
        </div>
    );
}

/**
 * ZReportBars — channel / payment-method visualisation. Each row is a
 * horizontal progress bar showing its share of the total revenue
 * across the set, plus the absolute amount + tx count alongside.
 */
function ZReportBars({ items, emptyText }) {
    const list = Array.isArray(items) ? items : [];
    const total = list.reduce((sum, x) => sum + Number(x.value || 0), 0);
    if (list.length === 0) {
        return <div className="pos-react-drawer__dashboard-meta">{emptyText}</div>;
    }
    return (
        <div className="pos-react-zreport__bars">
            {list.map((row) => {
                const pct = total > 0 ? Math.round((Number(row.value || 0) / total) * 100) : 0;
                return (
                    <div key={row.key} className="pos-react-zreport__bar">
                        <span className="pos-react-zreport__bar-label">{row.label}</span>
                        <span
                            className="pos-react-zreport__bar-track"
                            title={`${pct}% of total`}
                            role="progressbar"
                            aria-valuenow={pct}
                            aria-valuemin={0}
                            aria-valuemax={100}
                        >
                            <span
                                className="pos-react-zreport__bar-fill"
                                style={{ width: `${Math.max(2, pct)}%` }}
                            />
                        </span>
                        <span className="pos-react-zreport__bar-value">
                            {formatMoney(row.value)}
                            <span className="pos-react-zreport__bar-count">× {row.count}</span>
                        </span>
                    </div>
                );
            })}
        </div>
    );
}

/**
 * ZReportTopItems — top 10 products by units sold for the report day.
 * Server returns `top_items: [{name, units, line_count, revenue}, …]`
 * pre-sorted descending by units. Renders as a horizontal bar list
 * (units = bar width, revenue = trailing money) so the cashier can
 * spot the breadwinners at a glance.
 */
function ZReportTopItems({ items }) {
    const list = Array.isArray(items) ? items : [];
    if (list.length === 0) {
        return <div className="pos-react-drawer__dashboard-meta">No items sold for this day.</div>;
    }
    const peak = list.reduce((m, x) => Math.max(m, Number(x.units || 0)), 0);
    return (
        <ol className="pos-react-zreport__top-items">
            {list.map((row, idx) => {
                const units = Number(row.units || 0);
                const pct = peak > 0 ? Math.round((units / peak) * 100) : 0;
                return (
                    <li key={`${row.name}-${idx}`} className="pos-react-zreport__top-item">
                        <span className="pos-react-zreport__top-rank">{idx + 1}</span>
                        <span className="pos-react-zreport__top-body">
                            <span className="pos-react-zreport__top-name" title={row.name}>{row.name || '—'}</span>
                            <span
                                className="pos-react-zreport__top-track"
                                role="progressbar"
                                aria-valuenow={pct}
                                aria-valuemin={0}
                                aria-valuemax={100}
                                title={`${units} units · ${row.line_count} lines`}
                            >
                                <span
                                    className="pos-react-zreport__top-fill"
                                    style={{ width: `${Math.max(2, pct)}%` }}
                                />
                            </span>
                        </span>
                        <span className="pos-react-zreport__top-units">
                            <strong>{units}</strong>
                            <span className="pos-react-zreport__top-units-label">×</span>
                        </span>
                        <span className="pos-react-zreport__top-revenue">{formatMoney(row.revenue || 0)}</span>
                    </li>
                );
            })}
        </ol>
    );
}

/**
 * SnoozeControl — pause the auto-poll for a few minutes so the cashier
 * can do a handover / report without the live list shifting under their
 * cursor. Click cycles open a small menu with 1m / 3m / 10m options.
 * When paused, the button shows the remaining time and clicking resumes.
 */
function SnoozeControl({ pausedUntil, onSnooze, onResume }) {
    const [open, setOpen] = useState(false);
    const [, setTick] = useState(0);
    // While paused, tick once a second so the remaining-time label
    // counts down in the UI without a polling timer.
    useEffect(() => {
        if (pausedUntil <= 0) return undefined;
        const id = window.setInterval(() => setTick((n) => n + 1), 1000);
        return () => window.clearInterval(id);
    }, [pausedUntil]);

    const remaining = Math.max(0, Math.floor((pausedUntil - Date.now()) / 1000));
    const isPaused = remaining > 0;

    const ref = React.useRef(null);
    useEffect(() => {
        if (!open) return undefined;
        const handler = (e) => {
            if (ref.current && !ref.current.contains(e.target)) setOpen(false);
        };
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, [open]);

    if (isPaused) {
        const mins = Math.floor(remaining / 60);
        const secs = remaining % 60;
        const label = mins > 0 ? `${mins}m ${secs}s` : `${secs}s`;
        return (
            <button
                type="button"
                className="pos-react-drawer__refresh is-paused"
                onClick={() => onResume()}
                aria-label={`Polling paused — ${label} left, click to resume`}
                title={`Polling paused — ${label} left. Click to resume.`}
            >
                ⏸ {label}
            </button>
        );
    }

    return (
        <div className="pos-react-drawer__snooze" ref={ref}>
            <button
                type="button"
                className="pos-react-drawer__refresh"
                onClick={() => setOpen((v) => !v)}
                aria-haspopup="menu"
                aria-expanded={open}
                title="Pause auto-refresh"
            >
                ⏸
            </button>
            {open && (
                <div className="pos-react-drawer__snooze-menu" role="menu">
                    <button type="button" onClick={() => { onSnooze(60); setOpen(false); }}>1 min</button>
                    <button type="button" onClick={() => { onSnooze(180); setOpen(false); }}>3 min</button>
                    <button type="button" onClick={() => { onSnooze(600); setOpen(false); }}>10 min</button>
                </div>
            )}
        </div>
    );
}

/**
 * CompareDelta — small chip showing today vs yesterday. Green when
 * we're up, red when we're down, neutral when equal or there's no
 * prior. `money` flag formats the delta as currency, otherwise as a
 * plain count.
 */
function CompareDelta({ now, prev, money = false }) {
    const a = Number(now || 0);
    const b = Number(prev || 0);
    if (b === 0 && a === 0) return null;
    const delta = a - b;
    if (delta === 0) {
        return <span className="pos-react-drawer__delta is-flat" title="Same as yesterday">±0</span>;
    }
    const up = delta > 0;
    const formatted = money
        ? formatMoney(Math.abs(delta))
        : String(Math.abs(delta));
    const cls = `pos-react-drawer__delta ${up ? 'is-up' : 'is-down'}`;
    return (
        <span
            className={cls}
            title={`${up ? 'Up' : 'Down'} ${formatted} vs yesterday`}
        >
            {up ? '↑' : '↓'} {formatted}
        </span>
    );
}

function HubDashboardToggle() {
    const open = useStore((s) => s.orderHub.dashboardOpen);
    const toggle = useStore((s) => s.orderHub.toggleDashboard);
    return (
        <button
            type="button"
            className={`pos-react-drawer__dashboard-toggle ${open ? 'is-active' : ''}`}
            onClick={toggle}
            aria-pressed={open}
            title={open ? 'Hide dashboard panels' : 'Show dashboard panels'}
        >
            📊 {open ? 'Hide stats' : 'Show stats'}
        </button>
    );
}

function HubDashboard() {
    const open = useStore((s) => s.orderHub.dashboardOpen);
    const dashboard = useStore(useShallow((s) => s.orderHub.dashboard));
    const dashboardError = useStore((s) => s.orderHub.dashboardError);
    // Select the loader through the hook so the panel actually has a
    // callable when the effect fires. The previous `useStore.getState()`
    // pattern was a no-op here — useStore is the context-bound hook,
    // not a static zustand store, so `getState` is undefined and the
    // toggle would crash with "d.getState is not a function" before
    // ever rendering the dashboard.
    const loadDashboard = useStore((s) => s.orderHub.loadDashboard);

    useEffect(() => {
        if (open && !dashboard && !dashboardError && typeof loadDashboard === 'function') {
            loadDashboard();
        }
    }, [open, dashboard, dashboardError, loadDashboard]);

    if (!open) return null;
    if (dashboardError) {
        return (
            <div className="pos-react-drawer__dashboard">
                <div className="pos-react-drawer__dashboard-loading">⚠️ {dashboardError}</div>
            </div>
        );
    }
    if (!dashboard) {
        return (
            <div className="pos-react-drawer__dashboard">
                <div className="pos-react-drawer__dashboard-loading">Loading dashboard…</div>
            </div>
        );
    }

    const channelMix = dashboard.channel_mix || {};
    const channelTotal = Object.values(channelMix).reduce((a, b) => a + Number(b || 0), 0);

    return (
        <div className="pos-react-drawer__dashboard">
            <section className="pos-react-drawer__dashboard-panel">
                <header>
                    <h3>Flow snapshot</h3>
                    <span className="pos-react-drawer__dashboard-badge">{channelTotal}</span>
                </header>
                {channelTotal === 0 ? (
                    <p className="pos-react-drawer__dashboard-meta">No completed sales yet today.</p>
                ) : (
                    <ul className="pos-react-drawer__dashboard-bars">
                        {Object.entries(channelMix).map(([code, count]) => {
                            const pct = channelTotal > 0 ? Math.round((Number(count) / channelTotal) * 100) : 0;
                            return (
                                <li key={code}>
                                    <div className="pos-react-drawer__dashboard-bar-head">
                                        <span>{labelForChannel(code)}</span>
                                        <strong>{count}</strong>
                                    </div>
                                    <div className="pos-react-drawer__dashboard-bar">
                                        <span style={{ width: `${Math.max(6, pct)}%` }} />
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </section>

            <HubHourlyChart />
        </div>
    );
}

/**
 * HubHourlyChart — sparkline of sales-per-hour across the day, derived
 * from the completed tab's already-loaded rows. Renders an 18-bar
 * sparkline (06:00–24:00 by default) so cashiers can spot busy windows
 * without leaving the drawer. Updates live as the 10s poll appends new
 * completed sales.
 */
function HubHourlyChart() {
    const completed = useStore(useShallow((s) => s.orderHub.sales.completed || []));
    const bars = useMemo(() => {
        // Window: 06:00 → 24:00 (18 buckets). Stretches earlier if a
        // sale comes in pre-06:00 (e.g. an early opener), capping at
        // 00:00–24:00 to keep the chart at a fixed width.
        const buckets = Array.from({ length: 24 }, (_, h) => ({ hour: h, count: 0, value: 0 }));
        let earliest = 6;
        for (const sale of completed) {
            const stamp = sale.completed_at || sale.created_at;
            if (!stamp) continue;
            const d = new Date(stamp);
            const h = d.getHours();
            if (!buckets[h]) continue;
            buckets[h].count += 1;
            buckets[h].value += Number(sale.total || 0);
            if (h < earliest) earliest = Math.max(0, h);
        }
        const last = 23;
        return buckets.slice(earliest, last + 1).map((b) => ({
            ...b,
            label: `${String(b.hour).padStart(2, '0')}:00`,
        }));
    }, [completed]);

    const peak = bars.reduce((m, b) => Math.max(m, b.count), 0);
    const total = bars.reduce((m, b) => m + b.count, 0);
    if (total === 0) return null;

    const peakBucket = bars.reduce((best, b) => (b.count > (best?.count ?? 0) ? b : best), null);

    return (
        <section className="pos-react-drawer__dashboard-panel">
            <header>
                <h3>Hourly volume</h3>
                <span className="pos-react-drawer__dashboard-badge">
                    {peakBucket ? `${peakBucket.label} peak` : 'Today'}
                </span>
            </header>
            <ol className="pos-react-drawer__hourly-bars" aria-label="Sales per hour">
                {bars.map((b) => {
                    const pct = peak > 0 ? Math.round((b.count / peak) * 100) : 0;
                    const isPeak = b.count === peak && peak > 0;
                    return (
                        <li key={b.hour} title={`${b.label} — ${b.count} sale${b.count === 1 ? '' : 's'}, ${formatMoney(b.value)}`}>
                            <span
                                className={`pos-react-drawer__hourly-bar ${isPeak ? 'is-peak' : ''}`}
                                style={{ height: `${Math.max(4, pct)}%` }}
                                aria-hidden="true"
                            />
                            <span className="pos-react-drawer__hourly-tick">
                                {b.hour % 3 === 0 ? String(b.hour).padStart(2, '0') : ''}
                            </span>
                        </li>
                    );
                })}
            </ol>
        </section>
    );
}

function labelForChannel(code) {
    if (!code) return 'Counter POS';
    const map = {
        pos: 'Counter POS',
        web: 'Web',
        kiosk: 'Self-service kiosk',
    };
    return map[code] || (code.charAt(0).toUpperCase() + code.slice(1).replace(/_/g, ' '));
}

function sourceBadgeFor(sale) {
    if (sale.source_type === 'kiosk') {
        return { label: 'Customer kiosk', tone: 'kiosk', icon: '📱' };
    }
    if (sale.source_type === 'web') {
        return { label: 'Web order', tone: 'web', icon: '🌐' };
    }
    if (sale.sales_channel_code === 'pos' || !sale.sales_channel_code) {
        return { label: 'Counter POS', tone: 'pos', icon: '🛍' };
    }
    const code = String(sale.sales_channel_code || '').replace(/_/g, ' ');
    return { label: code.charAt(0).toUpperCase() + code.slice(1), tone: 'channel', icon: '⊞' };
}

function OrderHubDetailPane({ onClose }) {
    // ALL hooks must run on every render — moving the useStore calls
    // before the early-return guards (Rules of Hooks). The previous
    // arrangement called `recall` + `cartHasLines` AFTER `if (loading)`
    // / `if (!sale)`, which triggers React error #310 the moment a
    // detail finishes loading and the second render path includes
    // those hooks.
    const sale = useStore(useShallow((s) => s.orderHub.selectedSaleDetail));
    const customer = useStore(useShallow((s) => s.orderHub.selectedSaleCustomer));
    const loading = useStore((s) => s.orderHub.detailLoading);
    const openRefund = useStore((s) => s.ui.openRefundModal);
    const openVoid = useStore((s) => s.ui.openVoidModal);
    const recall = useStore((s) => s.orderHub.recall);
    const reprintReceipt = useStore((s) => s.orderHub.reprintReceipt);
    const addSaleNote = useStore((s) => s.orderHub.addSaleNote);
    const cloneFromSale = useStore((s) => s.cart.cloneFromSale);
    const closeDrawer = useStore((s) => s.orderHub.closeDrawer);
    const cartHasLines = useStore((s) => (s.cart.lines || []).length > 0);
    // Opens the shared styled confirm (centralised at the drawer root). useContext
    // is a hook — declared with the others, before any early return.
    const requestConfirm = useContext(HubConfirmContext);
    // Workspace-aware labels for the status pill in the detail header.
    // Pulled here once and looked up inline so the pill picks up the
    // same term the rail nav uses.
    const wsLabelsForDetail = useWorkspaceLabels();

    if (loading) {
        return (
            <div className="pos-react-drawer__detail-inner">
                <header className="pos-react-drawer__detail-header">
                    <strong>Loading…</strong>
                    <button type="button" className="pos-react-drawer__detail-close" onClick={onClose} aria-label="Close detail">✕</button>
                </header>
                <div className="pos-react-drawer__skeleton" aria-busy="true">
                    <div className="pos-react-drawer__skeleton-row pos-react-drawer__skeleton-row--lg" />
                    <div className="pos-react-drawer__skeleton-row" />
                    <div className="pos-react-drawer__skeleton-row" />
                </div>
            </div>
        );
    }
    if (!sale) return null;

    const canRefund = sale.status === 'completed' && Array.isArray(sale.payments) && sale.payments.length > 0;
    const canVoid = sale.status === 'completed' || sale.status === 'held';
    const isPayAtCounter = sale.status === 'held'
        && (sale.source_type === 'kiosk' || sale.source_type === 'web')
        && (sale.payment_status === 'unpaid' || sale.payment_status === '' || !sale.payment_status);

    const handleTakePayment = () => {
        // Replacing a non-empty cart is the only destructive part — confirm it
        // with the styled dialog; an empty cart takes payment straight through.
        if (!cartHasLines) { recall(sale.id); return; }
        requestConfirm?.({
            tone: 'accent', icon: '💳', title: 'Take payment now?', confirmLabel: 'Take payment',
            onConfirm: () => recall(sale.id),
            body: 'This loads the order into the till, replacing the current cart so you can take payment. Items already in the cart will be cleared.',
        });
    };

    // Map sale.status (+ fulfillment) → status colour token so the
    // header pill matches the row stripe colour the cashier just
    // tapped from.
    const detailStatus = (() => {
        if (sale.status === 'voided') return 'voided';
        if (sale.status === 'held') return 'held';
        if (sale.payment_status === 'unpaid' || sale.payment_status === 'partial') return 'unsettled';
        return 'completed';
    })();
    // Status label — takes the gym's own term for the sale's stage from
    // the workspace label map so the header pill reads consistently with
    // the row stripes + tab names.
    const detailStatusLabel = (() => {
        const v = (key, fallback) => {
            const lv = wsLabelsForDetail[key];
            return (typeof lv === 'string' && lv) ? lv : fallback;
        };
        switch (detailStatus) {
            case 'held': return 'Held';
            case 'unsettled': return v('pos_tab_unsettled', 'Payment due');
            case 'voided': return v('pos_tab_voided', 'Voided');
            default: return v('pos_tab_completed', 'Completed');
        }
    })();

    return (
        <div className="pos-react-drawer__detail-inner">
            <header className="pos-react-drawer__detail-header">
                <strong>
                    {`Order ${orderRefLabel(sale, { payAtCounter: isPayAtCounter })}`}
                </strong>
                <span className="pos-react-status-pill" data-status={detailStatus}>{detailStatusLabel}</span>
                <button
                    type="button"
                    className="pos-react-drawer__detail-close"
                    onClick={onClose}
                    aria-label="Close detail"
                >
                    ✕
                </button>
            </header>
            {isPayAtCounter && (
                <div className="pos-react-drawer__detail-callout pos-react-drawer__detail-callout--pay-at-counter" role="status">
                    <div className="pos-react-drawer__detail-callout-icon" aria-hidden="true">$</div>
                    <div className="pos-react-drawer__detail-callout-body">
                        <strong>
                            {sale.pickup_label
                                ? `${sale.pickup_label} — pay at counter`
                                : sale.source_type === 'kiosk'
                                    ? 'Customer kiosk — pay at counter'
                                    : 'Web order — pay at counter'}
                        </strong>
                        <span>
                            {sale.pickup_label
                                ? `${sale.pickup_label} is waiting. Take payment to finish this order.`
                                : 'Customer is waiting. Take payment to finish this order.'}
                        </span>
                    </div>
                    <button
                        type="button"
                        className="pos-react-drawer__detail-callout-cta"
                        onClick={handleTakePayment}
                    >
                        Take payment
                    </button>
                </div>
            )}
            <dl className="pos-react-drawer__detail-summary">
                <dt>Subtotal</dt><dd>{formatMoney(sale.subtotal)}</dd>
                {sale.discount_total > 0 && (<><dt>Discount</dt><dd>−{formatMoney(sale.discount_total)}</dd></>)}
                <dt>Tax</dt><dd>{formatMoney(sale.tax_total)}</dd>
                <dt>Total</dt><dd><strong>{formatMoney(sale.total)}</strong></dd>
            </dl>
            <h4>Items</h4>
            <ul className="pos-react-drawer__detail-items">
                {(sale.items || []).map((item) => (
                    <DetailSaleItem key={item.id} item={item} />
                ))}
            </ul>
            {(sale.payments || []).length > 0 && (
                <>
                    <h4>Payments</h4>
                    <ul className="pos-react-drawer__detail-payments">
                        {sale.payments.map((p) => (
                            <li key={p.id}>
                                <span className="pos-react-drawer__pay-method">{p.method}</span>
                                <span>{formatMoney(p.amount)}</span>
                                {canRefund && (
                                    <button type="button" onClick={() => openRefund(sale.id)}>Refund</button>
                                )}
                            </li>
                        ))}
                    </ul>
                </>
            )}
            {(sale.refunds || []).length > 0 && (
                <>
                    <h4>Refunds</h4>
                    <ul className="pos-react-drawer__detail-refunds">
                        {sale.refunds.map((r) => (
                            <li key={r.id}>
                                <span>{formatMoney(r.amount)}</span>
                                <span className={`pos-react-status pos-react-status--${r.status === 'succeeded' ? 'completed' : 'held'}`}>{r.status}</span>
                            </li>
                        ))}
                    </ul>
                </>
            )}

            <SaleTimeline sale={sale} />

            <TagPicker saleId={sale.id} />

            <SaleNotePanel sale={sale} addNote={addSaleNote} />

            {customer && <CustomerTouchpoint customer={customer} />}

            <ActivityFeed saleId={sale.id} />

            <div className="pos-react-drawer__detail-actions">
                {sale.status === 'completed' && (
                    <button
                        type="button"
                        className="pos-react-btn"
                        onClick={() => reprintReceipt?.(sale.id)}
                        title="Send a new receipt to the printer queue"
                    >
                        🖨 Reprint receipt
                    </button>
                )}
                {sale.status === 'completed' && Array.isArray(sale.items) && sale.items.length > 0 && (
                    <button
                        type="button"
                        className="pos-react-btn"
                        onClick={() => {
                            if (cloneFromSale(sale)) closeDrawer();
                        }}
                        title="Clone these items into a fresh cart so the customer can order the same again"
                    >
                        ↺ Re-order
                    </button>
                )}
                {canVoid && (
                    <button type="button" className="pos-react-btn pos-react-btn--danger" onClick={() => openVoid(sale.id)}>
                        Void order
                    </button>
                )}
            </div>
        </div>
    );
}

/**
 * Renders a single sale line in the Order Hub detail pane: quantity,
 * product name and the line total. Same shape the cart's CartLine uses
 * so the Hub view and the basket read consistently for the same sale.
 */
const DetailSaleItem = memo(function DetailSaleItem({ item }) {
    const it = item || {};
    const qty = Number(it.quantity || 0);

    return (
        <li className="pos-react-drawer__detail-item">
            <div className="pos-react-drawer__detail-item-head">
                <span className="pos-react-drawer__detail-item-name">
                    {qty}× {it.product_name || 'Item'}
                </span>
                <span className="pos-react-drawer__detail-item-price">
                    {formatMoney(it.line_total)}
                </span>
            </div>
        </li>
    );
});

/**
 * SaleTimeline — visualises the lifecycle of a sale. Each timestamp on
 * the sale (created → held → completed, plus voided) becomes a row with a
 * relative age and an absolute time on hover, so cashiers can see "held
 * 14 min ago, paid 2 min ago" without mentally subtracting timestamps.
 */
function SaleTimeline({ sale }) {
    const events = useMemo(() => {
        const out = [];
        const push = (key, label, stamp, tone) => {
            if (!stamp) return;
            out.push({ key, label, stamp, tone });
        };
        push('created', 'Order created', sale.created_at, 'created');
        push('held', 'Held', sale.held_at, 'held');
        push('completed', 'Payment completed', sale.completed_at, 'completed');
        push('voided', 'Voided', sale.voided_at, 'voided');
        // De-dupe by stamp so created_at + completed_at on instant cash
        // sales doesn't render two identical rows.
        const seen = new Set();
        return out.filter((ev) => {
            const k = `${ev.label}:${ev.stamp}`;
            if (seen.has(k)) return false;
            seen.add(k);
            return true;
        }).sort((a, b) => new Date(a.stamp).getTime() - new Date(b.stamp).getTime());
    }, [sale]);

    if (events.length === 0) return null;

    return (
        <>
            <h4>Timeline</h4>
            <ol className="pos-react-drawer__detail-timeline">
                {events.map((ev, idx) => {
                    const next = events[idx + 1];
                    const elapsed = next
                        ? Math.max(0, Math.round((new Date(next.stamp).getTime() - new Date(ev.stamp).getTime()) / 60000))
                        : null;
                    const absolute = (() => {
                        try { return new Date(ev.stamp).toLocaleString(); }
                        catch (_e) { return ev.stamp; }
                    })();
                    return (
                        <li key={ev.key} className={`pos-react-drawer__detail-timeline-row pos-react-drawer__detail-timeline-row--${ev.tone}`}>
                            <span className="pos-react-drawer__detail-timeline-dot" aria-hidden="true" />
                            <span className="pos-react-drawer__detail-timeline-label">{ev.label}</span>
                            <span className="pos-react-drawer__detail-timeline-time" title={absolute}>
                                {relativeTime(ev.stamp)}
                                {elapsed != null && elapsed > 0 ? ` · +${elapsed}m next` : ''}
                            </span>
                        </li>
                    );
                })}
            </ol>
        </>
    );
}

/**
 * TagPicker — quick triage labels for a sale. Preset tags cover the
 * common cases (VIP, Complaint, Follow-up, Pending callback) + a
 * free-form input for one-off labels. Tags live in localStorage so
 * different cashiers can keep their own triage state without polluting
 * the shared DB. Future server-side promotion plugs in via a single
 * toggleSaleTag call.
 */
const PRESET_TAGS = ['VIP', 'Complaint', 'Follow-up', 'Pending callback'];
// Stable empty-array reference for the no-tags branch of the selector.
// Falling back to `|| []` inside the selector creates a fresh array each
// call, which Zustand's Object.is check sees as a new value and
// schedules a re-render. With the detail pane mounting many subscribed
// components at once, those cascading "phantom" updates collide with
// the activity-load / customer-load sets the slice fires right after a
// card tap and pile into a React #185 ("Maximum update depth") loop.
const EMPTY_TAGS = Object.freeze([]);
function TagPicker({ saleId }) {
    // Subscribe to the whole tagsBySaleId map shallowly, then index into
    // it during render so the selector returns a stable reference when
    // the underlying entry is missing. useShallow on the map means a
    // tag toggle elsewhere on the page only re-renders the specific
    // sale's TagPicker, not every open sale's pane.
    const tagsBySaleId = useStore(useShallow((s) => s.orderHub.tagsBySaleId || {}));
    const tags = tagsBySaleId[saleId] || tagsBySaleId[String(saleId)] || EMPTY_TAGS;
    const toggleSaleTag = useStore((s) => s.orderHub.toggleSaleTag);
    const [draft, setDraft] = useState('');
    const handleAdd = (e) => {
        e?.preventDefault?.();
        const t = draft.trim().slice(0, 24);
        if (!t) return;
        toggleSaleTag(saleId, t);
        setDraft('');
    };
    return (
        <>
            <h4>Tags</h4>
            <div className="pos-react-drawer__detail-tags">
                <div className="pos-react-drawer__detail-tags-row">
                    {PRESET_TAGS.map((t) => {
                        const on = tags.includes(t);
                        return (
                            <button
                                key={t}
                                type="button"
                                className={`pos-react-drawer__filter-chip ${on ? 'is-active' : ''}`}
                                onClick={() => toggleSaleTag(saleId, t)}
                            >
                                {on ? '✓' : '🏷'} {t}
                            </button>
                        );
                    })}
                </div>
                <form onSubmit={handleAdd} className="pos-react-drawer__detail-tags-form">
                    <input
                        type="text"
                        value={draft}
                        onChange={(e) => setDraft(e.target.value.slice(0, 24))}
                        placeholder="Add custom tag…"
                        maxLength={24}
                    />
                    <button type="submit" disabled={!draft.trim()}>Add</button>
                </form>
                {tags.filter((t) => !PRESET_TAGS.includes(t)).length > 0 && (
                    <div className="pos-react-drawer__detail-tags-row">
                        {tags.filter((t) => !PRESET_TAGS.includes(t)).map((t) => (
                            <button
                                key={t}
                                type="button"
                                className="pos-react-drawer__filter-chip is-active"
                                onClick={() => toggleSaleTag(saleId, t)}
                                title="Click to remove"
                            >
                                ✓ {t}
                            </button>
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}

/**
 * SaleNotePanel — show any existing notes on the sale and let the
 * cashier append a new one. The server appends with a timestamped
 * attribution so the log stays intact. Pre-existing notes from the
 * Livewire register render as plain text above the input.
 */
function SaleNotePanel({ sale, addNote }) {
    const [draft, setDraft] = useState('');
    const [saving, setSaving] = useState(false);
    const submit = async (e) => {
        e?.preventDefault?.();
        const body = draft.trim();
        if (!body || saving) return;
        setSaving(true);
        const ok = await addNote(sale.id, body);
        setSaving(false);
        if (ok) setDraft('');
    };
    const existing = String(sale.notes ?? sale.note ?? '').trim();
    return (
        <>
            <h4>Notes</h4>
            <div className="pos-react-drawer__detail-notes">
                {existing ? (
                    <pre className="pos-react-drawer__detail-notes-existing">{existing}</pre>
                ) : (
                    <p className="pos-react-drawer__detail-notes-empty">No notes yet. Add the first one below.</p>
                )}
                <form onSubmit={submit} className="pos-react-drawer__detail-notes-form">
                    <textarea
                        value={draft}
                        onChange={(e) => setDraft(e.target.value.slice(0, 2000))}
                        placeholder="Add a note (callback, follow-up, anything the next person needs)"
                        maxLength={2000}
                        rows={2}
                        disabled={saving}
                    />
                    <div className="pos-react-drawer__detail-notes-foot">
                        <span className="pos-react-drawer__detail-notes-counter">{draft.length}/2000</span>
                        <button type="submit" className="pos-react-btn pos-react-btn--primary" disabled={saving || !draft.trim()}>
                            {saving ? 'Saving…' : 'Add note'}
                        </button>
                    </div>
                </form>
            </div>
        </>
    );
}

/**
 * ActivityFeed — recent ActivityLog entries scoped to a sale. The slice
 * fires loadActivity when a sale is opened so by the time we render
 * we usually have data. Falls back to a "no activity" line.
 */
function ActivityFeed({ saleId }) {
    const events = useStore(useShallow((s) => s.orderHub.activityEvents));
    const loading = useStore((s) => s.orderHub.activityLoading);
    if (loading) {
        return (
            <>
                <h4>Activity</h4>
                <div className="pos-react-drawer__detail-activity-loading">Loading activity…</div>
            </>
        );
    }
    if (!events || events.length === 0) {
        return null; // Nothing to show — keep the pane clean.
    }
    return (
        <>
            <h4>Activity</h4>
            <ol className="pos-react-drawer__detail-activity">
                {events.map((ev) => (
                    <li key={ev.id}>
                        <span className="pos-react-drawer__detail-activity-event">{labelForEvent(ev.event)}</span>
                        <span className="pos-react-drawer__detail-activity-meta">
                            {ev.actor_name ? `by ${ev.actor_name}` : ''}{ev.at ? ` · ${relativeTime(ev.at)}` : ''}
                        </span>
                        {ev.description && <span className="pos-react-drawer__detail-activity-desc">{ev.description}</span>}
                    </li>
                ))}
            </ol>
        </>
    );
}

function labelForEvent(code) {
    if (!code) return 'Update';
    const map = {
        'pos.order.note_added': 'Note added',
        'pos.order.refund': 'Refunded',
        'pos.order.void': 'Voided',
        'pos.order.held': 'Held',
        'pos.order.completed': 'Completed',
    };
    return map[code] || code.replace(/^pos\.order\./, '').replace(/_/g, ' ');
}

/**
 * CustomerTouchpoint — lifetime stats + recent orders for the customer
 * attached to the selected sale. Data comes from the existing
 * /pos/register/{r}/customers/{c}/detail endpoint, side-loaded by the
 * slice when a sale with a customer is opened. Gives cashiers context
 * before they make a refund call or upsell suggestion.
 */
function CustomerTouchpoint({ customer }) {
    if (!customer || !customer.id) return null;
    const recent = Array.isArray(customer.recent_orders) ? customer.recent_orders : [];
    const last = customer.last_order_at ? relativeTime(customer.last_order_at) : null;
    const avg = customer.order_count > 0
        ? Number(customer.total_spent || 0) / Number(customer.order_count)
        : 0;
    return (
        <>
            <h4>Customer touchpoint</h4>
            <div className="pos-react-drawer__detail-customer">
                <div className="pos-react-drawer__detail-customer-head">
                    <div className="pos-react-drawer__detail-customer-name">
                        <strong>{customer.name || 'Customer'}</strong>
                        {customer.phone && (
                            <a href={`tel:${customer.phone}`} className="pos-react-drawer__detail-customer-link">
                                📞 {customer.phone}
                            </a>
                        )}
                        {customer.email && (
                            <a href={`mailto:${customer.email}`} className="pos-react-drawer__detail-customer-link">
                                ✉ {customer.email}
                            </a>
                        )}
                    </div>
                </div>
                <dl className="pos-react-drawer__detail-customer-stats">
                    <div>
                        <dt>Orders</dt>
                        <dd>{customer.order_count ?? 0}</dd>
                    </div>
                    <div>
                        <dt>Lifetime spend</dt>
                        <dd>{formatMoney(customer.total_spent || 0)}</dd>
                    </div>
                    <div>
                        <dt>Avg sale</dt>
                        <dd>{formatMoney(avg)}</dd>
                    </div>
                    <div>
                        <dt>Last order</dt>
                        <dd>{last || '—'}</dd>
                    </div>
                </dl>
                {recent.length > 0 && (
                    <>
                        <div className="pos-react-drawer__detail-customer-subhead">Recent orders</div>
                        <ul className="pos-react-drawer__detail-customer-recent">
                            {recent.slice(0, 5).map((r) => (
                                <li key={r.id} className={r.status === 'voided' ? 'is-voided' : ''}>
                                    <span className="pos-react-drawer__detail-customer-recent-id">#{r.id}</span>
                                    <span className="pos-react-drawer__detail-customer-recent-channel">{r.channel || 'pos'}</span>
                                    <span className="pos-react-drawer__detail-customer-recent-when">
                                        {r.completed_at ? relativeTime(r.completed_at) : '—'}
                                    </span>
                                    <span className="pos-react-drawer__detail-customer-recent-total">
                                        {formatMoney(r.total)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </div>
        </>
    );
}
