import React, { useMemo, useRef, useState } from 'react';
import { ArrowUp, Paperclip, X } from 'lucide-react';
import type { ConversationSummary } from '../types';
import { cn } from '../utils';
import { useAutoResizeTextarea } from '../hooks/useAutoResizeTextarea';

interface ReplyComposerProps {
    conversation: ConversationSummary | null;
    replyAction?: string | null;
    replySubject?: string | null;
    isMobile: boolean;
}

export function ReplyComposer({
    conversation,
    replyAction,
    replySubject,
    isMobile,
}: ReplyComposerProps): JSX.Element {
    const fileInputRef = useRef<HTMLInputElement | null>(null);
    const textareaRef = useRef<HTMLTextAreaElement | null>(null);
    const [body, setBody] = useState('');
    const [attachmentKey, setAttachmentKey] = useState(0);
    const [attachments, setAttachments] = useState<File[]>([]);
    const [isSubmitting, setIsSubmitting] = useState(false);
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
    const effectiveReplySubject = replySubject || conversation?.subject || '';
    const canSend = body.trim() !== '' && Boolean(conversation) && Boolean(replyAction) && !isSubmitting;
    const routingEmail = conversation?.recipientEmail ?? null;

    useAutoResizeTextarea(textareaRef.current, body);

    const attachmentLabel = useMemo(() => {
        if (attachments.length === 0) {
            return 'Attach files';
        }

        return `${attachments.length} file${attachments.length === 1 ? '' : 's'} ready`;
    }, [attachments]);

    return (
        <div
            className={cn(
                'app-composer sticky bottom-0 z-20 bg-gradient-to-r from-amber-50 via-white to-orange-100 dark:from-neutral-950 dark:via-neutral-950 dark:to-neutral-900',
                isMobile ? 'pb-[max(14px,env(safe-area-inset-bottom))]' : '',
            )}
        >
            <div className="app-composer-tabs">
                <button type="button" className="app-composer-tab is-active">
                    Reply
                </button>
            </div>
            <div className="app-composer-area">
                {(effectiveReplySubject || routingEmail) && (
                    <div style={{ padding: '8px 12px 0', fontSize: 12, color: '#6b7280', display: 'flex', alignItems: 'center', justifyContent: 'space-between' }}>
                        <span>
                            Replying as{' '}
                            {routingEmail ? (
                                <code style={{ fontFamily: 'monospace', fontWeight: 600 }}>{routingEmail}</code>
                            ) : (
                                'Reach inbox'
                            )}
                            {effectiveReplySubject && <> - {effectiveReplySubject}</>}
                        </span>
                        {attachments.length > 0 && (
                            <button
                                type="button"
                                onClick={() => {
                                    setAttachments([]);
                                    setAttachmentKey((currentValue) => currentValue + 1);
                                }}
                                className="app-btn app-btn-secondary"
                                style={{ fontSize: 11, padding: '2px 8px' }}
                            >
                                <X className="h-3 w-3" />
                                Clear
                            </button>
                        )}
                    </div>
                )}

                <form
                    action={replyAction || '#'}
                    method="POST"
                    encType="multipart/form-data"
                    onSubmit={(event) => {
                        if (!canSend) {
                            event.preventDefault();
                            return;
                        }
                        setIsSubmitting(true);
                    }}
                >
                    <input type="hidden" name="_token" value={csrfToken} />
                    <input type="hidden" name="subject" value={effectiveReplySubject} />

                    <textarea
                        ref={textareaRef}
                        name="body"
                        value={body}
                        onChange={(event) => setBody(event.target.value)}
                        onKeyDown={(event) => {
                            if ((event.metaKey || event.ctrlKey) && event.key === 'Enter' && canSend) {
                                event.currentTarget.form?.requestSubmit();
                            }
                        }}
                        placeholder={conversation ? `Reply to ${conversation.name}...` : 'Select a conversation to start replying.'}
                        disabled={!conversation || !replyAction}
                        className="app-composer-input"
                        style={{ minHeight: 80 }}
                    />

                    {attachments.length > 0 && (
                        <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6, padding: '0 12px 6px' }}>
                            {attachments.map((file) => (
                                <div
                                    key={`${file.name}-${file.lastModified}`}
                                    style={{ display: 'inline-flex', alignItems: 'center', gap: 4, fontSize: 11, color: '#374151', background: '#f3f4f6', borderRadius: 6, padding: '2px 8px' }}
                                >
                                    <Paperclip className="h-3 w-3" />
                                    <span style={{ maxWidth: '12rem', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{file.name}</span>
                                </div>
                            ))}
                        </div>
                    )}

                    <div className="app-composer-foot">
                        <div className="app-composer-tools">
                            <input
                                key={attachmentKey}
                                ref={fileInputRef}
                                type="file"
                                name="attachments[]"
                                multiple
                                className="hidden"
                                onChange={(event) => {
                                    setAttachments(Array.from(event.target.files ?? []));
                                }}
                            />
                            <button
                                type="button"
                                className="app-composer-tool"
                                onClick={() => fileInputRef.current?.click()}
                                disabled={!conversation || !replyAction}
                                title={attachmentLabel}
                                aria-label={attachmentLabel}
                            >
                                <Paperclip className="h-4 w-4" />
                            </button>
                        </div>
                        <div className="app-composer-actions">
                            <button
                                type="submit"
                                disabled={!canSend}
                                className="app-btn app-btn-primary"
                                aria-label="Send reply"
                            >
                                <ArrowUp className="h-4 w-4" />
                                {isSubmitting ? 'Sending...' : 'Send reply'}
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    );
}
