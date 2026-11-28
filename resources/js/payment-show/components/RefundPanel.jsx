import React, { useState } from 'react';
import { TriangleAlert } from 'lucide-react';
import { Chip, SectionCard } from './bits';

export default function RefundPanel({ refund, currencySymbol, busy, onSubmit }) {
    const [amount, setAmount] = useState('');
    const [reason, setReason] = useState('');
    const [customReason, setCustomReason] = useState('');

    const numericAmount = Number.parseFloat(amount);
    const finalReason = reason === 'other' ? customReason.trim() : reason;
    const valid = Number.isFinite(numericAmount)
        && numericAmount > 0
        && numericAmount <= refund.available + 0.000001
        && finalReason !== '';

    const submit = async (event) => {
        event.preventDefault();
        if (!valid || busy) {
            return;
        }

        const ok = await onSubmit({ amount: numericAmount, reason: finalReason });
        if (ok) {
            setAmount('');
            setReason('');
            setCustomReason('');
        }
    };

    return (
        <SectionCard number={5} title="Refund">
            <p className="ps-refund-sub">
                Process refunds from this payment record. Each refund creates a dedicated ledger
                row and appends a note to this original payment.
            </p>

            <p className="ps-refund-available-label">Available to refund</p>
            <p className="ps-refund-available">{refund.available_formatted}</p>

            {refund.can && (
                <form onSubmit={submit}>
                    <div className="ps-refund-field">
                        <label className="ps-form-label" htmlFor="refund-amount">Refund amount</label>
                        <div className="ps-amount-input">
                            <span className="ps-amount-mark">{currencySymbol}</span>
                            <input
                                id="refund-amount"
                                type="number"
                                min="0.01"
                                max={refund.available}
                                step="0.01"
                                inputMode="decimal"
                                placeholder="0.00"
                                value={amount}
                                onChange={(event) => setAmount(event.target.value)}
                            />
                            <span className="ps-amount-max">Max {refund.available_formatted}</span>
                        </div>
                    </div>

                    <div className="ps-refund-field ps-select">
                        <label className="ps-form-label" htmlFor="refund-reason">Refund reason</label>
                        <select
                            id="refund-reason"
                            value={reason}
                            onChange={(event) => setReason(event.target.value)}
                        >
                            <option value="">Select a reason</option>
                            {refund.reasons.map((option) => (
                                <option key={option} value={option}>{option}</option>
                            ))}
                            <option value="other">Other…</option>
                        </select>
                    </div>

                    {reason === 'other' && (
                        <div className="ps-refund-field">
                            <label className="ps-form-label" htmlFor="refund-reason-other">Tell the ledger why</label>
                            <input
                                id="refund-reason-other"
                                type="text"
                                maxLength={255}
                                value={customReason}
                                onChange={(event) => setCustomReason(event.target.value)}
                                placeholder="Reason kept on the audit trail"
                            />
                        </div>
                    )}

                    <button
                        type="submit"
                        className="ps-button ps-button-primary ps-refund-submit"
                        disabled={!valid || busy}
                    >
                        {busy ? 'Processing…' : 'Process refund'}
                    </button>
                </form>
            )}

            {refund.blocked_reason && (
                <div className="ps-callout" data-tone={refund.blocked_tone}>
                    <TriangleAlert size={15} aria-hidden="true" />
                    <span>{refund.blocked_reason}</span>
                </div>
            )}

            {refund.provider_refund_ids.length > 0 && (
                <div className="ps-refund-ids">
                    {refund.provider_refund_ids.map((id) => (
                        <Chip key={id}>{id}</Chip>
                    ))}
                </div>
            )}
        </SectionCard>
    );
}
