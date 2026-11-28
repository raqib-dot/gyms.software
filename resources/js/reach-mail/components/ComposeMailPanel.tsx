import React, { useMemo, useState } from 'react';
import {
    Bold,
    Calendar,
    FileText,
    Image,
    Italic,
    Link,
    List,
    Mail,
    Paperclip,
    Send,
    Smile,
    Underline,
    X,
} from 'lucide-react';
import type { ReachMailRecipient, ReachMailTemplate, ReachMailWorkspacePayload } from '../types';
import { useRecipientSearch } from '../hooks/useRecipientSearch';
import { initialsFor } from '../utils';

interface ComposeMailPanelProps {
    payload: ReachMailWorkspacePayload;
    isSending?: boolean;
    isSavingDraft?: boolean;
    onSendEmail?: (payload: Record<string, unknown>) => Promise<void>;
    onSaveDraft?: (payload: Record<string, unknown>) => Promise<void>;
}

const tokenGroups = [
    '{{first_name}}',
    '{{gym_name}}',
    '{{member_portal}}',
    '{{membership_plan}}',
    '{{renewal_date}}',
    '{{support_email}}',
];

const snippets = [
    ['Membership Renewal Reminder', 'This is a friendly reminder that your membership renewal is coming up.'],
    ['Payment Failure - Support', 'We noticed an issue processing your recent payment.'],
    ['Inactive Member Re-engagement', 'We miss you at the gym. Here is a quick nudge to get moving again.'],
];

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

const escapeHtml = (value: string): string => value
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');

const bodyToHtml = (value: string): string => value
    .split(/\n{2,}/)
    .map((part) => `<p>${escapeHtml(part).replace(/\n/g, '<br />')}</p>`)
    .join('');

export function ComposeMailPanel({
    payload,
    isSending = false,
    isSavingDraft = false,
    onSendEmail,
    onSaveDraft,
}: ComposeMailPanelProps): JSX.Element {
    const { compose } = payload;
    const initialRecipients = useMemo(() => (
        compose.old.recipientIds.map((id) => ({
            id,
            name: `Recipient #${id}`,
            email: '',
        }))
    ), [compose.old.recipientIds]);
    const [recipients, setRecipients] = useState<ReachMailRecipient[]>(initialRecipients);
    const [subject, setSubject] = useState(compose.old.subject || '');
    const [body, setBody] = useState(compose.old.body || '');
    const [selectedTemplateId, setSelectedTemplateId] = useState(compose.templates[0]?.id || '');
    const searchState = useRecipientSearch(compose);

    const selectedTemplate = compose.templates.find((template) => template.id === selectedTemplateId) || null;
    const recipientEmails = recipients.map((recipient) => recipient.email).filter(Boolean);
    const canSend = recipientEmails.length > 0 && subject.trim() !== '' && body.trim() !== '' && !isSending && !isSavingDraft;
    const canSaveDraft = (recipientEmails.length > 0 || subject.trim() !== '' || body.trim() !== '') && !isSending && !isSavingDraft;

    const addRecipient = (recipient: ReachMailRecipient) => {
        if (!recipient.email) {
            return;
        }

        setRecipients((current) => current.some((item) => item.id === recipient.id)
            ? current
            : [...current, recipient]);
        searchState.clearResults();
    };

    const addTypedEmail = () => {
        const email = searchState.query.trim();
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            return;
        }

        addRecipient({
            id: Date.now() * -1,
            name: email,
            email,
        });
    };

    const removeRecipient = (recipientId: number) => {
        setRecipients((current) => current.filter((recipient) => recipient.id !== recipientId));
    };

    const loadTemplate = (template: ReachMailTemplate | null) => {
        if (!template) {
            return;
        }

        setSelectedTemplateId(template.id);
        setSubject(template.subject);
        setBody(template.body);
    };

    const buildPayload = () => ({
        to: recipientEmails,
        cc: [],
        bcc: [],
        subject,
        body,
        body_html: bodyToHtml(body),
        folder_id: null,
        customer_id: null,
        template_id: selectedTemplateId || null,
        track_opens: true,
        track_clicks: true,
        schedule_at: null,
        attachments: [],
    });

    const handleSubmit = async (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (!canSend || !onSendEmail) {
            return;
        }

        try {
            await onSendEmail(buildPayload());
            setRecipients([]);
            setSubject('');
            setBody('');
            showToast('Email sent.');
        } catch (error) {
            showToast(error instanceof Error ? error.message : 'We could not send that email.', 'error');
        }
    };

    const handleSaveDraft = async () => {
        if (!canSaveDraft || !onSaveDraft) {
            return;
        }

        try {
            await onSaveDraft(buildPayload());
            showToast('Draft saved.');
        } catch (error) {
            showToast(error instanceof Error ? error.message : 'We could not save that draft.', 'error');
        }
    };

    return (
        <main className="reach-mail-content reach-mail-compose" aria-label="Compose Mail">
            <section className="reach-mail-compose-main">
                <header className="reach-mail-compose-header">
                    <div>
                        <h1>Compose Mail</h1>
                        <p>Create and send professional emails to your customers and teams.</p>
                    </div>
                    <div>
                        <button type="button"><FileText size={16} /> Save as Template</button>
                        <button type="button" onClick={() => loadTemplate(selectedTemplate)}>Load Template</button>
                    </div>
                </header>

                <form method="POST" action={compose.routes.send || '#'} className="reach-mail-compose-form" onSubmit={(event) => void handleSubmit(event)}>
                    <input type="hidden" name="_token" value={payload.csrfToken || ''} />
                    {recipients.map((recipient) => (
                        <input key={recipient.id} type="hidden" name="recipient_ids[]" value={recipient.id} />
                    ))}

                    <div className="reach-mail-field reach-mail-recipient-field">
                        <span>To</span>
                        <div className="reach-mail-recipient-box">
                            {recipients.map((recipient) => (
                                <span className="reach-mail-chip" key={recipient.id}>
                                    {recipient.name || recipient.email || `Recipient #${recipient.id}`}
                                    <button type="button" onClick={() => removeRecipient(recipient.id)} aria-label={`Remove ${recipient.name}`}>
                                        <X size={14} aria-hidden="true" />
                                    </button>
                                </span>
                            ))}
                            <input
                                type="search"
                                value={searchState.query}
                                placeholder="Add more recipients..."
                                onChange={(event) => void searchState.search(event.target.value)}
                                onKeyDown={(event) => {
                                    if (event.key === 'Enter') {
                                        event.preventDefault();
                                        addTypedEmail();
                                    }
                                }}
                            />
                        </div>
                        {(searchState.results.length > 0 || searchState.isSearching) && (
                            <div className="reach-mail-recipient-results">
                                {searchState.isSearching && <span>Searching...</span>}
                                {searchState.results.map((recipient) => (
                                    <button
                                        type="button"
                                        key={recipient.id}
                                        onMouseDown={(event) => {
                                            event.preventDefault();
                                            addRecipient(recipient);
                                        }}
                                        onClick={() => addRecipient(recipient)}
                                    >
                                        <span className="reach-mail-avatar">{initialsFor(recipient.name)}</span>
                                        <span>
                                            <strong>{recipient.name}</strong>
                                            <em>{recipient.email}</em>
                                        </span>
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>

                    <div className="reach-mail-compose-subject-row">
                        <label className="reach-mail-field">
                            <span>Subject</span>
                            <input
                                name="subject"
                                value={subject}
                                onChange={(event) => setSubject(event.target.value)}
                                placeholder="Email subject line"
                                required
                            />
                        </label>
                        <label className="reach-mail-field">
                            <span>Template</span>
                            <select value={selectedTemplateId} onChange={(event) => {
                                const template = compose.templates.find((item) => item.id === event.target.value) || null;
                                if (template) {
                                    loadTemplate(template);
                                } else {
                                    setSelectedTemplateId('');
                                }
                            }}>
                                <option value="">No template</option>
                                {compose.templates.map((template) => (
                                    <option key={template.id} value={template.id}>{template.name}</option>
                                ))}
                            </select>
                        </label>
                    </div>

                    <div className="reach-mail-editor">
                        <div className="reach-mail-editor-toolbar" aria-label="Formatting controls">
                            <button type="button"><Bold size={17} /></button>
                            <button type="button"><Italic size={17} /></button>
                            <button type="button"><Underline size={17} /></button>
                            <button type="button"><List size={17} /></button>
                            <button type="button"><Link size={17} /></button>
                            <button type="button"><Image size={17} /></button>
                            <button type="button"><Smile size={17} /></button>
                            <button type="button">Merge Tags</button>
                        </div>
                        <textarea
                            name="body"
                            value={body}
                            onChange={(event) => setBody(event.target.value)}
                            placeholder="Write your message..."
                            required
                        />
                    </div>

                    <div className="reach-mail-attachments-row">
                        <div>
                            <Paperclip size={16} aria-hidden="true" />
                            <span>0 Attachments</span>
                        </div>
                        <button type="button">Add Attachment</button>
                    </div>

                    <footer className="reach-mail-compose-footer">
                        <button type="button" disabled={!canSaveDraft} onClick={() => void handleSaveDraft()}>
                            {isSavingDraft ? 'Saving...' : 'Save Draft'}
                        </button>
                        <button type="button"><Calendar size={16} /> Schedule Send</button>
                        <button type="button"><Send size={16} /> Send Test Email</button>
                        <button type="submit" disabled={!canSend}>
                            <Send size={16} />
                            {isSending ? 'Sending...' : 'Send Email'}
                        </button>
                    </footer>
                </form>
            </section>

            <aside className="reach-mail-compose-side">
                <section>
                    <header>
                        <h2>Customer Tokens</h2>
                        <a href={compose.routes.templates || '#'}>View all</a>
                    </header>
                    <div className="reach-mail-token-list">
                        {tokenGroups.map((token) => <button type="button" key={token}>{token}</button>)}
                    </div>
                </section>

                <section>
                    <header>
                        <h2>Snippets</h2>
                        <a href={compose.routes.templates || '#'}>View all</a>
                    </header>
                    {snippets.map(([title, text]) => (
                        <button type="button" className="reach-mail-snippet" key={title} onClick={() => setBody((current) => `${current.trim()}\n\n${text}`.trim())}>
                            <strong>{title}</strong>
                            <span>{text}</span>
                        </button>
                    ))}
                </section>

                <section>
                    <header>
                        <h2>Delivery Settings</h2>
                    </header>
                    {['Track opens', 'Track clicks', 'Suppress unsubscribed'].map((setting) => (
                        <label className="reach-mail-toggle" key={setting}>
                            <span>{setting}</span>
                            <input type="checkbox" defaultChecked />
                        </label>
                    ))}
                    <p><Mail size={14} /> From: {compose.settings.fromEmail || 'configured mail sender'}</p>
                </section>
            </aside>
        </main>
    );
}
