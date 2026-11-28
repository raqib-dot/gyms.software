import React, { useEffect, useMemo, useState } from 'react';
import {
    ArrowLeft, Banknote, CalendarClock, Check, ClipboardList,
    Loader2, RefreshCw, Tag, UserRound, Wallet,
} from 'lucide-react';
import { planMatchesGender, plansForGender } from '../members-create/components/planAudience';
import MemberPicker from './components/MemberPicker';
import PlanGrid from './components/PlanGrid';

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

const formatDisplayDate = (iso) => {
    if (!iso) {
        return '';
    }
    const [year, month, day] = iso.split('-');

    return `${day}/${month}/${year}`;
};

const PAYMENT_METHODS = [
    {
        value: 'push_account',
        label: 'Push to Account',
        sub: "Puts the charge on the member's account. The kiosk asks them to pay when they next sign in.",
        icon: Wallet,
    },
    {
        value: 'push_till',
        label: 'Push to Till',
        sub: 'Sends the sale to the till, where staff take the cash payment.',
        icon: Banknote,
    },
];

export default function MembershipCreateApp({ payload }) {
    const today = payload?.today ?? new Date().toISOString().slice(0, 10);
    const members = payload?.members ?? [];
    const plans = payload?.plans ?? [];

    const preselected = payload?.preselectedMemberId != null ? String(payload.preselectedMemberId) : '';
    const preselectedEligible = preselected !== ''
        && members.some((member) => String(member.id) === preselected);

    const [memberId, setMemberId] = useState(preselectedEligible ? preselected : '');
    const [planId, setPlanId] = useState('');
    const [startDate, setStartDate] = useState(today);
    const [paymentMethod, setPaymentMethod] = useState('');
    const [notes, setNotes] = useState('');
    const [errors, setErrors] = useState({});
    const [submitError, setSubmitError] = useState(null);
    const [submitting, setSubmitting] = useState(false);
    const [clearedForName, setClearedForName] = useState(null);

    const selectedMember = useMemo(
        () => members.find((member) => String(member.id) === memberId) ?? null,
        [members, memberId],
    );
    const selectedPlan = useMemo(
        () => plans.find((plan) => String(plan.id) === planId) ?? null,
        [plans, planId],
    );

    // A gym that charges women and men differently sells a plan for each. Show
    // the plans the chosen member can actually be put on. Until a member is
    // chosen, and for the many members with no gender recorded, the whole list
    // shows, so staff are never left with nothing to pick.
    const memberGender = selectedMember?.gender ?? null;
    const offeredPlans = useMemo(() => plansForGender(plans, memberGender), [plans, memberGender]);
    const noneForMember = plans.length > 0 && offeredPlans.length === 0;

    // Picking a different member can rule out the plan already chosen. Drop it
    // and say so, rather than send a plan the server will refuse on submit.
    useEffect(() => {
        if (selectedPlan && !planMatchesGender(selectedPlan, memberGender)) {
            setPlanId('');
            setClearedForName(selectedMember?.name ?? null);
        }
    }, [selectedPlan, memberGender, selectedMember]);

    const planNotice = clearedForName
        ? `That plan is not available to ${clearedForName}, so it was cleared. Pick another one.`
        : null;

    const clearError = (field) => setErrors((current) => {
        if (!current[field]) {
            return current;
        }
        const next = { ...current };
        delete next[field];

        return next;
    });

    const submit = async () => {
        if (submitting) {
            return;
        }
        setSubmitError(null);

        const found = {};
        if (memberId === '') {
            found.user_id = 'Select a member.';
        }
        if (planId === '') {
            found.membership_plan_id = 'Select a plan.';
        }
        if (paymentMethod === '') {
            found.payment_method = 'Select a payment method.';
        }
        if (Object.keys(found).length > 0) {
            setErrors(found);

            return;
        }

        const data = new FormData();
        data.append('user_id', memberId);
        data.append('membership_plan_id', planId);
        data.append('payment_method', paymentMethod);
        if (startDate) {
            data.append('start_date', startDate);
        }
        if (notes.trim() !== '') {
            data.append('notes', notes.trim());
        }

        setSubmitting(true);
        try {
            const response = await fetch(payload.urls.store, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: data,
            });

            if (response.status === 422) {
                const body = await response.json();
                const flat = {};
                Object.entries(body.errors ?? {}).forEach(([field, messages]) => {
                    flat[field] = Array.isArray(messages) ? messages[0] : String(messages);
                });
                setErrors(flat);
                if (Object.keys(flat).length === 0) {
                    setSubmitError(body.message ?? 'The membership could not be created. Check the form and try again.');
                }
                setSubmitting(false);

                return;
            }

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const body = await response.json();
            if (body.redirect) {
                window.location.assign(body.redirect);

                return; // Keep the button in its busy state while the browser navigates.
            }
            setSubmitting(false);
        } catch (submitFailure) {
            console.error('Membership create failed.', submitFailure);
            setSubmitError('The membership could not be created — the request failed. Check your connection and try again.');
            setSubmitting(false);
        }
    };

    if (!payload) {
        return (
            <div className="memberships-create">
                <section className="msc-card">
                    <h1 className="msc-title">Create Membership</h1>
                    <p className="msc-sub">The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    let summaryNote = null;
    if (selectedPlan) {
        const startLine = `This membership will start on ${formatDisplayDate(startDate || today)}. ${selectedPlan.renewalNote}`;
        if (selectedPlan.isFree) {
            summaryNote = `${startLine} There is nothing to pay, so it activates straight away.`;
        } else if (paymentMethod === 'push_till') {
            summaryNote = `${startLine} It stays inactive until the payment is taken at the till.`;
        } else if (paymentMethod === 'push_account') {
            summaryNote = `${startLine} It stays inactive until the member pays at the kiosk.`;
        } else {
            summaryNote = startLine;
        }
    }

    return (
        <div className="memberships-create">
            <header className="msc-header">
                <div>
                    <h1 className="msc-title">Create Membership</h1>
                    <p className="msc-sub">Assign a plan to a member and record payment.</p>
                </div>
                <a className="msc-btn msc-btn-ghost" href={payload.urls.back}>
                    <ArrowLeft size={14} aria-hidden="true" /> Back to Membership Plans
                </a>
            </header>

            {preselected !== '' && !preselectedEligible && (
                <p className="msc-notice" role="status">
                    That member can&apos;t be picked here. They may already have an active or paused membership.
                </p>
            )}

            <section className="msc-card">
                <div className="msc-top-grid">
                    <div className="msc-field">
                        <span className="msc-label">Member <span className="msc-required">*</span></span>
                        <MemberPicker
                            members={members}
                            selectedId={memberId}
                            onSelect={(id) => {
                                setMemberId(id);
                                setClearedForName(null);
                                clearError('user_id');
                            }}
                            error={errors.user_id}
                        />
                        {errors.user_id && <p className="msc-field-error" role="alert">{errors.user_id}</p>}
                    </div>

                    <div className="msc-field">
                        <label className="msc-label" htmlFor="msc-start-date">
                            Start Date <span className="msc-required">*</span>
                        </label>
                        <input
                            id="msc-start-date"
                            type="date"
                            className={`msc-input${errors.start_date ? ' has-error' : ''}`}
                            value={startDate}
                            min={today}
                            onChange={(event) => {
                                setStartDate(event.target.value);
                                clearError('start_date');
                            }}
                        />
                        {errors.start_date && <p className="msc-field-error" role="alert">{errors.start_date}</p>}
                    </div>

                    <div className="msc-field">
                        <span className="msc-label">Payment Method <span className="msc-required">*</span></span>
                        <div className={`msc-pay-panel${errors.payment_method ? ' has-error' : ''}`} role="radiogroup" aria-label="Payment method">
                            {PAYMENT_METHODS.map((method) => {
                                const active = paymentMethod === method.value;
                                const Icon = method.icon;

                                return (
                                    <button
                                        key={method.value}
                                        type="button"
                                        role="radio"
                                        aria-checked={active}
                                        className={`msc-pay-option${active ? ' is-selected' : ''}`}
                                        onClick={() => {
                                            setPaymentMethod(active ? '' : method.value);
                                            clearError('payment_method');
                                        }}
                                    >
                                        <span className={`msc-pay-box${active ? ' is-on' : ''}`} aria-hidden="true">
                                            {active && <Check size={12} strokeWidth={3} />}
                                        </span>
                                        <span className="msc-pay-text">
                                            <span className="msc-pay-label"><Icon size={14} aria-hidden="true" /> {method.label}</span>
                                            <span className="msc-pay-sub">{method.sub}</span>
                                        </span>
                                    </button>
                                );
                            })}
                        </div>
                        {errors.payment_method && <p className="msc-field-error" role="alert">{errors.payment_method}</p>}
                    </div>
                </div>
            </section>

            <PlanGrid
                plans={offeredPlans}
                selectedId={planId}
                onSelect={(id) => {
                    setPlanId(id);
                    setClearedForName(null);
                    clearError('membership_plan_id');
                }}
                error={errors.membership_plan_id}
                notice={planNotice}
                noneForMember={noneForMember}
            />

            {selectedPlan && (
                <section className="msc-facts" aria-label="Plan terms">
                    <div className="msc-fact">
                        <span className="msc-fact-icon" aria-hidden="true"><Tag size={15} /></span>
                        <div>
                            <p className="msc-fact-title">{selectedPlan.joiningFeeLabel ? `${selectedPlan.joiningFeeLabel} Joining Fee` : 'No Joining Fee'}</p>
                            <p className="msc-fact-sub">{selectedPlan.joiningFeeLabel ? 'Not added to the payment here. Take it separately.' : 'This plan has no joining fee.'}</p>
                        </div>
                    </div>
                    <div className="msc-fact">
                        <span className="msc-fact-icon" aria-hidden="true"><ClipboardList size={15} /></span>
                        <div>
                            <p className="msc-fact-title">{selectedPlan.commitmentLabel}</p>
                            <p className="msc-fact-sub">How long the member is committed for.</p>
                        </div>
                    </div>
                    <div className="msc-fact">
                        <span className="msc-fact-icon" aria-hidden="true"><CalendarClock size={15} /></span>
                        <div>
                            <p className="msc-fact-title">{selectedPlan.billingLabel}</p>
                            <p className="msc-fact-sub">How this plan bills.</p>
                        </div>
                    </div>
                    <div className="msc-fact">
                        <span className="msc-fact-icon" aria-hidden="true"><RefreshCw size={15} /></span>
                        <div>
                            <p className="msc-fact-title">{selectedPlan.autoRenew ? 'Auto Renew' : 'No Auto Renew'}</p>
                            <p className="msc-fact-sub">{selectedPlan.autoRenew ? 'Renews automatically until cancelled.' : 'Ends after its term unless renewed.'}</p>
                        </div>
                    </div>
                </section>
            )}

            <section className="msc-card">
                <header className="msc-card-head">
                    <span className="msc-card-icon" aria-hidden="true"><UserRound size={16} /></span>
                    <div>
                        <h2 className="msc-card-title">Membership Summary</h2>
                    </div>
                </header>

                <div className="msc-summary-grid">
                    <div>
                        <dl className="msc-summary-list">
                            <div className="msc-summary-row">
                                <dt>Member</dt>
                                <dd>{selectedMember ? selectedMember.name : '—'}</dd>
                            </div>
                            <div className="msc-summary-row">
                                <dt>Plan</dt>
                                <dd>{selectedPlan ? `${selectedPlan.name} (${selectedPlan.durationLabel})` : '—'}</dd>
                            </div>
                            <div className="msc-summary-row">
                                <dt>Start Date</dt>
                                <dd>{formatDisplayDate(startDate || today)}</dd>
                            </div>
                            <div className="msc-summary-row">
                                <dt>Billing</dt>
                                <dd>{selectedPlan ? selectedPlan.billingLabel : '—'}</dd>
                            </div>
                            {selectedPlan?.joiningFeeLabel && (
                                <div className="msc-summary-row">
                                    {/* Not in the amount below: this screen does not charge it. */}
                                    <dt>Joining Fee (take separately)</dt>
                                    <dd>{selectedPlan.joiningFeeLabel}</dd>
                                </div>
                            )}
                            <div className="msc-summary-row msc-summary-amount">
                                <dt>Amount</dt>
                                <dd>{selectedPlan ? selectedPlan.priceLabel : '—'}</dd>
                            </div>
                        </dl>
                    </div>

                    <div>
                        <label className="msc-label" htmlFor="msc-notes">Notes (Optional)</label>
                        <textarea
                            id="msc-notes"
                            className={`msc-input msc-textarea${errors.notes ? ' has-error' : ''}`}
                            rows={4}
                            maxLength={1000}
                            placeholder="Add any notes about this membership..."
                            value={notes}
                            onChange={(event) => {
                                setNotes(event.target.value);
                                clearError('notes');
                            }}
                        />
                        {errors.notes && <p className="msc-field-error" role="alert">{errors.notes}</p>}

                        {summaryNote && (
                            <p className="msc-summary-note" role="status">{summaryNote}</p>
                        )}
                    </div>
                </div>

                <footer className="msc-footer">
                    {submitError && <p className="msc-field-error msc-footer-error" role="alert">{submitError}</p>}
                    <div className="msc-footer-actions">
                        <a className="msc-btn msc-btn-ghost" href={payload.urls.back}>Cancel</a>
                        <button type="button" className="msc-btn msc-btn-primary" disabled={submitting} onClick={submit}>
                            {submitting
                                ? <Loader2 size={14} className="msc-spin" aria-hidden="true" />
                                : <Check size={14} aria-hidden="true" />}
                            {submitting ? 'Creating…' : 'Create Membership'}
                        </button>
                    </div>
                </footer>
            </section>
        </div>
    );
}
