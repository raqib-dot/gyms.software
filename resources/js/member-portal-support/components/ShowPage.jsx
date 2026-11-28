import React, { useCallback, useRef, useState } from 'react';
import Icon from '../../member-dashboard/icons';
import { AccountPanel, Badge } from './bits';

function Attachment({ attachment }) {
    const label = attachment.size ? `${attachment.name} (${attachment.size})` : attachment.name;

    if (!attachment.url) {
        return <span className="mps-attachment">{label}</span>;
    }

    return (
        <a className="mps-attachment" href={attachment.url} target="_blank" rel="noreferrer">
            <Icon name="paperclip" size={13} />
            {label}
        </a>
    );
}

function Message({ message }) {
    return (
        <article className={`mps-message${message.is_staff ? ' is-staff' : ' is-member'}`} data-testid="member-support-message">
            <span className={`mpd-avatar mps-message-avatar${message.is_staff ? ' is-staff' : ''}`}>
                {message.author.initials}
            </span>
            <div className="mps-message-body">
                <div className="mps-message-meta">
                    <strong>{message.author.name}</strong>
                    <span className="mps-badge is-plain">{message.author.role_label}</span>
                    <span className="mps-message-when" title={message.sent_label ?? undefined}>{message.sent_relative}</span>
                </div>
                <p>{message.body}</p>
                {message.attachments.length > 0 && (
                    <div className="mps-attachments">
                        {message.attachments.map((attachment, index) => (
                            <Attachment key={`${attachment.name}-${index}`} attachment={attachment} />
                        ))}
                    </div>
                )}
            </div>
        </article>
    );
}

export default function ShowPage({ payload, onToast }) {
    const { account, actions, t } = payload;

    const [caseData, setCaseData] = useState(payload.case);
    const [conversation, setConversation] = useState(payload.conversation);
    const [composer, setComposer] = useState(payload.composer);
    const [reply, setReply] = useState('');
    const [files, setFiles] = useState([]);
    const [busy, setBusy] = useState(null);
    const fileInputRef = useRef(null);

    const applyPayload = useCallback((data) => {
        if (data?.case) setCaseData(data.case);
        if (data?.conversation) setConversation(data.conversation);
        if (data?.composer) setComposer(data.composer);
    }, []);

    const post = useCallback(async (path, busyKey, body) => {
        setBusy(busyKey);
        try {
            const headers = {
                'X-CSRF-TOKEN': payload.csrf,
                'X-Requested-With': 'XMLHttpRequest',
                Accept: 'application/json',
            };

            const response = await fetch(path, {
                method: 'POST',
                credentials: 'same-origin',
                headers: body instanceof FormData ? headers : { ...headers, 'Content-Type': 'application/json' },
                body: body instanceof FormData ? body : '{}',
            });

            const data = await response.json().catch(() => null);

            if (!response.ok) {
                onToast({ kind: 'error', text: data?.message ?? data?.errors?.message?.[0] ?? t.error_generic });

                return false;
            }

            applyPayload(data?.payload);
            if (data?.message) {
                onToast({ kind: 'success', text: data.message });
            }

            return true;
        } catch {
            onToast({ kind: 'error', text: t.error_generic });

            return false;
        } finally {
            setBusy(null);
        }
    }, [payload.csrf, onToast, t, applyPayload]);

    const sendReply = useCallback(async (event) => {
        event.preventDefault();
        if (busy || reply.trim() === '') {
            return;
        }

        const body = new FormData();
        body.append('message', reply.trim());
        files.forEach((file) => body.append('attachments[]', file));

        const ok = await post(actions.reply, 'reply', body);
        if (ok) {
            setReply('');
            setFiles([]);
        }
    }, [busy, reply, files, post, actions.reply]);

    const addFiles = useCallback((incoming) => {
        const maxBytes = composer.max_file_mb * 1024 * 1024;
        const accepted = Array.from(incoming).filter((file) => {
            if (file.size > maxBytes) {
                onToast({
                    kind: 'error',
                    text: t.file_too_large.replace(':name', file.name).replace(':max', String(composer.max_file_mb)),
                });

                return false;
            }

            return true;
        });

        if (accepted.length > 0) {
            setFiles((current) => [...current, ...accepted]);
        }
    }, [composer.max_file_mb, onToast, t]);

    return (
        <div className="mps-stack">
            <a className="mps-back" href={actions.index}>
                <Icon name="chevronLeft" size={16} />
                {t.back_to_cases}
            </a>

            <section className="mpd-card mps-case-head" data-testid="member-support-case-head">
                <div className="mps-case-head-copy">
                    <span className="mps-case-ref">{caseData.reference}</span>
                    <h1>{caseData.subject}</h1>
                    <div className="mps-case-badges">
                        <Badge badge={caseData.status} testId="member-support-status" />
                        <Badge badge={caseData.priority} />
                        <span className="mps-badge is-plain">{caseData.category.label}</span>
                    </div>
                </div>
                <div className="mps-case-head-actions">
                    {caseData.is_closed ? (
                        <button
                            type="button"
                            className="mps-btn"
                            disabled={busy === 'reopen'}
                            onClick={() => post(actions.reopen, 'reopen')}
                            data-testid="member-support-reopen"
                        >
                            {t.reopen_case}
                        </button>
                    ) : (
                        <button
                            type="button"
                            className="mps-btn"
                            disabled={busy === 'close'}
                            onClick={() => post(actions.close, 'close')}
                            data-testid="member-support-close"
                        >
                            <Icon name="check" size={15} />
                            {t.close_case}
                        </button>
                    )}
                </div>
            </section>

            <div className="mps-layout">
                <div className="mps-main-col">
                    <section className="mpd-card mps-thread-card">
                        <div className="mps-panel-head">
                            <h2>{t.conversation}</h2>
                        </div>

                        <div className="mps-thread">
                            {conversation.map((message) => <Message key={message.id} message={message} />)}
                        </div>

                        {composer.can_reply ? (
                            <form className="mps-composer" onSubmit={sendReply}>
                                <label className="mps-field">
                                    <span className="sr-only">{t.reply_placeholder}</span>
                                    <textarea
                                        value={reply}
                                        rows={4}
                                        maxLength={composer.message_max}
                                        placeholder={t.reply_placeholder}
                                        onChange={(event) => setReply(event.target.value)}
                                        data-testid="member-support-reply-input"
                                    />
                                </label>

                                {files.length > 0 && (
                                    <div className="mps-files">
                                        {files.map((file, index) => (
                                            <div className="mps-file" key={`${file.name}-${index}`}>
                                                <span className="mps-file-icon" aria-hidden="true"><Icon name="file" size={16} /></span>
                                                <div className="mps-file-copy">
                                                    <strong>{file.name}</strong>
                                                </div>
                                                <button
                                                    type="button"
                                                    onClick={() => setFiles((current) => current.filter((_, i) => i !== index))}
                                                    aria-label={t.remove_file}
                                                >
                                                    <Icon name="close" size={15} />
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                )}

                                <div className="mps-composer-foot">
                                    <button
                                        type="button"
                                        className="mps-btn"
                                        onClick={() => fileInputRef.current?.click()}
                                    >
                                        <Icon name="paperclip" size={15} />
                                        {t.attach_files}
                                    </button>
                                    <input
                                        ref={fileInputRef}
                                        type="file"
                                        multiple
                                        className="sr-only"
                                        tabIndex={-1}
                                        onChange={(event) => {
                                            addFiles(event.target.files ?? []);
                                            event.target.value = '';
                                        }}
                                    />
                                    <button
                                        type="submit"
                                        className="mps-btn is-primary"
                                        disabled={busy === 'reply' || reply.trim() === ''}
                                        data-testid="member-support-send-reply"
                                    >
                                        <Icon name="send" size={15} />
                                        {busy === 'reply' ? t.sending : t.send_reply}
                                    </button>
                                </div>
                            </form>
                        ) : (
                            <div className="mps-closed-note" data-testid="member-support-closed-note">
                                <Icon name="lock" size={16} />
                                <span>{composer.closed_note}</span>
                                <button
                                    type="button"
                                    className="mps-btn"
                                    disabled={busy === 'reopen'}
                                    onClick={() => post(actions.reopen, 'reopen')}
                                >
                                    {t.reopen_case}
                                </button>
                            </div>
                        )}
                    </section>
                </div>

                <aside className="mps-rail">
                    <section className="mpd-card mps-panel" data-testid="member-support-details">
                        <h2 className="mps-panel-title">{t.case_details}</h2>
                        <dl className="mps-account-rows">
                            <div className="mps-account-row">
                                <dt>{t.status}</dt>
                                <dd><Badge badge={caseData.status} /></dd>
                            </div>
                            <div className="mps-account-row">
                                <dt>{t.priority}</dt>
                                <dd><Badge badge={caseData.priority} /></dd>
                            </div>
                            <div className="mps-account-row">
                                <dt>{t.category}</dt>
                                <dd>{caseData.category.label}</dd>
                            </div>
                            <div className="mps-account-row">
                                <dt>{t.opened}</dt>
                                <dd>{caseData.opened_label}</dd>
                            </div>
                            <div className="mps-account-row">
                                <dt>{t.latest_update}</dt>
                                <dd>{caseData.updated_label}</dd>
                            </div>
                            <div className="mps-account-row">
                                <dt>{t.email_updates}</dt>
                                <dd>{caseData.notify_via_email ? t.on : t.off}</dd>
                            </div>
                        </dl>
                    </section>

                    <AccountPanel account={account} t={t} />
                </aside>
            </div>
        </div>
    );
}
