import React, { useRef, useState } from 'react';
import { Banknote, CreditCard, Ellipsis, Landmark, RefreshCw, Repeat } from 'lucide-react';
import Popover from './Popover';

const METHOD_ICONS = {
    card: CreditCard,
    direct_debit: Landmark,
    cash: Banknote,
    bank_transfer: Landmark,
};

function MethodCell({ method }) {
    const Icon = METHOD_ICONS[method.key] ?? CreditCard;

    return (
        <div className="pay-method">
            <span className="pay-method-mark" aria-hidden="true"><Icon size={14} /></span>
            <span className="pay-method-label">{method.label}</span>
            {method.brand && <span className="pay-method-brand">{method.brand}</span>}
            {method.last_four && <span className="pay-method-tail">•••• {method.last_four}</span>}
        </div>
    );
}

function RowActions({ payment, canRefund, busy, onRetry }) {
    const anchorRef = useRef(null);
    const [open, setOpen] = useState(false);

    const copyReference = async () => {
        setOpen(false);
        try {
            await navigator.clipboard.writeText(payment.reference);
        } catch {
            // Clipboard access can be refused; the reference is on screen anyway.
        }
    };

    return (
        <div className="pay-row-actions">
            {payment.urls.retry ? (
                <button
                    type="button"
                    className="pay-button pay-button-small"
                    disabled={busy}
                    onClick={() => onRetry(payment)}
                >
                    <RefreshCw size={13} aria-hidden="true" />
                    {busy ? 'Retrying' : 'Retry'}
                </button>
            ) : (
                <a className="pay-button pay-button-small" href={payment.urls.view}>View</a>
            )}

            <button
                ref={anchorRef}
                type="button"
                className="pay-icon-button"
                aria-haspopup="menu"
                aria-expanded={open}
                aria-label={`More for ${payment.reference}`}
                onClick={() => setOpen((current) => !current)}
            >
                <Ellipsis size={16} aria-hidden="true" />
            </button>

            <Popover
                open={open}
                anchorRef={anchorRef}
                align="end"
                label={`Actions for ${payment.reference}`}
                className="pay-popover-list"
                onClose={() => setOpen(false)}
            >
                <a role="menuitem" href={payment.urls.view}>View details</a>
                <button type="button" role="menuitem" onClick={copyReference}>Copy reference</button>
                {canRefund && payment.urls.refund && (
                    <a role="menuitem" href={payment.urls.refund}>Refund this payment</a>
                )}
            </Popover>
        </div>
    );
}

export default function PaymentsTable({ payments = [], canRefund, busyId, onRetry }) {
    return (
        <div className="pay-table-wrap">
            <table className="pay-table">
                <thead>
                    <tr>
                        <th scope="col">Reference</th>
                        <th scope="col">Member</th>
                        <th scope="col">Plan</th>
                        <th scope="col" className="pay-align-end">Amount</th>
                        <th scope="col">Method</th>
                        <th scope="col">Provider</th>
                        <th scope="col">Status</th>
                        <th scope="col">Due / paid</th>
                        <th scope="col"><span className="pay-sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    {payments.map((payment) => (
                        <tr key={payment.id}>
                            <td>
                                <a className="pay-reference" href={payment.urls.view}>{payment.reference}</a>
                                {payment.member_reference && (
                                    <span className="pay-subtle">{payment.member_reference}</span>
                                )}
                            </td>
                            <td>
                                <div className="pay-member">
                                    <span className="pay-avatar" aria-hidden="true">{payment.member.initials}</span>
                                    <span>
                                        <span className="pay-member-name">{payment.member.name}</span>
                                        {payment.member.email && (
                                            <span className="pay-subtle">{payment.member.email}</span>
                                        )}
                                    </span>
                                </div>
                            </td>
                            <td>
                                <span className="pay-plan">{payment.plan}</span>
                                {payment.is_recurring && (
                                    <span className="pay-subtle pay-recurring">
                                        <Repeat size={11} aria-hidden="true" />
                                        Recurring
                                    </span>
                                )}
                            </td>
                            <td className="pay-align-end">
                                <span className="pay-amount-value">{payment.amount.formatted}</span>
                                {payment.amount.refunded && (
                                    <span className="pay-subtle">−{payment.amount.refunded} refunded</span>
                                )}
                            </td>
                            <td><MethodCell method={payment.method} /></td>
                            <td><span className="pay-provider-tag">{payment.provider.label}</span></td>
                            <td>
                                <span className="pay-status" data-tone={payment.status.tone}>
                                    {payment.status.label}
                                </span>
                                {payment.status.detail && (
                                    <span className="pay-subtle">{payment.status.detail}</span>
                                )}
                            </td>
                            <td>
                                <span className="pay-date">{payment.dates.due ?? '—'}</span>
                                <span className="pay-subtle">{payment.dates.paid ?? '—'}</span>
                            </td>
                            <td className="pay-actions-cell">
                                <RowActions
                                    payment={payment}
                                    canRefund={canRefund}
                                    busy={busyId === payment.id}
                                    onRetry={onRetry}
                                />
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
