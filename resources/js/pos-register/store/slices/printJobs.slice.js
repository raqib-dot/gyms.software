// @ts-check
import { getJson, postJson } from '../../services/api.js';
import { drainServerPrintJobs, reportNativePrintEvent } from '../../services/serverPrintJobs.js';
import { nudgePrintNow } from '../../util/nativeBridge.js';
import { resolveReceiptBranding } from './checkout.slice.js';

/** What services/serverPrintJobs.js needs from the store. */
function serverPrintContext(get) {
    return {
        registerId: get().bootstrap?.config?.registerId,
        post: postJson,
        branding: resolveReceiptBranding(get()),
        onCounts: (counts) => get().printJobs.applySummary(counts),
        onRefused: (message) => get().ui?.toast?.('error', message, 8000),
    };
}

/**
 * printJobs slice — exposes the recent pos_print_jobs queue health to
 * the cashier. Shows what's pending, what failed, with a "Retry" action
 * that requeues a failed job. Polled at 12s while the panel is open;
 * gracefully no-ops when pos_print_jobs hasn't been migrated.
 *
 * On the native till this slice is also what gets those jobs printed: the
 * app prints but does not fetch, so drainServerJobs() claims the jobs for
 * this till's printer and hands them over (services/serverPrintJobs.js).
 *
 * State:
 *   open            — modal visible
 *   counts          — { pending, queued, printing, printed, failed, cancelled }
 *   jobs            — filtered job rows (most-recent first)
 *   statusFilter    — '' (all) | 'pending' | 'failed' | 'queued' | ...
 *   loading         — first fetch flag
 *   refreshing      — background poll flag
 *   error           — last error string
 */
export function createPrintJobsSlice(set, get, _store) {
    return {
        open: false,
        counts: { pending: 0, queued: 0, printing: 0, printed: 0, failed: 0, cancelled: 0 },
        // summary is the lightweight roll-up updated by the 45s heartbeat;
        // it keeps the TopBar badge accurate without opening the modal.
        summary: { failed: 0, pending: 0 },
        jobs: [],
        statusFilter: '',
        loading: false,
        refreshing: false,
        retryingJobId: null,
        error: null,
        lastPolledAt: 0,

        applySummary(part) {
            if (!part || typeof part !== 'object') return;
            set((s) => {
                s.printJobs.summary = {
                    failed: Number(part.failed || 0),
                    pending: Number(part.pending || 0),
                };
                // Keep counts in sync so an open modal also benefits.
                s.printJobs.counts.failed = Number(part.failed || 0);
                s.printJobs.counts.pending = Number(part.pending || 0);
            });
        },

        openModal() {
            set((s) => {
                s.printJobs.open = true;
                s.ui.openModals = Array.from(new Set([...s.ui.openModals, 'print-jobs']));
            });
            get().printJobs.refresh();
        },

        closeModal() {
            set((s) => {
                s.printJobs.open = false;
                s.ui.openModals = s.ui.openModals.filter((m) => m !== 'print-jobs');
            });
        },

        setStatusFilter(value) {
            const next = String(value || '');
            set((s) => { s.printJobs.statusFilter = next; });
            get().printJobs.refresh();
        },

        async refresh() {
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId) return;
            const hadData = (get().printJobs.jobs || []).length > 0;
            set((s) => {
                if (hadData) s.printJobs.refreshing = true;
                else s.printJobs.loading = true;
                s.printJobs.error = null;
            });
            try {
                const q = get().printJobs.statusFilter;
                const url = `/pos/register/${registerId}/print-jobs${q ? `?status=${encodeURIComponent(q)}` : ''}`;
                const res = await getJson(url);
                set((s) => {
                    s.printJobs.counts = res?.counts || s.printJobs.counts;
                    s.printJobs.jobs = Array.isArray(res?.jobs) ? res.jobs : [];
                    s.printJobs.loading = false;
                    s.printJobs.refreshing = false;
                    s.printJobs.lastPolledAt = Date.now();
                });
            } catch (err) {
                set((s) => {
                    s.printJobs.loading = false;
                    s.printJobs.refreshing = false;
                    s.printJobs.error = err?.message || 'Could not load print queue.';
                });
            }
        },

        async retry(jobId) {
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId || !jobId) return;
            set((s) => { s.printJobs.retryingJobId = jobId; });
            try {
                await postJson(`/pos/register/${registerId}/print-jobs/${jobId}/retry`, {});
                nudgePrintNow();
                get().ui?.toast?.('success', 'Job requeued.', 2200);
                await get().printJobs.refresh();
            } catch (err) {
                get().ui?.toast?.('error', err?.message || 'Could not requeue job.');
            } finally {
                set((s) => { s.printJobs.retryingJobId = null; });
            }
        },

        /**
         * Print what the server has queued for this till's printer. Does
         * nothing on a till that cannot print for itself, so it is safe to
         * call from the heartbeat and after every action that queues a job.
         */
        async drainServerJobs() {
            const claimed = await drainServerPrintJobs(serverPrintContext(get));
            if (claimed > 0 && get().printJobs.open) get().printJobs.refresh();
        },

        /** The app's word on a print job: passed on when the server queued it. */
        async handleNativePrintEvent(detail) {
            const told = await reportNativePrintEvent(detail, serverPrintContext(get));
            if (told && get().printJobs.open) get().printJobs.refresh();
        },
    };
}
