// @ts-check
import React, { useState, useEffect } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { formatMoney } from '../util/money.js';

export function RefundModal() {
    const open = useStore((s) => s.ui.openModals.includes('refund'));
    const saleId = useStore((s) => s.ui.refundTargetSaleId);
    const sale = useStore(useShallow((s) => s.orderHub.selectedSaleDetail));
    const close = useStore((s) => s.ui.closeRefundModal);
    const refundPayment = useStore((s) => s.orderHub.refundPayment);

    // Each refund also writes a negative row on the sale. It is money given
    // back, not a payment that can be refunded, so it is not offered here.
    const payments = (sale?.payments || []).filter((p) => Number(p.amount) > 0);
    const [paymentId, setPaymentId] = useState(null);
    const [amount, setAmount] = useState('');
    const [reason, setReason] = useState('requested_by_customer');
    const [busy, setBusy] = useState(false);

    const selected = payments.find((p) => Number(p.id) === Number(paymentId)) || payments[0] || null;
    const refunded = (sale?.refunds || []).filter((r) => Number(r.pos_payment_id) === Number(selected?.id))
        .reduce((sum, r) => sum + Number(r.amount || 0), 0);
    const remaining = selected ? Math.max(0, Number(selected.amount) - refunded) : 0;
    // A card payment is refunded here too: the server asks Stripe to give
    // the money back to the card and records it once Stripe says yes. The
    // till used to send staff to the Stripe dashboard, and those refunds
    // never came back to the till.
    const method = String(selected?.method || '').toLowerCase();
    const isCardRefund = method === 'card' || method === 'card_present';

    useEffect(() => {
        if (open && payments.length > 0 && paymentId == null) {
            setPaymentId(payments[0].id);
        }
    }, [open, payments, paymentId]);

    useEffect(() => {
        if (selected) {
            setAmount(remaining > 0 ? remaining.toFixed(2) : '0.00');
        }
    }, [paymentId, remaining]);

    if (!open || !saleId) return null;

    const submit = async () => {
        if (!selected) return;
        setBusy(true);
        try {
            await refundPayment(selected.id, Number(amount), reason);
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Refund">
            <div className="pos-react-modal__backdrop" onClick={busy ? undefined : close} />
            <div className="pos-react-modal__panel">
                <header className="pos-react-modal__header">
                    <h2>Refund order #{saleId}</h2>
                    <button type="button" onClick={close} aria-label="Close" disabled={busy}>✕</button>
                </header>
                {payments.length === 0 && <p>No payments on this order.</p>}
                {payments.length > 1 && (
                    <fieldset className="pos-react-refund__payments" role="radiogroup">
                        <legend className="pos-react-section-title">Choose a payment</legend>
                        {payments.map((p) => {
                            const used = (sale?.refunds || [])
                                .filter((r) => Number(r.pos_payment_id) === Number(p.id))
                                .reduce((sum, r) => sum + Number(r.amount || 0), 0);
                            const left = Math.max(0, Number(p.amount) - used);
                            return (
                                <label key={p.id} className={`pos-react-refund__payment ${paymentId === p.id ? 'is-active' : ''}`}>
                                    <input
                                        type="radio"
                                        name="refund-payment"
                                        checked={paymentId === p.id}
                                        onChange={() => setPaymentId(p.id)}
                                    />
                                    <span className="pos-react-refund__payment-method">{p.method}</span>
                                    <span className="pos-react-refund__payment-amount">{formatMoney(p.amount)}</span>
                                    <span className="pos-react-refund__payment-remaining">
                                        {used > 0 ? `${formatMoney(left)} left` : 'Not yet refunded'}
                                    </span>
                                </label>
                            );
                        })}
                    </fieldset>
                )}
                {selected && (
                    <>
                        {payments.length === 1 && (
                            <div className="pos-react-modal__lede">
                                Payment via <strong>{selected.method}</strong> for {formatMoney(selected.amount)}
                                {refunded > 0 && <> · {formatMoney(remaining)} refundable</>}
                            </div>
                        )}
                        {isCardRefund && (
                            <div className="pos-react-modal__lede">
                                The money goes back to the card the customer paid with. It can take a few days
                                to show on their statement.
                            </div>
                        )}
                        <label className="pos-react-field">
                            <span>Refund amount</span>
                            <input
                                type="number"
                                step="0.01"
                                min="0.01"
                                max={remaining}
                                value={amount}
                                onChange={(e) => setAmount(e.target.value)}
                                autoFocus
                            />
                        </label>
                        <label className="pos-react-field">
                            <span>Reason</span>
                            <select value={reason} onChange={(e) => setReason(e.target.value)}>
                                <option value="requested_by_customer">Requested by customer</option>
                                <option value="duplicate">Duplicate</option>
                                <option value="fraudulent">Fraudulent</option>
                            </select>
                        </label>
                    </>
                )}
                <div className="pos-react-modal__actions">
                    <button type="button" className="pos-react-btn" onClick={close} disabled={busy}>Cancel</button>
                    <button
                        type="button"
                        className="pos-react-btn pos-react-btn--primary"
                        onClick={submit}
                        disabled={busy || !selected || !amount || Number(amount) <= 0 || Number(amount) > remaining + 0.0001}
                    >
                        {busy ? 'Refunding…' : 'Refund'}
                    </button>
                </div>
            </div>
        </div>
    );
}

export function VoidConfirmModal() {
    const open = useStore((s) => s.ui.openModals.includes('void'));
    const saleId = useStore((s) => s.ui.voidTargetSaleId);
    const close = useStore((s) => s.ui.closeVoidModal);
    const confirm = useStore((s) => s.orderHub.confirmVoid);
    const [busy, setBusy] = useState(false);

    if (!open || !saleId) return null;

    const submit = async () => {
        setBusy(true);
        try {
            await confirm(saleId);
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Confirm void">
            <div className="pos-react-modal__backdrop" onClick={busy ? undefined : close} />
            <div className="pos-react-modal__panel">
                <header className="pos-react-modal__header">
                    <h2>Void order #{saleId}?</h2>
                    <button type="button" onClick={close} aria-label="Close" disabled={busy}>✕</button>
                </header>
                <p className="pos-react-modal__lede">
                    This cancels the sale and takes it out of your sales reports.
                    To give money back on a sale the customer has already paid for, use Refund instead.
                </p>
                <div className="pos-react-modal__actions">
                    <button type="button" className="pos-react-btn" onClick={close} disabled={busy}>Cancel</button>
                    <button
                        type="button"
                        className="pos-react-btn pos-react-btn--primary pos-react-btn--danger"
                        onClick={submit}
                        disabled={busy}
                    >
                        {busy ? 'Voiding…' : 'Void order'}
                    </button>
                </div>
            </div>
        </div>
    );
}
