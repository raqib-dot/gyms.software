// @ts-check

const MAX_CONFLICT_LOG = 20;

function describeConflict(conflict) {
    if (!conflict) return '';
    const reason = conflict.error || conflict.conflict_type || 'sync conflict';
    const eventType = conflict.event_type || 'event';
    // Surface the most useful identifiers from the payload so the cashier
    // can recognise which sale or line the conflict refers to.
    const payload = conflict.payload || {};
    const saleId = payload.hold_sale_id || payload.sale_id || payload.held_bill_id;
    const ref = payload.external_order_reference || payload.cart_id || payload.line_id;
    const tail = saleId ? ` (#${saleId})` : ref ? ` (${ref})` : '';
    return `${eventType}${tail}: ${reason}`;
}

export function createOfflineSlice(set, get, _store) {
    return {
        phase: 'bootstrap',          // bootstrap | ready | syncing | offline | conflict | paired_rejected
        online: typeof navigator !== 'undefined' ? !!navigator.onLine : true,
        offlineTestMode: false,
        syncStatus: 'idle',          // idle | pending | success | error | offline
        syncError: null,
        lastSyncAt: 0,
        pendingOutboxCount: 0,
        runtimePhase: null,
        overlayActive: false,
        syncClient: null,            // populated on bootstrap
        pairing: null,               // { status, paired_device_id, paired_device_label, paired_at, pairing_locked }
        pairingRejection: null,      // { paired_device_label, paired_at } when 423 from bootstrap
        conflicts: [],               // ring buffer of recent server-side conflicts (newest first)
        unseenConflictCount: 0,      // bumped per conflict, reset when user opens the log
        stuckEvents: [],             // outbox rows with attempts >= 3 (refreshed on heartbeat)

        attachSyncClient(client) {
            set((state) => {
                state.offline.syncClient = client;
                state.offline.phase = 'ready';
            });
        },

        setOnline(online) {
            // Test-mode pins us offline regardless of what the browser
            // reports — without this guard, navigator's online event
            // would silently undo the cashier's "Test offline" toggle.
            if (get().offline.offlineTestMode) return;
            set((state) => {
                state.offline.online = !!online;
                if (!online) {
                    state.offline.phase = 'offline';
                } else if (state.offline.phase === 'offline') {
                    state.offline.phase = 'ready';
                }
            });
        },

        applyRuntimeState(payload) {
            set((state) => {
                state.offline.runtimePhase = payload?.phase ?? state.offline.runtimePhase;
                if (typeof payload?.pending === 'number') {
                    state.offline.pendingOutboxCount = Math.max(0, payload.pending);
                }
            });
        },

        applySyncState(payload) {
            set((state) => {
                state.offline.syncStatus = payload?.status ?? state.offline.syncStatus;
                state.offline.syncError = payload?.error ?? null;
                if (payload?.completedAt) {
                    state.offline.lastSyncAt = payload.completedAt;
                }
            });
        },

        /**
         * Toggle the simulated-offline test mode. Previously this just
         * flipped a boolean nothing read — the cashier saw no change in
         * the topbar chip, sync kept flushing, and the toggle felt
         * cosmetic.
         *
         * Now actually drives the offline state machine:
         *  • Flip `online` so the topbar chip switches to "Offline".
         *  • Park the phase at 'offline' so the sync client suspends.
         *  • On exit, restore `online` from navigator.onLine and pull
         *    the phase back to 'ready' so the queued outbox flushes.
         *  • Toast either way so the cashier knows the mode flipped.
         */
        setOfflineTestMode(active) {
            const wasActive = !!get().offline.offlineTestMode;
            const next = !!active;
            if (wasActive === next) return;
            const realOnline = typeof navigator !== 'undefined' ? !!navigator.onLine : true;
            set((state) => {
                state.offline.offlineTestMode = next;
                if (next) {
                    state.offline.online = false;
                    state.offline.phase = 'offline';
                } else {
                    state.offline.online = realOnline;
                    state.offline.phase = realOnline ? 'ready' : 'offline';
                }
            });
            try {
                const toast = get().ui?.toast;
                if (typeof toast === 'function') {
                    if (next) {
                        toast('info', 'Offline test mode — events will queue locally and flush on exit.', 4500);
                    } else {
                        toast('success', realOnline
                            ? 'Back online — flushing any queued events.'
                            : 'Offline test mode off — still offline because the network is down.',
                            3500);
                    }
                }
            } catch (_e) { /* noop */ }
            // Best-effort nudge the sync client to flush when we re-enter
            // online. Failure is harmless — the heartbeat will retry.
            if (!next && realOnline) {
                try { get().offline.syncClient?.flush?.(); } catch (_e) { /* noop */ }
            }
        },

        setPhase(phase) {
            set((state) => {
                state.offline.phase = phase;
            });
        },

        setPairing(pairing) {
            set((state) => {
                state.offline.pairing = pairing || null;
                state.offline.pairingRejection = null;
            });
        },

        setPairingRejection(info) {
            set((state) => {
                state.offline.pairingRejection = info || null;
                state.offline.phase = 'paired_rejected';
            });
        },

        recordConflicts(conflictList) {
            if (!Array.isArray(conflictList) || conflictList.length === 0) return;
            set((state) => {
                const stamped = conflictList.map((c) => ({
                    event_id: c.event_id,
                    event_type: c.event_type ?? null,
                    error: c.error ?? c.conflict_type ?? null,
                    conflict_type: c.conflict_type ?? null,
                    payload: c.payload ?? null,
                    summary: describeConflict(c),
                    at: Date.now(),
                }));
                state.offline.conflicts = [...stamped, ...state.offline.conflicts].slice(0, MAX_CONFLICT_LOG);
                state.offline.unseenConflictCount = Math.min(99, state.offline.unseenConflictCount + stamped.length);
            });
        },

        acknowledgeConflicts() {
            set((state) => {
                state.offline.unseenConflictCount = 0;
            });
        },

        clearConflicts() {
            set((state) => {
                state.offline.conflicts = [];
                state.offline.unseenConflictCount = 0;
            });
        },

        refreshStuckEvents() {
            set((state) => {
                const sync = state.offline.syncClient;
                state.offline.stuckEvents = sync?.stuckRows ? sync.stuckRows(3) : [];
            });
        },

        /**
         * "Send again" in the sync log: flush now, parked events included.
         * The list is rebuilt from the outbox afterwards, so whatever went
         * through drops off it and whatever did not shows its latest error.
         */
        async retryStuckEvents() {
            const sync = get().offline.syncClient;
            if (!sync?.flush) return;
            try {
                await sync.flush({ retryParked: true });
            } catch (_e) { /* told below */ }
            get().offline.refreshStuckEvents();
            set((state) => {
                state.offline.pendingOutboxCount = sync.pendingCount?.() ?? state.offline.pendingOutboxCount;
            });
            const left = get().offline.stuckEvents.length;
            if (left > 0) {
                try {
                    get().ui?.toast?.(
                        'warning',
                        `${left} event${left === 1 ? '' : 's'} still could not be sent. The till will keep trying.`,
                        5000,
                    );
                } catch (_e) { /* noop */ }
            }
        },

        async discardStuckEvent(eventId) {
            const sync = get().offline.syncClient;
            if (!sync?.discardEvent) return;
            await sync.discardEvent(eventId);
            set((state) => {
                state.offline.stuckEvents = state.offline.stuckEvents.filter((e) => e.event_id !== eventId);
                state.offline.pendingOutboxCount = sync.pendingCount?.() ?? state.offline.pendingOutboxCount;
            });
        },
    };
}
