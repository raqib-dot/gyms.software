// @ts-check
import { getJson, postJson } from '../../services/api.js';
import {
    hasLocalPrint,
    hasPrinterCheck,
    nativeAdoptPrinter,
    nativeCheckPrinters,
    nativeOpenCashDrawer,
    nativePrintLocalJob,
    nativeScanForPrinters,
    nativeSetReceiptPrinter,
    nudgePrintNow,
} from '../../util/nativeBridge.js';
import { composeTestPageJob, formatDateLine } from '../../services/receiptComposer.js';

// The till app searches 254 addresses on its own network, then on each of
// the networks printers ship on, and asks each printer what it is. That is
// over in about thirty seconds; past this nothing is coming.
const PRINTER_SCAN_GIVE_UP_MS = 75000;

// Moving a printer restarts it and waits for the router to give it an
// address; the till app gives up after seventy-five seconds and says so.
const PRINTER_ADOPT_GIVE_UP_MS = 100000;

let printerScanTimer = null;
let printerAdoptTimer = null;

const ADOPT_ERRORS = {
    no_root: 'This tablet cannot reach printers on other networks. Set the printer\'s address from its own settings page instead.',
    unsupported_printer: 'That printer\'s settings page is not one this till knows. Set its address from the printer\'s own settings page.',
    not_found_after: 'The printer restarted but has not appeared on this network yet. Give it a minute, then press Find printers.',
    no_network: 'This tablet is not on a network. Connect it to the Wi-Fi the printer is on and try again.',
};

/**
 * What to call a printer the search found until somebody names it: its make
 * and model when its settings page gave them, else a plain name.
 *
 * @param {{make?: string, model?: string}} found
 */
export function suggestedPrinterName(found) {
    const make = String(found?.make ?? '').trim();
    const model = String(found?.model ?? '').trim();
    if (make && model && !model.toLowerCase().startsWith(make.toLowerCase())) return `${make} ${model}`;
    return model || make || 'Receipt printer';
}

/**
 * A row in the search results: the printer's address, a name to offer, and
 * whether it is still on a factory network and so has to be moved first.
 *
 * @param {{host?: string, address?: string, network?: string|null, make?: string, model?: string}} found
 */
export function foundPrinterEntry(found) {
    const address = String(found?.address || '').trim();
    const network = String(found?.network || '').trim() || null;
    return {
        address,
        host: String(found?.host || '').trim() || address.split(':')[0],
        name: suggestedPrinterName(found),
        network,
        foreign: network !== null,
    };
}

// A drawer opened for one of these is already on the shift's record.
const DRAWER_REASONS_ALREADY_RECORDED = ['cash_sale', 'cash_event'];

/**
 * deviceHub slice — aggregated peripheral health AND printer management.
 *
 * Printers live in the SHARED server registry (pos_printers); a printer
 * scanned on one till (or added by IP here) can be selected from any till.
 * `selectedPrinterId` / `receiptPrinter` come from /devices/status so the
 * cashier sees "Printing to X" instead of "no printer assigned".
 *
 * Opens from the topbar overflow ("🔌 Device hub").
 */
export function createDeviceHubSlice(set, get, _store) {
    return {
        open: false,
        printers: [],
        selectedPrinterId: null,
        receiptPrinter: null,
        customerDisplay: { enabled: false },
        register: { id: 0, name: '' },
        loading: false,
        refreshing: false,
        busy: false,
        error: null,
        lastPolledAt: 0,

        // A search of the till's own network for printers (native till only).
        //   state: 'idle' | 'running' | 'done'
        //   printers: what was found; one with `foreign` true is still on the
        //   network it left the factory on (`network`) and must be moved
        //   before it can be used
        //   factorySubnets: the factory networks the search looked on too
        scan: { state: 'idle', printers: [], error: null, factorySubnets: [] },

        // Moving a found printer onto this network (rooted native till only).
        //   state: 'idle' | 'running'; host: the printer being moved
        adopt: { state: 'idle', host: null, error: null },

        // Whether each saved printer answered on its print port just now,
        // by address: true, false, or missing when never checked (a web
        // till cannot check, and a Bluetooth printer is not on the network).
        reachability: {},
        reachabilityCheckedAt: 0,

        // Canonical receipt-printer status for the topbar chip — kept warm
        // by the 45s heartbeat (applySummary) + seeded from bootstrap so it
        // shows immediately. Mirrors the terminal slice's chip-facing state.
        //   online: true  = checked in within the reachable window
        //           false = had a check-in but it's gone stale
        //           null  = never checked in (no heartbeat data) → show "Ready"
        status: {
            assigned: false,
            id: null,
            name: '',
            connectionType: '',
            active: true,
            online: null,
            recentFailures: 0,
            lastSeenAt: null,
        },

        applyFromBootstrap(printer) {
            if (!printer) return;
            set((s) => {
                s.deviceHub.status.assigned = !!printer.assigned;
                s.deviceHub.status.id = printer.id ?? null;
                s.deviceHub.status.name = String(printer.name || '');
                s.deviceHub.status.connectionType = String(printer.connectionType || '');
            });
        },

        // Consumes the `printer` block on the operations-summary heartbeat.
        applySummary(part) {
            if (!part || typeof part !== 'object') return;
            set((s) => {
                s.deviceHub.status.assigned = !!part.assigned;
                s.deviceHub.status.id = part.id ?? s.deviceHub.status.id;
                s.deviceHub.status.name = String(part.name || s.deviceHub.status.name || '');
                s.deviceHub.status.connectionType = String(part.connection_type || s.deviceHub.status.connectionType || '');
                s.deviceHub.status.active = part.active !== undefined ? !!part.active : s.deviceHub.status.active;
                s.deviceHub.status.online = (part.online === true || part.online === false) ? part.online : null;
                s.deviceHub.status.recentFailures = Number(part.recent_failures || 0);
                s.deviceHub.status.lastSeenAt = part.last_seen_at || null;
            });
        },

        openModal() {
            set((s) => {
                s.deviceHub.open = true;
                s.ui.openModals = Array.from(new Set([...s.ui.openModals, 'device-hub']));
            });
            get().deviceHub.refresh().then(() => get().deviceHub.checkPrinters());
        },

        /**
         * Ask the till app whether each saved printer can be reached right
         * now. Run when the hub opens and when the cashier presses refresh,
         * not on the timer: the check opens a connection to each printer,
         * and some cheap ones feed a blank slip for that.
         */
        checkPrinters() {
            if (!hasPrinterCheck()) return;
            const addresses = (get().deviceHub.printers || [])
                .filter((p) => String(p.connection_type || 'network') === 'network')
                .map((p) => String(p.address || '').trim())
                .filter(Boolean);
            if (addresses.length === 0) return;
            nativeCheckPrinters(addresses);
        },

        /**
         * What the till app's connectivity check found.
         *
         * @param {{status?: string, printers?: Array<{address?: string, online?: boolean}>}} detail
         */
        handlePrinterStatus(detail) {
            if (!detail || detail.status !== 'done' || !Array.isArray(detail.printers)) return;
            set((s) => {
                for (const printer of detail.printers) {
                    const address = String(printer?.address || '').trim();
                    if (address) s.deviceHub.reachability[address] = printer.online === true;
                }
                s.deviceHub.reachabilityCheckedAt = Date.now();
            });
        },

        /** Take a printer off the till. Any till pointed at it is pointed at none. */
        async removePrinter(printerId) {
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId) return false;
            const id = Number(printerId) || 0;
            const printer = (get().deviceHub.printers || []).find((p) => Number(p.id) === id);
            set((s) => { s.deviceHub.busy = true; });
            try {
                await postJson(`/pos/register/${registerId}/devices/printer/${id}/delete`, {});
                get().ui?.toast?.('success', `Removed "${printer?.name || 'the printer'}".`, 3000);
                await get().deviceHub.refresh();
                return true;
            } catch (err) {
                get().ui?.toast?.('error', err?.payload?.message || err?.message || 'Could not remove that printer.');
                return false;
            } finally {
                set((s) => { s.deviceHub.busy = false; });
            }
        },

        closeModal() {
            set((s) => {
                s.deviceHub.open = false;
                s.ui.openModals = s.ui.openModals.filter((m) => m !== 'device-hub');
            });
        },

        async refresh() {
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId) return;
            const had = (get().deviceHub.printers || []).length > 0;
            set((s) => {
                if (had) s.deviceHub.refreshing = true;
                else s.deviceHub.loading = true;
                s.deviceHub.error = null;
            });
            try {
                const res = await getJson(`/pos/register/${registerId}/devices/status`);
                set((s) => {
                    s.deviceHub.printers = Array.isArray(res?.printers) ? res.printers : [];
                    s.deviceHub.selectedPrinterId = res?.register?.selected_printer_id ?? null;
                    s.deviceHub.receiptPrinter = res?.receipt_printer || null;
                    s.deviceHub.customerDisplay = res?.customer_display || { enabled: false };
                    s.deviceHub.register = res?.register || { id: 0, name: '' };
                    s.deviceHub.loading = false;
                    s.deviceHub.refreshing = false;
                    s.deviceHub.lastPolledAt = Date.now();
                });
                // The native till prints straight to the printer, so it has to
                // hear about a change of printer now, not at the next reload.
                if (res && 'print_target' in res) {
                    nativeSetReceiptPrinter(res.print_target);
                }
            } catch (err) {
                set((s) => {
                    s.deviceHub.loading = false;
                    s.deviceHub.refreshing = false;
                    s.deviceHub.error = err?.message || 'Could not load device status.';
                });
            }
        },

        /** Pick which shared printer THIS till prints receipts/drawer through. */
        async selectPrinter(printerId) {
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId) return;
            const id = Number(printerId) || 0;
            set((s) => { s.deviceHub.busy = true; });
            try {
                await postJson(`/pos/register/${registerId}/devices/printer/select`, { printer_id: id });
                get().ui?.toast?.('success', id ? 'Printer selected for this till.' : 'Printer unassigned.', 3000);
                await get().deviceHub.refresh();
            } catch (err) {
                get().ui?.toast?.('error', err?.payload?.message || err?.message || 'Could not select that printer.');
            } finally {
                set((s) => { s.deviceHub.busy = false; });
            }
        },

        /** Register a printer (e.g. by IP) into the shared registry + select it. */
        async registerPrinter(input) {
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId) return false;
            const name = String(input?.name ?? '').trim();
            if (!name) {
                get().ui?.toast?.('warning', 'Give the printer a name.');
                return false;
            }
            set((s) => { s.deviceHub.busy = true; });
            try {
                await postJson(`/pos/register/${registerId}/devices/printer`, {
                    name,
                    address: String(input?.address ?? '').trim(),
                    purpose: input?.purpose || 'receipt',
                    connection_type: input?.connection_type || 'network',
                    select: input?.select !== false,
                });
                get().ui?.toast?.('success', `Added "${name}" and selected it for this till.`, 3500);
                await get().deviceHub.refresh();
                return true;
            } catch (err) {
                get().ui?.toast?.('error', err?.payload?.message || err?.message || 'Could not add that printer.');
                return false;
            } finally {
                set((s) => { s.deviceHub.busy = false; });
            }
        },

        /**
         * Look for printers on the network the tablet is on. The printers
         * already listed are not tried again, so a second search does not
         * poke the one the gym is printing on. Results arrive through
         * handlePrinterScan().
         */
        scanForPrinters() {
            if (get().deviceHub.scan.state === 'running') return;

            const known = (get().deviceHub.printers || []).map((p) => String(p.address || '')).filter(Boolean);
            const started = nativeScanForPrinters({ skip: known });

            if (!started.ok && started.error !== 'scan_in_progress') {
                set((s) => {
                    s.deviceHub.scan = {
                        state: 'idle',
                        printers: [],
                        factorySubnets: [],
                        error: started.error === 'no_network'
                            ? ADOPT_ERRORS.no_network
                            : 'The search could not start. Try again.',
                    };
                });
                return;
            }

            set((s) => { s.deviceHub.scan = { state: 'running', printers: [], error: null, factorySubnets: [] }; });
            clearTimeout(printerScanTimer);
            printerScanTimer = setTimeout(() => {
                if (get().deviceHub.scan.state !== 'running') return;
                set((s) => {
                    s.deviceHub.scan = { state: 'idle', printers: [], factorySubnets: [], error: 'The search did not finish. Try again.' };
                });
            }, PRINTER_SCAN_GIVE_UP_MS);
        },

        /**
         * What the till app's search found.
         *
         * @param {{status?: string, printers?: Array<{host?: string, port?: number, address?: string, make?: string, model?: string}>}} detail
         */
        handlePrinterScan(detail) {
            clearTimeout(printerScanTimer);
            if (!detail || detail.status !== 'done') {
                set((s) => {
                    s.deviceHub.scan = { state: 'idle', printers: [], factorySubnets: [], error: 'The search did not finish. Try again.' };
                });
                return;
            }

            const printers = (Array.isArray(detail.printers) ? detail.printers : [])
                .filter((found) => String(found?.address || '').trim() !== '')
                .map((found) => foundPrinterEntry(found));
            const factorySubnets = (Array.isArray(detail.factory_subnets) ? detail.factory_subnets : [])
                .map((subnet) => String(subnet || '').trim())
                .filter(Boolean);
            set((s) => { s.deviceHub.scan = { state: 'done', printers, error: null, factorySubnets }; });
        },

        /**
         * Move a printer the search found on a factory network onto this
         * one. The till app does it and answers through handlePrinterAdopt();
         * the row waits as "moving" until then.
         */
        adoptFoundPrinter(host) {
            if (get().deviceHub.adopt.state === 'running') return;
            const target = String(host || '').trim();
            if (!target) return;

            // Everything already on this network is left alone by the search
            // that follows the move, so the moved printer is the only thing
            // it can find: the saved printers, and the others the search
            // just turned up.
            const known = (get().deviceHub.printers || []).map((p) => String(p.address || '')).filter(Boolean);
            const alsoFound = (get().deviceHub.scan.printers || []).filter((f) => !f.foreign).map((f) => f.address);
            const started = nativeAdoptPrinter({ host: target, skip: Array.from(new Set([...known, ...alsoFound])) });
            if (!started.ok) {
                const error = started.error === 'scan_in_progress'
                    ? 'The till is still looking for printers. Wait for it to finish.'
                    : (ADOPT_ERRORS[started.error] || 'Moving the printer could not start. Try again.');
                set((s) => { s.deviceHub.adopt = { state: 'idle', host: null, error }; });
                return;
            }

            set((s) => { s.deviceHub.adopt = { state: 'running', host: target, error: null }; });
            clearTimeout(printerAdoptTimer);
            printerAdoptTimer = setTimeout(() => {
                if (get().deviceHub.adopt.state !== 'running') return;
                set((s) => {
                    s.deviceHub.adopt = { state: 'idle', host: null, error: ADOPT_ERRORS.not_found_after };
                });
            }, PRINTER_ADOPT_GIVE_UP_MS);
        },

        /**
         * How moving a printer went. On success the printer's row in the
         * search results becomes an ordinary one at its new address, ready
         * to be named and added.
         *
         * @param {{status?: string, error?: string, host?: string, address?: string, make?: string, model?: string}} detail
         */
        handlePrinterAdopt(detail) {
            clearTimeout(printerAdoptTimer);
            const moving = get().deviceHub.adopt.host;
            if (!detail || detail.status !== 'done' || !String(detail.address || '').trim()) {
                const error = ADOPT_ERRORS[detail?.error] || 'Moving the printer did not finish. Try again.';
                set((s) => { s.deviceHub.adopt = { state: 'idle', host: null, error }; });
                return;
            }

            const arrived = foundPrinterEntry(detail);
            set((s) => {
                const rows = s.deviceHub.scan.printers.filter((found) => found.host !== moving && found.address !== arrived.address);
                rows.push(arrived);
                s.deviceHub.scan = { ...s.deviceHub.scan, state: 'done', printers: rows, error: null };
                s.deviceHub.adopt = { state: 'idle', host: null, error: null };
            });
            get().ui?.toast?.('success', `The printer is now on this network at ${arrived.address}. Reserve that address in your router so it keeps it.`, 6000);
        },

        /** Add a printer the search found, under the name the cashier gave it, and use it on this till. */
        async addFoundPrinter(address, name) {
            const added = await get().deviceHub.registerPrinter({ name, address, purpose: 'receipt', connection_type: 'network' });
            if (added) {
                set((s) => {
                    s.deviceHub.scan.printers = s.deviceHub.scan.printers.filter((found) => found.address !== address);
                    if (s.deviceHub.scan.printers.length === 0) s.deviceHub.scan.state = 'idle';
                });
            }
            return added;
        },

        closeScan() {
            clearTimeout(printerScanTimer);
            clearTimeout(printerAdoptTimer);
            set((s) => {
                s.deviceHub.scan = { state: 'idle', printers: [], error: null, factorySubnets: [] };
                s.deviceHub.adopt = { state: 'idle', host: null, error: null };
            });
        },

        /**
         * Print a test page. The native till prints it itself, on the printer
         * the cashier pressed Test beside. Anywhere else it is queued on the
         * server.
         */
        async testPrinter(printerId) {
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId) return;

            const printer = (get().deviceHub.printers || []).find((p) => Number(p.id) === Number(printerId));
            if (hasLocalPrint() && printer?.address) {
                const gymName = get().catalog?.snapshot?.receipt?.company_name
                    || get().bootstrap?.config?.receiptBranding?.company_name
                    || '';
                const tillName = get().deviceHub.register?.name || '';
                const sent = nativePrintLocalJob(composeTestPageJob({
                    printer,
                    lines: [gymName, 'Test page', tillName ? `Till: ${tillName}` : '', formatDateLine()],
                }));
                if (sent) {
                    get().ui?.toast?.('success', `Test page sent to ${printer.name}.`, 3500);
                    return;
                }
            }
            try {
                await postJson(`/pos/register/${registerId}/devices/printer/test`, { printer_id: Number(printerId) || 0 });
                nudgePrintNow();
                get().ui?.toast?.('success', 'Test page queued — it prints when the till app picks it up.', 5000);
            } catch (err) {
                get().ui?.toast?.('error', err?.payload?.message || err?.message || 'Could not queue a test print.');
            }
        },

        /**
         * How a job on the native till's own print queue went, or a drawer
         * kick. The cashier hears about the first failed try and about a job
         * the till has given up on, not about every retry in between.
         *
         * @param {{type?: string, status?: string, printer?: string, error?: string, attempt?: number, job_type?: string}} detail
         */
        handleNativePrintEvent(detail) {
            const toast = get().ui?.toast;
            if (!toast || !detail || typeof detail !== 'object') return;

            const printer = String(detail.printer || '').trim() || 'the printer';
            const unreachable = String(detail.error || '').startsWith('printer_unreachable');

            if (detail.type === 'drawer') {
                if (detail.status === 'failed') {
                    toast('error', `The cash drawer did not open. Check ${printer} is switched on.`, 6000);
                }
                return;
            }

            if (detail.status === 'printed') {
                if (detail.job_type === 'test') {
                    toast('success', `Test page printed on ${printer}.`, 3500);
                }
                return;
            }

            if (detail.status === 'retrying' && Number(detail.attempt) === 1) {
                toast(
                    'warning',
                    unreachable
                        ? `Could not reach ${printer}. Check it is switched on. The till will keep trying.`
                        : 'That did not print. The till will try again.',
                    6000,
                );
                return;
            }

            if (detail.status === 'failed') {
                toast(
                    'error',
                    `The till has stopped trying to print on ${printer}. Print it again once the printer is working.`,
                    9000,
                );
            }
        },

        openCustomerDisplay() {
            const url = get().bootstrap?.config?.customerDisplayUrl;
            if (!url) {
                get().ui?.toast?.('info', 'No customer display URL configured.');
                return;
            }
            if (typeof window !== 'undefined') {
                window.open(url, 'pos-customer-display', 'noopener,popup,width=1024,height=720');
                get().ui?.toast?.('success', 'Customer display opened.', 2200);
            }
        },

        /**
         * Fire the cash drawer. On the native till the WebView can't reach the
         * printer, so we hand off to the bridge for an INSTANT local kick (no
         * server round-trip, works offline). On the web POS (no bridge) we queue
         * the server-side kick, which a till app sharing the printer picks up.
         * A native till that refused the kick queues it too, then takes it
         * straight back with the server's word on which printer to use.
         *
         * @param {{ source?: string, silent?: boolean }} [opts]
         *   source — why the drawer opened: manual, cash_sale, or cash_event
         *            (a drop / paid-out / no-sale already saved). The server
         *            records a no-sale only when it is neither of the last two.
         *   silent — suppress the confirmation toast (auto-open on a cash sale
         *            shouldn't toast on every transaction).
         */
        async openCashDrawer(opts = {}) {
            const silent = opts.silent === true;
            const source = opts.source || 'manual';

            // Instant native kick — the till app pulses its local printer.
            const dispatched = nativeOpenCashDrawer({
                register_id: get().bootstrap?.config?.registerId ?? 0,
                session_id: get().shift?.sessionId ?? 0,
                source,
                at: new Date().toISOString(),
            });
            if (dispatched) {
                // The drawer is open. One opened by hand is a no-sale, and the
                // server is what writes that on the shift, so it is still told.
                // It queues no kick of its own for a drawer that is already open.
                const tillId = get().bootstrap?.config?.registerId;
                if (tillId && !DRAWER_REASONS_ALREADY_RECORDED.includes(source)) {
                    postJson(`/pos/register/${tillId}/devices/cash-drawer/open`, {
                        reason: source,
                        opened_on_till: true,
                    }).catch(() => {});
                }
                return;
            }

            // Web POS / older till without the bridge: queue the server kick.
            const registerId = get().bootstrap?.config?.registerId;
            if (!registerId) {
                if (!silent) get().ui?.toast?.('info', 'No register context for the drawer.');
                return;
            }
            try {
                await postJson(`/pos/register/${registerId}/devices/cash-drawer/open`, { reason: source });
                nudgePrintNow();
                if (!silent) get().ui?.toast?.('success', 'Cash drawer kick sent.', 2500);
            } catch (err) {
                if (!silent) get().ui?.toast?.('error', err?.payload?.message || err?.message || 'No receipt printer selected for the drawer.');
            }
        },
    };
}
