import React from 'react';
import { Check, LayoutGrid } from 'lucide-react';

const TONE_COUNT = 6;

/**
 * The numbered plan cards. Tones cycle so neighbouring cards get
 * different badge colours, like the design.
 *
 * The plans arrive already narrowed to the chosen member: a plan sold only to
 * women or only to men is left out for everyone else.
 */
export default function PlanGrid({ plans, selectedId, onSelect, error, notice, noneForMember }) {
    return (
        <section className="msc-card" id="msc-plan-section">
            <header className="msc-card-head">
                <span className="msc-card-icon" aria-hidden="true"><LayoutGrid size={16} /></span>
                <div>
                    <h2 className="msc-card-title">Choose Plan</h2>
                    <p className="msc-card-sub">Select a membership plan to assign to this member.</p>
                </div>
            </header>

            {plans.length === 0 && !noneForMember && (
                <p className="msc-empty">No active plans yet. Create one on the Plans page first.</p>
            )}

            {noneForMember && (
                <p className="msc-empty">No plans for this member&apos;s gender yet. Create one on the Plans page.</p>
            )}

            {notice && <p className="msc-notice" role="status">{notice}</p>}

            <div className="msc-plan-grid">
                {plans.map((plan, index) => {
                    const selected = String(plan.id) === String(selectedId);
                    const number = String(index + 1).padStart(2, '0');

                    return (
                        <button
                            key={plan.id}
                            type="button"
                            className={`msc-plan-card${selected ? ' is-selected' : ''}`}
                            aria-pressed={selected}
                            onClick={() => onSelect(selected ? '' : String(plan.id))}
                        >
                            <span className="msc-plan-card-top">
                                <span className={`msc-plan-number msc-tone-${index % TONE_COUNT}`}>{number}</span>
                                {selected && (
                                    <span className="msc-plan-check" aria-hidden="true">
                                        <Check size={13} strokeWidth={3} />
                                    </span>
                                )}
                            </span>
                            <span className="msc-plan-name">{plan.name}</span>
                            <span className="msc-plan-duration">{plan.durationLabel}</span>
                            <span className="msc-plan-summary">{plan.summary}</span>
                            <span className="msc-plan-price">
                                {plan.priceLabel}
                                {!plan.perMonthLabel && plan.durationLabel === '1 Month' && (
                                    <span className="msc-plan-per"> /month</span>
                                )}
                            </span>
                            {plan.perMonthLabel && (
                                <span className="msc-plan-permonth">{plan.perMonthLabel} /month</span>
                            )}
                        </button>
                    );
                })}
            </div>

            {error && <p className="msc-field-error" role="alert">{error}</p>}
        </section>
    );
}
