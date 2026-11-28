import React, { useMemo, useState } from 'react';
import { Loader2 } from 'lucide-react';

const MAX_PERCENT = 50;
const EXAMPLE_MINOR = 4000;

const Toggle = ({ on, onChange, label }) => (
    <button
        type="button"
        role="switch"
        aria-checked={on}
        aria-label={label}
        className={`spc-toggle${on ? ' is-on' : ''}`}
        onClick={() => onChange(!on)}
    >
        <span className="spc-toggle-knob" />
    </button>
);

const toNumber = (value) => {
    const parsed = Number.parseFloat(value);
    return Number.isFinite(parsed) && parsed > 0 ? parsed : 0;
};

/** The same sum as StripeApplicationFeeService::feeMinorForAmount, for the example line. */
const exampleFeeMinor = (form) => {
    const percent = Math.min(MAX_PERCENT, toNumber(form.percent));
    const fixed = Math.floor(toNumber(form.fixed_minor));
    const cap = Math.floor(toNumber(form.max_minor));

    let fee = fixed + Math.round((EXAMPLE_MINOR * percent) / 100);
    if (cap > 0) {
        fee = Math.min(fee, cap);
    }
    return Math.min(fee, Math.floor(EXAMPLE_MINOR / 2));
};

const money = (minor) => (minor / 100).toFixed(2);

export default function PlatformFeeCard({ applicationFee, onSave }) {
    const initialForm = useMemo(() => ({
        enabled: Boolean(applicationFee?.enabled),
        percent: String(applicationFee?.percent ?? 0),
        fixed_minor: String(applicationFee?.fixedMinor ?? 0),
        max_minor: String(applicationFee?.maxMinor ?? 0),
        own_accounts: Boolean(applicationFee?.ownAccounts),
    }), [applicationFee]);

    const [form, setForm] = useState(initialForm);
    const [saving, setSaving] = useState(false);

    const setField = (field, value) => setForm((prev) => ({ ...prev, [field]: value }));

    const submit = async () => {
        if (saving) {
            return;
        }
        setSaving(true);

        await onSave({
            enabled: form.enabled ? '1' : '0',
            percent: form.percent === '' ? '0' : form.percent,
            fixed_minor: form.fixed_minor === '' ? '0' : form.fixed_minor,
            max_minor: form.max_minor === '' ? '0' : form.max_minor,
            own_accounts: form.own_accounts ? '1' : '0',
        });

        setSaving(false);
    };

    const numberField = (field, label, hint, step = '1', max = undefined) => (
        <div className="spc-field">
            <label htmlFor={`spc-fee-${field}`}>{label}</label>
            <div className="spc-input-wrap">
                <input
                    id={`spc-fee-${field}`}
                    type="number"
                    inputMode="decimal"
                    min="0"
                    max={max}
                    step={step}
                    value={form[field]}
                    onChange={(event) => setField(field, event.target.value)}
                />
            </div>
            {hint ? <p className="spc-field-hint">{hint}</p> : null}
        </div>
    );

    const feeMinor = exampleFeeMinor(form);
    const takesNothing = feeMinor <= 0;

    return (
        <section className="spc-card spc-panel">
            <div className="spc-card-head">
                <div>
                    <h2>Platform fee</h2>
                    <p className="spc-subtle">What the platform keeps from each payment a gym takes through Stripe. Stripe takes it out of the gym's payout.</p>
                </div>
                <label className="spc-toggle-wrap">
                    <span>Charge a platform fee</span>
                    <Toggle
                        on={form.enabled}
                        onChange={(value) => setField('enabled', value)}
                        label="Charge a platform fee"
                    />
                </label>
            </div>

            <div className={`spc-fee-grid${form.enabled ? '' : ' is-off'}`}>
                {numberField('percent', 'Percent of each payment', `Up to ${MAX_PERCENT}%.`, '0.01', MAX_PERCENT)}
                {numberField('fixed_minor', 'Fixed amount per payment', 'In pence or cents. 0 for none.')}
                {numberField('max_minor', 'Most to take from one payment', 'In pence or cents. 0 for no limit.')}
            </div>

            <p className="spc-fee-example" aria-live="polite">
                {!form.enabled
                    ? 'The fee is off. Gyms keep every payment in full.'
                    : takesNothing
                        ? 'Set a percent or a fixed amount, or nothing is taken.'
                        : `On a payment of ${money(EXAMPLE_MINOR)} the platform keeps ${money(feeMinor)}.`}
            </p>

            <div className="spc-fee-row">
                <div>
                    <p className="spc-fee-row-name">Gyms that connected their own Stripe account</p>
                    <p className="spc-field-hint">
                        Off: only gyms on an account the platform created for them pay the fee. On: every connected gym pays it.
                    </p>
                </div>
                <label className="spc-toggle-wrap">
                    <span>{form.own_accounts ? 'Charged' : 'Not charged'}</span>
                    <Toggle
                        on={form.own_accounts}
                        onChange={(value) => setField('own_accounts', value)}
                        label="Charge gyms that connected their own Stripe account"
                    />
                </label>
            </div>

            <div className="spc-card-foot">
                <p className="spc-lock-note">
                    Never more than half of a payment. A membership sold as a Stripe subscription from a gym's website pays the percent only.
                </p>
                <button type="button" className="spc-btn is-primary" onClick={submit} disabled={saving}>
                    {saving ? <Loader2 size={14} className="spc-spin" aria-hidden="true" /> : null}
                    Save platform fee
                </button>
            </div>
        </section>
    );
}
