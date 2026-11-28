import React, { useState } from 'react';
import { CreditCard, Pause, Play, RefreshCw, Trash2, X, Zap } from 'lucide-react';
import { Modal, SectionCard, postJson } from './bits';

/**
 * The sidebar Actions card: pause / resume / cancel / delete / change plan /
 * renew / go to payments. Each mutating action posts JSON and reloads on success.
 */
export default function ActionsCard({ payload, notify }) {
    const { permissions, urls, membership, changePlanOptions, minPauseDate } = payload;

    const [modal, setModal] = useState(null); // 'pause' | 'cancel' | 'change-plan' | 'delete' | 'record-payment'

    // Record-payment form (a missed payment taken by hand, or waived)
    const [recordMethod, setRecordMethod] = useState('cash');
    const [recordNote, setRecordNote] = useState('');
    const [busy, setBusy] = useState(false);
    const [formError, setFormError] = useState('');

    // Pause form
    const [resumeDate, setResumeDate] = useState('');
    const [pauseReason, setPauseReason] = useState('');

    // Cancel form
    const [cancelReason, setCancelReason] = useState('');
    const [cancelImmediate, setCancelImmediate] = useState(false);

    // Change-plan form
    const [newPlanId, setNewPlanId] = useState(null);
    const [changeImmediate, setChangeImmediate] = useState(true);

    const openModal = (name) => {
        setFormError('');
        setModal(name);
    };

    const closeModal = () => {
        if (!busy) {
            setModal(null);
        }
    };

    const run = async (action, { reloadAfter = true } = {}) => {
        setBusy(true);
        setFormError('');
        try {
            const data = await action();
            if (data?.redirect) {
                window.location.assign(data.redirect);
                return;
            }
            if (data?.message) {
                notify(data.message, 'green');
            }
            if (reloadAfter) {
                window.location.reload();
                return;
            }
            setBusy(false);
            setModal(null);
        } catch (error) {
            setFormError(error.message);
            if (modal === null) {
                notify(error.message, 'red');
            }
            setBusy(false);
        }
    };

    const submitPause = () => run(() => postJson(urls.pause, {
        resume_date: resumeDate,
        reason: pauseReason.trim() || null,
    }));

    const submitResume = () => run(() => postJson(urls.resume));

    const submitCancel = () => run(() => postJson(urls.cancel, {
        reason: cancelReason.trim(),
        immediate: cancelImmediate,
    }));

    const submitChangePlan = () => run(() => postJson(urls.changePlan, {
        new_plan_id: newPlanId,
        immediate: changeImmediate,
    }));

    const submitDelete = () => run(() => postJson(urls.destroy, null, 'DELETE'));

    const submitRenew = () => run(() => postJson(urls.renew));

    const submitRecordPayment = () => run(() => postJson(urls.recordPayment, {
        method: recordMethod,
        note: recordNote.trim() || null,
    }));

    // A coach can do none of these, so the card would be an empty box.
    const hasActions = permissions.canRecordPayment || permissions.canRenew || permissions.canPause
        || permissions.canResume || permissions.canCancel || permissions.underContract
        || permissions.canDelete || permissions.canChangePlan || Boolean(urls.payments);

    if (!hasActions) {
        return null;
    }

    return (
        <SectionCard icon={Zap} iconTone="amber" title="Actions">
            <div className="msd-actions">
                {permissions.canRecordPayment && (
                    <button type="button" className="msd-button" data-variant="green" data-block="true" disabled={busy} onClick={() => openModal('record-payment')} data-testid="membership-record-payment">
                        <CreditCard size={14} aria-hidden="true" />
                        Record Missed Payment
                    </button>
                )}

                {permissions.canRenew && !permissions.canRecordPayment && (
                    <button type="button" className="msd-button" data-variant="green" data-block="true" disabled={busy} onClick={submitRenew}>
                        <RefreshCw size={14} aria-hidden="true" />
                        Pay &amp; Renew
                    </button>
                )}

                {permissions.canPause && (
                    <button type="button" className="msd-button" data-block="true" disabled={busy} onClick={() => openModal('pause')}>
                        <Pause size={14} aria-hidden="true" />
                        Pause Membership
                    </button>
                )}

                {permissions.canResume && (
                    <button type="button" className="msd-button" data-variant="green" data-block="true" disabled={busy} onClick={submitResume}>
                        <Play size={14} aria-hidden="true" />
                        Resume Membership
                    </button>
                )}

                {permissions.canCancel && (
                    <button type="button" className="msd-button" data-variant="danger-outline" data-block="true" disabled={busy} onClick={() => openModal('cancel')}>
                        <X size={14} aria-hidden="true" />
                        Cancel Membership
                    </button>
                )}

                {permissions.underContract && (
                    <p className="msd-contract-note">
                        This membership is under its minimum contract term and can be cancelled
                        from {membership.contractNoticeDateLabel ?? 'a later date'}.
                    </p>
                )}

                {permissions.canDelete && (
                    <button type="button" className="msd-button" data-variant="danger-outline" data-block="true" disabled={busy} onClick={() => openModal('delete')}>
                        <Trash2 size={14} aria-hidden="true" />
                        Delete Membership
                    </button>
                )}

                {permissions.canChangePlan && (
                    <button type="button" className="msd-button" data-block="true" disabled={busy} onClick={() => openModal('change-plan')}>
                        <RefreshCw size={14} aria-hidden="true" />
                        Change Plan
                    </button>
                )}

                {/* The payments ledger needs finance access, so a coach gets no link. */}
                {urls.payments && (
                    <a className="msd-button" data-variant="blue-outline" data-block="true" href={urls.payments}>
                        <CreditCard size={14} aria-hidden="true" />
                        Record Payment / View Invoices
                    </a>
                )}
            </div>

            {modal === 'record-payment' && (
                <Modal
                    title="Record Missed Payment"
                    subtitle="The member is paid up again and can sign in. Any retry still queued is withdrawn."
                    onClose={closeModal}
                >
                    <label className="msd-field">
                        <span>How was it paid?</span>
                        <select value={recordMethod} onChange={(event) => setRecordMethod(event.target.value)}>
                            <option value="cash">Cash</option>
                            <option value="card">Card on the desk terminal</option>
                            <option value="bank_transfer">Bank transfer</option>
                            {permissions.canWaivePayment && (
                                <option value="waived">Waive this period (nothing paid)</option>
                            )}
                        </select>
                    </label>
                    <label className="msd-field">
                        <span>Note (optional)</span>
                        <input type="text" maxLength={500} value={recordNote} onChange={(event) => setRecordNote(event.target.value)} placeholder="e.g. paid at reception on Tuesday" />
                    </label>
                    {formError && <p className="msd-form-error">{formError}</p>}
                    <div className="msd-modal-actions">
                        <button type="button" className="msd-button" onClick={closeModal} disabled={busy}>Cancel</button>
                        <button type="button" className="msd-button" data-variant="green" onClick={submitRecordPayment} disabled={busy}>
                            {busy ? 'Saving…' : 'Record'}
                        </button>
                    </div>
                </Modal>
            )}

            {modal === 'pause' && (
                <Modal
                    title="Pause Membership"
                    subtitle="Billing and access stop until the membership resumes."
                    onClose={closeModal}
                >
                    {formError && <p className="msd-form-error">{formError}</p>}
                    <div className="msd-field">
                        <label htmlFor="msd-resume-date">Resume date</label>
                        <input
                            id="msd-resume-date"
                            type="date"
                            min={minPauseDate}
                            value={resumeDate}
                            onChange={(event) => setResumeDate(event.target.value)}
                        />
                    </div>
                    <div className="msd-field">
                        <label htmlFor="msd-pause-reason">Reason (optional)</label>
                        <textarea
                            id="msd-pause-reason"
                            rows={3}
                            value={pauseReason}
                            onChange={(event) => setPauseReason(event.target.value)}
                        />
                    </div>
                    <div className="msd-modal-actions">
                        <button type="button" className="msd-button" onClick={closeModal} disabled={busy}>Go Back</button>
                        <button type="button" className="msd-button" data-variant="primary" onClick={submitPause} disabled={busy || !resumeDate}>
                            {busy ? 'Pausing…' : 'Pause Membership'}
                        </button>
                    </div>
                </Modal>
            )}

            {modal === 'cancel' && (
                <Modal
                    title="Cancel Membership"
                    subtitle="Tell us why this membership is being cancelled."
                    onClose={closeModal}
                >
                    {formError && <p className="msd-form-error">{formError}</p>}
                    <div className="msd-field">
                        <label htmlFor="msd-cancel-reason">Reason</label>
                        <textarea
                            id="msd-cancel-reason"
                            rows={3}
                            value={cancelReason}
                            onChange={(event) => setCancelReason(event.target.value)}
                        />
                    </div>
                    <label className="msd-check">
                        <input
                            type="checkbox"
                            checked={cancelImmediate}
                            onChange={(event) => setCancelImmediate(event.target.checked)}
                        />
                        Cancel immediately (otherwise at the end of the billing period)
                    </label>
                    <div className="msd-modal-actions">
                        <button type="button" className="msd-button" onClick={closeModal} disabled={busy}>Go Back</button>
                        <button type="button" className="msd-button" data-variant="danger" onClick={submitCancel} disabled={busy || cancelReason.trim() === ''}>
                            {busy ? 'Cancelling…' : 'Cancel Membership'}
                        </button>
                    </div>
                </Modal>
            )}

            {modal === 'change-plan' && (
                <Modal
                    title="Change Plan"
                    subtitle="Pick the plan this membership should move to."
                    onClose={closeModal}
                >
                    {formError && <p className="msd-form-error">{formError}</p>}
                    <div className="msd-plan-options" role="radiogroup" aria-label="New plan">
                        {changePlanOptions.map((option) => (
                            <label
                                key={option.id}
                                className="msd-plan-option"
                                data-selected={newPlanId === option.id ? 'true' : undefined}
                                data-current={option.isCurrent ? 'true' : undefined}
                            >
                                <input
                                    type="radio"
                                    name="msd-new-plan"
                                    disabled={option.isCurrent}
                                    checked={newPlanId === option.id}
                                    onChange={() => setNewPlanId(option.id)}
                                />
                                <div>
                                    <p className="msd-plan-option-name">
                                        {option.name}{option.isCurrent ? ' (current plan)' : ''}
                                    </p>
                                    <p className="msd-plan-option-sub">{option.priceLabel} · {option.billingLabel}</p>
                                </div>
                            </label>
                        ))}
                    </div>
                    <label className="msd-check">
                        <input
                            type="checkbox"
                            checked={changeImmediate}
                            onChange={(event) => setChangeImmediate(event.target.checked)}
                        />
                        Apply immediately (otherwise from the next billing period)
                    </label>
                    <div className="msd-modal-actions">
                        <button type="button" className="msd-button" onClick={closeModal} disabled={busy}>Go Back</button>
                        <button type="button" className="msd-button" data-variant="primary" onClick={submitChangePlan} disabled={busy || !newPlanId}>
                            {busy ? 'Changing…' : 'Change Plan'}
                        </button>
                    </div>
                </Modal>
            )}

            {modal === 'delete' && (
                <Modal
                    title="Delete Membership"
                    subtitle="This removes the membership entry, and the member profile too if this is their only membership. If this membership is paid by Direct Debit or card, those payments are cancelled. This cannot be undone."
                    onClose={closeModal}
                >
                    {formError && <p className="msd-form-error">{formError}</p>}
                    <div className="msd-modal-actions">
                        <button type="button" className="msd-button" onClick={closeModal} disabled={busy}>Go Back</button>
                        <button type="button" className="msd-button" data-variant="danger" onClick={submitDelete} disabled={busy}>
                            {busy ? 'Deleting…' : 'Delete Membership'}
                        </button>
                    </div>
                </Modal>
            )}
        </SectionCard>
    );
}
