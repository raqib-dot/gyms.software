import React, { useEffect, useRef } from 'react';
import { Circle } from 'lucide-react';
import type { ReachMailConversationSummary } from '../types';
import { firstNonEmpty, formatMailTime, getConversationPreview, initialsFor } from '../utils';

interface MailListProps {
    conversations: ReachMailConversationSummary[];
    selectedConversationId: string | null;
    activeFolder?: string;
    loading?: boolean;
    hasMore?: boolean;
    loadingMore?: boolean;
    loadMoreError?: string | null;
    onLoadMore?: () => void;
    onSelectConversation: (conversation: ReachMailConversationSummary) => void;
}

export function MailList({
    conversations,
    selectedConversationId,
    activeFolder = 'inbox',
    loading = false,
    hasMore = false,
    loadingMore = false,
    loadMoreError = null,
    onLoadMore,
    onSelectConversation,
}: MailListProps): JSX.Element {
    const loadMoreRef = useRef<HTMLDivElement | null>(null);
    const onLoadMoreRef = useRef(onLoadMore);
    onLoadMoreRef.current = onLoadMore;

    // Watching starts again after every page, so a page too short to push the
    // marker out of view is followed by the next one. A failed page waits for
    // the button instead of retrying on its own.
    useEffect(() => {
        const marker = loadMoreRef.current;
        if (!marker || !hasMore || loading || loadingMore || loadMoreError) {
            return undefined;
        }

        const observer = new IntersectionObserver((entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                onLoadMoreRef.current?.();
            }
        });
        observer.observe(marker);

        return () => observer.disconnect();
    }, [conversations.length, hasMore, loading, loadingMore, loadMoreError]);

    if (loading && conversations.length === 0) {
        return (
            <div className="reach-mail-list">
                {Array.from({ length: 7 }).map((_, index) => (
                    <div className="reach-mail-row" key={`mail-row-loading-${index}`}>
                        <span className="reach-mail-avatar animate-pulse" />
                        <span className="reach-mail-row-main">
                            <span className="h-4 w-36 animate-pulse rounded-full bg-neutral-200 dark:bg-neutral-800" />
                            <span className="h-3 w-48 animate-pulse rounded-full bg-neutral-100 dark:bg-neutral-800" />
                            <span className="h-3 w-56 animate-pulse rounded-full bg-neutral-100 dark:bg-neutral-800" />
                        </span>
                    </div>
                ))}
            </div>
        );
    }

    if (conversations.length === 0) {
        return (
            <div className="reach-mail-empty">
                <strong>No conversations yet</strong>
                <span>No messages matched the {activeFolder.replace(/-/g, ' ')} folder.</span>
            </div>
        );
    }

    return (
        <div className="reach-mail-list">
            {conversations.map((conversation) => {
                const isActive = conversation.id === selectedConversationId;
                const title = firstNonEmpty(conversation.customer, conversation.name, conversation.email, 'Unknown sender');
                const subject = firstNonEmpty(conversation.subject, 'No subject');
                const tag = firstNonEmpty(conversation.tag);
                const preview = getConversationPreview(conversation);
                const isUnread = Boolean(conversation.unread ?? Number(conversation.unreadCount || 0) > 0);

                return (
                    <button
                        key={conversation.id}
                        className={[
                            'reach-mail-row',
                            isActive ? 'is-active' : '',
                            isUnread ? 'is-unread' : '',
                        ].filter(Boolean).join(' ')}
                        type="button"
                        data-route={conversation.displayRoute || ''}
                        onClick={() => onSelectConversation(conversation)}
                    >
                        <span className="reach-mail-avatar">{firstNonEmpty(conversation.initials, initialsFor(title))}</span>
                        <span className="reach-mail-row-main">
                            <span className="reach-mail-row-title">
                                <strong>{title}</strong>
                                <time>{firstNonEmpty(conversation.time, formatMailTime(conversation.timestamp))}</time>
                            </span>
                            <span className="reach-mail-row-subject" title={subject}>{subject}</span>
                            <span className="reach-mail-row-preview" title={preview}>{preview}</span>
                            {tag && <span className="reach-mail-tag">{tag}</span>}
                        </span>
                        {isUnread && (
                            <Circle className="reach-mail-unread-dot" size={9} fill="currentColor" aria-label="Unread" />
                        )}
                    </button>
                );
            })}
            {hasMore && (
                <div ref={loadMoreRef} className="reach-mail-load-more">
                    {loadMoreError && <span role="alert">More emails could not be loaded.</span>}
                    <button
                        type="button"
                        className="reach-mail-outline-action"
                        disabled={loading || loadingMore}
                        onClick={() => onLoadMore?.()}
                    >
                        {loadingMore ? 'Loading more emails…' : loadMoreError ? 'Try again' : 'Load more emails'}
                    </button>
                </div>
            )}
        </div>
    );
}
