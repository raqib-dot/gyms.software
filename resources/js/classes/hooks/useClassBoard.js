import { useCallback, useEffect, useRef, useState } from 'react';

import { fetchBoard, syncUrl } from '../services/classesApi';

/** Filters the "Clear" button and the count badge care about. */
export const FILTER_KEYS = ['search', 'category', 'trainer', 'location'];

export const countActiveFilters = (filters) => FILTER_KEYS
    .filter((key) => filters[key] !== '' && filters[key] !== null && filters[key] !== undefined)
    .length;

export function useClassBoard(payload) {
    const [board, setBoard] = useState(() => payload.board ?? {});
    const [filters, setFilters] = useState(() => payload.board?.filters ?? {});
    const [isLoading, setIsLoading] = useState(false);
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
     * Typing in the search box waits for a pause; everything else goes straight
     * out, because those are single clicks rather than a stream of keystrokes.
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

    const clearFilters = useCallback(() => {
        updateFilters({ search: '', category: '', trainer: '', location: '' });
    }, [updateFilters]);

    const goToWeek = useCallback((week) => updateFilters({ week }), [updateFilters]);

    /** The view toggles are presentation only, so they never hit the server. */
    const setView = useCallback((view) => {
        setFilters((current) => {
            const next = { ...current, view };
            syncUrl(indexUrl, next);

            return next;
        });
    }, [indexUrl]);

    const setTableMode = useCallback((table) => {
        setFilters((current) => {
            const next = { ...current, table };
            syncUrl(indexUrl, next);

            return next;
        });
    }, [indexUrl]);

    const retry = useCallback(() => refresh(filters), [filters, refresh]);

    useEffect(() => () => {
        window.clearTimeout(searchTimerRef.current);
        abortRef.current?.abort();
    }, []);

    return {
        board,
        filters,
        isLoading,
        error,
        updateFilters,
        clearFilters,
        goToWeek,
        setView,
        setTableMode,
        retry,
    };
}
