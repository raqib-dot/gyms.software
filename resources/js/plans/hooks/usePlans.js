import { useCallback, useEffect, useRef, useState } from 'react';

import { fetchBoard, submitAction, syncUrl } from '../services/plansApi';

/** Filters the "Clear" button and the count badge care about. */
export const FILTER_KEYS = ['search', 'status', 'billing'];

const EMPTY_FILTERS = { search: '', status: '', billing: '' };

export const countActiveFilters = (filters) => FILTER_KEYS
    .filter((key) => filters[key] !== '' && filters[key] !== null && filters[key] !== undefined)
    .length;

export const showPlansToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `pln-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.classList.add('is-visible'), 10);
    window.setTimeout(() => toast.remove(), 5000);
};

export function usePlans(payload) {
    const [board, setBoard] = useState(() => payload.board ?? {});
    const [filters, setFilters] = useState(() => ({ ...EMPTY_FILTERS, ...(payload.board?.filters ?? {}) }));
    const [isLoading, setIsLoading] = useState(false);
    const [busyId, setBusyId] = useState(null);
    const [error, setError] = useState(null);

    const abortRef = useRef(null);
    const searchTimerRef = useRef(null);
    const dataUrl = payload.routes?.data;
    const indexUrl = payload.routes?.index ?? window.location.pathname;

    const refresh = useCallback(async (nextFilters) => {
        if (!dataUrl) {
            return;
        }

        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setError(null);
        setIsLoading(true);

        try {
            const result = await fetchBoard(dataUrl, nextFilters, controller.signal);
            setBoard(result);
            if (result.filters) {
                // Keep what is typed in the search box: the server's trimmed
                // copy ate trailing spaces and rolled back keystrokes.
                setFilters((current) => ({ ...result.filters, search: current.search ?? result.filters.search }));
            }
            syncUrl(indexUrl, result.filters ?? nextFilters);
        } catch (requestError) {
            if (requestError?.name !== 'AbortError') {
                setError(requestError);
            }
        } finally {
            setIsLoading(false);
        }
    }, [dataUrl, indexUrl]);

    /**
     * Typing in the search box waits for a pause; a dropdown or a button goes
     * straight out, because that is one click rather than a run of keystrokes.
     */
    const updateFilters = useCallback((patch) => {
        setFilters((current) => {
            const next = { ...current, ...patch };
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
     * Every write goes through here: it runs the request, says what happened
     * and pulls a fresh board so the head counts and the income figures line up
     * with the change that was just made.
     */
    const runAction = useCallback(async (key, url, { method = 'POST', body = {} } = {}) => {
        setBusyId(key);

        try {
            const result = await submitAction(url, { method, body });
            showPlansToast(result.message ?? 'Saved.');
            await refresh(filters);

            return result;
        } catch (actionError) {
            showPlansToast(actionError.message, 'error');
            throw actionError;
        } finally {
            setBusyId(null);
        }
    }, [filters, refresh]);

    useEffect(() => () => {
        window.clearTimeout(searchTimerRef.current);
        abortRef.current?.abort();
    }, []);

    return { board, filters, isLoading, busyId, error, updateFilters, clearFilters, retry, runAction };
}
