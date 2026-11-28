import React, { useEffect, useMemo, useState } from 'react';
import { X } from 'lucide-react';

import { BLANK_PLAN, isOneOff, normalizeForm } from '../services/planForm';

function Field({ label, hint, children, wide = false }) {
    return (
        <label className="pln-field" data-wide={wide}>
            <span className="pln-field-label">{label}</span>
            {children}
            {hint && <span className="pln-field-hint">{hint}</span>}
        </label>
    );
}

function Toggle({ label, hint, checked, onChange }) {
    return (
        <label className="pln-toggle">
            <input type="checkbox" checked={Boolean(checked)} onChange={(event) => onChange(event.target.checked)} />
            <span>
                <span className="pln-toggle-label">{label}</span>
                {hint && <span className="pln-toggle-hint">{hint}</span>}
            </span>
        </label>
    );
}

export default function PlanDialog({ plan, options, busy, onClose, onSubmit }) {
    const [form, setForm] = useState(() => ({ ...BLANK_PLAN, ...(plan?.form ?? {}) }));

    useEffect(() => {
        setForm({ ...BLANK_PLAN, ...(plan?.form ?? {}) });
    }, [plan]);

    useEffect(() => {
        const onKey = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };

        document.addEventListener('keydown', onKey);

        return () => document.removeEventListener('keydown', onKey);
    }, [onClose]);

    const set = (patch) => setForm((current) => normalizeForm({ ...current, ...patch }));
    const oneOff = isOneOff(form);
    const linkedGyms = options.linked_gyms ?? [];

    /*
     * Contracts and "always automatic" plans are charged without the member
     * present. A gym with neither Stripe nor GoCardless connected cannot make
     * one; a plan it already has of that kind stays editable.
     */
    const cashOnly = options.has_automatic_payment_provider === false;
    const contractLocked = cashOnly && form.commitment_type !== 'contract';
    const automaticLocked = cashOnly && form.renewal_collection !== 'automatic';
    const commitmentOptions = useMemo(
        () => (options.commitment_types ?? [])
            .filter((option) => (oneOff ? option.value === 'one_off' : option.value !== 'one_off'))
            .map((option) => (option.value === 'contract' && contractLocked
                ? { ...option, disabled: true, label: `${option.label} (needs card or Direct Debit)` }
                : option)),
        [options.commitment_types, oneOff, contractLocked],
    );
    const renewalCollectionOptions = useMemo(
        () => (options.renewal_collections ?? []).map((option) => (option.value === 'automatic' && automaticLocked
            ? { ...option, disabled: true }
            : option)),
        [options.renewal_collections, automaticLocked],
    );

    const submit = (event) => {
        event.preventDefault();
        onSubmit(form);
    };

    const toggleGym = (id, checked) => {
        const current = new Set(form.linked_gym_access_gym_ids ?? []);
        if (checked) {
            current.add(id);
        } else {
            current.delete(id);
        }

        set({ linked_gym_access_gym_ids: [...current] });
    };

    return (
        <div className="pln-modal" role="presentation" onClick={(event) => event.target === event.currentTarget && onClose()}>
            <div className="pln-modal-panel" role="dialog" aria-modal="true" aria-label={plan ? `Edit ${plan.name}` : 'New plan'}>
                <header className="pln-modal-head">
                    <div>
                        <h2>{plan ? `Edit ${plan.name}` : 'New plan'}</h2>
                        <p>Price, what it includes and whether members can buy it.</p>
                    </div>
                    <button type="button" className="pln-icon-button" onClick={onClose} aria-label="Close">
                        <X size={16} aria-hidden="true" />
                    </button>
                </header>

                <form className="pln-modal-body" onSubmit={submit}>
                    <section className="pln-fieldset">
                        <h3>Plan details</h3>
                        <div className="pln-field-grid">
                            <Field label="Plan name" wide>
                                <input
                                    type="text"
                                    required
                                    maxLength={100}
                                    value={form.name}
                                    placeholder="Standard monthly"
                                    onChange={(event) => set({ name: event.target.value })}
                                />
                            </Field>

                            {/* The nightly renewal charge for a member inside a contract is
                                capped at the price they signed at (MembershipRenewalChargeService::
                                renewalPrice). A payment taken at the kiosk or till after a failed
                                one still uses the plan's price, so the hint promises no more. */}
                            <Field
                                label="Price"
                                hint="Automatic renewals for members inside a contract are charged at no more than the price they signed up at."
                            >
                                <input
                                    type="number"
                                    required
                                    step="0.01"
                                    min="0"
                                    value={form.price}
                                    placeholder="29.99"
                                    onChange={(event) => set({ price: event.target.value })}
                                />
                            </Field>

                            <Field
                                label="Available to"
                                hint="A Women only or Men only plan is only offered to members recorded as that gender. Members with no gender recorded still see every plan."
                            >
                                <select
                                    value={form.audience}
                                    onChange={(event) => set({ audience: event.target.value })}
                                >
                                    {(options.audiences ?? []).map((option) => (
                                        <option key={option.value} value={option.value}>{option.label}</option>
                                    ))}
                                </select>
                            </Field>

                            {/* Name exactly where the fee is charged. Card joins on the website
                                and the kiosk (hosted card page and card reader) and PayPal on the
                                website add it to the first payment; the kiosk offers no PayPal.
                                Direct Debit, cash and staff sign-ups do not. Telling owners to take
                                it themselves for a flow that already charges it makes the member
                                pay it twice; leaving a flow out means it goes uncollected. */}
                            <Field
                                label="Joining fee"
                                hint="Added to the first payment when someone joins by card on your website or kiosk, or by PayPal on your website. For Direct Debit, cash or a sign-up at the desk, take it yourself. Leave blank for none."
                            >
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    value={form.joining_fee}
                                    placeholder="0.00"
                                    onChange={(event) => set({ joining_fee: event.target.value })}
                                />
                            </Field>

                            <Field label="Billing period">
                                <select
                                    value={form.billing_period}
                                    onChange={(event) => set({ billing_period: event.target.value })}
                                >
                                    {(options.billing_periods ?? []).map((option) => (
                                        <option key={option.value} value={option.value}>{option.label}</option>
                                    ))}
                                </select>
                            </Field>

                            {!oneOff && (
                                <Field label="Charge every" hint="1 means every period.">
                                    <input
                                        type="number"
                                        min="1"
                                        max="12"
                                        value={form.billing_interval}
                                        onChange={(event) => set({ billing_interval: event.target.value })}
                                    />
                                </Field>
                            )}

                            <Field label="Membership type">
                                <select
                                    value={form.commitment_type}
                                    onChange={(event) => set({ commitment_type: event.target.value })}
                                >
                                    {commitmentOptions.map((option) => (
                                        <option key={option.value} value={option.value} disabled={option.disabled}>{option.label}</option>
                                    ))}
                                </select>
                            </Field>

                            {contractLocked && !oneOff && (
                                <p className="pln-field-hint" data-wide="true" data-testid="plan-contract-locked-hint">
                                    Contracts are paid by card or Direct Debit. Connect Stripe or GoCardless in Settings &gt; Integrations to offer them.
                                </p>
                            )}

                            {form.commitment_type === 'contract' && (
                                <Field label="Minimum term (months)">
                                    <input
                                        type="number"
                                        min="1"
                                        max="60"
                                        value={form.minimum_contract_months}
                                        placeholder="12"
                                        onChange={(event) => set({ minimum_contract_months: event.target.value })}
                                    />
                                </Field>
                            )}

                            {form.commitment_type === 'contract' && (
                                <Field
                                    label="When the contract ends"
                                    hint="Payments are taken by card or Direct Debit every period until then."
                                >
                                    <select
                                        value={form.contract_end_behaviour}
                                        onChange={(event) => set({ contract_end_behaviour: event.target.value })}
                                    >
                                        {(options.contract_end_behaviours ?? []).map((option) => (
                                            <option key={option.value} value={option.value}>{option.label}</option>
                                        ))}
                                    </select>
                                </Field>
                            )}

                            {form.commitment_type === 'contract' && cashOnly && (
                                <p className="pln-field-hint" data-wide="true" data-testid="plan-contract-provider-hint">
                                    This contract cannot be sold until Stripe or GoCardless is connected in Settings &gt; Integrations. Contract payments are taken by card or Direct Debit.
                                </p>
                            )}

                            {form.commitment_type === 'rolling' && !oneOff && (
                                <Field
                                    label="How members pay each period"
                                    hint={automaticLocked
                                        ? '“Always automatic” needs Stripe or GoCardless connected in Settings > Integrations. With “Member chooses”, the kiosk asks them once and they can change it in their account.'
                                        : 'With “Member chooses”, the kiosk asks them once and they can change it in their account.'}
                                >
                                    <select
                                        value={form.renewal_collection}
                                        onChange={(event) => set({ renewal_collection: event.target.value })}
                                    >
                                        {renewalCollectionOptions.map((option) => (
                                            <option key={option.value} value={option.value} disabled={option.disabled}>{option.label}</option>
                                        ))}
                                    </select>
                                </Field>
                            )}

                            {!oneOff && (
                                <Field label="Runs for (days)" hint="Leave blank to run until cancelled.">
                                    <input
                                        type="number"
                                        min="1"
                                        value={form.duration_days}
                                        onChange={(event) => set({ duration_days: event.target.value })}
                                    />
                                </Field>
                            )}

                            <Field label="Description" wide hint="Shown to staff and on your website.">
                                <textarea
                                    rows={2}
                                    maxLength={500}
                                    value={form.description}
                                    onChange={(event) => set({ description: event.target.value })}
                                />
                            </Field>
                        </div>
                    </section>

                    <section className="pln-fieldset">
                        <h3>Access and limits</h3>
                        <div className="pln-toggle-grid">
                            <div className="pln-toggle-card">
                                <Toggle
                                    label="Class access"
                                    hint="Members on this plan can book classes."
                                    checked={form.has_class_access}
                                    onChange={(value) => set({ has_class_access: value })}
                                />
                                {form.has_class_access && (
                                    <Field label="Bookings per period" hint="Blank means unlimited.">
                                        <input
                                            type="number"
                                            min="0"
                                            value={form.class_bookings_per_period}
                                            onChange={(event) => set({ class_bookings_per_period: event.target.value })}
                                        />
                                    </Field>
                                )}
                            </div>

                            <div className="pln-toggle-card">
                                <Toggle
                                    label="24/7 gym access"
                                    hint="Entry outside opening hours."
                                    checked={form.has_24_7_access}
                                    onChange={(value) => set({ has_24_7_access: value })}
                                />
                            </div>

                            <div className="pln-toggle-card">
                                <Toggle
                                    label="Shop discount"
                                    hint="Applied at the till for plan holders."
                                    checked={form.has_epos_discount}
                                    onChange={(value) => set({ has_epos_discount: value })}
                                />
                                {form.has_epos_discount && (
                                    <Field label="Discount (%)">
                                        <input
                                            type="number"
                                            min="0"
                                            max="100"
                                            step="0.1"
                                            value={form.epos_discount_percentage}
                                            onChange={(event) => set({ epos_discount_percentage: event.target.value })}
                                        />
                                    </Field>
                                )}
                            </div>

                            {linkedGyms.length > 0 && (
                                <div className="pln-toggle-card">
                                    <Toggle
                                        label="Linked gym access"
                                        hint="Use this membership at your other sites."
                                        checked={form.allows_linked_gym_access}
                                        onChange={(value) => set({ allows_linked_gym_access: value })}
                                    />
                                    {form.allows_linked_gym_access && (
                                        <div className="pln-gym-list">
                                            <span className="pln-field-hint">Leave all unticked to include every linked gym.</span>
                                            {linkedGyms.map((gym) => (
                                                <label key={gym.id} className="pln-check">
                                                    <input
                                                        type="checkbox"
                                                        checked={(form.linked_gym_access_gym_ids ?? []).includes(gym.id)}
                                                        onChange={(event) => toggleGym(gym.id, event.target.checked)}
                                                    />
                                                    {gym.name}
                                                </label>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            )}

                            <div className="pln-toggle-card">
                                <Field label="Visits per period" hint="Blank means unlimited.">
                                    <input
                                        type="number"
                                        min="0"
                                        value={form.visit_limit_per_period}
                                        onChange={(event) => set({ visit_limit_per_period: event.target.value })}
                                    />
                                </Field>
                                <Field label="Visits per day" hint="Optional cap at the door.">
                                    <input
                                        type="number"
                                        min="0"
                                        value={form.max_access_per_day}
                                        onChange={(event) => set({ max_access_per_day: event.target.value })}
                                    />
                                </Field>
                            </div>

                            {!oneOff && form.commitment_type === 'rolling' && form.renewal_collection === 'member_choice' && (
                                <div className="pln-toggle-card">
                                    <Toggle
                                        label="Start new members on automatic renewal"
                                        hint="Until they choose otherwise at the kiosk or in their account."
                                        checked={form.auto_renew}
                                        onChange={(value) => set({ auto_renew: value })}
                                    />
                                </div>
                            )}
                        </div>
                    </section>

                    <section className="pln-fieldset">
                        <h3>Where it shows</h3>
                        <div className="pln-toggle-grid">
                            <div className="pln-toggle-card">
                                <Toggle
                                    label="Active"
                                    hint="Staff can sell it and assign it."
                                    checked={form.is_active}
                                    onChange={(value) => set({ is_active: value })}
                                />
                            </div>
                            <div className="pln-toggle-card">
                                <Toggle
                                    label="Show on your website"
                                    hint="Listed on your public memberships page."
                                    checked={form.is_visible}
                                    onChange={(value) => set({ is_visible: value })}
                                />
                            </div>
                            <div className="pln-toggle-card">
                                <Toggle
                                    label="Feature this plan"
                                    hint="Highlighted ahead of the others."
                                    checked={form.is_featured}
                                    onChange={(value) => set({ is_featured: value })}
                                />
                            </div>
                        </div>
                    </section>

                    <footer className="pln-modal-foot">
                        <button type="button" className="pln-button" onClick={onClose}>Cancel</button>
                        <button type="submit" className="pln-button pln-button-primary" disabled={busy}>
                            {busy ? 'Saving…' : 'Save plan'}
                        </button>
                    </footer>
                </form>
            </div>
        </div>
    );
}
