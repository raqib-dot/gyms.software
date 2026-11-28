import React, { useEffect, useState } from 'react';
import { Loader2, X } from 'lucide-react';

/**
 * Reply to a ticket without leaving the list. Posts to the ticket's reply
 * endpoint and lets the parent refetch the table on success.
 */
export default function ReplyModal({ ticket, csrf, onClose, onSent }) {
    const [message, setMessage] = useState('');
    const [error, setError] = useState(null);
    const [sending, setSending] = useState(false);

    useEffect(() => {
        if (ticket) {
            setMessage('');
            setError(null);
        }
    }, [ticket?.id]);

    // Escape closes the dialog, as other dialogs in the app do; the X and
    // Cancel buttons were the only way out before.
    useEffect(() => {
        if (!ticket) {
            return undefined;
        }

        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        document.addEventListener('keydown', onKeyDown);

        return () => document.removeEventListener('keydown', onKeyDown);
    }, [ticket, onClose]);

    if (!ticket) {
        return null;
    }

    const submit = async (event) => {
        event.preventDefault();
        setSending(true);
        setError(null);

        try {
            const response = await fetch(ticket.urls.reply, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                credentials: 'same-origin',
                body: JSON.stringify({ message }),
            });

            const body = await response.json().catch(() => ({}));

            if (response.status === 422) {
                setError(body.errors?.message?.[0] ?? body.message ?? 'Write a reply before sending.');

                return;
            }

            if (!response.ok) {
                throw new Error(body.message || 'The reply could not be sent. Try again.');
            }

            onSent(body.message || 'Your reply has been added to the ticket.');
        } catch (submitError) {
            setError(submitError.message || 'The reply could not be sent. Try again.');
        } finally {
            setSending(false);
        }
    };

    return (
        <div className="ro-modal-backdrop" role="dialog" aria-modal="true" aria-label={`Reply to ticket ${ticket.reference}`}>
            <form className="ro-modal st-reply-modal" onSubmit={submit}>
                <div className="ro-modal-head">
                    <div>
                        <h2>Reply to {ticket.reference}</h2>
                        <p>{ticket.subject}</p>
                    </div>
                    <button type="button" className="ro-icon-button" onClick={onClose} aria-label="Close">
                        <X size={16} />
                    </button>
                </div>

                {error && <p className="ro-modal-error">{error}</p>}

                <div className="ro-field">
                    <label htmlFor="st-reply-message">Your reply</label>
                    <textarea
                        id="st-reply-message"
                        value={message}
                        rows={6}
                        maxLength={5000}
                        placeholder="Type your reply"
                        onChange={(event) => setMessage(event.target.value)}
                        required
                        autoFocus
                    />
                </div>

                <div className="ro-modal-actions">
                    <button type="button" className="ro-button" onClick={onClose}>
                        Cancel
                    </button>
                    <button type="submit" className="ro-button is-primary" disabled={sending || message.trim() === ''}>
                        {sending && <Loader2 size={14} className="animate-spin" />}
                        Send reply
                    </button>
                </div>
            </form>
        </div>
    );
}
