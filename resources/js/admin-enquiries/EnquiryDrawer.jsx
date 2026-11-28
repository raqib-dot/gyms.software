import React, { useEffect, useRef, useState } from 'react';
import { Loader2, Mail, Send, StickyNote, X } from 'lucide-react';
import { Badge, ErrorState } from './parts';

const MAX_REPLY = 5000;

export default function EnquiryDrawer({ open, detail, loading, error, options, onClose, onReply, onUpdate }) {
    const [body, setBody] = useState('');
    const [isInternal, setIsInternal] = useState(false);
    const [sending, setSending] = useState(false);
    const [composerError, setComposerError] = useState('');
    const closeRef = useRef(null);

    const enquiry = detail?.enquiry;

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };

        document.addEventListener('keydown', onKeyDown);
        closeRef.current?.focus();

        return () => document.removeEventListener('keydown', onKeyDown);
    }, [open, onClose]);

    useEffect(() => {
        setBody('');
        setIsInternal(false);
        setComposerError('');
    }, [enquiry?.id]);

    if (!open) {
        return null;
    }

    const submitReply = async (event) => {
        event.preventDefault();

        const trimmed = body.trim();

        if (trimmed.length < 2) {
            setComposerError('Write something before sending.');
            return;
        }

        setSending(true);
        setComposerError('');

        try {
            await onReply(trimmed, isInternal);
            setBody('');
            setIsInternal(false);
        } catch (replyError) {
            setComposerError(replyError.message);
        } finally {
            setSending(false);
        }
    };

    const change = (patch) => {
        Promise.resolve(onUpdate(patch)).catch(() => {
            /* The page toast already reports the failure. */
        });
    };

    return (
        <div className="aeq-drawer-backdrop" onMouseDown={(event) => event.target === event.currentTarget && onClose()}>
            <aside className="aeq-drawer" role="dialog" aria-modal="true" aria-label="Enquiry detail">
                <header className="aeq-drawer-head">
                    <div>
                        <p className="aeq-drawer-ref">{enquiry?.reference || 'Enquiry'}</p>
                        <h2>{enquiry ? enquiry.name : 'Loading'}</h2>
                        {enquiry && (
                            <p className="aeq-drawer-sub">
                                {enquiry.topic.label} &middot; received {enquiry.createdAbsolute}
                            </p>
                        )}
                    </div>
                    <button type="button" className="aeq-icon-btn" onClick={onClose} ref={closeRef} aria-label="Close">
                        <X size={18} aria-hidden="true" />
                    </button>
                </header>

                {loading && (
                    <div className="aeq-drawer-loading">
                        <Loader2 size={18} className="aeq-spin" aria-hidden="true" />
                        Loading the enquiry
                    </div>
                )}

                {error !== '' && <ErrorState message={error} />}

                {enquiry && (
                    <div className="aeq-drawer-body">
                        <div className="aeq-drawer-controls">
                            <label className="aeq-select-field">
                                <span>Status</span>
                                <select
                                    value={enquiry.status.value}
                                    onChange={(event) => change({ status: event.target.value })}
                                >
                                    {(options.statuses || [])
                                        .filter((option) => option.value !== 'unassigned')
                                        .map((option) => (
                                            <option key={option.value} value={option.value}>
                                                {option.label}
                                            </option>
                                        ))}
                                </select>
                            </label>
                            <label className="aeq-select-field">
                                <span>Priority</span>
                                <select
                                    value={enquiry.priority.value}
                                    onChange={(event) => change({ priority: event.target.value })}
                                >
                                    {(options.priorities || []).map((option) => (
                                        <option key={option.value} value={option.value}>
                                            {option.label}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="aeq-select-field">
                                <span>Assigned to</span>
                                <select
                                    value={enquiry.assignee.id || 'unassigned'}
                                    onChange={(event) =>
                                        change({
                                            assigned_user_id:
                                                event.target.value === 'unassigned' ? null : Number(event.target.value),
                                        })
                                    }
                                >
                                    {(options.assignees || []).map((option) => (
                                        <option key={option.value} value={option.value}>
                                            {option.label}
                                        </option>
                                    ))}
                                </select>
                            </label>
                        </div>

                        <dl className="aeq-detail-list">
                            {(detail.details || []).map((row) => (
                                <div key={row.label}>
                                    <dt>{row.label}</dt>
                                    <dd>
                                        {row.label === 'Email' ? (
                                            <a href={`mailto:${row.value}`}>{row.value}</a>
                                        ) : (
                                            row.value
                                        )}
                                    </dd>
                                </div>
                            ))}
                        </dl>

                        <section className="aeq-thread">
                            <h3>Conversation</h3>
                            {(detail.conversation || []).length === 0 && (
                                <p className="aeq-thread-empty">
                                    {enquiry?.topic?.value === 'registration_waitlist'
                                        ? 'They asked to be emailed when registration opens. Reply below when it does.'
                                        : 'They did not write a message, only picked a topic. Reply below to start the conversation.'}
                                </p>
                            )}
                            {(detail.conversation || []).map((message) => (
                                <article
                                    className={`aeq-message${message.isStaffReply ? ' is-staff' : ''}`}
                                    key={message.id}
                                >
                                    <header>
                                        <span className="aeq-avatar" aria-hidden="true">
                                            {message.authorInitials}
                                        </span>
                                        <strong>{message.authorName}</strong>
                                        <time title={message.createdAbsolute}>{message.createdRelative}</time>
                                    </header>
                                    <p>{message.body}</p>
                                </article>
                            ))}
                        </section>

                        {(detail.internalNotes || []).length > 0 && (
                            <section className="aeq-thread aeq-notes">
                                <h3>
                                    <StickyNote size={15} aria-hidden="true" />
                                    Internal notes
                                </h3>
                                {detail.internalNotes.map((note) => (
                                    <article className="aeq-message is-note" key={note.id}>
                                        <header>
                                            <strong>{note.authorName}</strong>
                                            <time title={note.createdAbsolute}>{note.createdRelative}</time>
                                        </header>
                                        <p>{note.body}</p>
                                    </article>
                                ))}
                            </section>
                        )}

                        <form className="aeq-composer" onSubmit={submitReply}>
                            <div className="aeq-composer-head">
                                <h3>{isInternal ? 'Add an internal note' : 'Reply by email'}</h3>
                                <label className="aeq-switch">
                                    <input
                                        type="checkbox"
                                        checked={isInternal}
                                        onChange={(event) => setIsInternal(event.target.checked)}
                                    />
                                    Internal note only
                                </label>
                            </div>

                            <textarea
                                value={body}
                                maxLength={MAX_REPLY}
                                onChange={(event) => setBody(event.target.value)}
                                rows={5}
                                placeholder={
                                    isInternal
                                        ? 'Only other admins will see this.'
                                        : `This is emailed to ${enquiry.email}.`
                                }
                            />

                            {composerError !== '' && <p className="aeq-composer-error">{composerError}</p>}

                            <div className="aeq-composer-foot">
                                <span className="aeq-composer-hint">
                                    {isInternal ? (
                                        <>
                                            <StickyNote size={13} aria-hidden="true" />
                                            Not sent to anyone
                                        </>
                                    ) : (
                                        <>
                                            <Mail size={13} aria-hidden="true" />
                                            Goes to {enquiry.email}
                                        </>
                                    )}
                                </span>
                                <button type="submit" className="aeq-btn aeq-btn-primary" disabled={sending}>
                                    {sending ? (
                                        <Loader2 size={15} className="aeq-spin" aria-hidden="true" />
                                    ) : (
                                        <Send size={15} aria-hidden="true" />
                                    )}
                                    {isInternal ? 'Save note' : 'Send reply'}
                                </button>
                            </div>
                        </form>

                        <p className="aeq-drawer-footnote">
                            <Badge tone={enquiry.status.tone}>{enquiry.status.label}</Badge>
                            {enquiry.lastReplyRelative}
                        </p>
                    </div>
                )}
            </aside>
        </div>
    );
}
