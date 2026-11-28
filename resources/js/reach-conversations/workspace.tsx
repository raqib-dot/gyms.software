import React, { useMemo } from 'react';
import type { WorkspacePayload } from './types';
import { useConversationWorkspaceState } from './hooks/useConversationWorkspaceState';
import { ConversationsToolbar } from './components/ConversationsToolbar';
import { ConversationListPane } from './components/ConversationListPane';
import { ConversationThreadPane } from './components/ConversationThreadPane';

interface ConversationsWorkspaceProps {
    initialPayload: WorkspacePayload;
}

export function ConversationsWorkspace({
    initialPayload,
}: ConversationsWorkspaceProps): JSX.Element {
    const mobileBackLabel = 'Back to conversations';
    const {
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
    } = useConversationWorkspaceState(initialPayload);

    const listPane = useMemo(() => (
        <ConversationListPane
            title="Conversations"
            activeTab={activeTab}
            searchQuery={searchQuery}
            onSearchChange={setSearchQuery}
            onTabChange={(folder) => void selectTab(folder)}
            conversations={filteredConversations}
            selectedConversationId={selectedConversationId}
            onSelectConversation={(conversation) => void selectConversation(conversation)}
            loadingFolder={loadingFolder}
            listScrollerRef={listScrollerRef}
            onListScroll={onListScroll}
            className="border-r border-neutral-200/80 dark:border-neutral-800"
        />
    ), [
        activeTab,
        filteredConversations,
        listScrollerRef,
        loadingFolder,
        onListScroll,
        searchQuery,
        selectedConversationId,
        selectConversation,
        selectTab,
        setSearchQuery,
    ]);

    return (
        <div
            data-mobile-back-label={mobileBackLabel}
            className="app-inbox min-h-[calc(100vh-10rem)] overflow-hidden"
            style={{ display: 'flex', flexDirection: 'column' }}
        >
            <ConversationsToolbar
                scope={payload.scope}
                selectedConversation={selectedConversation}
                onRefresh={refreshWorkspace}
                isRefreshing={loadingFolder || loadingThread}
            />

            {fetchError && (
                <div style={{ borderBottom: '1px solid #fecaca', background: '#fef2f2', padding: '10px 16px', fontSize: 13, color: '#b91c1c' }}>
                    {fetchError}
                </div>
            )}

            {isMobile ? (
                <div className="flex flex-col md:hidden" style={{ flex: 1, minHeight: 0 }}>
                    {mobileView === 'list' ? (
                        listPane
                    ) : (
                        <ConversationThreadPane
                            conversation={selectedConversation}
                            loadingThread={loadingThread}
                            replyAction={payload.routes.reply}
                            replySubject={payload.replySubject}
                            isMobile={isMobile}
                            onBack={backToList}
                        />
                    )}
                </div>
            ) : (
                <div
                    className="hidden md:grid md:grid-cols-[320px_minmax(0,1fr)] lg:grid-cols-[380px_minmax(0,1fr)]"
                    style={{ flex: 1, minHeight: 0 }}
                >
                    {listPane}
                    <ConversationThreadPane
                        conversation={selectedConversation}
                        loadingThread={loadingThread}
                        replyAction={payload.routes.reply}
                        replySubject={payload.replySubject}
                        isMobile={false}
                        onBack={backToList}
                    />
                </div>
            )}
        </div>
    );
}
