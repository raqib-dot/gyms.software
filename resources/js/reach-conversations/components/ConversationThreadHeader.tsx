import React from 'react';
import { ArrowLeft, Circle, Clock3, ExternalLink, MailOpen, MessagesSquare, Tag } from 'lucide-react';
import type { ConversationSummary } from '../types';
import { cn, formatAddress, formatAddressList, formatLongTimestamp, getInitials } from '../utils';

interface ConversationThreadHeaderProps {
    conversation: ConversationSummary;
    isMobile: boolean;
    onBack: () => void;
}

export function ConversationThreadHeader({
    conversation,
    isMobile,
    onBack,
}: ConversationThreadHeaderProps): JSX.Element {
    const messageCount = conversation.messages?.length ?? 0;
    const latestMessage = conversation.messages?.[conversation.messages.length - 1] ?? null;
    const fromLabel = formatAddress(latestMessage ? {
        name: latestMessage.senderName,
        email: latestMessage.senderEmail || conversation.email || conversation.recipientEmail || '',
    } : {
        name: conversation.name,
        email: conversation.email || conversation.recipientEmail || '',
    });
    const toLabel = latestMessage && latestMessage.toAddresses.length > 0
        ? formatAddressList(latestMessage.toAddresses)
        : formatAddress({
            name: null,
            email: conversation.recipientEmail || conversation.email || '',
        });
    const detailCardClassName = 'rounded-xl border border-neutral-200 bg-neutral-50 px-4 py-3 dark:border-neutral-700 dark:bg-neutral-900/60';
    const headerColumns = isMobile ? 'auto 44px minmax(0,1fr)' : '44px minmax(0,1fr) auto';

    return (
        <header
            className="app-conv-head sticky top-0 z-20 bg-gradient-to-r from-amber-50 via-white to-orange-100 backdrop-blur dark:from-neutral-950 dark:via-neutral-950 dark:to-neutral-900"
            style={{ gridTemplateColumns: headerColumns }}
        >
            {isMobile && (
                <button
                    type="button"
                    onClick={onBack}
                    className="app-btn app-btn-secondary"
                    style={{ padding: 8 }}
                    aria-label="Back to conversations"
                >
                    <ArrowLeft className="h-4 w-4" />
                </button>
            )}

            <div className="app-member-avatar" style={{ width: 44, height: 44, fontSize: 13 }}>
                {getInitials(conversation.name)}
            </div>

            <div style={{ minWidth: 0, flex: 1 }}>
                <div className="app-conv-name">{conversation.name}</div>
                <div className="app-conv-meta">
                    <span>{fromLabel}</span>
                    <span className="app-conv-meta-dot" />
                    <span>
                        <Circle
                            className={cn(
                                'mr-1 h-2 w-2 fill-current',
                                conversation.isOpen ? 'text-emerald-500' : 'text-neutral-400',
                            )}
                            style={{ display: 'inline' }}
                        />
                        {conversation.isOpen ? 'Open' : 'Resolved'}
                    </span>
                    {conversation.hasEvents && (
                        <>
                            <span className="app-conv-meta-dot" />
                            <span>Events</span>
                        </>
                    )}
                </div>
                <div style={{ fontSize: 12, color: '#6b7280', marginTop: 2 }}>
                    {conversation.subject || 'No subject line'} - {formatLongTimestamp(conversation.timestamp)}
                </div>
            </div>

            {!isMobile && (
                <div className="app-conv-actions">
                    {conversation.displayRoute && (
                        <a
                            href={conversation.displayRoute}
                            className="app-btn app-btn-secondary"
                        >
                            <ExternalLink className="h-4 w-4" />
                            Open route
                        </a>
                    )}
                    <span className="app-btn app-btn-secondary" style={{ pointerEvents: 'none' }}>
                        <MailOpen className="h-4 w-4" />
                        {conversation.unreadCount > 0 ? `${conversation.unreadCount} unread` : 'Up to date'}
                    </span>
                </div>
            )}

            <div className="col-span-full grid gap-3 pt-3 sm:grid-cols-2">
                <section className={detailCardClassName} aria-label="Conversation details">
                    <div className="mb-2 flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">
                        <Tag className="h-3.5 w-3.5" />
                        Conversation details
                    </div>
                    <dl className="grid gap-2 text-sm">
                        <div className="grid gap-1 sm:grid-cols-[3rem_minmax(0,1fr)]">
                            <dt className="text-xs font-semibold uppercase tracking-wide text-neutral-400">From</dt>
                            <dd className="min-w-0 break-words text-neutral-700 dark:text-neutral-200">{fromLabel}</dd>
                        </div>
                        <div className="grid gap-1 sm:grid-cols-[3rem_minmax(0,1fr)]">
                            <dt className="text-xs font-semibold uppercase tracking-wide text-neutral-400">To</dt>
                            <dd className="min-w-0 break-words text-neutral-700 dark:text-neutral-200">{toLabel}</dd>
                        </div>
                    </dl>
                </section>

                <section className={detailCardClassName} aria-label="Message history">
                    <div className="mb-2 flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">
                        <MessagesSquare className="h-3.5 w-3.5" />
                        Message history
                    </div>
                    <div className="flex flex-wrap items-center gap-2 text-sm text-neutral-700 dark:text-neutral-200">
                        <span className="inline-flex items-center gap-1 rounded-lg bg-white px-2 py-1 text-xs font-semibold text-neutral-600 dark:bg-neutral-950 dark:text-neutral-300">
                            <MessagesSquare className="h-3.5 w-3.5" />
                            {messageCount} {messageCount === 1 ? 'message' : 'messages'}
                        </span>
                        <span className="inline-flex items-center gap-1 rounded-lg bg-white px-2 py-1 text-xs font-semibold text-neutral-600 dark:bg-neutral-950 dark:text-neutral-300">
                            <Clock3 className="h-3.5 w-3.5" />
                            {formatLongTimestamp(conversation.timestamp) || 'No timestamp'}
                        </span>
                    </div>
                </section>
            </div>

            {isMobile && (
                <div className="app-conv-actions col-span-full">
                    {conversation.displayRoute && (
                        <a
                            href={conversation.displayRoute}
                            className="app-btn app-btn-secondary"
                        >
                            <ExternalLink className="h-4 w-4" />
                            Open route
                        </a>
                    )}
                    <span className="app-btn app-btn-secondary" style={{ pointerEvents: 'none' }}>
                        <MailOpen className="h-4 w-4" />
                        {conversation.unreadCount > 0 ? `${conversation.unreadCount} unread` : 'Up to date'}
                    </span>
                </div>
            )}
        </header>
    );
}
