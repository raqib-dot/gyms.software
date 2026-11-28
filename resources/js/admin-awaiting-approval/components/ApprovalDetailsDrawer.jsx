import React, { useEffect, useState } from 'react';
import { CheckCircle2, LoaderCircle, X } from 'lucide-react';
import { ChecklistBadge, RiskBadge, RoleBadge, StatusBadge } from './ApprovalBadges';

const asArray = (value) => (Array.isArray(value) ? value : []);

const gymOwnerBaseName = (approval) => {
    const gymName = String(approval?.gym?.name || '').trim();
    return gymName.replace(/\s+gym$/i, '').trim() || 'Gym';
};

const displayUserForApproval = (approval) => {
    const userName = String(approval?.user?.name || '').trim();
    const gymName = String(approval?.gym?.name || '').trim().toLowerCase();
    const gymBase = gymOwnerBaseName(approval);
    const normalizedUser = userName.toLowerCase();
    const name = !userName || normalizedUser === gymName || normalizedUser === gymBase.toLowerCase()
        ? `${gymBase} Owner`
        : userName;

    return {
        name,
        email: approval?.user?.email || 'Email unavailable',
    };
};

function DetailField({ label, value }) {
    return (
        <div className="aap-detail-field">
            <span>{label}</span>
            <strong>{value ?? '-'}</strong>
        </div>
    );
}

export default function ApprovalDetailsDrawer({
    detail,
    loading = false,
    error,
    actionLoading = false,
    onClose,
    onApprove,
    onReject,
}) {
    const approval = detail?.approval;
    const displayUser = approval ? displayUserForApproval(approval) : null;
    const [notes, setNotes] = useState('');

    useEffect(() => {
        setNotes('');
    }, [approval?.id]);

    if (!detail) {
        return null;
    }

    return (
        <div className="aap-drawer-backdrop" role="presentation">
            <aside className="aap-drawer" role="dialog" aria-modal="true" aria-labelledby="approval-drawer-title">
                <header className="aap-drawer-header">
                    <div>
                        <h2 id="approval-drawer-title">{displayUser?.name || 'Approval details'}</h2>
                        <p>{displayUser?.email || 'Loading applicant details...'}</p>
                    </div>
                    <button type="button" aria-label="Close approval details" onClick={onClose}>
                        <X size={18} aria-hidden="true" />
                    </button>
                </header>

                {loading ? (
                    <div className="aap-drawer-loading">
                        <LoaderCircle size={26} aria-hidden="true" />
                        Loading approval details...
                    </div>
                ) : error ? (
                    <div className="aap-drawer-error" role="alert">{error.message || 'Unable to load details.'}</div>
                ) : approval ? (
                    <>
                        <section className="aap-drawer-section">
                            <div className="aap-detail-badges">
                                <RoleBadge approval={approval} />
                                <StatusBadge approval={approval} />
                                <RiskBadge approval={approval} />
                            </div>
                            <div className="aap-detail-grid">
                                <DetailField label="Applicant" value={displayUser.name} />
                                <DetailField label="Email" value={displayUser.email} />
                                <DetailField label="Gym" value={approval.gym?.name} />
                                <DetailField label="Package selected" value={approval.package_name || approval.gym?.plan_name || 'No package selected'} />
                                <DetailField label="Onboarding status" value={approval.onboarding_status} />
                                <DetailField label="Signup date" value={approval.signup_date || approval.submitted_label} />
                                <DetailField label="Email verified" value={approval.email_verified ? 'Yes' : 'No'} />
                                <DetailField label="Phone verified" value={approval.phone_verified ? 'Yes' : 'No'} />
                                <DetailField label="Billing method" value={approval.billing_method_selected ? 'Selected' : 'Missing'} />
                                <DetailField label="IP / Country" value={[approval.ip_address, approval.country].filter(Boolean).join(' / ') || '-'} />
                            </div>
                        </section>

                        <section className="aap-drawer-section">
                            <h3>Manual Review Checklist</h3>
                            <div className="aap-checklist">
                                {Object.entries(approval.checklist ?? {}).map(([key, item]) => (
                                    <div key={key}>
                                        <span>{item.label}</span>
                                        <ChecklistBadge passed={Boolean(item.passed)} />
                                    </div>
                                ))}
                            </div>
                        </section>

                        <section className="aap-drawer-section">
                            <h3>Risk Flags</h3>
                            {asArray(approval.flags).length ? (
                                <ul className="aap-flag-list">
                                    {approval.flags.map((flag) => <li key={flag}>{flag}</li>)}
                                </ul>
                            ) : (
                                <p className="aap-muted-line">No risk flags returned by the approval checks.</p>
                            )}
                        </section>

                        <section className="aap-drawer-section">
                            <h3>Admin Notes</h3>
                            <label className="aap-field">
                                <span>Notes</span>
                                <textarea value={notes} rows={5} onChange={(event) => setNotes(event.target.value)} />
                            </label>
                        </section>

                        <section className="aap-drawer-section">
                            <h3>Audit History</h3>
                            <div className="aap-audit-list">
                                {asArray(approval.audit_history).map((event) => (
                                    <div key={`${event.label}-${event.timestamp}`}>
                                        <CheckCircle2 size={15} aria-hidden="true" />
                                        <span>{event.label}</span>
                                        <small>{event.description}</small>
                                    </div>
                                ))}
                            </div>
                        </section>

                        <footer className="aap-drawer-actions">
                            <button type="button" className="aap-modal-secondary" onClick={onClose} disabled={actionLoading}>Close</button>
                            <button type="button" className="aap-modal-danger" onClick={() => onReject(approval)} disabled={actionLoading}>Reject</button>
                            <button
                                type="button"
                                className="aap-modal-primary"
                                onClick={() => onApprove(approval, approval.status === 'manual_review' ? 'manual' : 'standard', notes)}
                                disabled={actionLoading}
                            >
                                {actionLoading ? 'Working...' : approval.status === 'manual_review' ? 'Approve Manually' : 'Approve'}
                            </button>
                        </footer>
                    </>
                ) : null}
            </aside>
        </div>
    );
}
