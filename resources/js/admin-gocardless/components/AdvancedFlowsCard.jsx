import React, { useMemo, useState } from 'react';
import { Loader2, SlidersHorizontal } from 'lucide-react';

const Toggle = ({ on, onChange, label }) => (
    <label className="gcp-toggle-wrap">
        <button
            type="button"
            role="switch"
            aria-checked={on}
            aria-label={label}
            className={`gcp-toggle${on ? ' is-on' : ''}`}
            onClick={() => onChange(!on)}
        >
            <span className="gcp-toggle-knob" />
        </button>
        {on ? 'Enabled' : 'Disabled'}
    </label>
);

export default function AdvancedFlowsCard({ advanced, onSave }) {
    const initialForm = useMemo(() => ({
        app_fees_enabled: Boolean(advanced?.appFeesEnabled),
        app_fee_percent: String(advanced?.appFeePercent ?? 0),
        app_fee_fixed_minor: String(advanced?.appFeeFixedMinor ?? 0),
        app_fee_max_minor: String(advanced?.appFeeMaxMinor ?? 0),
        success_plus_enabled: Boolean(advanced?.successPlusEnabled),
        protect_plus_enabled: Boolean(advanced?.protectPlusEnabled),
        protect_plus_mandate_verify: advanced?.protectPlusMandateVerify || 'recommended',
        outbound_payments_enabled: Boolean(advanced?.outboundPaymentsEnabled),
    }), [advanced]);

    const [form, setForm] = useState(initialForm);
    const [saving, setSaving] = useState(false);

    const setField = (field, value) => setForm((prev) => ({ ...prev, [field]: value }));

    const submit = async () => {
        if (saving) {
            return;
        }
        setSaving(true);

        await onSave({
            app_fees_enabled: form.app_fees_enabled ? '1' : '0',
            app_fee_percent: form.app_fee_percent === '' ? '0' : form.app_fee_percent,
            app_fee_fixed_minor: form.app_fee_fixed_minor === '' ? '0' : form.app_fee_fixed_minor,
            app_fee_max_minor: form.app_fee_max_minor === '' ? '0' : form.app_fee_max_minor,
            success_plus_enabled: form.success_plus_enabled ? '1' : '0',
            protect_plus_enabled: form.protect_plus_enabled ? '1' : '0',
            protect_plus_mandate_verify: form.protect_plus_mandate_verify,
            outbound_payments_enabled: form.outbound_payments_enabled ? '1' : '0',
        });

        setSaving(false);
    };

    const numberField = (field, label, step = '1') => (
        <div className="gcp-field">
            <label htmlFor={`gcp-${field}`}>{label}</label>
            <div className="gcp-input-wrap">
                <input
                    id={`gcp-${field}`}
                    type="number"
                    min="0"
                    step={step}
                    value={form[field]}
                    onChange={(event) => setField(field, event.target.value)}
                />
            </div>
        </div>
    );

    return (
        <section className="gcp-card gcp-panel">
            <div className="gcp-card-head">
                <div>
                    <h2>
                        <span className="gcp-head-icon"><SlidersHorizontal size={13} aria-hidden="true" /></span>
                        Advanced Product Flows
                    </h2>
                    <p className="gcp-subtle">App-fee, Success+, Protect+ and Outbound Payment behavior across node-hosted billing flows.</p>
                </div>
                <button type="button" className="gcp-btn is-primary" onClick={submit} disabled={saving}>
                    {saving ? <Loader2 size={14} className="gcp-spin" aria-hidden="true" /> : null}
                    Save Flow Settings
                </button>
            </div>

            <div className="gcp-flows">
                <div className={`gcp-flow${form.app_fees_enabled ? ' is-on' : ''}`}>
                    <div className="gcp-flow-head">
                        <p className="gcp-flow-name">App Fees</p>
                        <Toggle
                            on={form.app_fees_enabled}
                            onChange={(value) => setField('app_fees_enabled', value)}
                            label="App fees"
                        />
                    </div>
                    {numberField('app_fee_percent', 'Percent (%)', '0.01')}
                    <div className="gcp-flow-fields">
                        {numberField('app_fee_fixed_minor', 'Fixed (minor units)')}
                        {numberField('app_fee_max_minor', 'Max cap (minor units)')}
                    </div>
                    <p className="gcp-flow-note">Applied per payment and capped to the GoCardless 50% ceiling.</p>
                </div>

                <div className={`gcp-flow${form.success_plus_enabled ? ' is-on' : ''}`}>
                    <div className="gcp-flow-head">
                        <p className="gcp-flow-name">Success+</p>
                        <Toggle
                            on={form.success_plus_enabled}
                            onChange={(value) => setField('success_plus_enabled', value)}
                            label="Success plus"
                        />
                    </div>
                    <p className="gcp-flow-note">Sends retry_if_possible on supported payment and subscription create requests.</p>
                </div>

                <div className={`gcp-flow${form.protect_plus_enabled ? ' is-on' : ''}`}>
                    <div className="gcp-flow-head">
                        <p className="gcp-flow-name">Protect+</p>
                        <Toggle
                            on={form.protect_plus_enabled}
                            onChange={(value) => setField('protect_plus_enabled', value)}
                            label="Protect plus"
                        />
                    </div>
                    <div className="gcp-field">
                        <label htmlFor="gcp-protect_plus_mandate_verify">Mandate verification level</label>
                        <div className="gcp-input-wrap">
                            <select
                                id="gcp-protect_plus_mandate_verify"
                                value={form.protect_plus_mandate_verify}
                                onChange={(event) => setField('protect_plus_mandate_verify', event.target.value)}
                            >
                                <option value="recommended">Recommended</option>
                                <option value="when_available">When available</option>
                                <option value="always">Always</option>
                                <option value="minimum">Minimum</option>
                            </select>
                        </div>
                    </div>
                    <p className="gcp-flow-note">Stronger mandate checks to reduce failed payments.</p>
                </div>

                <div className={`gcp-flow${form.outbound_payments_enabled ? ' is-on' : ''}`}>
                    <div className="gcp-flow-head">
                        <p className="gcp-flow-name">Outbound Payments</p>
                        <Toggle
                            on={form.outbound_payments_enabled}
                            onChange={(value) => setField('outbound_payments_enabled', value)}
                            label="Outbound payments"
                        />
                    </div>
                    <p className="gcp-flow-note">Enables create, approve and cancel actions in the console below, using each gym’s connected account.</p>
                </div>
            </div>
        </section>
    );
}
