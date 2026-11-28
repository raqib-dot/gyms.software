import React, { useEffect, useMemo, useState } from 'react';
import { CheckCircle2, CreditCard } from 'lucide-react';
import { SectionCard, SelectField } from '../../members-create/components/fields';
import { planMatchesGender, plansForGender } from '../../members-create/components/planAudience';

/** The plan's own "Available to" label, lowercased to sit inside a sentence. */
const audiencePhrase = (plan) => {
    const label = String(plan?.audienceLabel ?? '').trim();

    return (label !== '' ? label : `${String(plan?.audience ?? '').trim()} only`).toLowerCase();
};

export default function MembershipSection({ form, errors, onChange, plans, selectedPlan, membership, originalPlanId }) {
    const current = membership.current;

    // The plan the member is already on. It is the one plan this form never
    // takes away from them.
    const originalId = String(originalPlanId ?? '');

    // The plans that fit this member. The gender field is on the same form, so
    // the list follows it as staff change it.
    const fittingPlans = useMemo(() => plansForGender(plans, form.gender), [plans, form.gender]);

    // The plan the member is already on stays in the list even when it no
    // longer fits their recorded gender. The day a gym switches a mixed plan to
    // "Women only", every man already on it lands here, and staff have to be
    // able to leave them on it or put them back.
    const offeredPlans = useMemo(
        () => (plans ?? []).filter(
            (plan) => String(plan.id) === originalId || planMatchesGender(plan, form.gender),
        ),
        [plans, form.gender, originalId],
    );

    // The plan the picker last dropped, so staff read what happened instead of
    // watching the select fall back to no change.
    const [clearedPlan, setClearedPlan] = useState(null);

    // Changing the gender can rule out a plan staff picked in this session.
    // Drop that one rather than send a plan the server will refuse, and say so.
    // The member's own plan is never dropped: clearing it on load would empty
    // the picker and hide the plan the panel above says they are on.
    useEffect(() => {
        if (!selectedPlan) {
            return;
        }

        if (String(selectedPlan.id) === originalId || planMatchesGender(selectedPlan, form.gender)) {
            setClearedPlan(null);

            return;
        }

        setClearedPlan({ name: selectedPlan.name, audience: audiencePhrase(selectedPlan) });
        onChange('membership_plan_id', '');
    }, [selectedPlan, form.gender, onChange, originalId]);

    const hiddenByGender = plans.length > 0 && fittingPlans.length === 0;

    // The member is still on a plan their recorded gender does not fit. Say so
    // rather than let the two panels contradict each other.
    const keptPlanMismatch = selectedPlan
        && String(selectedPlan.id) === originalId
        && !planMatchesGender(selectedPlan, form.gender)
            ? {
                audience: audiencePhrase(selectedPlan),
                gender: String(form.gender ?? '').trim().toLowerCase(),
            }
            : null;

    return (
        <SectionCard id="me-section-membership" icon={CreditCard} title="2. Membership">
            <div className="me-membership-grid">
                <div>
                    <SelectField
                        name="membership_plan_id"
                        label="Membership Plan"
                        value={form.membership_plan_id}
                        error={errors.membership_plan_id}
                        onChange={onChange}
                    >
                        <option value="">{membership.hasActive ? 'No change' : 'No membership'}</option>
                        {offeredPlans.map((plan) => (
                            <option key={plan.id} value={plan.id}>
                                {plan.audienceLabel ? `${plan.label} · ${plan.audienceLabel}` : plan.label}
                            </option>
                        ))}
                    </SelectField>
                    {keptPlanMismatch && (
                        <p className="mc-hint" role="status">
                            {`This plan is for ${keptPlanMismatch.audience}. This member is recorded as ${keptPlanMismatch.gender}. Leave the plan as it is, or pick another one.`}
                        </p>
                    )}
                    {clearedPlan && (
                        <p className="mc-hint" role="status">
                            {`${clearedPlan.name} is for ${clearedPlan.audience}, so it is no longer selected. Pick another plan.`}
                        </p>
                    )}
                    {hiddenByGender && (
                        <p className="mc-hint">No plans for this gender yet. Create one from the Plans page.</p>
                    )}
                    {membership.hasActive && selectedPlan && String(selectedPlan.id) !== originalId && (
                        <p className="mc-hint">Plan changes take effect immediately when you save.</p>
                    )}
                    {!membership.hasActive && (
                        <p className="mc-hint">
                            {membership.isPaused
                                ? 'This membership is paused. Resume it from the button above.'
                                : 'This member has no active membership. Pick a plan to start one when you save.'}
                        </p>
                    )}
                </div>

                <div className="me-panel">
                    <p className="me-panel-title">Current Membership</p>
                    {current ? (
                        <div className="me-panel-grid">
                            <div>
                                <p className="me-panel-label">Plan</p>
                                <p className="me-panel-value">{current.plan}</p>
                            </div>
                            <div>
                                <p className="me-panel-label">Price</p>
                                <p className="me-panel-value">{current.priceLabel ?? '—'}</p>
                            </div>
                            <div>
                                <p className="me-panel-label">Start Date</p>
                                <p className="me-panel-value">{current.startDate ?? '—'}</p>
                            </div>
                            <div>
                                <p className="me-panel-label">Renews On</p>
                                <p className="me-panel-value">{current.renewsOn ?? 'No end date'}</p>
                            </div>
                            <div>
                                <p className="me-panel-label">Status</p>
                                <p className="me-panel-value">
                                    <span className={`mc-badge is-${current.statusTone}`}>{current.status}</span>
                                </p>
                            </div>
                        </div>
                    ) : (
                        <p className="mc-hint">No active membership.</p>
                    )}
                </div>

                {(selectedPlan?.features?.length ?? 0) > 0 && (
                    <div className="me-panel me-benefits">
                        <p className="me-panel-title">{selectedPlan.name} Benefits</p>
                        <ul className="me-benefit-list">
                            {selectedPlan.features.map((feature) => (
                                <li key={feature}>
                                    <CheckCircle2 size={14} aria-hidden="true" /> {feature}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </div>
        </SectionCard>
    );
}
