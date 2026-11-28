import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { downloadExport, fetchMembers, postBulkAction, syncUrl } from '../services/membersApi';

const DEFAULT_FILTERS = {
    search: '',
    status: '',
    plan: '',
    access: '',
    attendance: '',
    renewal: '',
    joined: '',
    sort: 'recently_active',
    page: 1,
    per_page: 20,
};

/** Filters that live behind the "More filters" toggle. */
export const ADVANCED_FILTER_KEYS = ['access', 'attendance', 'renewal', 'joined'];

/** Every filter the "Clear all" button and the count badge care about. */
export const FILTER_KEYS = ['search', 'status', 'plan', ...ADVANCED_FILTER_KEYS];

export const countActiveFilters = (filters) => FILTER_KEYS.filter((key) => {
    const value = filters[key];

    return value !== '' && value !== null && value !== undefined;
}).length;

export const showMembersToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `mbr-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.classList.add('is-visible'), 10);
    window.setTimeout(() => toast.remove(), 5000);
};

export function useMembers(payload) {
    const [members, setMembers] = useState(() => payload.members ?? []);
    const [pagination, setPagination] = useState(() => payload.pagination ?? {
        current_page: 1, last_page: 1, per_page: 20, total: 0, from: 0, to: 0,
    });
    const [filters, setFilters] = useState(() => ({ ...DEFAULT_FILTERS, ...(payload.filters ?? {}) }));
    const [metrics, setMetrics] = useState(() => payload.metrics ?? []);
    const [selectedIds, setSelectedIds] = useState(() => new Set());
    const [isLoading, setIsLoading] = useState(false);
    const [busyAction, setBusyAction] = useState(null);
    const [error, setError] = useState(null);

    const abortRef = useRef(null);
    const searchTimerRef = useRef(null);
    const dataUrl = payload.api?.data;
    const bulkUrl = payload.api?.bulk;
    const indexUrl = payload.routes?.index ?? window.location.pathname;
    const exportUrl = payload.routes?.export;

    /**
     * `withMetrics` asks for the headline tiles too. Only a change to the
     * members themselves (bulk action, check-in) moves them, so a filter or
     * a keystroke does not pay for the counts.
     */
    const refresh = useCallback(async (nextFilters, { keepSelection = false, withMetrics = false } = {}) => {
        if (!dataUrl) {
            return;
        }

        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setError(null);
        setIsLoading(true);

        try {
            const params = withMetrics ? { ...nextFilters, with_metrics: 1 } : nextFilters;
            const result = await fetchMembers(dataUrl, params, controller.signal);
            setMembers(result.members ?? []);
            setPagination(result.pagination ?? pagination);
            if (result.filters) {
                // The server trims the search, and staff may have typed more
                // while the request was out. Taking its copy ate the space in
                // "john smith" and rolled back keystrokes, so the box keeps
                // what is typed in it.
                setFilters((current) => ({ ...result.filters, search: current.search }));
            }
            if (Array.isArray(result.metrics)) {
                setMetrics(result.metrics);
            }
            if (!keepSelection) {
                setSelectedIds(new Set());
            }
            syncUrl(indexUrl, result.filters ?? nextFilters);
        } catch (requestError) {
            if (requestError?.name !== 'AbortError') {
                setError(requestError);
            }
        } finally {
            setIsLoading(false);
        }
    // pagination is only read as a fallback, so it is deliberately not a dependency.
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [dataUrl, indexUrl]);

    const updateFilters = useCallback((patch) => {
        const next = { ...filters, ...patch, page: patch.page ?? 1 };
        setFilters(next);

        // Typing should not fire a request per keystroke. Any other change
        // goes out now and already carries the typed search, so a search
        // still waiting must not land after it with the old filters.
        window.clearTimeout(searchTimerRef.current);
        if (Object.prototype.hasOwnProperty.call(patch, 'search')) {
            searchTimerRef.current = window.setTimeout(() => void refresh(next), 300);
            return;
        }

        void refresh(next);
    }, [filters, refresh]);

    const clearFilters = useCallback(() => {
        const next = { ...DEFAULT_FILTERS, sort: filters.sort, per_page: filters.per_page };
        window.clearTimeout(searchTimerRef.current);
        setFilters(next);
        void refresh(next);
    }, [filters.sort, filters.per_page, refresh]);

    const toggleMember = useCallback((id) => {
        setSelectedIds((current) => {
            const next = new Set(current);
            if (next.has(id)) {
                next.delete(id);
            } else {
                next.add(id);
            }
            return next;
        });
    }, []);

    const toggleAll = useCallback((checked) => {
        setSelectedIds(checked ? new Set(members.map((member) => member.id)) : new Set());
    }, [members]);

    const clearSelection = useCallback(() => setSelectedIds(new Set()), []);

    /** `idsOverride` lets a single row reuse the same authorised endpoint. */
    const runBulkAction = useCallback(async (action, extra = {}, idsOverride = null) => {
        const ids = idsOverride ?? [...selectedIds];
        if (ids.length === 0 || !bulkUrl) {
            return null;
        }

        setBusyAction(action);

        try {
            const result = await postBulkAction(bulkUrl, { action, ids, ...extra });
            showMembersToast(result.message ?? 'Done.');

            if (Array.isArray(result.skipped) && result.skipped.length > 0) {
                const detail = result.skipped
                    .slice(0, 3)
                    .map((entry) => `${entry.name}: ${entry.reason}`)
                    .join(' · ');
                showMembersToast(detail, 'warn');
            }

            // Deleting or moving members changes the headline counts too.
            await refresh(filters, { withMetrics: true });
            return result;
        } catch (actionError) {
            showMembersToast(actionError.message || 'That action did not go through.', 'error');
            throw actionError;
        } finally {
            setBusyAction(null);
        }
    }, [bulkUrl, filters, refresh, selectedIds]);

    const exportMembers = useCallback((onlySelected = false) => {
        if (!exportUrl) {
            return;
        }

        downloadExport(exportUrl, onlySelected ? [...selectedIds] : []);
    }, [exportUrl, selectedIds]);

    useEffect(() => () => {
        abortRef.current?.abort();
        window.clearTimeout(searchTimerRef.current);
    }, []);

    const selectedMembers = useMemo(
        () => members.filter((member) => selectedIds.has(member.id)),
        [members, selectedIds],
    );

    return {
        members,
        metrics,
        pagination,
        filters,
        selectedIds,
        selectedMembers,
        isLoading,
        busyAction,
        error,
        updateFilters,
        clearFilters,
        goToPage: (page) => updateFilters({ page }),
        setPerPage: (perPage) => updateFilters({ per_page: perPage, page: 1 }),
        setSort: (sort) => updateFilters({ sort }),
        toggleMember,
        toggleAll,
        clearSelection,
        runBulkAction,
        exportMembers,
        // Also used after a check-in, which moves the "at risk" count.
        retry: () => refresh(filters, { keepSelection: true, withMetrics: true }),
    };
}
