import { useCallback, useEffect, useRef, useState } from 'react';

import { fetchJson, submitAction, syncUrl } from '../services/paymentsApi';

/** Filters the "Clear" button and the count badge care about. */
export const FILTER_KEYS = ['search', 'status', 'provider', 'method', 'from', 'to', 'min', 'max'];

export const EMPTY_FILTERS = {
    search: '',
    status: '',
    provider: '',
    method: '',
    from: '',
    to: '',
    min: '',
    max: '',
};

export const countActiveFilters = (filters) => FILTER_KEYS
    .filter((key) => filters[key] !== '' && filters[key] !== null && filters[key] !== undefined)
    .length;

export const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `pay-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.classList.add('is-visible'), 10);
    window.setTimeout(() => toast.remove(), 5000);
};

export function usePayments(payload) {
    const [board, setBoard] = useState(() => payload.board ?? {});
    // The headline tiles. Taking or retrying a payment sends fresh ones back;
    // reading them only from the first page load left the totals short of
    // the money staff had just recorded.
    const [metrics, setMetrics] = useState(() => payload.metrics ?? []);
    const [insights, setInsights] = useState(() => payload.insights ?? {});
    const [methods, setMethods] = useState(() => payload.methods ?? []);
    const [providers, setProviders] = useState(() => payload.providers ?? []);
    const [filters, setFilters] = useState(() => ({ ...EMPTY_FILTERS, ...(payload.board?.filters ?? {}) }));
    const [ranges, setRanges] = useState(() => payload.insights?.ranges ?? {});
    const [isLoading, setIsLoading] = useState(false);
    const [busyId, setBusyId] = useState(null);
    const [error, setError] = useState(null);

    const abortRef = useRef(null);
    const insightAbortRef = useRef(null);
    const searchTimerRef = useRef(null);

    const routes = payload.routes ?? {};
    const indexUrl = routes.index ?? window.location.pathname;

    const refresh = useCallback(async (nextFilters) => {
        if (!routes.data) {
            return;
        }

        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setError(null);
        setIsLoading(true);

        try {
            const result = await fetchJson(routes.data, nextFilters, controller.signal);
            setBoard(result);
            if (result.filters) {
                // The server trims what it is sent, and staff may have typed
                // more while the request was out. The typed boxes keep their
                // own text so a space or a keystroke is not rolled back.
                setFilters((current) => ({
                    ...result.filters,
                    search: current.search,
                    min: current.min,
                    max: current.max,
                }));
            }
            syncUrl(indexUrl, result.filters ?? nextFilters);
        } catch (requestError) {
            if (requestError?.name !== 'AbortError') {
                setError(requestError);
            }
        } finally {
            setIsLoading(false);
        }
    }, [routes.data, indexUrl]);

    /**
     * Typing in the search box waits for a pause; anything else is one click
     * rather than a run of keystrokes, so it goes straight out.
     */
    const updateFilters = useCallback((patch) => {
        setFilters((current) => {
            const resetsPage = !('page' in patch);
            const next = { ...current, ...patch, ...(resetsPage ? { page: 1 } : {}) };
            const typing = Object.keys(patch).length === 1 && ('search' in patch || 'min' in patch || 'max' in patch);

            window.clearTimeout(searchTimerRef.current);

            if (typing) {
                searchTimerRef.current = window.setTimeout(() => refresh(next), 300);
            } else {
                refresh(next);
            }

            return next;
        });
    }, [refresh]);

    const clearFilters = useCallback(() => updateFilters({ ...EMPTY_FILTERS }), [updateFilters]);

    const applyView = useCallback((view) => {
        updateFilters({ ...EMPTY_FILTERS, sort: 'newest', ...(view.filters ?? {}) });
    }, [updateFilters]);

    const retry = useCallback(() => refresh(filters), [filters, refresh]);

    /** The bottom cards each carry their own range and reload on their own. */
    const updateRange = useCallback(async (patch) => {
        if (!routes.insights) {
            return;
        }

        const next = { ...ranges, ...patch };
        setRanges(next);

        insightAbortRef.current?.abort();
        const controller = new AbortController();
        insightAbortRef.current = controller;

        try {
            const result = await fetchJson(routes.insights, {
                health_range: next.health,
                failure_range: next.failure,
                upcoming_range: next.upcoming,
            }, controller.signal);

            setInsights(result);
            if (result.ranges) {
                setRanges(result.ranges);
            }
        } catch (requestError) {
            if (requestError?.name !== 'AbortError') {
                showToast(requestError.message, 'error');
            }
        }
    }, [ranges, routes.insights]);

    /**
     * Writes go through here: run the request, say what happened, then pull a
     * fresh table so the totals line up with the change just made.
     */
    const runAction = useCallback(async (key, url, body = {}, { reload = true } = {}) => {
        setBusyId(key);

        try {
            const result = await submitAction(url, body);
            showToast(result.message ?? 'Saved.');

            if (result.methods) {
                setMethods(result.methods);
            }
            if (result.providers) {
                setProviders(result.providers);
            }
            if (Array.isArray(result.metrics)) {
                setMetrics(result.metrics);
            }
            if (reload) {
                await refresh(filters);
            }

            return result;
        } catch (actionError) {
            showToast(actionError.message, 'error');
            throw actionError;
        } finally {
            setBusyId(null);
        }
    }, [filters, refresh]);

    useEffect(() => () => {
        window.clearTimeout(searchTimerRef.current);
        abortRef.current?.abort();
        insightAbortRef.current?.abort();
    }, []);

    return {
        board,
        metrics,
        insights,
        methods,
        providers,
        filters,
        ranges,
        isLoading,
        busyId,
        error,
        updateFilters,
        clearFilters,
        applyView,
        updateRange,
        retry,
        runAction,
    };
}
