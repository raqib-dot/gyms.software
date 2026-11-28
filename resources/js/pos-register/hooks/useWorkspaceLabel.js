// @ts-check
import { useStore } from './useStore.js';

/**
 * Gym wording for the label keys the register still asks for.
 *
 * The snapshot may carry its own `workspace.labels` map; when it
 * doesn't — or when it has nothing for a key — these are what the
 * cashier reads, so no copy in the till depends on a server round trip
 * to come out right. They also win over a call-site fallback, which is
 * the point of the seam: a component that still passes an old
 * hospitality string can never put it on screen.
 *
 * Keys that went out with the features they named are deliberately
 * absent — nothing in the gym till should resolve them.
 *
 * @type {Record<string, string>}
 */
export const GYM_LABEL_DEFAULTS = {
    // Cart panel header noun — matches the Orders button in the topbar.
    pos_cart_header: 'Order',
    // Order Hub tabs.
    pos_tab_held: 'Open bills',
    pos_tab_held_sublabel: 'Parked and unpaid',
    pos_tab_unsettled: 'Payment due',
    pos_tab_completed: 'Completed',
    pos_tab_voided: 'Voided',
};

/**
 * useWorkspaceLabel — look up a cashier-facing label by key.
 *
 * Resolution order: the snapshot's `workspace.labels` map, then the gym
 * default above, then the caller's fallback, then the key itself. The
 * labels map is populated from `workspace.labels` on the bootstrap
 * snapshot, so a gym can reword the till without editing JSX.
 *
 * Typical call:
 *   const label = useWorkspaceLabel('pos_tab_held', 'Open bills');
 *
 * @param {string} key
 * @param {string} [fallback]
 * @returns {string}
 */
export function useWorkspaceLabel(key, fallback = '') {
    return useStore((s) => {
        const labels = s.catalog?.workspaceLabels || {};
        const value = labels[key];
        if (typeof value === 'string' && value !== '') return value;
        return GYM_LABEL_DEFAULTS[key] || fallback || key;
    });
}

/**
 * Stable empty map for the selector below. A bare `|| {}` fallback would
 * hand zustand a brand-new object on every render, which it reads as a
 * change - so the component re-renders, builds another new object, and
 * loops until React gives up with error #185. The snapshot does not
 * currently ship workspace.labels at all, so this is the common path,
 * not the edge case.
 */
const EMPTY_LABELS = Object.freeze({});

/**
 * Convenience for components that need many labels — returns the
 * snapshot map as-is. Use sparingly; the per-key hook above is
 * preferred, both because re-renders stay scoped tight and because it
 * is the only path that applies GYM_LABEL_DEFAULTS. Read those
 * yourself if you index this map directly.
 *
 * Returns the stored object by reference on purpose — building a merged
 * map here would hand React a new object every render.
 *
 * @returns {Record<string, string>}
 */
export function useWorkspaceLabels() {
    return useStore((s) => s.catalog?.workspaceLabels || EMPTY_LABELS);
}

/**
 * Workspace type — for a component that needs to branch on the kind of
 * business rather than just swap a string. The gym till is the only
 * workspace this register ships for, so it reads 'gym' unless the
 * snapshot says otherwise.
 *
 * @returns {string}
 */
export function useWorkspaceType() {
    return useStore((s) => s.catalog?.workspaceType || 'gym');
}
