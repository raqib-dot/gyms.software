import React, { useEffect, useMemo, useState } from 'react';
import { Check, Crown, Info, Dumbbell } from 'lucide-react';
import { FieldError, SectionCard, SelectField, TextField } from './fields';
import { planMatchesGender, plansForGender } from './planAudience';
import { firstPaymentHint, formatDisplayDate } from '../billingStart';

/** The plan's own "Available to" label, lowercased to sit inside a sentence. */
const audiencePhrase = (plan) => {
    const label = String(plan?.audienceLabel ?? '').trim();

    return (label !== '' ? label : `${String(plan?.audience ?? '').trim()} only`).toLowerCase();
};

export default function MembershipSection({ innerRef, form, errors, onChange, plans, plansUrl, today }) {
    const startsToday = !form.membership_start_date || form.membership_start_date === today;

    // Offer the plans that fit the member being added. The gender field is on
    // this same form, so the list has to follow it as staff change it.
    const offeredPlans = useMemo(() => plansForGender(plans, form.gender), [plans, form.gender]);

    const selectedPlan = useMemo(
        () => plans.find((plan) => String(plan.id) === String(form.membership_plan_id)) ?? null,
        [plans, form.membership_plan_id],
    );

    // The plan the picker last dropped, so staff read what happened instead of
    // watching the card disappear and the select fall back to no membership.
    const [clearedPlan, setClearedPlan] = useState(null);

    // Changing the gender can rule out the plan already picked. Drop it rather
    // than send a plan the server will refuse, and say so.
    useEffect(() => {
        if (!selectedPlan) {
            return;
        }

        if (planMatchesGender(selectedPlan, form.gender)) {
            setClearedPlan(null);

            return;
        }

        setClearedPlan({ name: selectedPlan.name, audience: audiencePhrase(selectedPlan) });
        onChange('membership_plan_id', '');
    }, [selectedPlan, form.gender, onChange]);

    const hiddenByGender = plans.length > 0 && offeredPlans.length === 0;

    return (
        <SectionCard
            id="mc-section-membership"
            innerRef={innerRef}
            icon={Dumbbell}
            title="Membership"
            sub="Optionally assign a membership plan."
        >
            <div className="mc-membership-grid">
                <div>
                    <SelectField
                        name="membership_plan_id"
                        label="Membership Plan"
                        value={form.membership_plan_id}
                        error={errors.membership_plan_id}
                        onChange={onChange}
                    >
                        <option value="">No membership</option>
                        {offeredPlans.map((plan) => (
                            <option key={plan.id} value={String(plan.id)}>
                                {plan.name} — {plan.priceLabel} / {plan.periodLabel}
                            </option>
                        ))}
                    </SelectField>

                    {clearedPlan && (
                        <p className="mc-hint mc-hint-info" role="status">
                            <Info size={13} aria-hidden="true" />
                            {`${clearedPlan.name} is for ${clearedPlan.audience}, so it is no longer selected. Pick another plan.`}
                        </p>
                    )}

                    <div className="mc-grid-2">
                        <TextField
                            name="membership_start_date"
                            label="Membership Start Date"
                            type="date"
                            value={form.membership_start_date}
                            error={errors.membership_start_date}
                            onChange={onChange}
                        />
                        <TextField
                            name="billing_start_date"
                            label="Billing Start"
                            type="date"
                            value={form.billing_start_date}
                            error={errors.billing_start_date}
                            onChange={onChange}
                        />
                    </div>

                    <p className="mc-hint mc-hint-info">
                        <Info size={13} aria-hidden="true" />
                        {startsToday
                            ? 'Membership will start today if selected.'
                            : `Membership will start on ${formatDisplayDate(form.membership_start_date)} if selected.`}
                    </p>
                    {selectedPlan?.renewsAutomatically && (
                        <p className="mc-hint mc-hint-info">
                            <Info size={13} aria-hidden="true" />
                            {firstPaymentHint(form, today)}
                        </p>
                    )}
                    <FieldError error={errors.package} />
                </div>

                <aside className="mc-plans-panel">
                    <div className="mc-plans-head">
                        <p>Available Plans</p>
                        <a className="mc-link" href={plansUrl}>View all plans</a>
                    </div>

                    {plans.length === 0 && (
                        <p className="mc-hint">No active plans yet. Create one from the Plans page.</p>
                    )}

                    {hiddenByGender && (
                        <p className="mc-hint">No plans for this gender yet. Create one from the Plans page.</p>
                    )}

                    <div className="mc-plans-list">
                        {offeredPlans.map((plan) => {
                            const selected = String(plan.id) === String(form.membership_plan_id);

                            return (
                                <button
                                    key={plan.id}
                                    type="button"
                                    className={`mc-plan-card${selected ? ' is-selected' : ''}`}
                                    aria-pressed={selected}
                                    onClick={() => onChange('membership_plan_id', selected ? '' : String(plan.id))}
                                >
                                    <span className="mc-plan-top">
                                        <span className="mc-plan-name">
                                            {plan.name}
                                            {plan.isFeatured && <span className="mc-plan-popular">Popular</span>}
                                            {plan.audienceLabel && (
                                                <span className="mc-badge is-blue">{plan.audienceLabel}</span>
                                            )}
                                        </span>
                                        <span className="mc-plan-price">
                                            {plan.priceLabel}
                                            <span> / {plan.periodLabel}</span>
                                        </span>
                                    </span>
                                    {plan.features.length > 0 && (
                                        <span className="mc-plan-features">
                                            {plan.features.map((feature) => (
                                                <span key={feature} className="mc-plan-feature">
                                                    <Check size={12} aria-hidden="true" /> {feature}
                                                </span>
                                            ))}
                                        </span>
                                    )}
                                    <span className="mc-plan-glyph" aria-hidden="true">
                                        <Crown size={18} />
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                </aside>
            </div>
        </SectionCard>
    );
}
