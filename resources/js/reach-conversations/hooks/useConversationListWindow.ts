import { useEffect, useMemo, useRef, useState } from 'react';
import type { ConversationSummary } from '../types';

interface ConversationListWindowResult {
    visibleItems: ConversationSummary[];
    hasMore: boolean;
    loadingMore: boolean;
    sentinelRef: (node: HTMLDivElement | null) => void;
}

export const useConversationListWindow = (
    items: ConversationSummary[],
    pageSize = 10,
): ConversationListWindowResult => {
    const [visibleCount, setVisibleCount] = useState(() => Math.min(pageSize, items.length));
    const [loadingMore, setLoadingMore] = useState(false);
    const observerRef = useRef<IntersectionObserver | null>(null);
    const timeoutRef = useRef<number | null>(null);

    useEffect(() => {
        setVisibleCount(Math.min(pageSize, items.length));
        setLoadingMore(false);
    }, [items, pageSize]);

    useEffect(() => () => {
        if (timeoutRef.current !== null) {
            window.clearTimeout(timeoutRef.current);
        }

        observerRef.current?.disconnect();
    }, []);

    const hasMore = visibleCount < items.length;
    const visibleItems = useMemo(() => items.slice(0, visibleCount), [items, visibleCount]);

    const sentinelRef = (node: HTMLDivElement | null) => {
        observerRef.current?.disconnect();
        observerRef.current = null;

        if (!node || !hasMore) {
            return;
        }

        observerRef.current = new IntersectionObserver((entries) => {
            const [entry] = entries;
            if (!entry?.isIntersecting || loadingMore) {
                return;
            }

            setLoadingMore(true);
            timeoutRef.current = window.setTimeout(() => {
                setVisibleCount((currentCount) => Math.min(currentCount + pageSize, items.length));
                setLoadingMore(false);
            }, 360);
        }, {
            rootMargin: '180px 0px',
            threshold: 0.1,
        });

        observerRef.current.observe(node);
    };

    return {
        visibleItems,
        hasMore,
        loadingMore,
        sentinelRef,
    };
};
