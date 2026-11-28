// @ts-check
import { getJson } from './api.js';

/**
 * refreshOperationsSummary — pulls the rolled-up counts for the two
 * "attention" surfaces (print failures, stock outs) in a single round
 * trip and dispatches them into each slice's applySummary.
 *
 * Designed to ride the existing 45-second heartbeat in RegisterApp so
 * the TopBar badges stay accurate without the cashier opening any of
 * the operations modals.
 *
 * Side effect: on each successful refresh, compares the new counts to
 * the previously-observed ones and fires a desktop Notification API
 * alert when an "attention" count grows AND the tab is hidden. Reuses
 * the Order Hub permission pattern (lazy request, silent on denied).
 *
 * Best-effort: a failure logs nothing and leaves the prior counts in
 * place. Badge accuracy is non-critical for register operation.
 *
 * @param {() => any} getState  zustand-style getter, e.g. `useStore.getState`
 */

// Module-scoped previous values so we can compute deltas across calls.
// Lives outside the store on purpose: nothing else should reach in and
// mutate these, and we don't want the deltas to survive a hot-reload.
const previous = {
    print_failed: 0,
    stock_out: 0,
    initialised: false,
};

export async function refreshOperationsSummary(getState) {
    try {
        const state = getState?.();
        const registerId = state?.bootstrap?.config?.registerId;
        if (!registerId) return;
        const res = await getJson(`/pos/register/${registerId}/operations/summary`);
        const summary = res?.summary || {};

        state?.printJobs?.applySummary?.(summary.print_jobs);
        state?.stockAlerts?.applySummary?.(summary.stock_alerts);
        state?.deviceHub?.applySummary?.(summary.printer);

        // Something is waiting to print. A till that prints for itself takes
        // whatever is for its printer; a browser till leaves it alone.
        if (Number(summary?.print_jobs?.pending || 0) > 0) {
            state?.printJobs?.drainServerJobs?.();
        }

        // Detect "I just got taken over" — the server's active session opener
        // no longer matches the cashier this kiosk thinks it's running as.
        // Re-gate via shift.applySessionTakenOver so the displaced cashier
        // can't keep ringing sales. Latency is bounded by the 45s heartbeat.
        const activeSession = summary?.shift?.active_session || null;
        const localUserId = Number(state?.shift?.openedByUserId || 0) || null;
        const serverUserId = Number(activeSession?.opened_by_user_id || 0) || null;
        if (localUserId && serverUserId && localUserId !== serverUserId) {
            try {
                state?.shift?.applySessionTakenOver?.(activeSession);
            } catch (_e) { /* slice not ready yet — next tick will catch it */ }
        }

        notifyDeltas(getState, summary);
    } catch (_e) {
        // intentionally silent — TopBar badges are advisory.
    }
}

/**
 * Fire desktop notifications when an attention count crosses into "more
 * than before". Skips entirely until we have a baseline so the first
 * refresh after page load doesn't blow up notifications with "0 → 3"
 * for state that was already there before the cashier loaded the tab.
 */
function notifyDeltas(getState, summary) {
    const printFailed = Number(summary?.print_jobs?.failed || 0);
    const stockOut = Number(summary?.stock_alerts?.out || 0);

    if (!previous.initialised) {
        previous.print_failed = printFailed;
        previous.stock_out = stockOut;
        previous.initialised = true;
        return;
    }

    const printDelta = printFailed - previous.print_failed;
    const stockDelta = stockOut - previous.stock_out;

    if (printDelta > 0) {
        fireNotification({
            title: 'Print job failed',
            body: printFailed === 1
                ? 'A print job just failed — open the print queue to retry.'
                : `${printFailed} print jobs have failed — open the print queue to retry.`,
            tag: 'pos-react-print-failed',
            onClick: () => {
                try {
                    getState?.()?.printJobs?.openModal?.();
                } catch (_e) { /* ignore */ }
            },
        });
    }

    if (stockDelta > 0) {
        fireNotification({
            title: 'Out of stock',
            body: stockOut === 1
                ? 'A product on the till has run out.'
                : `${stockOut} products on the till are out of stock.`,
            tag: 'pos-react-stock-out',
            onClick: () => {
                try {
                    getState?.()?.stockAlerts?.openModal?.();
                } catch (_e) { /* ignore */ }
            },
        });
    }

    previous.print_failed = printFailed;
    previous.stock_out = stockOut;
}

/**
 * Fire a single desktop notification. Same shape as the Order Hub's
 * notifyNewOrders helper — silent on denied, lazy-requests permission
 * on first use, no-ops when the tab is visible (the badge + colour
 * change already cover that case).
 *
 * @param {{ title: string, body: string, tag: string, onClick?: () => void }} payload
 */
function fireNotification({ title, body, tag, onClick }) {
    try {
        if (typeof document === 'undefined') return;
        if (!document.hidden) return; // foreground — badge change is enough
        if (typeof Notification === 'undefined') return;
        if (Notification.permission === 'denied') return;
        const fire = () => {
            try {
                const n = new Notification(title, {
                    body,
                    tag,
                    requireInteraction: false,
                });
                n.onclick = () => {
                    try { window.focus(); } catch (_e) {}
                    if (onClick) {
                        try { onClick(); } catch (_e) {}
                    }
                    n.close();
                };
            } catch (_e) { /* ctor can throw on some browsers */ }
        };
        if (Notification.permission === 'granted') {
            fire();
        } else if (Notification.permission === 'default') {
            Notification.requestPermission().then((p) => {
                if (p === 'granted') fire();
            });
        }
    } catch (_e) { /* no-op */ }
}
