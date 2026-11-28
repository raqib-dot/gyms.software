import React from 'react';
import type { ConversationSummary } from '../types';
import { ConversationEmptyState } from './ConversationEmptyState';
import { ConversationThreadHeader } from './ConversationThreadHeader';
import { MessageCard } from './MessageCard';
import { ReplyComposer } from './ReplyComposer';

interface ConversationThreadPaneProps {
    conversation: ConversationSummary | null;
    loadingThread: boolean;
    replyAction?: string | null;
    replySubject?: string | null;
    isMobile: boolean;
    onBack: () => void;
}

function ThreadLoadingState(): JSX.Element {
    return (
        <div className="space-y-3 px-4 py-6 sm:px-6">
            {Array.from({ length: 3 }).map((_, index) => (
                <div
                    key={`thread-loading-${index}`}
                    className="rounded-xl border border-neutral-200 bg-neutral-50 px-5 py-5 dark:border-neutral-800 dark:bg-neutral-900"
                >
                    <div className="h-4 w-40 animate-pulse rounded-full bg-neutral-200 dark:bg-neutral-700" />
                    <div className="mt-3 h-3.5 w-32 animate-pulse rounded-full bg-neutral-100 dark:bg-neutral-800" />
                    <div className="mt-4 space-y-2">
                        <div className="h-3.5 w-full animate-pulse rounded-full bg-neutral-100 dark:bg-neutral-800" />
                        <div className="h-3.5 w-4/5 animate-pulse rounded-full bg-neutral-100 dark:bg-neutral-800" />
                        <div className="h-3.5 w-3/5 animate-pulse rounded-full bg-neutral-100 dark:bg-neutral-800" />
                    </div>
                </div>
            ))}
        </div>
    );
}

export function ConversationThreadPane({
    conversation,
    loadingThread,
    replyAction,
    replySubject,
    isMobile,
    onBack,
}: ConversationThreadPaneProps): JSX.Element {
    if (!conversation && !loadingThread) {
        return (
            <section className="app-inbox-pane bg-gradient-to-br from-amber-50/80 via-white to-orange-100/70 dark:from-neutral-950 dark:via-neutral-950 dark:to-neutral-900">
                <ConversationEmptyState compact={isMobile} />
            </section>
        );
    }

    return (
        <section
            className="app-inbox-pane bg-gradient-to-br from-amber-50/80 via-white to-orange-100/70 dark:from-neutral-950 dark:via-neutral-950 dark:to-neutral-900"
            style={{ display: 'flex', flexDirection: 'column', height: '100%', minHeight: 0 }}
        >
            {conversation && (
                <ConversationThreadHeader
                    conversation={conversation}
                    isMobile={isMobile}
                    onBack={onBack}
                />
            )}

            <div className="app-conv-body" style={{ overflowY: 'auto', flex: 1, minHeight: 0 }}>
                <h2 className="sr-only">Message history</h2>
                {loadingThread ? (
                    <ThreadLoadingState />
                ) : (
                    <>
                        {conversation?.messages && conversation.messages.length > 0 ? (
                            conversation.messages.map((message) => (
                                <MessageCard
                                    key={message.id}
                                    message={message}
                                />
                            ))
                        ) : (
                            <ConversationEmptyState compact={isMobile} />
                        )}
                    </>
                )}
            </div>

            <ReplyComposer
                conversation={conversation}
                replyAction={replyAction}
                replySubject={replySubject}
                isMobile={isMobile}
            />
        </section>
    );
}
