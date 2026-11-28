import React, { useCallback, useEffect, useRef, useState } from 'react';
import { AlertTriangle, ArrowLeft, XCircle } from 'lucide-react';
import ActionsCard from './components/ActionsCard';
import { CheckInsCard, PaymentsCard, TimelineCard } from './components/HistoryCards';
import MembershipInfoCard from './components/MembershipInfoCard';
import MetricCards from './components/MetricCards';
import { BillingSnapshotCard, NotesCard, PlanFeaturesCard } from './components/SideCards';
import StripeCardCard from './components/StripeCardCard';
import { Modal, postJson, takeReloadToast } from './components/bits';

export default function MembershipShowApp({ payload }) {
    const [toast, setToast] = useState(null);
    const toastTimer = useRef(null);

    const [memberDeleteOpen, setMemberDeleteOpen] = useState(false);
    const [memberDeleteBusy, setMemberDeleteBusy] = useState(false);
    const [memberDeleteError, setMemberDeleteError] = useState('');

    const notify = useCallback((message, tone = 'green') => {
        setToast({ message, tone });
        window.clearTimeout(toastTimer.current);
        toastTimer.current = window.setTimeout(() => setToast(null), 4000);
    }, []);

    // A message an action left behind before it reloaded the page.
    useEffect(() => {
        const message = takeReloadToast();
        if (message) {
            notify(message, 'green');
        }
    }, [notify]);

    if (!payload) {
        return (
            <div className="membership-show">
                <section className="msd-card">
                    <div className="msd-card-body">
                        <h1 style={{ margin: 0, fontSize: 18, fontWeight: 700 }}>Membership details</h1>
                        <p className="msd-page-sub">The page data could not be loaded. Refresh the page to try again.</p>
                    </div>
                </section>
            </div>
        );
    }

    const { membership, permissions, urls } = payload;

    const deleteMember = async () => {
        setMemberDeleteBusy(true);
        setMemberDeleteError('');
        try {
            // Come back to the memberships list: the membership this page
            // shows is deleted along with the member.
            const data = await postJson(urls.memberDelete, { redirect_to: urls.back }, 'DELETE');
            window.location.assign(data.redirect ?? urls.back);
        } catch (error) {
            setMemberDeleteError(error.message);
            setMemberDeleteBusy(false);
        }
    };

    return (
        <div className="membership-show">
            <header className="msd-page-head">
                <div>
                    <h1>Membership Details</h1>
                    <p className="msd-page-sub">{membership.number}</p>
                </div>
                <a className="msd-button" href={urls.back}>
                    <ArrowLeft size={14} aria-hidden="true" />
                    {permissions.canViewPayments ? 'Back to Membership Plans' : 'Back to Members'}
                </a>
            </header>

            <MetricCards membership={membership} />

            {membership.status === 'paused' && (
                <div className="msd-banner" data-tone="amber">
                    <AlertTriangle size={16} aria-hidden="true" style={{ flex: 'none', marginTop: 1 }} />
                    <div>
                        <strong>Membership Paused</strong>
                        <p>
                            Paused on {membership.pausedAtLabel ?? '—'}.
                            {' '}Scheduled to resume on {membership.pauseResumeDateLabel ?? '—'}.
                        </p>
                    </div>
                </div>
            )}

            {membership.status === 'cancelled' && (
                <div className="msd-banner" data-tone="red">
                    <XCircle size={16} aria-hidden="true" style={{ flex: 'none', marginTop: 1 }} />
                    <div>
                        <strong>Membership Cancelled</strong>
                        <p>
                            Cancelled on {membership.cancelledAtLabel ?? '—'}.
                            {membership.cancellationReason ? ` Reason: ${membership.cancellationReason}` : ''}
                        </p>
                    </div>
                </div>
            )}

            <div className="msd-grid">
                <div className="msd-column">
                    <MembershipInfoCard payload={payload} onDeleteMember={() => setMemberDeleteOpen(true)} />
                    {/* Staff without finance access (coaches) get no payment records. */}
                    {permissions.canViewPayments && <PaymentsCard payments={payload.payments} />}
                    <div className="msd-split">
                        <CheckInsCard checkIns={payload.checkIns} />
                        <TimelineCard timeline={payload.timeline} activityLogUrl={urls.activityLog} />
                    </div>
                </div>

                <div className="msd-column">
                    <ActionsCard payload={payload} notify={notify} />
                    <PlanFeaturesCard features={payload.planFeatures} />
                    <BillingSnapshotCard payload={payload} notify={notify} />
                    <StripeCardCard stripeCard={payload.stripeCard} />
                    <NotesCard payload={payload} notify={notify} />
                </div>
            </div>

            {memberDeleteOpen && permissions.canDeleteMember && (
                <Modal
                    title="Delete Member"
                    subtitle="This deletes the member profile and cancels any Direct Debit or card payments they set up. This cannot be undone."
                    onClose={() => !memberDeleteBusy && setMemberDeleteOpen(false)}
                >
                    {memberDeleteError && <p className="msd-form-error">{memberDeleteError}</p>}
                    <div className="msd-modal-actions">
                        <button type="button" className="msd-button" onClick={() => setMemberDeleteOpen(false)} disabled={memberDeleteBusy}>
                            Go Back
                        </button>
                        <button type="button" className="msd-button" data-variant="danger" onClick={deleteMember} disabled={memberDeleteBusy}>
                            {memberDeleteBusy ? 'Deleting…' : 'Delete Member'}
                        </button>
                    </div>
                </Modal>
            )}

            {toast && (
                <div className="msd-toast" data-tone={toast.tone} role="status">
                    {toast.message}
                </div>
            )}
        </div>
    );
}
