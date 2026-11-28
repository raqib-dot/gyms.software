// @ts-check
import { postJson } from '../../services/api.js';

/**
 * managerOverride slice — promise-bridge between a calling site (e.g.
 * a discount modal that wants to enforce a manager PIN before a large
 * percent applies) and the PIN entry modal.
 *
 * Usage:
 *   const result = await store.managerOverride.requireOverride({
 *       reason: 'Large discount over 25%',
 *       context: { discount: { type: 'percent', value: 50 } },
 *   });
 *   if (result.ok) { ...proceed... } // also has result.approver
 *   else            { ...user dismissed... }
 *
 * The modal subscribes to `open` + `reason` and calls `submitPin(pin)`
 * to attempt validation. On success it resolves the pending promise
 * and closes itself. On failure it surfaces an error message for the
 * cashier to retry.
 *
 * Self-contained — the slice owns the pending-promise resolver so
 * neither the caller nor the modal has to thread callbacks through
 * the store.
 */
export function createManagerOverrideSlice(set, get) {
    let pendingResolve = null;

    function close(result) {
        set((s) => {
            s.managerOverride.open = false;
            s.managerOverride.submitting = false;
            s.managerOverride.error = '';
            s.managerOverride.reason = '';
            s.managerOverride.context = null;
            s.managerOverride.lastApprover = result?.approver || null;
        });
        const resolve = pendingResolve;
        pendingResolve = null;
        if (resolve) resolve(result || { ok: false, cancelled: true });
    }

    return {
        open: false,
        submitting: false,
        error: '',
        reason: '',
        context: null,
        lastApprover: null,

        /**
         * Open the modal and return a promise that resolves once the
         * cashier either supplies a valid manager PIN or cancels.
         *
         * @param {{ reason?: string, context?: any }} opts
         * @returns {Promise<{ ok: boolean, approver?: any, cancelled?: boolean }>}
         */
        requireOverride(opts = {}) {
            // If a previous request is still in flight, treat it as
            // cancelled so the old caller's awaiters get resolved (and
            // we don't end up with two queued promises).
            if (pendingResolve) {
                const prev = pendingResolve;
                pendingResolve = null;
                prev({ ok: false, cancelled: true });
            }
            set((s) => {
                s.managerOverride.open = true;
                s.managerOverride.submitting = false;
                s.managerOverride.error = '';
                s.managerOverride.reason = String(opts?.reason ?? '');
                s.managerOverride.context = opts?.context ?? null;
            });
            return new Promise((resolve) => { pendingResolve = resolve; });
        },

        /** Cashier hit cancel or closed via backdrop. */
        cancel() {
            close({ ok: false, cancelled: true });
        },

        /**
         * Validate the typed PIN against the backend. Returns the same
         * promise shape (so callers can also `await submitPin()` if
         * they prefer not to go through requireOverride).
         *
         * @param {string} pin
         */
        async submitPin(pin) {
            const cleaned = String(pin || '').replace(/\D+/g, '');
            if (cleaned.length < 4 || cleaned.length > 8) {
                set((s) => {
                    s.managerOverride.error = 'PIN must be 4 to 8 digits.';
                });
                return;
            }
            const state = get();
            const registerId = state?.bootstrap?.config?.registerId;
            if (!registerId) {
                set((s) => { s.managerOverride.error = 'Register not initialised.'; });
                return;
            }
            set((s) => {
                s.managerOverride.submitting = true;
                s.managerOverride.error = '';
            });
            try {
                const res = await postJson(`/pos/register/${registerId}/manager-override`, {
                    pin: cleaned,
                    reason: state.managerOverride.reason || '',
                    context: state.managerOverride.context || {},
                    // Paired tablets all sign in as the same account, so the
                    // audit trail tells them apart by this.
                    device_id: state?.bootstrap?.config?.deviceId || null,
                });
                if (res?.ok && res?.approver) {
                    close({ ok: true, approver: res.approver });
                } else {
                    set((s) => {
                        s.managerOverride.submitting = false;
                        s.managerOverride.error = res?.message || 'Invalid PIN.';
                    });
                }
            } catch (e) {
                set((s) => {
                    s.managerOverride.submitting = false;
                    s.managerOverride.error = e?.message || 'PIN check failed.';
                });
            }
        },
    };
}
