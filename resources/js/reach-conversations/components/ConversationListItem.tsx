import React, { memo } from 'react';
import { ChevronRight, Dot } from 'lucide-react';
import type { ConversationSummary } from '../types';
import {
    cn,
    formatRelativeTimestamp,
    getConversationSnippet,
    getInitials,
} from '../utils';

interface ConversationListItemProps {
    conversation: ConversationSummary;
    selected: boolean;
    onSelect: (conversation: ConversationSummary) => void;
}

export const ConversationListItem = memo(function ConversationListItem({
    conversation,
    selected,
    onSelect,
}: ConversationListItemProps): JSX.Element {
    const snippet = getConversationSnippet(conversation);

    return (
        <div
            role="button"
            tabIndex={0}
            onClick={() => onSelect(conversation)}
            onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') onSelect(conversation); }}
            className={cn('app-thread min-h-11', selected ? 'is-active' : '', conversation.unreadCount > 0 ? 'is-unread' : '')}
            aria-pressed={selected}
        >
            <div className="app-thread-avatar">
                {getInitials(conversation.name)}
            </div>
            <div className="app-thread-body">
                <div className="app-thread-row">
                    <span className="app-thread-name">{conversation.name}</span>
                    <span className="app-thread-time">{formatRelativeTimestamp(conversation.timestamp)}</span>
                </div>
                <div className="app-thread-preview">{snippet}</div>
                {conversation.hasEvents && (
                    <div className="app-thread-tags">
                        <span className="app-thread-tag">Events</span>
                    </div>
                )}
            </div>
            <div className="app-thread-meta">
                {conversation.unreadCount > 0 && (
                    <span className="app-thread-badge">{conversation.unreadCount}</span>
                )}
            </div>
        </div>
    );
});
