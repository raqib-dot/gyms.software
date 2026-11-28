import React from 'react';
import { Send } from 'lucide-react';

export default function OutboundPaymentsPanel({ payments, canSend, blockedReason, busyAction, onSend, onCancel }) {
    const awaitingApproval = payments.some((payment) => payment.awaiting_approval);

    return (
        <div className="gcm-panel" id="gcs-outbound">
            <div className="gcm-toolbar">
                <h2 className="gcs-panel-title">Money sent to this member</h2>
                <button
                    type="button"
                    className="gcm-button"
                    disabled={!canSend}
                    title={canSend ? undefined : (blockedReason || 'Needs a mandate and a connected account.')}
                    onClick={onSend}
                >
                    <Send size={14} aria-hidden="true" />
                    Send money
                </button>
            </div>

            {awaitingApproval && (
                <p className="gcs-panel-note">
                    A payment awaiting approval goes out once someone approves it in your GoCardless dashboard.
                </p>
            )}

            <div className="gcm-table-scroll">
                <table className="gcm-table gcs-table">
                    <thead>
                        <tr>
                            <th>Description</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Sent</th>
                            <th className="gcs-th-action">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        {payments.length === 0 && (
                            <tr>
                                <td colSpan={5}>
                                    <div className="gcm-empty">
                                        <strong>Nothing sent yet</strong>
                                        Money you send to this member&apos;s bank account through GoCardless shows here.
                                    </div>
                                </td>
                            </tr>
                        )}
                        {payments.map((payment) => (
                            <tr key={payment.id}>
                                <td>
                                    <p className="gcm-cell-main">{payment.description}</p>
                                    <p className="gcm-cell-sub">
                                        <span className="gcs-mono">{payment.id}</span>
                                        {payment.reference && <> · Ref {payment.reference}</>}
                                    </p>
                                </td>
                                <td>{payment.amount}</td>
                                <td>
                                    <span className="gcm-badge" data-tone={payment.status.tone}>{payment.status.label}</span>
                                    {payment.status_reason && <p className="gcm-cell-sub">{payment.status_reason}</p>}
                                </td>
                                <td>
                                    <p className="gcm-cell-main">{payment.created_at ?? '—'}</p>
                                    {payment.created_by && <p className="gcm-cell-sub">by {payment.created_by}</p>}
                                </td>
                                <td className="gcs-td-action">
                                    {payment.can_cancel && (
                                        <button
                                            type="button"
                                            className="gcm-row-button"
                                            disabled={busyAction === `cancel-outbound-${payment.id}`}
                                            onClick={() => onCancel(payment)}
                                        >
                                            Cancel
                                        </button>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
