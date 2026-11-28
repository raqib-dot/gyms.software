import React, { useMemo, useRef } from 'react';
import {
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Clock,
    Download,
    FileText,
    Forward,
    Link,
    MailOpen,
    MoreHorizontal,
    Paperclip,
    Reply,
    RotateCcw,
    Smile,
    Star,
    Trash2,
    Type,
} from 'lucide-react';
import { EmailPreview } from './EmailPreview';
import type { ReachMailAttachment, ReachMailConversationSummary, ReachMailWorkspacePayload } from '../types';
import { firstNonEmpty, formatAttachmentSize, formatMailTime, initialsFor } from '../utils';

interface ConversationDetailPanelProps {
    conversation: ReachMailConversationSummary | null;
    payload: ReachMailWorkspacePayload;
    loading?: boolean;
    isSendingReply?: boolean;
    onSendReply?: (
        conversation: ReachMailConversationSummary,
        payload: { body: string; body_html?: string; internal_note?: boolean; attachments?: File[] },
    ) => Promise<void>;
    onMarkConversationUnread?: (conversation: ReachMailConversationSummary) => void;
    onDeleteConversation?: (conversation: ReachMailConversationSummary) => Promise<void>;
    onRestoreConversation?: (conversation: ReachMailConversationSummary) => Promise<void>;
    onForceDeleteConversation?: (conversation: ReachMailConversationSummary) => Promise<void>;
    isDeletingConversation?: boolean;
    isRestoringConversation?: boolean;
    isForceDeletingConversation?: boolean;
}

function AttachmentCard({ attachment }: { attachment: ReachMailAttachment }): JSX.Element {
    return (
        <a className="reach-mail-attachment" href={attachment.downloadUrl || '#'} aria-label={`Open ${attachment.filename}`}>
            <FileText size={19} aria-hidden="true" />
            <span>
                <strong>{attachment.filename}</strong>
                <em>{formatAttachmentSize(attachment.size)}</em>
            </span>
            <Download size={16} aria-label="Download attachment" />
        </a>
    );
}

function showToast(message: string, tone: 'success' | 'error' = 'success'): void {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    toast.style.cssText = [
        'border-radius:10px',
        'box-shadow:0 18px 40px rgba(15,23,42,.18)',
        'color:#fff',
        `background:${tone === 'error' ? '#dc2626' : '#059669'}`,
        'padding:12px 14px',
        'font-size:13px',
        'font-weight:700',
        'max-width:320px',
    ].join(';');
    container.appendChild(toast);
    window.setTimeout(() => toast.remove(), 4200);
}

export function ConversationDetailPanel({
    conversation,
    payload,
    loading = false,
    isSendingReply = false,
    onSendReply,
    onMarkConversationUnread,
    onDeleteConversation,
    onRestoreConversation,
    onForceDeleteConversation,
    isDeletingConversation = false,
    isRestoringConversation = false,
    isForceDeletingConversation = false,
}: ConversationDetailPanelProps): JSX.Element {
    const replyInputRef = useRef<HTMLTextAreaElement | null>(null);
    const [replyBody, setReplyBody] = React.useState('');
    const [isInternalNote, setIsInternalNote] = React.useState(false);
    const latestMessage = conversation?.messages?.[conversation.messages.length - 1] || null;
    const title = firstNonEmpty(conversation?.subject, latestMessage?.subject, 'Select a conversation');
    const customer = firstNonEmpty(conversation?.customer, conversation?.name, latestMessage?.senderName, 'Unknown sender');
    const senderEmail = firstNonEmpty(conversation?.email, latestMessage?.senderEmail);
    const recipientEmail = firstNonEmpty(conversation?.recipientEmail, latestMessage?.toEmail);
    const priority = firstNonEmpty(conversation?.priority, 'medium');
    const status = firstNonEmpty(conversation?.status, 'open');
    const displayTimestamp = firstNonEmpty(formatMailTime(conversation?.timestamp || latestMessage?.timestamp), conversation?.time);
    const replyAction = payload.conversation.routes.reply || '';
    const attachments = useMemo(() => (
        conversation?.messages?.flatMap((message) => message.attachments || []) || []
    ), [conversation]);
    const isDeleted = Boolean(conversation?.isDeleted || conversation?.deletedAt || conversation?.folder === 'deleted');
    const isConversationActionBusy = isDeletingConversation || isRestoringConversation || isForceDeletingConversation;
    const canSendReply = Boolean(conversation) && !isDeleted && replyBody.trim() !== '' && !isSendingReply;

    const focusReply = () => {
        replyInputRef.current?.focus();
    };

    const handleReplySubmit = async (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (!conversation || !canSendReply || !onSendReply) {
            return;
        }

        try {
            await onSendReply(conversation, {
                body: replyBody,
                body_html: replyBody
                    .split(/\n{2,}/)
                    .map((part) => `<p>${part.replace(/\n/g, '<br />')}</p>`)
                    .join(''),
                internal_note: isInternalNote,
                attachments: [],
            });
            setReplyBody('');
            showToast(isInternalNote ? 'Internal note saved.' : 'Reply sent.');
        } catch (error) {
            showToast(error instanceof Error ? error.message : 'We could not send that reply.', 'error');
        }
    };

    const handleDeleteConversation = async () => {
        if (!conversation || !onDeleteConversation || isConversationActionBusy) {
            return;
        }

        try {
            await onDeleteConversation(conversation);
            showToast('Conversation moved to Deleted.');
        } catch (error) {
            showToast(error instanceof Error ? error.message : 'We could not move that conversation to Deleted.', 'error');
        }
    };

    const handleRestoreConversation = async () => {
        if (!conversation || !onRestoreConversation || isConversationActionBusy) {
            return;
        }

        try {
            await onRestoreConversation(conversation);
            showToast('Conversation restored.');
        } catch (error) {
            showToast(error instanceof Error ? error.message : 'We could not restore that conversation.', 'error');
        }
    };

    const handleForceDeleteConversation = async () => {
        if (!conversation || !onForceDeleteConversation || isConversationActionBusy) {
            return;
        }

        if (!window.confirm('Permanently delete this conversation? This cannot be undone.')) {
            return;
        }

        try {
            await onForceDeleteConversation(conversation);
            showToast('Conversation permanently deleted.');
        } catch (error) {
            showToast(error instanceof Error ? error.message : 'We could not permanently delete that conversation.', 'error');
        }
    };

    if (loading) {
        return (
            <section className="reach-mail-detail" aria-label="Conversation Detail">
                <div className="reach-mail-detail-header">
                    <div className="h-5 w-56 animate-pulse rounded-full bg-neutral-200 dark:bg-neutral-800" />
                    <div className="h-8 w-32 animate-pulse rounded-full bg-neutral-200 dark:bg-neutral-800" />
                </div>
                <div className="reach-mail-detail-scroll">
                    <div className="reach-mail-message-card">
                        <div className="h-4 w-44 animate-pulse rounded-full bg-neutral-200 dark:bg-neutral-800" />
                        <div className="mt-4 h-3 w-full animate-pulse rounded-full bg-neutral-100 dark:bg-neutral-800" />
                        <div className="mt-2 h-3 w-4/5 animate-pulse rounded-full bg-neutral-100 dark:bg-neutral-800" />
                        <div className="mt-2 h-3 w-3/5 animate-pulse rounded-full bg-neutral-100 dark:bg-neutral-800" />
                    </div>
                </div>
            </section>
        );
    }

    if (!conversation) {
        return (
            <section className="reach-mail-detail" aria-label="Conversation Detail">
                <div className="reach-mail-detail-scroll">
                    <div className="reach-mail-empty reach-mail-empty-large">
                        <strong>No conversations yet</strong>
                        <span>When this folder has messages, the selected email appears here.</span>
                    </div>
                </div>
            </section>
        );
    }

    return (
        <section className="reach-mail-detail" aria-label="Conversation Detail">
            <header className="reach-mail-detail-header">
                <div className="reach-mail-detail-header-top">
                    <div className="reach-mail-detail-title">
                        <h2 title={title}>{title}</h2>
                        <span className="reach-mail-detail-badges">
                            {conversation.folder && <span className="reach-mail-folder-pill">{conversation.folder}</span>}
                            <span className="reach-mail-priority-pill">{priority}</span>
                            <span className="reach-mail-status-pill">{status}</span>
                        </span>
                    </div>
                    <div className="reach-mail-detail-actions">
                        <button type="button" aria-label="Star conversation"><Star size={17} /></button>
                        <button type="button" aria-label="Snooze conversation"><Clock size={17} /></button>
                        {!isDeleted && onMarkConversationUnread && (
                            <button
                                type="button"
                                aria-label="Mark as unread"
                                title="Mark as unread"
                                onClick={() => {
                                    onMarkConversationUnread(conversation);
                                    showToast('Conversation marked as unread.');
                                }}
                            >
                                <MailOpen size={17} />
                            </button>
                        )}
                        {!isDeleted && (
                            <button
                                type="button"
                                aria-label="Move conversation to Deleted"
                                disabled={isDeletingConversation}
                                onClick={() => void handleDeleteConversation()}
                            >
                                <Trash2 size={17} />
                            </button>
                        )}
                        <button type="button" aria-label="More actions"><MoreHorizontal size={17} /></button>
                        <button type="button" aria-label="Previous conversation"><ChevronLeft size={17} /></button>
                        <button type="button" aria-label="Next conversation"><ChevronRight size={17} /></button>
                    </div>
                </div>

                <div className="reach-mail-sender-block">
                    <span className="reach-mail-avatar">{firstNonEmpty(conversation.initials, initialsFor(customer))}</span>
                    <div>
                        <strong>{customer} {senderEmail && <em>&lt;{senderEmail}&gt;</em>}</strong>
                        {recipientEmail && <span>To: {recipientEmail}</span>}
                        <button type="button">Show details</button>
                    </div>
                    <time>{displayTimestamp}</time>
                </div>

                {!isDeleted && (
                    <div className="reach-mail-message-actions">
                        <button type="button" onClick={focusReply}><Reply size={15} /> Reply</button>
                        <button type="button" onClick={focusReply}><Reply size={15} /> Reply All</button>
                        <button type="button" onClick={focusReply}><Forward size={15} /> Forward</button>
                    </div>
                )}
            </header>

            <div className="reach-mail-detail-scroll">
                {isDeleted && (
                    <div className="reach-mail-deleted-banner" role="status">
                        <span>This conversation is in Deleted.</span>
                        <div>
                            <button type="button" onClick={() => void handleRestoreConversation()} disabled={isRestoringConversation}>
                                <RotateCcw size={15} aria-hidden="true" />
                                Restore
                            </button>
                            <button type="button" onClick={() => void handleForceDeleteConversation()} disabled={isForceDeletingConversation}>
                                <Trash2 size={15} aria-hidden="true" />
                                Delete forever
                            </button>
                        </div>
                    </div>
                )}

                {(conversation.messages || []).map((message) => (
                    <article className="reach-mail-message-card reach-mail-email-card" key={message.id}>
                        <div className="reach-mail-message-from">
                            <span className="reach-mail-avatar">{initialsFor(message.senderName || message.senderEmail || customer)}</span>
                            <div>
                                <strong>{firstNonEmpty(message.senderName, message.senderEmail, customer)}</strong>
                                {message.senderEmail && <span>{message.senderEmail}</span>}
                            </div>
                            <time>{formatMailTime(message.timestamp)}</time>
                        </div>
                        <EmailPreview
                            messageId={message.id}
                            html={message.htmlBody}
                            text={message.body}
                            subject={firstNonEmpty(message.subject, title)}
                        />
                    </article>
                ))}

                <div className="reach-mail-attachments">
                    <h3>Attachments ({attachments.length})</h3>
                    <div>
                        {attachments.map((attachment) => (
                            <AttachmentCard key={attachment.id} attachment={attachment} />
                        ))}
                    </div>
                </div>

                {isDeleted ? (
                    <div className="reach-mail-quick-reply reach-mail-quick-reply-disabled">
                        <strong>Restore this conversation before replying.</strong>
                        <button type="button" onClick={() => void handleRestoreConversation()} disabled={isRestoringConversation}>
                            <RotateCcw size={15} aria-hidden="true" />
                            Restore
                        </button>
                    </div>
                ) : (
                    <form className="reach-mail-quick-reply" method="POST" action={replyAction || '#'} onSubmit={(event) => void handleReplySubmit(event)}>
                        <input type="hidden" name="_token" value={payload.csrfToken || ''} />
                        <input type="hidden" name="subject" value={payload.conversation.replySubject || `Re: ${title}`} />
                        <div className="reach-mail-tabs">
                            <button type="button" className={!isInternalNote ? 'is-active' : ''} onClick={() => setIsInternalNote(false)}>Quick Reply</button>
                            <button type="button" className={isInternalNote ? 'is-active' : ''} onClick={() => setIsInternalNote(true)}>Internal Note</button>
                        </div>
                        <textarea
                            ref={replyInputRef}
                            name="body"
                            value={replyBody}
                            onChange={(event) => setReplyBody(event.target.value)}
                            placeholder={isInternalNote ? 'Write an internal note...' : 'Write your reply...'}
                        />
                        <div className="reach-mail-reply-actions">
                            <div className="reach-mail-reply-toolbar" aria-label="Reply formatting tools">
                                <button type="button" aria-label="Formatting"><Type size={15} /></button>
                                <button type="button" aria-label="Emoji"><Smile size={15} /></button>
                                <button type="button" aria-label="Attach file"><Paperclip size={15} /></button>
                                <button type="button" aria-label="Insert link"><Link size={15} /></button>
                                <button type="button" aria-label="More reply actions"><MoreHorizontal size={15} /></button>
                            </div>
                            <button type="submit" disabled={!canSendReply}>
                                {isSendingReply ? 'Sending...' : isInternalNote ? 'Save Note' : 'Send Reply'} <ChevronDown size={15} aria-hidden="true" />
                            </button>
                        </div>
                    </form>
                )}
            </div>
        </section>
    );
}
