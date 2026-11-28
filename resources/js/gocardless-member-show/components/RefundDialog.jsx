import React, { useEffect, useMemo, useState } from 'react';
import { X } from 'lucide-react';

export default function RefundDialog({ refundable, currencySymbol, busy, onClose, onSubmit }) {
    const [paymentId, setPaymentId] = useState(refundable[0]?.id ?? null);
    const [amount, setAmount] = useState(refundable[0] ? String(refundable[0].max.toFixed(2)) : '');
    const [reason, setReason] = useState('');
    const [error, setError] = useState(null);

    const selected = useMemo(
        () => refundable.find((payment) => payment.id === paymentId) ?? null,
        [refundable, paymentId],
    );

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
        if (!selected) {
            setError('Pick a payment to refund.');
            return;
        }
        if (!Number.isFinite(value) || value <= 0) {
            setError('Enter a refund amount above zero.');
            return;
        }
        if (value > selected.max) {
            setError(`At most ${selected.available} can be refunded on this payment.`);
            return;
        }
        if (!reason.trim()) {
            setError('Give a reason. It is kept with the payment record.');
            return;
        }

        setError(null);
        onSubmit({ payment_id: selected.id, amount: value.toFixed(2), reason: reason.trim() });
    };

    return (
        <div className="gcs-overlay" role="presentation" onMouseDown={(event) => {
            if (event.target === event.currentTarget) onClose();
        }}>
            <form className="gcs-dialog" role="dialog" aria-modal="true" aria-label="Refund a GoCardless payment" onSubmit={submit}>
                <div className="gcs-dialog-head">
                    <h2>Refund a payment</h2>
                    <button type="button" className="gcm-kebab" aria-label="Close" onClick={onClose}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>

                <label className="gcs-field">
                    <span>Payment</span>
                    <select
                        value={paymentId ?? ''}
                        onChange={(event) => {
                            const id = Number(event.target.value);
                            setPaymentId(id);
                            const payment = refundable.find((candidate) => candidate.id === id);
                            if (payment) setAmount(payment.max.toFixed(2));
                        }}
                    >
                        {refundable.map((payment) => (
                            <option key={payment.id} value={payment.id}>
                                {payment.reference} · {payment.date} · {payment.available} available
                            </option>
                        ))}
                    </select>
                </label>

                <label className="gcs-field">
                    <span>Refund amount ({currencySymbol})</span>
                    <input
                        type="number"
                        min="0.01"
                        step="0.01"
                        max={selected?.max}
                        value={amount}
                        onChange={(event) => setAmount(event.target.value)}
                    />
                </label>

                <label className="gcs-field">
                    <span>Reason</span>
                    <textarea
                        rows={3}
                        value={reason}
                        placeholder="Kept with the payment record."
                        onChange={(event) => setReason(event.target.value)}
                    />
                </label>

                {error && <p className="gcs-dialog-error">{error}</p>}

                <div className="gcs-dialog-actions">
                    <button type="button" className="gcm-button" onClick={onClose}>Cancel</button>
                    <button type="submit" className="gcm-button gcm-button-dark" disabled={busy}>
                        {busy ? 'Processing…' : 'Process refund'}
                    </button>
                </div>
            </form>
        </div>
    );
}
