import React from 'react';
import { Mail, RefreshCcw } from 'lucide-react';
import type { ConversationScope, ConversationSummary } from '../types';
import { cn } from '../utils';

interface ConversationsToolbarProps {
    scope: ConversationScope;
    selectedConversation: ConversationSummary | null;
    onRefresh: () => Promise<void>;
    isRefreshing: boolean;
}

export function ConversationsToolbar({
    scope,
    selectedConversation,
    onRefresh,
    isRefreshing,
}: ConversationsToolbarProps): JSX.Element {
    return (
        <div className="app-conv-head" style={{ borderBottom: '1px solid #e5e7eb', background: 'white', padding: '14px 18px' }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 12, flex: 1, minWidth: 0 }}>
                <div className="app-member-avatar" style={{ width: 40, height: 40 }}>
                    <Mail className="h-5 w-5" />
                </div>
                <div style={{ minWidth: 0 }}>
                    <div className="app-conv-name" style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                        Conversations
                        <span className="app-pill app-pill-good" style={{ fontSize: 11 }}>
                            {scope === 'admin' ? 'Admin' : 'Gym Owner'}
                        </span>
                    </div>
                    <div className="app-conv-meta">
                        {selectedConversation
                            ? `Viewing · ${selectedConversation.name}`
                            : 'Manage replies, events, and member conversations.'}
                    </div>
                </div>
            </div>

            <div className="app-conv-actions">
                <button
                    type="button"
                    onClick={() => void onRefresh()}
                    className="app-btn app-btn-secondary"
                    aria-label="Refresh conversations inbox"
                >
                    <RefreshCcw className={cn('h-4 w-4', isRefreshing && 'animate-spin')} />
                    Refresh
                </button>
            </div>
        </div>
    );
}
