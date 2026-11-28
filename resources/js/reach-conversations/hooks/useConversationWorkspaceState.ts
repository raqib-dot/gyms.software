import { startTransition, useEffect, useMemo, useRef, useState } from 'react';
import type {
    ConversationFolder,
    ConversationSummary,
    MobileView,
    WorkspacePayload,
} from '../types';
import {
    buildWorkspaceUrl,
    extractWorkspacePayloadFromHtml,
    filterConversations,
} from '../utils';

interface WorkspaceState {
    payload: WorkspacePayload;
    activeTab: ConversationFolder;
    searchQuery: string;
    filteredConversations: ConversationSummary[];
    selectedConversation: ConversationSummary | null;
    selectedConversationId: string | null;
    loadingThread: boolean;
    loadingFolder: boolean;
    fetchError: string | null;
    isMobile: boolean;
    mobileView: MobileView;
    listScrollerRef: (node: HTMLDivElement | null) => void;
    onListScroll: () => void;
    setSearchQuery: (query: string) => void;
    selectConversation: (conversation: ConversationSummary) => Promise<void>;
    selectTab: (folder: ConversationFolder) => Promise<void>;
    backToList: () => void;
    refreshWorkspace: () => Promise<void>;
}

const MOBILE_BREAKPOINT = 768;

const fetchWorkspacePayload = async (url: string): Promise<WorkspacePayload> => {
    const response = await window.fetch(url, {
        headers: {
            'X-Requested-With': 'XMLHttpRequest',
            Accept: 'text/html, application/xhtml+xml',
        },
        credentials: 'same-origin',
    });

    if (!response.ok) {
        throw new Error(`Unable to load conversations (${response.status}).`);
    }

    const html = await response.text();
    const payload = extractWorkspacePayloadFromHtml(html);
    if (!payload) {
        throw new Error('Unable to read the conversations payload.');
    }

    return payload;
};

export const useConversationWorkspaceState = (
    initialPayload: WorkspacePayload,
): WorkspaceState => {
    const [payload, setPayload] = useState<WorkspacePayload>(initialPayload);
    const [activeTab, setActiveTab] = useState<ConversationFolder>(initialPayload.folder);
    const [searchQuery, setSearchQuery] = useState(initialPayload.search);
    const [selectedConversationId, setSelectedConversationId] = useState<string | null>(
        initialPayload.selectedConversationId ?? initialPayload.selectedConversation?.id ?? null,
    );
    const [selectedConversation, setSelectedConversation] = useState<ConversationSummary | null>(
        initialPayload.selectedConversation ?? null,
    );
    const [loadingThread, setLoadingThread] = useState(false);
    const [loadingFolder, setLoadingFolder] = useState(false);
    const [fetchError, setFetchError] = useState<string | null>(null);
    const [isMobile, setIsMobile] = useState<boolean>(() => (
        typeof window !== 'undefined' ? window.innerWidth < MOBILE_BREAKPOINT : false
    ));
    const [mobileView, setMobileView] = useState<MobileView>(
        initialPayload.selectedConversation ? 'thread' : 'list',
    );
    const scrollNodeRef = useRef<HTMLDivElement | null>(null);
    const savedScrollTopRef = useRef(0);
    const latestRequestRef = useRef(0);

    useEffect(() => {
        const handleResize = () => {
            const nextIsMobile = window.innerWidth < MOBILE_BREAKPOINT;
            setIsMobile(nextIsMobile);

            if (!nextIsMobile) {
                setMobileView('thread');
            } else if (!selectedConversation) {
                setMobileView('list');
            }
        };

        handleResize();
        window.addEventListener('resize', handleResize, { passive: true });

        return () => window.removeEventListener('resize', handleResize);
    }, [selectedConversation]);

    useEffect(() => {
        const handlePopState = () => {
            void fetchWorkspacePayload(window.location.href)
                .then((nextPayload) => {
                    startTransition(() => {
                        setPayload(nextPayload);
                        setActiveTab(nextPayload.folder);
                        setSelectedConversation(nextPayload.selectedConversation ?? null);
                        setSelectedConversationId(nextPayload.selectedConversationId ?? nextPayload.selectedConversation?.id ?? null);
                        setFetchError(null);
                    });

                    if (window.innerWidth < MOBILE_BREAKPOINT) {
                        setMobileView(nextPayload.selectedConversation ? 'thread' : 'list');
                    }
                })
                .catch(() => {
                    window.location.reload();
                });
        };

        window.addEventListener('popstate', handlePopState);
        return () => window.removeEventListener('popstate', handlePopState);
    }, []);

    const filteredConversations = useMemo(() => (
        filterConversations(payload.conversations, searchQuery)
    ), [payload.conversations, searchQuery]);

    const listScrollerRef = (node: HTMLDivElement | null) => {
        scrollNodeRef.current = node;
        if (node && isMobile && mobileView === 'list' && savedScrollTopRef.current > 0) {
            node.scrollTop = savedScrollTopRef.current;
        }
    };

    const onListScroll = () => {
        if (!scrollNodeRef.current) {
            return;
        }

        savedScrollTopRef.current = scrollNodeRef.current.scrollTop;
    };

    const hydratePayload = (nextPayload: WorkspacePayload) => {
        startTransition(() => {
            setPayload(nextPayload);
            setActiveTab(nextPayload.folder);
            setSelectedConversation(nextPayload.selectedConversation ?? null);
            setSelectedConversationId(nextPayload.selectedConversationId ?? nextPayload.selectedConversation?.id ?? null);
        });
    };

    const loadPayloadIntoWorkspace = async (
        url: string,
        options: {
            markAsThread?: boolean;
            replaceHistory?: boolean;
        } = {},
    ): Promise<void> => {
        const requestId = latestRequestRef.current + 1;
        latestRequestRef.current = requestId;

        const nextPayload = await fetchWorkspacePayload(url);
        if (latestRequestRef.current !== requestId) {
            return;
        }

        hydratePayload(nextPayload);
        setFetchError(null);

        if (typeof window !== 'undefined') {
            if (options.replaceHistory) {
                window.history.replaceState({}, '', url);
            } else {
                window.history.pushState({}, '', url);
            }
        }

        if (window.innerWidth < MOBILE_BREAKPOINT) {
            setMobileView(options.markAsThread && nextPayload.selectedConversation ? 'thread' : 'list');
        }
    };

    const updateUnreadState = (conversationId: string) => {
        setPayload((currentPayload) => ({
            ...currentPayload,
            conversations: currentPayload.conversations.map((conversation) => (
                conversation.id === conversationId
                    ? { ...conversation, unreadCount: 0 }
                    : conversation
            )),
        }));
    };

    const selectConversation = async (conversation: ConversationSummary): Promise<void> => {
        savedScrollTopRef.current = scrollNodeRef.current?.scrollTop ?? savedScrollTopRef.current;
        setSelectedConversationId(conversation.id);
        setFetchError(null);
        updateUnreadState(conversation.id);

        if (isMobile) {
            setMobileView('thread');
        }

        if (selectedConversation?.id === conversation.id && selectedConversation.messages && selectedConversation.messages.length > 0) {
            setSelectedConversation((currentConversation) => currentConversation ? { ...currentConversation, unreadCount: 0 } : currentConversation);
            return;
        }

        const targetUrl = buildWorkspaceUrl(conversation.displayRoute, {
            folder: activeTab,
        });

        if (!targetUrl) {
            return;
        }

        setLoadingThread(true);

        try {
            await loadPayloadIntoWorkspace(targetUrl, { markAsThread: true });
        } catch (error) {
            window.location.assign(targetUrl);
        } finally {
            setLoadingThread(false);
        }
    };

    const selectTab = async (folder: ConversationFolder): Promise<void> => {
        if (folder === activeTab) {
            return;
        }

        const targetUrl = buildWorkspaceUrl(payload.routes.index, {
            folder,
        });

        if (!targetUrl) {
            return;
        }

        setActiveTab(folder);
        setLoadingFolder(true);
        setFetchError(null);

        try {
            await loadPayloadIntoWorkspace(targetUrl, { replaceHistory: true });
        } catch (error) {
            window.location.assign(targetUrl);
        } finally {
            setLoadingFolder(false);
        }
    };

    const backToList = () => {
        setMobileView('list');

        const indexUrl = buildWorkspaceUrl(payload.routes.index, {
            folder: activeTab,
        });

        if (indexUrl) {
            window.history.replaceState({}, '', indexUrl);
        }

        window.requestAnimationFrame(() => {
            if (scrollNodeRef.current) {
                scrollNodeRef.current.scrollTo({
                    top: savedScrollTopRef.current,
                    behavior: 'auto',
                });
            }
        });
    };

    const refreshWorkspace = async (): Promise<void> => {
        const refreshUrl = selectedConversation?.displayRoute
            ? buildWorkspaceUrl(selectedConversation.displayRoute, { folder: activeTab })
            : buildWorkspaceUrl(payload.routes.index, { folder: activeTab });

        if (!refreshUrl) {
            return;
        }

        if (selectedConversation) {
            setLoadingThread(true);
        } else {
            setLoadingFolder(true);
        }

        try {
            await loadPayloadIntoWorkspace(refreshUrl, {
                markAsThread: Boolean(selectedConversation),
                replaceHistory: true,
            });
        } catch (error) {
            setFetchError('We could not refresh the inbox just now.');
        } finally {
            setLoadingThread(false);
            setLoadingFolder(false);
        }
    };

    return {
        payload,
        activeTab,
        searchQuery,
        filteredConversations,
        selectedConversation,
        selectedConversationId,
        loadingThread,
        loadingFolder,
        fetchError,
        isMobile,
        mobileView,
        listScrollerRef,
        onListScroll,
        setSearchQuery,
        selectConversation,
        selectTab,
        backToList,
        refreshWorkspace,
    };
};
