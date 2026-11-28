import React from 'react';
import { Inbox, Search, Zap } from 'lucide-react';
import type { ConversationFolder, ConversationSummary } from '../types';
import { cn } from '../utils';
import { useConversationListWindow } from '../hooks/useConversationListWindow';
import { ConversationList } from './ConversationList';

interface ConversationListPaneProps {
    title: string;
    activeTab: ConversationFolder;
    searchQuery: string;
    onSearchChange: (query: string) => void;
    onTabChange: (folder: ConversationFolder) => void;
    conversations: ConversationSummary[];
    selectedConversationId: string | null;
    onSelectConversation: (conversation: ConversationSummary) => void;
    loadingFolder: boolean;
    listScrollerRef: (node: HTMLDivElement | null) => void;
    onListScroll: () => void;
    className?: string;
}

const tabOptions = [
    { value: 'inbox', label: 'Inbox', Icon: Inbox },
    { value: 'events', label: 'Events', Icon: Zap },
] as const;

export function ConversationListPane({
    title,
    activeTab,
    searchQuery,
    onSearchChange,
    onTabChange,
    conversations,
    selectedConversationId,
    onSelectConversation,
    loadingFolder,
    listScrollerRef,
    onListScroll,
    className,
}: ConversationListPaneProps): JSX.Element {
    const {
        visibleItems,
        hasMore,
        loadingMore,
        sentinelRef,
    } = useConversationListWindow(conversations, 9);

    return (
        <section className={cn('app-inbox-pane', className)}>
            <div className="sticky top-0 z-10 border-b border-neutral-200/80 bg-white/95 backdrop-blur dark:border-neutral-800 dark:bg-neutral-950/95">
                <div className="app-rail-head">
                    {title}
                    <span className="app-rail-count">{conversations.length}</span>
                </div>

                <div style={{ display: 'flex', gap: 8, padding: '8px 14px' }}>
                    {tabOptions.map(({ value, label, Icon }) => (
                        <button
                            key={value}
                            type="button"
                            onClick={() => void onTabChange(value)}
                            className={cn('app-chip', activeTab === value ? 'is-active' : '')}
                        >
                            <Icon className="h-3.5 w-3.5" />
                            {label}
                        </button>
                    ))}
                </div>

                <div className="app-thread-head">
                    <div className="app-thread-search">
                        <Search className="h-4 w-4" />
                        <input
                            type="search"
                            value={searchQuery}
                            onChange={(event) => onSearchChange(event.target.value)}
                            placeholder="Search conversations..."
                            className="app-filter-input"
                            aria-label="Search conversations"
                        />
                    </div>
                </div>
            </div>

            <div
                ref={listScrollerRef}
                onScroll={onListScroll}
                className="app-thread-list"
                style={{ overflowY: 'auto', flex: 1, minHeight: 0 }}
            >
                <ConversationList
                    conversations={visibleItems}
                    selectedConversationId={selectedConversationId}
                    onSelectConversation={onSelectConversation}
                    sentinelRef={sentinelRef}
                    loadingMore={loadingMore}
                    hasMore={hasMore}
                    loadingFolder={loadingFolder}
                />
            </div>
        </section>
    );
}
