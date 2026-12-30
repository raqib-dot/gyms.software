import React, { useState } from 'react';
import { ChevronDown, FolderCog, Inbox, RefreshCcw, Search, Settings2, X } from 'lucide-react';
import { ComposeMailPanel } from './ComposeMailPanel';
import { ConversationDetailPanel } from './ConversationDetailPanel';
import { CustomerFoldersPanel } from './CustomerFoldersPanel';
import { MailList } from './MailList';
import { MailSidebar } from './MailSidebar';
import type {
    ReachMailConversationSummary,
    ReachMailFolder,
    ReachMailMode,
    ReachMailWorkspacePayload,
} from '../types';

interface MailShellProps {
    availableModes: string[];
    conversations: ReachMailConversationSummary[];
    mode: ReachMailMode;
    payload: ReachMailWorkspacePayload;
    selectedConversation: ReachMailConversationSummary | null;
    selectedConversationId: string | null;
    activeFolder: string;
    searchQuery: string;
    sort: string;
    unreadOnly: boolean;
    folderCounts: Record<string, number>;
    folders: ReachMailFolder[];
    isListLoading: boolean;
    hasMoreConversations: boolean;
    isLoadingMore: boolean;
    loadMoreError: string | null;
    listKey: string;
    onLoadMore: () => void;
    isDetailLoading: boolean;
    isFoldersLoading: boolean;
    error: string | null;
    onModeChange: (mode: ReachMailMode) => void;
    onSearchChange: (query: string) => void;
    onSortChange: (sort: string) => void;
    onUnreadOnlyChange: (unreadOnly: boolean) => void;
    onFolderChange: (folder: string) => void;
    onSelectConversation: (conversation: ReachMailConversationSummary) => void;
    onMarkConversationUnread: (conversation: ReachMailConversationSummary) => void;
    onRefresh: () => void;
    onSendReply: (
        conversation: ReachMailConversationSummary,
        payload: { body: string; body_html?: string; internal_note?: boolean; attachments?: File[] },
    ) => Promise<void>;
    onSendEmail: (payload: Record<string, unknown>) => Promise<void>;
    onSaveDraft: (payload: Record<string, unknown>) => Promise<void>;
    isSendingReply: boolean;
    isSendingEmail: boolean;
    isSavingDraft: boolean;
    onMoveConversation: (conversation: ReachMailConversationSummary, folder: string) => Promise<void>;
    onDeleteConversation: (conversation: ReachMailConversationSummary) => Promise<void>;
    onRestoreConversation: (conversation: ReachMailConversationSummary) => Promise<void>;
    onForceDeleteConversation: (conversation: ReachMailConversationSummary) => Promise<void>;
    isDeletingConversation: boolean;
    isRestoringConversation: boolean;
    isForceDeletingConversation: boolean;
    onCreateFolder: (payload: { name: string; color?: string; description?: string }) => Promise<void>;
    onUpdateFolder: (folder: ReachMailFolder, payload: { name?: string; color?: string; description?: string }) => Promise<void>;
    onDeleteFolder: (folder: ReachMailFolder) => Promise<void>;
}

export function MailShell({
    availableModes,
    conversations,
    mode,
    payload,
    selectedConversation,
    selectedConversationId,
    activeFolder,
    searchQuery,
    sort,
    unreadOnly,
    folderCounts,
    folders,
    isListLoading,
    hasMoreConversations,
    isLoadingMore,
    loadMoreError,
    listKey,
    onLoadMore,
    isDetailLoading,
    isFoldersLoading,
    error,
    onModeChange,
    onSearchChange,
    onSortChange,
    onUnreadOnlyChange,
    onFolderChange,
    onSelectConversation,
    onMarkConversationUnread,
    onRefresh,
    onSendReply,
    onSendEmail,
    onSaveDraft,
    isSendingReply,
    isSendingEmail,
    isSavingDraft,
    isDeletingConversation,
    isRestoringConversation,
    isForceDeletingConversation,
    onDeleteConversation,
    onRestoreConversation,
    onForceDeleteConversation,
    onCreateFolder,
    onUpdateFolder,
    onDeleteFolder,
}: MailShellProps): JSX.Element {
    const [activeTab, setActiveTab] = useState(unreadOnly ? 'Unread' : 'All');
    const [foldersOpen, setFoldersOpen] = useState(false);
    const [listOpen, setListOpen] = useState(false);
    const tabs = ['All', 'Unread', 'Starred', 'Snoozed'];

    const handleFolderChange = (folder: string) => {
        onModeChange('inbox');
        onFolderChange(folder);
        // Folders always open showing everything — the Unread tab is an
        // explicit filter the user picks, never a side effect of navigation.
        onUnreadOnlyChange(false);
        setActiveTab('All');
    };

    const handleTabChange = (tab: string) => {
        setActiveTab(tab);

        if (tab === 'Unread') {
            onUnreadOnlyChange(true);
            onFolderChange(activeFolder);
        }
        if (tab === 'Starred') {
            onUnreadOnlyChange(false);
            onFolderChange('starred');
        }
        if (tab === 'Snoozed') {
            onUnreadOnlyChange(false);
            onFolderChange('snoozed');
        }
        if (tab === 'All') {
            onUnreadOnlyChange(false);
            onFolderChange(activeFolder === 'starred' || activeFolder === 'snoozed' ? 'inbox' : activeFolder);
        }
    };

    const renderListPanel = (onSelect?: () => void) => (
        <section className="reach-mail-list-panel" aria-label="Inbox conversations">
            <div className="reach-mail-list-toolbar">
                <div className="reach-mail-list-tabs" role="tablist" aria-label="Conversation filters">
                    {tabs.map((tab) => (
                        <button
                            key={tab}
                            type="button"
                            className={activeTab === tab ? 'is-active' : ''}
                            onClick={() => handleTabChange(tab)}
                        >
                            {tab}
                        </button>
                    ))}
                </div>
                <label className="reach-mail-sort-button">
                    <span>Sort</span>
                    <select
                        value={sort}
                        onChange={(event) => onSortChange(event.target.value)}
                        aria-label="Sort conversations"
                    >
                        <option value="newest">Newest</option>
                        <option value="oldest">Oldest</option>
                        <option value="priority">Priority</option>
                        <option value="unread">Unread</option>
                    </select>
                    <ChevronDown size={14} aria-hidden="true" />
                </label>
            </div>
            <MailList
                key={listKey}
                activeFolder={activeFolder}
                conversations={conversations}
                selectedConversationId={selectedConversation?.id || selectedConversationId}
                loading={isListLoading}
                hasMore={hasMoreConversations}
                loadingMore={isLoadingMore}
                loadMoreError={loadMoreError}
                onLoadMore={onLoadMore}
                onSelectConversation={(conversation) => {
                    onSelectConversation(conversation);
                    onSelect?.();
                }}
            />
        </section>
    );

    return (
        <div className="reach-mail-shell" data-mode={mode} data-available-modes={availableModes.join(',')}>
            <header className="reach-mail-topbar">
                <div className="reach-mail-search">
                    <Search size={18} aria-hidden="true" />
                    <input
                        type="search"
                        value={searchQuery}
                        placeholder="Search conversations, gyms, members..."
                        onChange={(event) => onSearchChange(event.target.value)}
                    />
                </div>
                <div className="reach-mail-actions">
                    <button type="button" className="reach-mail-outline-action reach-mail-list-toggle" onClick={() => setListOpen(true)}>
                        <Inbox size={16} aria-hidden="true" />
                        Conversations
                    </button>
                    <button type="button" className="reach-mail-outline-action" aria-label="Refresh conversations" onClick={onRefresh}>
                        <RefreshCcw size={16} aria-hidden="true" />
                        Refresh
                    </button>
                    <button type="button" className="reach-mail-outline-action" aria-label="Filter conversations">
                        <Settings2 size={16} aria-hidden="true" />
                        Filters
                    </button>
                    <button type="button" className="reach-mail-outline-action" onClick={() => setFoldersOpen(true)}>
                        <FolderCog size={16} aria-hidden="true" />
                        Manage folders
                    </button>
                </div>
            </header>

            <div className={`reach-mail-body reach-mail-body-${mode}${foldersOpen ? ' is-folders-open' : ''}`}>
                <MailSidebar
                    activeFolder={activeFolder}
                    mode={mode}
                    conversations={conversations}
                    folders={folders}
                    folderCounts={folderCounts}
                    loadingFolders={isFoldersLoading}
                    composeHref={payload.routes.compose}
                    onFolderChange={handleFolderChange}
                    onModeChange={onModeChange}
                />

                {mode === 'compose' ? (
                    <ComposeMailPanel
                        payload={payload}
                        isSending={isSendingEmail}
                        isSavingDraft={isSavingDraft}
                        onSendEmail={onSendEmail}
                        onSaveDraft={onSaveDraft}
                    />
                ) : (
                    <main className="reach-mail-content">
                        {error && (
                            <div className="reach-mail-warning" role="alert">
                                {error}
                            </div>
                        )}
                        <div className="reach-mail-conversation-grid">
                            {renderListPanel()}
                            <ConversationDetailPanel
                                conversation={selectedConversation}
                                payload={payload}
                                loading={isDetailLoading}
                                isSendingReply={isSendingReply}
                                onSendReply={onSendReply}
                                onMarkConversationUnread={onMarkConversationUnread}
                                onDeleteConversation={onDeleteConversation}
                                onRestoreConversation={onRestoreConversation}
                                onForceDeleteConversation={onForceDeleteConversation}
                                isDeletingConversation={isDeletingConversation}
                                isRestoringConversation={isRestoringConversation}
                                isForceDeletingConversation={isForceDeletingConversation}
                            />
                        </div>
                    </main>
                )}
            </div>

            {foldersOpen && (
                <div className="reach-mail-folder-overlay" role="dialog" aria-modal="true" aria-label="Customer Folders">
                    <button type="button" className="reach-mail-folder-scrim" aria-label="Close customer folders" onClick={() => setFoldersOpen(false)} />
                    <div className="reach-mail-folder-drawer">
                        <CustomerFoldersPanel
                            folders={folders}
                            loading={isFoldersLoading}
                            onClose={() => setFoldersOpen(false)}
                            onCreateFolder={onCreateFolder}
                            onUpdateFolder={onUpdateFolder}
                            onDeleteFolder={onDeleteFolder}
                        />
                    </div>
                </div>
            )}

            {listOpen && (
                <div className="reach-mail-list-overlay" role="dialog" aria-modal="true" aria-label="Conversations">
                    <button type="button" className="reach-mail-list-scrim" aria-label="Close conversations" onClick={() => setListOpen(false)} />
                    <div className="reach-mail-list-drawer">
                        <header>
                            <strong>Conversations</strong>
                            <button type="button" aria-label="Close conversations" onClick={() => setListOpen(false)}>
                                <X size={17} aria-hidden="true" />
                            </button>
                        </header>
                        {renderListPanel(() => setListOpen(false))}
                    </div>
                </div>
            )}

        </div>
    );
}
