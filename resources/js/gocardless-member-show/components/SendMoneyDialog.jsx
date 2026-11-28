import React, { useEffect, useState } from 'react';
import { X } from 'lucide-react';

export default function SendMoneyDialog({ memberName, maxReferenceLength, currencySymbol, busy, onClose, onSubmit }) {
    const [amount, setAmount] = useState('');
    const [description, setDescription] = useState('');
    const [reference, setReference] = useState('');
    const [error, setError] = useState(null);

    useEffect(() => {
        const handleKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };

        document.addEventListener('keydown', handleKeyDown);
        return () => document.removeEventListener('keydown', handleKeyDown);
    }, [onClose]);

    const submit = (event) => {
        event.preventDefault();

        const value = Number.parseFloat(amount);
        if (!Number.isFinite(value) || value <= 0) {
            setError('Enter an amount above zero.');
            return;
        }
        if (!description.trim()) {
            setError('Give a description. It is kept with the payment.');
            return;
        }
        if (reference.trim().length > maxReferenceLength) {
            setError(`The bank reference can be at most ${maxReferenceLength} characters.`);
            return;
        }

        setError(null);
        onSubmit({
            amount: value.toFixed(2),
            description: description.trim(),
            reference: reference.trim() || null,
        });
    };

    return (
        <div className="gcs-overlay" role="presentation" onMouseDown={(event) => {
            if (event.target === event.currentTarget) onClose();
        }}>
            <form className="gcs-dialog" role="dialog" aria-modal="true" aria-label="Send money to the member" onSubmit={submit}>
                <div className="gcs-dialog-head">
                    <h2>Send money</h2>
                    <button type="button" className="gcm-kebab" aria-label="Close" onClick={onClose}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>

                <p className="gcs-dialog-message gcs-dialog-intro">
                    Pays {memberName} by bank transfer from your GoCardless account, into the bank account on their Direct Debit mandate.
                </p>

                <label className="gcs-field">
                    <span>Amount ({currencySymbol})</span>
                    <input
                        type="number"
                        min="0.01"
                        step="0.01"
                        value={amount}
                        onChange={(event) => setAmount(event.target.value)}
                    />
                </label>

                <label className="gcs-field">
                    <span>Description</span>
                    <input
                        type="text"
                        maxLength={255}
                        value={description}
                        placeholder="Kept with the payment, e.g. Overpayment returned"
                        onChange={(event) => setDescription(event.target.value)}
                    />
                </label>

                <label className="gcs-field">
                    <span>Bank reference (optional, up to {maxReferenceLength} characters)</span>
                    <input
                        type="text"
                        maxLength={maxReferenceLength}
                        value={reference}
                        placeholder="Shown on the member's statement"
                        onChange={(event) => setReference(event.target.value)}
                    />
                </label>

                <p className="gcs-dialog-hint">
                    GoCardless may hold the payment as &ldquo;Awaiting approval&rdquo; until someone approves it in your GoCardless dashboard.
                </p>

                {error && <p className="gcs-dialog-error">{error}</p>}

                <div className="gcs-dialog-actions">
                    <button type="button" className="gcm-button" onClick={onClose}>Cancel</button>
                    <button type="submit" className="gcm-button gcm-button-dark" disabled={busy}>
                        {busy ? 'Sending…' : 'Send money'}
                    </button>
                </div>
            </form>
        </div>
    );
}
