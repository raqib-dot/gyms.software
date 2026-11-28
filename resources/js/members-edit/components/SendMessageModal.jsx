import React, { useState } from 'react';
import { Loader2, Mail, X } from 'lucide-react';

export default function SendMessageModal({ url, csrf, memberName, onClose, onToast }) {
    const [subject, setSubject] = useState('');
    const [message, setMessage] = useState('');
    const [sending, setSending] = useState(false);
    const [error, setError] = useState(null);

    const send = async () => {
        if (subject.trim() === '' || message.trim() === '') {
            setError('Add a subject and a message before sending.');

            return;
        }
        setSending(true);
        setError(null);
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({ subject: subject.trim(), message: message.trim() }),
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok || data?.success === false) {
                const firstError = data?.errors ? Object.values(data.errors).flat()[0] : null;
                throw new Error(firstError || data?.message || 'The email could not be sent.');
            }
            onToast('success', data.message || 'Email sent.');
            onClose();
        } catch (failure) {
            setError(failure?.message || 'The email could not be sent.');
        } finally {
            setSending(false);
        }
    };

    return (
        <div className="mc-overlay" role="dialog" aria-modal="true" aria-label={`Send a message to ${memberName}`}>
            <div className="me-modal">
                <div className="me-modal-head">
                    <h2>Send Message</h2>
                    <button type="button" className="me-modal-close" onClick={onClose} aria-label="Close">
                        <X size={16} />
                    </button>
                </div>
                <p className="mc-card-sub">Emails {memberName} directly from the gym.</p>
                <div className="mc-field">
                    <label className="mc-label" htmlFor="me-msg-subject">Subject</label>
                    <input
                        id="me-msg-subject"
                        className="mc-input"
                        type="text"
                        maxLength={150}
                        value={subject}
                        onChange={(event) => setSubject(event.target.value)}
                    />
                </div>
                <div className="mc-field">
                    <label className="mc-label" htmlFor="me-msg-body">Message</label>
                    <textarea
                        id="me-msg-body"
                        className="mc-input mc-textarea"
                        rows={5}
                        maxLength={5000}
                        value={message}
                        onChange={(event) => setMessage(event.target.value)}
                    />
                </div>
                {error && <p className="mc-field-error" role="alert">{error}</p>}
                <div className="me-modal-actions">
                    <button type="button" className="mc-btn mc-btn-ghost" onClick={onClose}>Cancel</button>
                    <button type="button" className="mc-btn mc-btn-primary" disabled={sending} onClick={send}>
                        {sending ? <Loader2 size={14} className="mc-spin" aria-hidden="true" /> : <Mail size={14} aria-hidden="true" />}
                        {sending ? 'Sending…' : 'Send Email'}
                    </button>
                </div>
            </div>
        </div>
    );
}
