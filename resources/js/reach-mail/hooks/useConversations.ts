import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type {
    ReachMailConversationSummary,
    ReachMailFolder,
    ReachMailRouteMap,
} from '../types';
import {
    type ConversationFoldersResponse,
    type ConversationQueryParams,
    createFolder,
    deleteConversation,
    deleteFolder,
    fetchConversation,
    fetchConversationFolders,
    fetchConversations,
    forceDeleteConversation,
    markConversationRead,
    moveConversation,
    restoreConversation,
    saveDraft,
    sendEmail,
    sendReply,
    starConversation,
    updateConversation,
    updateFolder,
} from '../services/conversationsApi';
import { appendConversations, CONVERSATIONS_PER_PAGE, refreshRequests } from '../utils';

interface AsyncState<T> {
    data: T;
    isLoading: boolean;
    error: string | null;
}

interface MutationState<TArgs extends unknown[], TResult> {
    mutate: (...args: TArgs) => Promise<TResult>;
    isLoading: boolean;
    error: string | null;
}

const emptyFolderData: ConversationFoldersResponse = {
    folders: [],
    folderCounts: {
        inbox: 0,
        starred: 0,
        sent: 0,
        drafts: 0,
        junk: 0,
        archive: 0,
        snoozed: 0,
    },
};

const normalizeError = (error: unknown): string => (
    error instanceof Error ? error.message : 'Something went wrong.'
);

const stableParamsKey = (params: ConversationQueryParams): string => JSON.stringify({
    folder: params.folder || 'inbox',
    status: params.status || 'all',
    unread: Boolean(params.unread),
    search: params.search || '',
    customer_id: params.customer_id || null,
    priority: params.priority || '',
    assigned_to: params.assigned_to || null,
    sort: params.sort || 'newest',
});

interface ConversationListState {
    conversations: ReachMailConversationSummary[];
    total: number;
    pagesLoaded: number;
    isLoading: boolean;
    isLoadingMore: boolean;
    error: string | null;
    loadMoreError: string | null;
}

const emptyList = {
    conversations: [] as ReachMailConversationSummary[],
    total: 0,
    pagesLoaded: 0,
};

export function useConversations(
    routes: ReachMailRouteMap,
    params: ConversationQueryParams,
): ConversationListState & { hasMore: boolean; listKey: string; loadMore: () => void; refetch: () => void } {
    const [refreshKey, setRefreshKey] = useState(0);
    const [state, setState] = useState<ConversationListState>({
        ...emptyList,
        isLoading: true,
        isLoadingMore: false,
        error: null,
        loadMoreError: null,
    });
    const paramsKey = stableParamsKey(params);
    const loadedRef = useRef({ paramsKey: '', pages: 0 });
    const loadMoreController = useRef<AbortController | null>(null);

    useEffect(() => {
        const controller = new AbortController();
        // A new folder, search or sort starts at page 1. A refresh reloads as
        // many pages as are already on screen.
        const pages = loadedRef.current.paramsKey === paramsKey ? Math.max(1, loadedRef.current.pages) : 1;
        loadMoreController.current?.abort();
        loadMoreController.current = null;
        setState((current) => ({ ...current, isLoading: true, isLoadingMore: false, error: null, loadMoreError: null }));

        void Promise.all(refreshRequests(pages).map((request) => (
            fetchConversations(routes, { ...params, ...request }, controller.signal)
        )))
            .then((responses) => {
                if (controller.signal.aborted) {
                    return;
                }

                const requested = refreshRequests(pages);
                const rowsRequested = requested.length * requested[0].per_page;
                const pagesLoaded = rowsRequested / CONVERSATIONS_PER_PAGE;
                loadedRef.current = { paramsKey, pages: pagesLoaded };
                setState({
                    conversations: responses.reduce<ReachMailConversationSummary[]>(
                        (rows, response) => appendConversations(rows, response.conversations),
                        [],
                    ),
                    total: responses[0].meta.total,
                    pagesLoaded,
                    isLoading: false,
                    isLoadingMore: false,
                    error: null,
                    loadMoreError: null,
                });
            })
            .catch((error) => {
                if (controller.signal.aborted) {
                    return;
                }

                loadedRef.current = { paramsKey, pages: 0 };
                setState({
                    ...emptyList,
                    isLoading: false,
                    isLoadingMore: false,
                    error: normalizeError(error),
                    loadMoreError: null,
                });
            });

        return () => {
            controller.abort();
            loadMoreController.current?.abort();
            loadMoreController.current = null;
        };
    }, [routes, paramsKey, refreshKey]);

    const hasMore = state.pagesLoaded > 0 && state.pagesLoaded * CONVERSATIONS_PER_PAGE < state.total;

    const loadMore = () => {
        if (state.isLoading || !hasMore || loadMoreController.current) {
            return;
        }

        const controller = new AbortController();
        const nextPage = state.pagesLoaded + 1;
        loadMoreController.current = controller;
        setState((current) => ({ ...current, isLoadingMore: true, loadMoreError: null }));

        void fetchConversations(routes, {
            ...params,
            page: nextPage,
            per_page: CONVERSATIONS_PER_PAGE,
        }, controller.signal)
            .then((response) => {
                if (controller.signal.aborted) {
                    return;
                }

                loadMoreController.current = null;
                loadedRef.current = { paramsKey, pages: nextPage };
                setState((current) => ({
                    ...current,
                    conversations: appendConversations(current.conversations, response.conversations),
                    total: response.meta.total,
                    pagesLoaded: nextPage,
                    isLoadingMore: false,
                }));
            })
            .catch((error) => {
                if (controller.signal.aborted) {
                    return;
                }

                loadMoreController.current = null;
                setState((current) => ({ ...current, isLoadingMore: false, loadMoreError: normalizeError(error) }));
            });
    };

    return {
        ...state,
        hasMore,
        listKey: paramsKey,
        loadMore,
        refetch: () => setRefreshKey((current) => current + 1),
    };
}

export function useConversation(
    routes: ReachMailRouteMap,
    id: string | number | null,
): AsyncState<ReachMailConversationSummary | null> & { refetch: () => void } {
    const [refreshKey, setRefreshKey] = useState(0);
    const [state, setState] = useState<AsyncState<ReachMailConversationSummary | null>>({
        data: null,
        isLoading: false,
        error: null,
    });

    useEffect(() => {
        if (!id) {
            setState({ data: null, isLoading: false, error: null });
            return undefined;
        }

        const controller = new AbortController();
        setState((current) => ({ ...current, isLoading: true, error: null }));

        void fetchConversation(routes, id, controller.signal)
            .then((conversation) => {
                setState({
                    data: conversation,
                    isLoading: false,
                    error: null,
                });
            })
            .catch((error) => {
                if (controller.signal.aborted) {
                    return;
                }

                setState({
                    data: null,
                    isLoading: false,
                    error: normalizeError(error),
                });
            });

        return () => controller.abort();
    }, [routes, id, refreshKey]);

    return {
        ...state,
        refetch: () => setRefreshKey((current) => current + 1),
    };
}

export function useConversationFolders(routes: ReachMailRouteMap): AsyncState<ConversationFoldersResponse> & { refetch: () => void } {
    const [refreshKey, setRefreshKey] = useState(0);
    const [state, setState] = useState<AsyncState<ConversationFoldersResponse>>({
        data: emptyFolderData,
        isLoading: true,
        error: null,
    });

    useEffect(() => {
        const controller = new AbortController();
        setState((current) => ({ ...current, isLoading: true, error: null }));

        void fetchConversationFolders(routes, controller.signal)
            .then((data) => setState({ data, isLoading: false, error: null }))
            .catch((error) => {
                if (!controller.signal.aborted) {
                    setState({ data: emptyFolderData, isLoading: false, error: normalizeError(error) });
                }
            });

        return () => controller.abort();
    }, [routes, refreshKey]);

    return {
        ...state,
        refetch: () => setRefreshKey((current) => current + 1),
    };
}

function useMutation<TArgs extends unknown[], TResult>(
    action: (...args: TArgs) => Promise<TResult>,
): MutationState<TArgs, TResult> {
    const [isLoading, setIsLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const mutate = useCallback(async (...args: TArgs): Promise<TResult> => {
        setIsLoading(true);
        setError(null);

        try {
            return await action(...args);
        } catch (caught) {
            const message = normalizeError(caught);
            setError(message);
            throw caught;
        } finally {
            setIsLoading(false);
        }
    }, [action]);

    return { mutate, isLoading, error };
}

export const useSendReply = (routes: ReachMailRouteMap) => useMutation(
    (id: string | number, payload: Parameters<typeof sendReply>[2]) => sendReply(routes, id, payload),
);

export const useSendEmail = (routes: ReachMailRouteMap) => useMutation(
    (payload: Record<string, unknown>) => sendEmail(routes, payload),
);

export const useSaveDraft = (routes: ReachMailRouteMap) => useMutation(
    (payload: Record<string, unknown>) => saveDraft(routes, payload),
);

export const useUpdateConversation = (routes: ReachMailRouteMap) => useMutation(
    (id: string | number, payload: Record<string, unknown>) => updateConversation(routes, id, payload),
);

export const useMoveConversation = (routes: ReachMailRouteMap) => useMutation(
    (id: string | number, folder: string) => moveConversation(routes, id, folder),
);

export const useMarkConversationRead = (routes: ReachMailRouteMap) => useMutation(
    (id: string | number, isRead = true) => markConversationRead(routes, id, isRead),
);

export const useStarConversation = (routes: ReachMailRouteMap) => useMutation(
    (id: string | number, isStarred: boolean) => starConversation(routes, id, isStarred),
);

export const useDeleteConversation = (routes: ReachMailRouteMap) => useMutation(
    (id: string | number) => deleteConversation(routes, id),
);

export const useRestoreConversation = (routes: ReachMailRouteMap) => useMutation(
    (id: string | number) => restoreConversation(routes, id),
);

export const useForceDeleteConversation = (routes: ReachMailRouteMap) => useMutation(
    (id: string | number) => forceDeleteConversation(routes, id),
);

export const useCreateFolder = (routes: ReachMailRouteMap) => useMutation(
    (payload: Record<string, unknown>) => createFolder(routes, payload),
);

export const useUpdateFolder = (routes: ReachMailRouteMap) => useMutation(
    (id: string | number, payload: Record<string, unknown>) => updateFolder(routes, id, payload),
);

export const useDeleteFolder = (routes: ReachMailRouteMap) => useMutation(
    (id: string | number) => deleteFolder(routes, id),
);

export function useDebouncedValue<T>(value: T, delay = 300): T {
    const [debounced, setDebounced] = useState(value);

    useEffect(() => {
        const timeout = window.setTimeout(() => setDebounced(value), delay);

        return () => window.clearTimeout(timeout);
    }, [value, delay]);

    return debounced;
}

export function useConversationWorkspaceData(
    initialRoutes: ReachMailRouteMap,
    initialFolder = 'inbox',
): {
    activeFolder: string;
    searchQuery: string;
    sort: string;
    conversations: ReachMailConversationSummary[];
    hasMoreConversations: boolean;
    isLoadingMore: boolean;
    loadMoreError: string | null;
    listKey: string;
    loadMoreConversations: () => void;
    selectedConversation: ReachMailConversationSummary | null;
    selectedConversationId: string | null;
    unreadOnly: boolean;
    folderCounts: Record<string, number>;
    folders: ReachMailFolder[];
    isListLoading: boolean;
    isDetailLoading: boolean;
    isFoldersLoading: boolean;
    error: string | null;
    setSearchQuery: (value: string) => void;
    setSort: (value: string) => void;
    setUnreadOnly: (value: boolean) => void;
    selectFolder: (folder: string) => void;
    selectConversation: (conversation: ReachMailConversationSummary) => void;
    markConversationUnread: (conversation: ReachMailConversationSummary) => void;
    clearSelectedConversation: () => void;
    refreshAll: () => void;
} {
    const urlFolder = new URLSearchParams(window.location.search).get('folder');
    const [activeFolder, setActiveFolder] = useState(urlFolder || initialFolder || 'inbox');
    const [searchQuery, setSearchQuery] = useState(new URLSearchParams(window.location.search).get('search') || '');
    const [sort, setSort] = useState(new URLSearchParams(window.location.search).get('sort') || 'newest');
    const [unreadOnly, setUnreadOnly] = useState(new URLSearchParams(window.location.search).get('unread') === '1');
    const [selectedConversationId, setSelectedConversationId] = useState<string | null>(null);
    const debouncedSearch = useDebouncedValue(searchQuery, 300);
    const markRead = useMarkConversationRead(initialRoutes);

    const queryParams = useMemo(() => ({
        folder: activeFolder,
        status: 'all',
        unread: unreadOnly,
        search: debouncedSearch,
        sort,
    }), [activeFolder, debouncedSearch, sort, unreadOnly]);

    const list = useConversations(initialRoutes, queryParams);
    const detail = useConversation(initialRoutes, selectedConversationId);
    const folders = useConversationFolders(initialRoutes);

    useEffect(() => {
        if (list.isLoading) {
            return;
        }

        // Only fill an EMPTY selection with the first row — never replace an
        // existing one. Replacing it made the Unread view jump to the next
        // message the moment the open conversation was marked read and
        // dropped out of the filtered list.
        const rows = list.conversations;
        if (!selectedConversationId && rows.length > 0) {
            setSelectedConversationId(rows[0].id);
        }
    }, [list.conversations, list.isLoading, selectedConversationId]);

    // Read state only changes on explicit user action: clicking an unread
    // conversation marks it read, and "Mark as unread" flips it back. The
    // auto-selection of the first row above must never touch read state —
    // it used to, silently clearing the newest unread badge on every load.
    const setConversationRead = useCallback((conversationId: string, isRead: boolean) => {
        void markRead.mutate(conversationId, isRead)
            .then(() => {
                list.refetch();
                folders.refetch();
            })
            .catch(() => {
                // The list still shows the server state on the next refetch.
            });
    }, [markRead.mutate, list.refetch, folders.refetch]);

    useEffect(() => {
        const target = new URL(window.location.href);
        target.searchParams.set('folder', activeFolder);
        if (debouncedSearch) {
            target.searchParams.set('search', debouncedSearch);
        } else {
            target.searchParams.delete('search');
        }
        if (sort !== 'newest') {
            target.searchParams.set('sort', sort);
        } else {
            target.searchParams.delete('sort');
        }
        if (unreadOnly) {
            target.searchParams.set('unread', '1');
        } else {
            target.searchParams.delete('unread');
        }

        window.history.replaceState({}, '', target.toString());
    }, [activeFolder, debouncedSearch, sort, unreadOnly]);

    const selectFolder = useCallback((folder: string) => {
        setActiveFolder(folder);
        setSelectedConversationId(null);
    }, []);

    const refreshAll = useCallback(() => {
        list.refetch();
        detail.refetch();
        folders.refetch();
    }, [list.refetch, detail.refetch, folders.refetch]);

    const selectedConversation = detail.data
        || list.conversations.find((conversation) => conversation.id === selectedConversationId)
        || null;

    return {
        activeFolder,
        searchQuery,
        sort,
        conversations: list.conversations,
        hasMoreConversations: list.hasMore,
        isLoadingMore: list.isLoadingMore,
        loadMoreError: list.loadMoreError,
        listKey: list.listKey,
        loadMoreConversations: list.loadMore,
        selectedConversation,
        selectedConversationId,
        unreadOnly,
        folderCounts: folders.data.folderCounts,
        folders: folders.data.folders,
        isListLoading: list.isLoading,
        isDetailLoading: detail.isLoading,
        isFoldersLoading: folders.isLoading,
        error: list.error || detail.error || folders.error,
        setSearchQuery,
        setSort,
        setUnreadOnly,
        selectFolder,
        selectConversation: (conversation) => {
            setSelectedConversationId(conversation.id);
            if (conversation.unread || Number(conversation.unreadCount || 0) > 0) {
                setConversationRead(conversation.id, true);
            }
        },
        markConversationUnread: (conversation) => setConversationRead(conversation.id, false),
        clearSelectedConversation: () => setSelectedConversationId(null),
        refreshAll,
    };
}
