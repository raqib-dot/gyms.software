// @ts-check
import { getJson, postJson } from '../../services/api.js';

function selectedStorageKey(registerId) {
    const id = Number(registerId || 0);
    return id > 0 ? `pos.terminal.selected.${id}` : '';
}

function readStoredSelection(registerId) {
    const key = selectedStorageKey(registerId);
    if (!key || typeof window === 'undefined' || !window.localStorage) return 0;
    try {
        return Number(window.localStorage.getItem(key) || 0) || 0;
    } catch (_e) {
        return 0;
    }
}

function writeStoredSelection(registerId, readerId) {
    const key = selectedStorageKey(registerId);
    if (!key || typeof window === 'undefined' || !window.localStorage) return;
    try {
        if (Number(readerId) > 0) {
            window.localStorage.setItem(key, String(Number(readerId)));
        } else {
            window.localStorage.removeItem(key);
        }
    } catch (_e) {
        /* best-effort: a dead localStorage just means the pick won't persist */
    }
}

export function createTerminalSlice(set, get, _store) {
    return {
        assigned: false,
        online: false,
        label: '',
        status: 'unknown',          // unknown | online | offline | busy | error
        readerId: '',
        locationId: '',
        deviceType: '',
        actionType: null,           // null | charge | refund | reset_pin
        actionStatus: null,         // idle | in_progress | failed
        actionFailureCode: null,
        actionFailureMessage: null,
        pollingIntentId: null,
        lastPollPayload: null,
        cancelInFlight: false,
        healthLoading: false,
        lastPolledAt: 0,
        version: '',                // server reader-config token, echoed back on the heartbeat
        modalOpen: false,           // drives TerminalStatusModal visibility

        // Shared-reader picker: the terminals this register may send to, which
        // one the cashier picked, and the live busy/online state of each.
        availableTerminals: [],     // [{id,label,status,online,device_type,location_id,is_home,is_shared,busy}]
        selectedReaderId: 0,        // DB id of the reader the cashier picked
        availableLoading: false,
        takeOverInFlight: false,

        openModal() {
            set((s) => {
                s.terminal.modalOpen = true;
                s.ui.openModals = Array.from(new Set([...(s.ui.openModals || []), 'terminal']));
            });
            // Refresh in the background so the modal shows fresh data.
            try { get().terminal.refreshStatus?.(); } catch (_e) { /* noop */ }
            try { get().terminal.refreshAvailable?.(); } catch (_e) { /* noop */ }
        },
        closeModal() {
            set((s) => {
                s.terminal.modalOpen = false;
                s.ui.openModals = (s.ui.openModals || []).filter((m) => m !== 'terminal');
            });
        },

        applyFromBootstrap(stripe) {
            const t = stripe?.terminal || {};
            const registerId = get().bootstrap?.config?.registerId;
            const stored = readStoredSelection(registerId);
            const fallback = Number(t.readerDbId || 0) || 0;
            set((s) => {
                s.terminal.assigned = !!t.assigned;
                s.terminal.label = String(t.label || '');
                s.terminal.readerId = String(t.readerId || '');
                s.terminal.locationId = String(t.locationId || '');
                s.terminal.status = t.assigned ? 'unknown' : 'unassigned';
                // Persisted pick (this tablet) wins over the server default; the
                // list refresh reconciles it if that reader is no longer shared.
                s.terminal.selectedReaderId = stored || fallback;
            });
        },

        applyStatusPayload(payload) {
            if (!payload || typeof payload !== 'object') return;
            set((s) => {
                // Track the assignment + reader identity, not just online/status,
                // so a reader assigned/unassigned/swapped since page load is
                // reflected live (the old code only updated online/status, so a
                // reassigned-away reader stayed "assigned" and went stale).
                if (typeof payload.assigned === 'boolean') s.terminal.assigned = payload.assigned;
                if (payload.reader_id !== undefined) s.terminal.readerId = String(payload.reader_id || '');
                if (payload.location_id !== undefined) s.terminal.locationId = String(payload.location_id || '');
                s.terminal.online = !!payload.online;
                s.terminal.status = String(payload.status || (payload.online ? 'online' : 'offline'));
                s.terminal.deviceType = String(payload.device_type || s.terminal.deviceType);
                s.terminal.label = String(payload.label || s.terminal.label);
                s.terminal.actionType = payload.action_type ?? null;
                s.terminal.actionStatus = payload.action_status ?? null;
                s.terminal.actionFailureCode = payload.action_failure_code ?? null;
                s.terminal.actionFailureMessage = payload.action_failure_message ?? null;
                s.terminal.lastPollPayload = payload;
                s.terminal.lastPolledAt = Date.now();
            });
        },

        // DB-only reader binding delivered by the session heartbeat (no Stripe).
        // Swaps in the currently-assigned reader's identity/online state, and
        // fully clears it when the reader was unassigned/reassigned away — this
        // is what lets a register pick up an assignment change without a reload.
        applyBinding(binding) {
            if (!binding || typeof binding !== 'object') return;
            set((s) => {
                const assigned = !!binding.assigned;
                s.terminal.assigned = assigned;
                s.terminal.online = !!binding.online;
                s.terminal.status = String(binding.status || (assigned ? (binding.online ? 'online' : 'offline') : 'unassigned'));
                s.terminal.label = String(binding.label || '');
                s.terminal.readerId = String(binding.reader_id || '');
                s.terminal.locationId = String(binding.location_id || '');
                s.terminal.deviceType = String(binding.device_type || '');
                if (!assigned) {
                    s.terminal.actionType = null;
                    s.terminal.actionStatus = null;
                    s.terminal.actionFailureCode = null;
                    s.terminal.actionFailureMessage = null;
                }
            });
            // The bound (default) reader changed — refresh the shared-reader
            // picker so the available list + selection reconcile too.
            try { get().terminal.refreshAvailable?.(); } catch (_e) { /* noop */ }
        },

        // Consume the `terminal` block piggybacked on the session heartbeat:
        // store the version, and only re-apply the binding when it actually
        // changed (server omits it otherwise to keep the reply tiny).
        applyHeartbeat(terminal) {
            if (!terminal || typeof terminal !== 'object') return;
            set((s) => { s.terminal.version = String(terminal.version ?? s.terminal.version ?? ''); });
            if (terminal.changed && terminal.binding) {
                get().terminal.applyBinding(terminal.binding);
            }
        },

        async refreshStatus() {
            // Keep the available list (picker + chip tone) live on the same tick.
            try { get().terminal.refreshAvailable?.(); } catch (_e) { /* noop */ }

            const config = get().bootstrap?.config?.stripe?.terminal;
            const url = config?.registerStatusUrl || config?.statusUrl;
            // Gate on the LIVE assignment (heartbeat-updated), not the page-load
            // bootstrap flag — otherwise a register that booted with no reader
            // never refreshes even after one is assigned/shared to it.
            if (!url || !get().terminal.assigned) return null;
            set((s) => { s.terminal.healthLoading = true; });
            try {
                const res = await getJson(url);
                get().terminal.applyStatusPayload(res?.terminal || res || {});
                return res;
            } catch (err) {
                set((s) => {
                    s.terminal.status = 'error';
                    s.terminal.actionFailureMessage = err?.message || 'Terminal status unreachable';
                });
                return null;
            } finally {
                set((s) => { s.terminal.healthLoading = false; });
            }
        },

        async refreshAvailable() {
            const config = get().bootstrap?.config?.stripe?.terminal;
            const url = config?.availableUrl;
            if (!url) return null;
            set((s) => { s.terminal.availableLoading = true; });
            try {
                const res = await getJson(url);
                const list = Array.isArray(res?.terminals) ? res.terminals : [];
                set((s) => {
                    s.terminal.availableTerminals = list;
                    // Reconcile the pick: keep it if still available, else fall
                    // back to the home reader, else the first available one.
                    const ids = list.map((t) => Number(t.id));
                    const sel = Number(s.terminal.selectedReaderId || 0);
                    if (!ids.includes(sel)) {
                        const home = list.find((t) => t.is_home);
                        s.terminal.selectedReaderId = Number((home || list[0])?.id || 0);
                    }
                });
                return res;
            } catch (_err) {
                return null;
            } finally {
                set((s) => { s.terminal.availableLoading = false; });
            }
        },

        // Pick which available reader the next card sale routes to. We DON'T
        // overwrite the bound-reader display fields here (the heartbeat binding
        // owns those) — the picker + checkout read selectedReaderId straight
        // from availableTerminals, so the two never fight.
        selectTerminal(readerId) {
            const id = Number(readerId || 0);
            const registerId = get().bootstrap?.config?.registerId;
            writeStoredSelection(registerId, id);
            set((s) => { s.terminal.selectedReaderId = id; });
        },

        async takeOver(readerId) {
            const config = get().bootstrap?.config?.stripe?.terminal;
            const url = config?.takeOverUrl;
            const registerId = get().bootstrap?.config?.registerId;
            const id = Number(readerId || get().terminal.selectedReaderId || 0);
            if (!url || id <= 0) return false;
            set((s) => { s.terminal.takeOverInFlight = true; });
            try {
                await postJson(url, { pos_register_id: registerId, stripe_terminal_reader_id: id });
                get().terminal.selectTerminal(id);
                await get().terminal.refreshAvailable();
                return true;
            } catch (err) {
                try { get().ui?.toast?.('error', err?.message || 'Could not take over the terminal.'); } catch (_e) { /* noop */ }
                return false;
            } finally {
                set((s) => { s.terminal.takeOverInFlight = false; });
            }
        },
    };
}
