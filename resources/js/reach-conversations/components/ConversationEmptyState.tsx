import React from 'react';
import { Inbox } from 'lucide-react';

interface ConversationEmptyStateProps {
    compact?: boolean;
}

export function ConversationEmptyState({
    compact = false,
}: ConversationEmptyStateProps): JSX.Element {
    return (
        <div className="app-empty">
            <p className="app-empty-title">Select a conversation</p>
            <p className="app-empty-sub">
                {compact
                    ? 'Pick a thread from the list to continue.'
                    : 'Choose a conversation from the left to view the full history, attachments, and reply tools.'}
            </p>
        </div>
    );
}
