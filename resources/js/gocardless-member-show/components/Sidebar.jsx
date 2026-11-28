import React from 'react';
import {
    Ban,
    CalendarClock,
    CircleCheck,
    History,
    Lock,
    Pause,
    Play,
    RotateCcw,
    Send,
    ShieldAlert,
    SlidersHorizontal,
    TriangleAlert,
    Undo2,
    UserRound,
} from 'lucide-react';

function DetailRow({ label, children }) {
    return (
        <div className="gcs-detail-row">
            <dt>{label}</dt>
            <dd>{children ?? '—'}</dd>
        </div>
    );
}

export default function Sidebar({ member, details, actions, risk, busyAction, onOpenDialog, onRetry }) {
    const canRefund = actions.refundable.length > 0;
    const subscriptionAction = actions.subscription.can_resume
        ? { kind: 'resume', label: 'Resume subscription', icon: Play, enabled: true }
        : { kind: 'pause', label: 'Pause subscription', icon: Pause, enabled: actions.subscription.can_pause };

    return (
        <aside className="gcs-aside">
            <div className="gcs-side-card">
                <div className="gcs-side-head">
                    <h2><UserRound size={15} aria-hidden="true" /> Member profile</h2>
                    {member.edit_url && <a className="gcm-button gcs-side-button" href={member.edit_url}>Edit</a>}
                </div>
                <dl className="gcs-details">
                    <DetailRow label="Email">{member.email || null}</DetailRow>
                    <DetailRow label="Member number">{member.member_number || null}</DetailRow>
                    <DetailRow label="Payment method">{details.payment_method}</DetailRow>
                    <DetailRow label="Action required">
                        {details.action_required
                            ? (
                                <span className="gcs-flag" data-tone="warn">
                                    <TriangleAlert size={13} aria-hidden="true" />
                                    {details.action_reason}
                                </span>
                            )
                            : (
                                <span className="gcs-flag" data-tone="good">
                                    <CircleCheck size={13} aria-hidden="true" />
                                    No
                                </span>
                            )}
                    </DetailRow>
                </dl>
            </div>

            <div className="gcs-side-card" id="gcs-mandate">
                <div className="gcs-side-head">
                    <h2><ShieldAlert size={15} aria-hidden="true" /> Mandate &amp; billing details</h2>
                </div>
                <dl className="gcs-details">
                    <DetailRow label="Mandate status">
                        {details.mandate_status && (
                            <span className="gcm-badge" data-tone={details.mandate_status.tone}>
                                {details.mandate_status.label}
                            </span>
                        )}
                    </DetailRow>
                    <DetailRow label="Mandate reference">
                        {details.mandate_reference && <span className="gcs-mono">{details.mandate_reference}</span>}
                    </DetailRow>
                    <DetailRow label="Billing cycle">{details.billing_cycle}</DetailRow>
                    <DetailRow label="Start date">{details.start_date}</DetailRow>
                    <DetailRow label="Last successful payment">{details.last_successful_payment}</DetailRow>
                    <DetailRow label="Retry status">
                        <span className="gcs-flag" data-tone={details.retry_status.tone}>
                            {details.retry_status.tone === 'good'
                                ? <CircleCheck size={13} aria-hidden="true" />
                                : <RotateCcw size={13} aria-hidden="true" />}
                            {details.retry_status.label}
                        </span>
                    </DetailRow>
                </dl>
            </div>

            <div className="gcs-side-card" id="gcs-actions">
                <div className="gcs-side-head">
                    <h2><SlidersHorizontal size={15} aria-hidden="true" /> Actions</h2>
                </div>
                <p className="gcs-side-note">
                    Refunds for settled GoCardless payments go through your connected gym account.
                </p>
                <div className="gcs-action-grid">
                    <a className="gcm-button gcs-action" href={actions.history_url}>
                        <History size={14} aria-hidden="true" />
                        Open payment history
                    </a>
                    <button
                        type="button"
                        className="gcm-button gcs-action"
                        disabled={!canRefund || busyAction === 'refund'}
                        title={canRefund ? undefined : 'No settled payments are available to refund.'}
                        onClick={() => onOpenDialog({ kind: 'refund' })}
                    >
                        {canRefund ? <Undo2 size={14} aria-hidden="true" /> : <Lock size={14} aria-hidden="true" />}
                        Refund a payment
                    </button>
                    <button
                        type="button"
                        className="gcm-button gcs-action"
                        disabled={!subscriptionAction.enabled || busyAction === subscriptionAction.kind}
                        title={subscriptionAction.enabled
                            ? undefined
                            : 'Needs an active GoCardless subscription and a connected account.'}
                        onClick={() => onOpenDialog({ kind: subscriptionAction.kind })}
                    >
                        <subscriptionAction.icon size={14} aria-hidden="true" />
                        {subscriptionAction.label}
                    </button>
                    <button
                        type="button"
                        className="gcm-button gcs-action"
                        disabled={!actions.instalments.can_create}
                        title={actions.instalments.can_create
                            ? undefined
                            : 'Needs an active mandate and a connected account.'}
                        onClick={() => onOpenDialog({ kind: 'instalment-plan' })}
                    >
                        <CalendarClock size={14} aria-hidden="true" />
                        Set up instalment plan
                    </button>
                    {actions.outbound.enabled && (
                        <button
                            type="button"
                            className="gcm-button gcs-action"
                            disabled={!actions.outbound.can_send}
                            title={actions.outbound.can_send
                                ? undefined
                                : (actions.outbound.blocked_reason || 'Needs a mandate and a connected account.')}
                            onClick={() => onOpenDialog({ kind: 'send-money' })}
                        >
                            <Send size={14} aria-hidden="true" />
                            Send money
                        </button>
                    )}
                    <button
                        type="button"
                        className="gcm-button gcs-action gcs-action-danger"
                        disabled={!actions.mandate.can_cancel || busyAction === 'cancel-mandate'}
                        title={actions.mandate.can_cancel
                            ? undefined
                            : 'Needs an active mandate and a connected account.'}
                        onClick={() => onOpenDialog({ kind: 'cancel-mandate' })}
                    >
                        <Ban size={14} aria-hidden="true" />
                        Cancel mandate
                    </button>
                </div>
            </div>

            <div className="gcs-side-card gcs-risk" data-tone={risk.tone} id="gcs-risk">
                <div className="gcs-side-head">
                    <h2>
                        {risk.tone === 'good'
                            ? <CircleCheck size={15} aria-hidden="true" />
                            : <TriangleAlert size={15} aria-hidden="true" />}
                        Risk &amp; alerts
                    </h2>
                </div>
                <p className="gcs-risk-title" data-tone={risk.tone}>{risk.title}</p>
                <p className="gcs-side-note">{risk.message}</p>
                {risk.retry_url && (
                    <button
                        type="button"
                        className="gcm-button gcs-action"
                        disabled={busyAction === 'retry'}
                        onClick={() => onRetry(risk.retry_url)}
                    >
                        <RotateCcw size={14} aria-hidden="true" />
                        Retry last payment
                    </button>
                )}
            </div>
        </aside>
    );
}
