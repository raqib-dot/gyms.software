import { useCallback, useEffect, useRef, useState } from 'react';

import { fetchJson, submitAction, syncUrl } from '../services/templatesApi';

/** Filters the "Clear" button and the count badge care about. */
export const FILTER_KEYS = ['search', 'category', 'type', 'status'];

export const EMPTY_FILTERS = {
    search: '',
    category: '',
    type: '',
    status: '',
};

export const countActiveFilters = (filters) => FILTER_KEYS
    .filter((key) => filters[key] !== '' && filters[key] !== null && filters[key] !== undefined)
    .length;

export const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `tpl-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.classList.add('is-visible'), 10);
    window.setTimeout(() => toast.remove(), 5000);
};

export function useTemplates(payload) {
    const [board, setBoard] = useState(() => payload.board ?? {});
    const [metrics, setMetrics] = useState(() => payload.board?.metrics ?? []);
    const [filters, setFilters] = useState(() => ({ ...EMPTY_FILTERS, ...(payload.board?.filters ?? {}) }));
    const [isLoading, setIsLoading] = useState(false);
    const [busyId, setBusyId] = useState(null);
    const [error, setError] = useState(null);

    const abortRef = useRef(null);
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
                setFilters(result.filters);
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
            const typing = Object.keys(patch).length === 1 && 'search' in patch;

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

    const retry = useCallback(() => refresh(filters), [filters, refresh]);

    /**
     * Writes go through here: run the request, say what happened, then pull a
     * fresh table so the counts line up with the change just made.
     */
    const runAction = useCallback(async (key, url, { method = 'POST', body = {} } = {}) => {
        setBusyId(key);

        try {
            const result = await submitAction(url, { method, body });
            showToast(result.message ?? 'Saved.');
            await refresh(filters);

            return result;
        } catch (actionError) {
            showToast(actionError.message, 'error');
            throw actionError;
        } finally {
            setBusyId(null);
        }
    }, [filters, refresh]);

    /** Metric tiles are counted over every template, so they follow the table. */
    useEffect(() => {
        setMetrics((current) => (board.metrics ? board.metrics : current));
    }, [board.metrics]);

    useEffect(() => () => {
        window.clearTimeout(searchTimerRef.current);
        abortRef.current?.abort();
    }, []);

    return {
        board,
        metrics,
        filters,
        isLoading,
        busyId,
        error,
        updateFilters,
        clearFilters,
        retry,
        runAction,
    };
}
