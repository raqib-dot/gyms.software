import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { searchSuperAdmin } from '../services/superAdminSearchApi';

export function useGlobalSearch(api) {
    const [isOpen, setIsOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [results, setResults] = useState([]);
    const [isLoading, setIsLoading] = useState(false);
    const [error, setError] = useState(null);
    const [selectedIndex, setSelectedIndex] = useState(0);
    const inputRef = useRef(null);

    useEffect(() => {
        const onKeyDown = (event) => {
            const isCommandK = (event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k';
            if (!isCommandK) {
                return;
            }

            event.preventDefault();
            setIsOpen(true);
            window.setTimeout(() => inputRef.current?.focus(), 0);
        };

        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, []);

    useEffect(() => {
        if (!isOpen || query.trim().length < 2) {
            setResults([]);
            setIsLoading(false);
            return undefined;
        }

        const controller = new AbortController();
        const timeout = window.setTimeout(() => {
            setIsLoading(true);
            setError(null);

            searchSuperAdmin(api, query.trim(), controller.signal)
                .then((payload) => {
                    setResults(Array.isArray(payload?.results) ? payload.results : []);
                    setSelectedIndex(0);
                })
                .catch((requestError) => {
                    if (requestError?.name === 'CanceledError' || requestError?.name === 'AbortError') {
                        return;
                    }
                    setError(requestError);
                })
                .finally(() => setIsLoading(false));
        }, 250);

        return () => {
            window.clearTimeout(timeout);
            controller.abort();
        };
    }, [api, isOpen, query]);

    const groupedResults = useMemo(() => results.reduce((groups, result) => {
        const type = result.type ?? 'result';
        groups[type] = groups[type] || [];
        groups[type].push(result);
        return groups;
    }, {}), [results]);

    const open = useCallback(() => {
        setIsOpen(true);
        window.setTimeout(() => inputRef.current?.focus(), 0);
    }, []);

    const close = useCallback(() => {
        setIsOpen(false);
        setSelectedIndex(0);
    }, []);

    const openSelected = useCallback(() => {
        const selected = results[selectedIndex];
        if (selected?.route) {
            window.location.href = selected.route;
        }
    }, [results, selectedIndex]);

    const onKeyDown = useCallback((event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            close();
            return;
        }

        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setSelectedIndex((index) => Math.min(index + 1, Math.max(results.length - 1, 0)));
            return;
        }

        if (event.key === 'ArrowUp') {
            event.preventDefault();
            setSelectedIndex((index) => Math.max(index - 1, 0));
            return;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            openSelected();
        }
    }, [close, openSelected, results.length]);

    return {
        inputRef,
        isOpen,
        open,
        close,
        query,
        setQuery,
        results,
        groupedResults,
        selectedIndex,
        setSelectedIndex,
        isLoading,
        error,
        onKeyDown,
    };
}
