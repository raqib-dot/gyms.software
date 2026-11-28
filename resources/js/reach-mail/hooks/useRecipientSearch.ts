import { useCallback, useRef, useState } from 'react';
import type { ReachMailComposePayload, ReachMailRecipient } from '../types';

const normalizeRecipient = (value: unknown): ReachMailRecipient | null => {
    if (!value || typeof value !== 'object') {
        return null;
    }

    const candidate = value as Partial<ReachMailRecipient>;
    const id = Number(candidate.id || 0);
    const email = String(candidate.email || '').trim();
    if (!Number.isFinite(id) || id <= 0 || email === '') {
        return null;
    }

    return {
        id,
        email,
        name: String(candidate.name || email).trim(),
        role: String(candidate.role || '').trim(),
    };
};

export function useRecipientSearch(compose: ReachMailComposePayload) {
    const requestId = useRef(0);
    const [query, setQuery] = useState('');
    const [results, setResults] = useState<ReachMailRecipient[]>([]);
    const [isSearching, setIsSearching] = useState(false);

    const search = useCallback(async (nextQuery: string) => {
        const normalizedQuery = nextQuery.trim();
        setQuery(nextQuery);

        if (normalizedQuery.length < 2 || !compose.routes.search) {
            setResults([]);
            setIsSearching(false);
            return;
        }

        const currentRequestId = requestId.current + 1;
        requestId.current = currentRequestId;
        setIsSearching(true);

        try {
            const url = new URL(compose.routes.search, window.location.origin);
            url.searchParams.set('q', normalizedQuery);

            const response = await fetch(url.toString(), {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            const payload = await response.json();
            if (requestId.current !== currentRequestId) {
                return;
            }

            const nextResults = Array.isArray(payload)
                ? payload.map(normalizeRecipient).filter(Boolean) as ReachMailRecipient[]
                : [];
            setResults(nextResults);
        } catch {
            if (requestId.current === currentRequestId) {
                setResults([]);
            }
        } finally {
            if (requestId.current === currentRequestId) {
                setIsSearching(false);
            }
        }
    }, [compose.routes.search]);

    const clearResults = useCallback(() => {
        setQuery('');
        setResults([]);
        setIsSearching(false);
    }, []);

    return {
        query,
        results,
        isSearching,
        search,
        clearResults,
    };
}
