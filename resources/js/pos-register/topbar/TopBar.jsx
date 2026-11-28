// @ts-check
import React, { useEffect, useState } from 'react';
import {
    AlertTriangle,
    BadgePoundSterling,
    Banknote,
    BarChart3,
    Bell,
    BellOff,
    ClipboardList,
    Clock3,
    CloudOff,
    CreditCard,
    Image,
    ImageOff,
    Monitor,
    MoreHorizontal,
    PackageX,
    PlugZap,
    Printer,
    ReceiptText,
    RefreshCw,
    ScrollText,
    Sun,
    UserRound,
    Wifi,
    WifiOff,
    Moon,
} from 'lucide-react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { isChimeMuted, setChimeMuted, playPayAtCounterChime } from '../services/chime.js';
import TodaySummaryChip from './TodaySummaryChip.jsx';

const KNOWN_TERMINAL_STATUSES = new Set(['online', 'offline', 'busy', 'error']);

function HeaderIcon({ icon: Icon }) {
    return <Icon className="pos-react-topbar__chip-icon" aria-hidden="true" size={15} strokeWidth={2.3} />;
}

function MenuIcon({ icon: Icon }) {
    return <Icon className="pos-react-topbar__menu-icon" aria-hidden="true" size={16} strokeWidth={2.2} />;
}

/**
 * Live wall-clock for the topbar. Kiosk WebViews run full-screen and
 * hide the OS status bar, so the cashier otherwise has no time
 * reference — useful for "what time did this order come in" and for
 * end-of-shift timing. Ticks aligned to the minute boundary (not a
 * naive 60s interval) so it flips exactly when the minute changes,
 * and only re-renders this one chip.
 */
function TopBarClock() {
    const [now, setNow] = useState(() => new Date());
    useEffect(() => {
        let intervalId = null;
        // Align the first tick to the next minute boundary so HH:MM is
        // never up to 59s stale, then tick once per minute.
        const msToNextMinute = 60000 - (Date.now() % 60000);
        const timeoutId = setTimeout(() => {
            setNow(new Date());
            intervalId = setInterval(() => setNow(new Date()), 60000);
        }, msToNextMinute + 50);
        return () => {
            clearTimeout(timeoutId);
            if (intervalId) clearInterval(intervalId);
        };
    }, []);

    const time = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    const dateLabel = now.toLocaleDateString([], { weekday: 'long', day: 'numeric', month: 'long' });

    return (
        <span
            className="pos-react-topbar__chip pos-react-topbar__chip--clock"
            title={dateLabel}
            aria-label={`Current time ${time}, ${dateLabel}`}
        >
            <HeaderIcon icon={Clock3} />
            <span className="pos-react-topbar__clock-time">{time}</span>
        </span>
    );
}

export default function TopBar() {
    const registerName = useStore((s) => s.bootstrap.config?.registerName);
    const mode = useStore((s) => s.bootstrap.config?.mode);
    const online = useStore((s) => s.offline.online);
    const pending = useStore((s) => s.offline.pendingOutboxCount);
    const syncStatus = useStore((s) => s.offline.syncStatus);
    const theme = useStore((s) => s.ui.theme);
    const setTheme = useStore((s) => s.ui.setTheme);
    const imageMode = useStore((s) => s.ui.imageMode);
    const toggleImageMode = useStore((s) => s.ui.toggleImageMode);
    const terminal = useStore(useShallow((s) => s.bootstrap.config?.stripe?.terminal));
    const terminalState = useStore(useShallow((s) => ({
        assigned: s.terminal?.assigned,
        status: s.terminal?.status,
        online: s.terminal?.online,
        label: s.terminal?.label,
        actionStatus: s.terminal?.actionStatus,
        availableCount: (s.terminal?.availableTerminals || []).length,
    })));
    const refreshTerminal = useStore((s) => s.terminal?.refreshStatus);
    const openTerminalModal = useStore((s) => s.terminal?.openModal);
    const openOrderHub = useStore((s) => s.orderHub.openDrawer);
    const heldCount = useStore((s) => s.orderHub.counts?.held ?? 0);
    const payAtCounter = useStore((s) => s.orderHub.counts?.pay_at_counter ?? 0);
    const shiftSessionId = useStore((s) => s.shift?.sessionId);
    const shiftOpenedBy = useStore((s) => s.shift?.openedByName);
    const unseenConflicts = useStore((s) => s.offline.unseenConflictCount ?? 0);
    const stuckCount = useStore((s) => s.offline.stuckEvents?.length ?? 0);
    const openSyncLog = useStore((s) => s.ui.openSyncLog);
    const showEndOfDay = useStore((s) => s.shift?.showSummary);
    const closeShift = useStore((s) => s.shift?.closeShift);
    const requestShiftGate = useStore((s) => s.shift?.requestGate);
    // A paired tablet signed in as an owner or manager: its shift keypad
    // would ask cashiers for the PIN that also approves discounts and
    // refunds. Give the tablet a front desk account to open shifts on it.
    const shiftPinIsManagerPin = useStore((s) => !!(
        s.bootstrap?.config?.terminalSession && s.bootstrap?.config?.permissions?.is_manager
    ));
    const openPrintJobs = useStore((s) => s.printJobs?.openModal);
    const openStockAlerts = useStore((s) => s.stockAlerts?.openModal);
    const openDeviceHub = useStore((s) => s.deviceHub?.openModal);
    const fireCashDrawer = useStore((s) => s.deviceHub?.openCashDrawer);
    const openRecentTransactions = useStore((s) => s.recentTransactions?.openModal);
    const openCashDrawerLedger = useStore((s) => s.cashDrawer?.openModal);
    const openShiftActivity = useStore((s) => s.shiftActivity?.openModal);
    // Summary counts ride the 45s heartbeat so they're accurate even
    // when the cashier has never opened the respective modal.
    const stockOutCount = useStore((s) => s.stockAlerts?.summary?.out ?? 0);
    // Failed-print count still drives the ⋯ overflow "Print queue" badge.
    const printFailedCount = useStore((s) => s.printJobs?.summary?.failed ?? 0);
    const kioskMode = mode === 'kiosk';
    const [muted, setMuted] = useState(() => isChimeMuted());
    const [moreOpen, setMoreOpen] = useState(false);
    const terminalLabel = terminalState.label || terminal?.label || 'Card reader';
    const rawTerminalStatus = terminalState.status || (terminalState.online === true ? 'online' : terminalState.online === false ? 'offline' : 'unknown');
    const terminalStatus = String(rawTerminalStatus || 'unknown').toLowerCase();
    const terminalTone = KNOWN_TERMINAL_STATUSES.has(terminalStatus) ? terminalStatus : 'unknown';
    const terminalStatusLabel = terminalStatus.charAt(0).toUpperCase() + terminalStatus.slice(1);

    const openCashDrawer = () => {
        // Fire the drawer through the register's assigned receipt printer —
        // the same path as the Device hub "Open drawer" button. The server
        // resolves the selected printer and enqueues the ESC/POS kick (and
        // toasts a clear message if no receipt printer is selected), so the
        // overflow item no longer dead-ends on a missing cashDrawerUrl.
        if (fireCashDrawer) {
            fireCashDrawer();
            return;
        }
        // Legacy fallback for any register that still has an explicit
        // cash-drawer URL configured.
        const store = window.__POS_REGISTER_STORE__;
        const url = store?.getState?.()?.bootstrap?.config?.cashDrawerUrl;
        const toast = (...args) => {
            try { store?.getState?.()?.ui?.toast?.(...args); } catch (_e) { /* noop */ }
        };
        if (url) {
            fetch(url, { method: 'POST', credentials: 'same-origin' })
                .then(() => toast('success', 'Cash drawer opened.', 1800))
                .catch(() => toast('error', 'Could not open the drawer.'));
        } else {
            toast('info', 'No cash drawer is configured for this register.');
        }
    };

    const endDay = async () => {
        setMoreOpen(false);
        if (!shiftSessionId) {
            // No active shift — nothing to close. Surface a quick toast
            // so the cashier knows why nothing happened.
            try {
                window.__POS_REGISTER_STORE__?.getState?.()?.ui?.toast?.(
                    'info',
                    'No shift is currently open — nothing to end.',
                    3500,
                );
            } catch (_e) { /* noop */ }
            return;
        }
        // Open the denomination-by-denomination cash count walkthrough
        // instead of a bare prompt(). The modal pulls expected balance
        // from /cash-drawer/summary, lets the cashier count every note
        // and coin in the drawer, and calls closeShift on confirm.
        try {
            window.__POS_REGISTER_STORE__?.getState?.()?.ui?.openModal?.('cash-count');
        } catch (_e) { /* noop */ }
    };

    const toggleMute = () => {
        const next = !muted;
        setChimeMuted(next);
        setMuted(next);
        // Tapping the chime button is a user gesture — perfect moment to
        // "prime" the WebAudio context AND let the cashier hear the
        // chime when unmuting so they know it works.
        if (!next) {
            playPayAtCounterChime();
        }
    };

    return (
        <header className="pos-react-topbar" role="banner">
            <div className="pos-react-topbar__brand">
                <span className="pos-react-topbar__badge">POS</span>
                <h1 className="pos-react-topbar__title">{registerName || 'Register'}</h1>
                <span className={`pos-react-topbar__chip pos-react-topbar__chip--mode pos-react-topbar__chip--mode-${kioskMode ? 'kiosk' : 'owner'}`}>
                    <HeaderIcon icon={kioskMode ? Monitor : UserRound} />
                    <span>{kioskMode ? 'Kiosk' : 'Owner'}</span>
                </span>
            </div>
            <div className="pos-react-topbar__status" aria-live="polite">
                <TopBarClock />
                <span
                    className={`pos-react-topbar__chip pos-react-topbar__chip--shift ${shiftSessionId ? 'is-open' : 'is-closed'}`}
                    title={shiftSessionId ? 'Shift open' : 'No shift active'}
                >
                    <HeaderIcon icon={Clock3} />
                    <span>{shiftSessionId ? (shiftOpenedBy || 'Shift open') : 'Shift closed'}</span>
                </span>
                <span className={`pos-react-topbar__chip pos-react-topbar__chip--${online ? 'online' : 'offline'}`}>
                    <HeaderIcon icon={online ? Wifi : WifiOff} />
                    <span>{online ? 'Online' : 'Offline'}</span>
                </span>
                {/* Today-at-a-glance — self-polling chip showing today's
                    sales count + revenue. Self-mounts and self-polls;
                    silently disappears when the summary endpoint is
                    unavailable. */}
                <TodaySummaryChip />
                {pending > 0 && (
                    <span className="pos-react-topbar__chip pos-react-topbar__chip--pending">
                        <HeaderIcon icon={RefreshCw} />
                        <span>{pending} pending</span>
                    </span>
                )}
                {syncStatus === 'error' && (
                    <button
                        type="button"
                        className="pos-react-topbar__chip pos-react-topbar__chip--error"
                        onClick={openSyncLog}
                        title="Sync errors — click to review"
                    >
                        <HeaderIcon icon={AlertTriangle} />
                        <span>Sync</span>
                    </button>
                )}
                {unseenConflicts > 0 && (
                    <button
                        type="button"
                        className="pos-react-topbar__chip pos-react-topbar__chip--conflict"
                        onClick={openSyncLog}
                        aria-label={`${unseenConflicts} sync conflict${unseenConflicts === 1 ? '' : 's'} — open log`}
                    >
                        <HeaderIcon icon={AlertTriangle} />
                        <span>{unseenConflicts} conflict{unseenConflicts === 1 ? '' : 's'}</span>
                    </button>
                )}
                {stuckCount > 0 && (
                    <button
                        type="button"
                        className="pos-react-topbar__chip pos-react-topbar__chip--stuck"
                        onClick={openSyncLog}
                        title={`${stuckCount} event${stuckCount === 1 ? '' : 's'} failed to sync 3+ times`}
                    >
                        <HeaderIcon icon={CloudOff} />
                        <span>{stuckCount} stuck</span>
                    </button>
                )}
                {(terminal?.assigned || terminalState.availableCount > 0) && (
                    <button
                        type="button"
                        className={`pos-react-topbar__chip pos-react-topbar__chip--terminal pos-react-topbar__chip--terminal--${terminalTone}`}
                        title={`${terminalLabel} — ${terminalStatusLabel}. Click to pick a reader.`}
                        aria-label={`${terminalLabel}, ${terminalStatusLabel}. Click to pick a reader.`}
                        onClick={() => openTerminalModal?.()}
                    >
                        <span className="pos-react-topbar__terminal-icon" aria-hidden="true">
                            <CreditCard size={15} strokeWidth={2.3} />
                            <span className="pos-react-topbar__terminal-dot" aria-hidden="true" />
                        </span>
                        <span className="pos-react-topbar__terminal-label">{terminalLabel}</span>
                        {terminalState.actionStatus === 'in_progress' && (
                            <span className="pos-react-topbar__terminal-spinner" aria-hidden="true" />
                        )}
                    </button>
                )}
                {/* Printer status chip intentionally NOT rendered in the header:
                    the WebView can't see the LAN/receipt printer (the native
                    till app owns that connection), so a "Network printer · N
                    failed" pill here is misleading. Printer status, test and
                    the print queue live in the ⋯ overflow menu + Device hub. */}
                <button
                    type="button"
                    className={`pos-react-topbar__chip pos-react-topbar__hub-btn ${payAtCounter > 0 ? 'pos-react-topbar__hub-btn--pay-at-counter' : ''}`}
                    onClick={openOrderHub}
                    aria-label={payAtCounter > 0 ? `Open Order Hub — ${payAtCounter} customer order${payAtCounter === 1 ? '' : 's'} awaiting payment` : 'Open Order Hub'}
                >
                    <HeaderIcon icon={ReceiptText} />
                    <span>Orders</span>
                    {payAtCounter > 0 && (
                        <span className="pos-react-topbar__hub-badge pos-react-topbar__hub-badge--pay-at-counter">
                            {payAtCounter} pay
                        </span>
                    )}
                    {payAtCounter === 0 && heldCount > 0 && (
                        <span className="pos-react-topbar__hub-badge">{heldCount}</span>
                    )}
                </button>
                <button
                    type="button"
                    className={`pos-react-topbar__action pos-react-topbar__chime ${imageMode === 'off' ? 'pos-react-topbar__chime--muted' : ''}`}
                    aria-label={imageMode === 'off' ? 'Show product images' : 'Hide product images'}
                    onClick={() => toggleImageMode?.()}
                    title={imageMode === 'off' ? 'Images hidden — click to show' : 'Images shown — click to hide'}
                >
                    {imageMode === 'off' ? <ImageOff aria-hidden="true" size={16} strokeWidth={2.3} /> : <Image aria-hidden="true" size={16} strokeWidth={2.3} />}
                </button>
                <button
                    type="button"
                    className={`pos-react-topbar__action pos-react-topbar__chime ${muted ? 'pos-react-topbar__chime--muted' : ''}`}
                    aria-label={muted ? 'Unmute new-order chime' : 'Mute new-order chime'}
                    onClick={toggleMute}
                    title={muted ? 'Chime muted — click to enable' : 'Chime on — click to mute'}
                >
                    {muted ? <BellOff aria-hidden="true" size={16} strokeWidth={2.3} /> : <Bell aria-hidden="true" size={16} strokeWidth={2.3} />}
                </button>
                <button
                    type="button"
                    className="pos-react-topbar__action pos-react-topbar__theme"
                    aria-label={`Switch to ${theme === 'light' ? 'dark' : 'light'} theme`}
                    onClick={() => setTheme(theme === 'light' ? 'dark' : 'light')}
                >
                    {theme === 'light' ? <Moon aria-hidden="true" size={16} strokeWidth={2.3} /> : <Sun aria-hidden="true" size={16} strokeWidth={2.3} />}
                </button>
                <div className="pos-react-topbar__more">
                    <button
                        type="button"
                        className="pos-react-topbar__action pos-react-topbar__more-toggle"
                        aria-label="More actions"
                        aria-expanded={moreOpen}
                        onClick={() => setMoreOpen((v) => !v)}
                    >
                        <MoreHorizontal aria-hidden="true" size={16} strokeWidth={2.3} />
                    </button>
                    {moreOpen && (
                        <>
                            <div className="pos-react-topbar__more-backdrop" onClick={() => setMoreOpen(false)} />
                            <div className="pos-react-topbar__more-menu" role="menu">
                                {/* Quick — the most-used drawer kick, no header. */}
                                <button
                                    type="button"
                                    role="menuitem"
                                    onClick={() => { openCashDrawer(); setMoreOpen(false); }}
                                >
                                    <MenuIcon icon={Banknote} />
                                    <span>Open cash drawer</span>
                                </button>

                                {/* Operations — attention surfaces. Order matches
                                    importance: queue health first, then stock
                                    gaps, then peripherals. */}
                                <div className="pos-react-topbar__more-section" role="presentation">Operations</div>
                                <button
                                    type="button"
                                    role="menuitem"
                                    onClick={() => { openPrintJobs?.(); setMoreOpen(false); }}
                                >
                                    <MenuIcon icon={Printer} />
                                    <span>Print queue</span>
                                    {printFailedCount > 0 && (
                                        <span className="pos-react-topbar__more-badge pos-react-topbar__more-badge--danger">
                                            {printFailedCount}
                                        </span>
                                    )}
                                </button>
                                <button
                                    type="button"
                                    role="menuitem"
                                    onClick={() => { openStockAlerts?.(); setMoreOpen(false); }}
                                >
                                    <MenuIcon icon={PackageX} />
                                    <span>Stock alerts</span>
                                    {stockOutCount > 0 && (
                                        <span className="pos-react-topbar__more-badge pos-react-topbar__more-badge--danger">
                                            {stockOutCount}
                                        </span>
                                    )}
                                </button>
                                <button
                                    type="button"
                                    role="menuitem"
                                    onClick={() => { openDeviceHub?.(); setMoreOpen(false); }}
                                >
                                    <MenuIcon icon={PlugZap} />
                                    <span>Device hub</span>
                                </button>

                                {/* History — look-back surfaces */}
                                <div className="pos-react-topbar__more-section" role="presentation">History</div>
                                <button
                                    type="button"
                                    role="menuitem"
                                    onClick={() => { openRecentTransactions?.(); setMoreOpen(false); }}
                                >
                                    <MenuIcon icon={ScrollText} />
                                    <span>Recent transactions</span>
                                </button>
                                <button
                                    type="button"
                                    role="menuitem"
                                    onClick={() => { openShiftActivity?.(); setMoreOpen(false); }}
                                >
                                    <MenuIcon icon={ClipboardList} />
                                    <span>Shift activity</span>
                                </button>
                                <button
                                    type="button"
                                    role="menuitem"
                                    onClick={() => { openCashDrawerLedger?.(); setMoreOpen(false); }}
                                >
                                    <MenuIcon icon={BadgePoundSterling} />
                                    <span>Cash drawer ledger</span>
                                </button>

                                {/* Shift — close-of-day flow */}
                                <div className="pos-react-topbar__more-section" role="presentation">Shift</div>
                                {/* The only way into a shift on a till that is
                                    not gated on load: the gate's keypad checks
                                    the cashier's till PIN and opens it. Hidden
                                    on a paired tablet signed in as an owner or
                                    manager, whose PIN is also the approval PIN. */}
                                {!shiftSessionId && !shiftPinIsManagerPin && (
                                    <button
                                        type="button"
                                        role="menuitem"
                                        onClick={() => { setMoreOpen(false); requestShiftGate?.(); }}
                                    >
                                        <MenuIcon icon={Clock3} />
                                        <span>Open shift</span>
                                    </button>
                                )}
                                <button
                                    type="button"
                                    role="menuitem"
                                    onClick={endDay}
                                >
                                    <MenuIcon icon={BarChart3} />
                                    <span>End of day</span>
                                </button>
                            </div>
                        </>
                    )}
                </div>
            </div>
        </header>
    );
}
