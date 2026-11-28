import React from 'react';
import type { ConversationSummary } from '../types';
import { ConversationListItem } from './ConversationListItem';
import { ConversationListSkeleton } from './ConversationListSkeleton';

interface ConversationListProps {
    conversations: ConversationSummary[];
    selectedConversationId: string | null;
    onSelectConversation: (conversation: ConversationSummary) => void;
    sentinelRef: (node: HTMLDivElement | null) => void;
    loadingMore: boolean;
    hasMore: boolean;
    loadingFolder: boolean;
}

export function ConversationList({
    conversations,
    selectedConversationId,
    onSelectConversation,
    sentinelRef,
    loadingMore,
    hasMore,
    loadingFolder,
}: ConversationListProps): JSX.Element {
    if (loadingFolder && conversations.length === 0) {
        return <ConversationListSkeleton rows={6} />;
    }

    if (conversations.length === 0) {
        return (
            <div className="flex h-full items-center justify-center px-6 py-14 text-center">
                <div className="max-w-sm space-y-3">
                    <h2 className="text-base font-semibold text-slate-900 dark:text-white">
                        Nothing to review yet
                    </h2>
                    <p className="text-sm leading-6 text-slate-500 dark:text-slate-400">
                        When new conversations or events arrive, they will appear here immediately.
                    </p>
                </div>
            </div>
        );
    }

    return (
        <div className="space-y-2 px-3 py-3">
            {conversations.map((conversation) => (
                <ConversationListItem
                    key={conversation.id}
                    conversation={conversation}
                    selected={selectedConversationId === conversation.id}
                    onSelect={onSelectConversation}
                />
            ))}

            {loadingMore && <ConversationListSkeleton rows={3} />}

            <div ref={sentinelRef} className="h-1 w-full" aria-hidden="true" />

            {!hasMore && (
                <div className="px-2 py-3 text-center text-xs font-medium uppercase tracking-[0.18em] text-slate-400 dark:text-slate-500">
                    You are all caught up
                </div>
            )}
        </div>
    );
}
