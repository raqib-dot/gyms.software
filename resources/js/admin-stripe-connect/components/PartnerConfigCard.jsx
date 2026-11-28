import React, { useMemo, useState } from 'react';
import { Check, Copy, Eye, EyeOff, Loader2, Lock } from 'lucide-react';
import { copyText } from '../lib/format';

const SECRET_FIELDS = ['partner_client_secret', 'webhook_secret_sandbox', 'webhook_secret_live'];

const CopyButton = ({ value, label }) => {
    const [copied, setCopied] = useState(false);

    return (
        <button
            type="button"
            className="spc-input-btn"
            aria-label={`Copy ${label}`}
            title={`Copy ${label}`}
            onClick={async () => {
                if (await copyText(value)) {
                    setCopied(true);
                    setTimeout(() => setCopied(false), 1500);
                }
            }}
        >
            {copied ? <Check size={14} aria-hidden="true" /> : <Copy size={14} aria-hidden="true" />}
        </button>
    );
};

export default function PartnerConfigCard({ partner, onSave }) {
    const initialForm = useMemo(() => ({
        enabled: Boolean(partner?.enabled),
        partner_client_id: partner?.values?.partner_client_id ?? '',
        partner_scope: partner?.values?.partner_scope || 'read_write',
        authorize_base_sandbox: partner?.values?.authorize_base_sandbox ?? '',
        authorize_base_live: partner?.values?.authorize_base_live ?? '',
        token_url_sandbox: partner?.values?.token_url_sandbox ?? '',
        token_url_live: partner?.values?.token_url_live ?? '',
        partner_client_secret: '',
        webhook_secret_sandbox: '',
        webhook_secret_live: '',
    }), [partner]);

    const [form, setForm] = useState(initialForm);
    const [revealed, setRevealed] = useState({});
    const [saving, setSaving] = useState(false);

    const setField = (field, value) => setForm((prev) => ({ ...prev, [field]: value }));

    const submit = async () => {
        if (saving) {
            return;
        }
        setSaving(true);

        const body = {
            enabled: form.enabled ? '1' : '0',
            partner_client_id: form.partner_client_id,
            partner_scope: form.partner_scope,
            authorize_base_sandbox: form.authorize_base_sandbox,
            authorize_base_live: form.authorize_base_live,
            token_url_sandbox: form.token_url_sandbox,
            token_url_live: form.token_url_live,
        };

        // Stored secrets never reach this page, so an untouched field is
        // omitted and the server keeps its current value.
        SECRET_FIELDS.forEach((field) => {
            if (form[field].trim() !== '') {
                body[field] = form[field].trim();
            }
        });

        const saved = await onSave(body);
        if (saved) {
            setForm((prev) => ({
                ...prev,
                partner_client_secret: '',
                webhook_secret_sandbox: '',
                webhook_secret_live: '',
            }));
            setRevealed({});
        }
        setSaving(false);
    };

    const textField = (field, label, placeholder = '') => (
        <div className="spc-field">
            <label htmlFor={`spc-${field}`}>{label}</label>
            <div className="spc-input-wrap">
                <input
                    id={`spc-${field}`}
                    type="text"
                    value={form[field]}
                    placeholder={placeholder}
                    onChange={(event) => setField(field, event.target.value)}
                />
                <CopyButton value={form[field]} label={label} />
            </div>
        </div>
    );

    const secretField = (field, label) => {
        const stored = Boolean(partner?.secrets?.[field]);
        const show = Boolean(revealed[field]);

        return (
            <div className="spc-field">
                <label htmlFor={`spc-${field}`}>{label}</label>
                <div className="spc-input-wrap">
                    <input
                        id={`spc-${field}`}
                        type={show ? 'text' : 'password'}
                        value={form[field]}
                        placeholder={stored ? '••••••••••••••••••••••••' : 'Not set'}
                        autoComplete="off"
                        onChange={(event) => setField(field, event.target.value)}
                    />
                    <button
                        type="button"
                        className="spc-input-btn"
                        aria-label={show ? `Hide ${label}` : `Show ${label}`}
                        title={form[field] ? (show ? 'Hide typed value' : 'Show typed value') : 'Stored values are never shown'}
                        disabled={!form[field]}
                        onClick={() => setRevealed((prev) => ({ ...prev, [field]: !prev[field] }))}
                    >
                        {show ? <EyeOff size={14} aria-hidden="true" /> : <Eye size={14} aria-hidden="true" />}
                    </button>
                </div>
                <p className="spc-field-hint">
                    {stored ? 'Stored securely and encrypted.' : 'Not set yet.'}
                    {stored ? ' Type a new value to replace it.' : ''}
                </p>
            </div>
        );
    };

    const readOnlyField = (value, label) => (
        <div className="spc-field">
            <label>{label}</label>
            <div className="spc-input-wrap">
                <input type="text" value={value ?? ''} readOnly />
                <CopyButton value={value ?? ''} label={label} />
            </div>
        </div>
    );

    return (
        <section className="spc-card spc-panel">
            <div className="spc-card-head">
                <div>
                    <h2>Partner OAuth Configuration</h2>
                    <p className="spc-subtle">Configure Stripe Connect partner onboarding and API integration settings.</p>
                </div>
                <label className="spc-toggle-wrap">
                    <span>Enable Stripe Connect partner onboarding</span>
                    <button
                        type="button"
                        role="switch"
                        aria-checked={form.enabled}
                        className={`spc-toggle${form.enabled ? ' is-on' : ''}`}
                        onClick={() => setField('enabled', !form.enabled)}
                    >
                        <span className="spc-toggle-knob" />
                    </button>
                </label>
            </div>

            <div className="spc-form-grid">
                {textField('partner_client_id', 'Partner Client ID', 'ca_...')}
                {secretField('partner_client_secret', 'Partner Client Secret')}

                <div className="spc-field">
                    <label htmlFor="spc-partner_scope">OAuth Scope</label>
                    <div className="spc-input-wrap">
                        <select
                            id="spc-partner_scope"
                            value={form.partner_scope}
                            onChange={(event) => setField('partner_scope', event.target.value)}
                        >
                            <option value="read_write">read_write</option>
                            <option value="read_only">read_only</option>
                        </select>
                    </div>
                </div>
                {textField('authorize_base_live', 'Live Authorize Endpoint', 'https://connect.stripe.com/oauth/authorize')}

                {textField('authorize_base_sandbox', 'Sandbox Authorize Endpoint', 'https://connect.stripe.com/oauth/authorize')}
                {textField('token_url_live', 'Live Token Endpoint', 'https://connect.stripe.com/oauth/token')}

                {textField('token_url_sandbox', 'Sandbox Token Endpoint', 'https://connect.stripe.com/oauth/token')}
                {secretField('webhook_secret_live', 'Webhook Secret (Live)')}

                {secretField('webhook_secret_sandbox', 'Webhook Secret (Sandbox)')}
                {readOnlyField(partner?.registration?.oauth_redirect_url, 'Redirect URL (OAuth Callback)')}

                {readOnlyField(partner?.registration?.webhook_url, 'Webhook URL')}
                {readOnlyField(partner?.registration?.post_onboarding_url, 'Post-Onboarding URL')}
            </div>

            <div className="spc-card-foot">
                <p className="spc-lock-note">
                    <Lock size={13} aria-hidden="true" />
                    All sensitive values are encrypted at rest and never displayed in plain text.
                </p>
                <button type="button" className="spc-btn is-primary" onClick={submit} disabled={saving}>
                    {saving ? <Loader2 size={14} className="spc-spin" aria-hidden="true" /> : null}
                    Save Partner Settings
                </button>
            </div>
        </section>
    );
}
