import React, { useMemo, useState } from 'react';
import { Check, Copy, Eye, EyeOff, KeyRound, Loader2, Lock } from 'lucide-react';
import { copyText } from '../lib/format';

const SECRET_FIELDS = ['partner_client_secret', 'webhook_secret', 'webhook_secret_sandbox', 'webhook_secret_live'];

const CopyButton = ({ value, label }) => {
    const [copied, setCopied] = useState(false);

    return (
        <button
            type="button"
            className="gcp-input-btn"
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
        partner_client_id: partner?.values?.partner_client_id ?? '',
        partner_scope: partner?.values?.partner_scope || 'read_write',
        authorize_base_sandbox: partner?.values?.authorize_base_sandbox ?? '',
        authorize_base_live: partner?.values?.authorize_base_live ?? '',
        access_token_url_sandbox: partner?.values?.access_token_url_sandbox ?? '',
        access_token_url_live: partner?.values?.access_token_url_live ?? '',
        partner_client_secret: '',
        webhook_secret: '',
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
            partner_client_id: form.partner_client_id,
            partner_scope: form.partner_scope,
            authorize_base_sandbox: form.authorize_base_sandbox,
            authorize_base_live: form.authorize_base_live,
            access_token_url_sandbox: form.access_token_url_sandbox,
            access_token_url_live: form.access_token_url_live,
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
                webhook_secret: '',
                webhook_secret_sandbox: '',
                webhook_secret_live: '',
            }));
            setRevealed({});
        }
        setSaving(false);
    };

    const textField = (field, label, placeholder = '') => (
        <div className="gcp-field">
            <label htmlFor={`gcp-${field}`}>{label}</label>
            <div className="gcp-input-wrap">
                <input
                    id={`gcp-${field}`}
                    type="text"
                    value={form[field]}
                    placeholder={placeholder}
                    onChange={(event) => setField(field, event.target.value)}
                />
                <div className="gcp-input-btns">
                    <CopyButton value={form[field]} label={label} />
                </div>
            </div>
        </div>
    );

    const secretField = (field, label, hint = null) => {
        const stored = Boolean(partner?.secrets?.[field]);
        const show = Boolean(revealed[field]);

        return (
            <div className="gcp-field">
                <label htmlFor={`gcp-${field}`}>{label}</label>
                <div className="gcp-input-wrap">
                    <input
                        id={`gcp-${field}`}
                        type={show ? 'text' : 'password'}
                        value={form[field]}
                        placeholder={stored ? '••••••••••••••••••••••••' : 'Not set'}
                        autoComplete="off"
                        onChange={(event) => setField(field, event.target.value)}
                    />
                    <div className="gcp-input-btns">
                        <button
                            type="button"
                            className="gcp-input-btn"
                            aria-label={show ? `Hide ${label}` : `Show ${label}`}
                            title={form[field] ? (show ? 'Hide typed value' : 'Show typed value') : 'Stored values are never shown'}
                            disabled={!form[field]}
                            onClick={() => setRevealed((prev) => ({ ...prev, [field]: !prev[field] }))}
                        >
                            {show ? <EyeOff size={14} aria-hidden="true" /> : <Eye size={14} aria-hidden="true" />}
                        </button>
                    </div>
                </div>
                <p className="gcp-field-hint">
                    {hint ?? (stored ? 'Stored securely and encrypted. Type a new value to replace it.' : 'Not set yet.')}
                </p>
            </div>
        );
    };

    return (
        <section className="gcp-card gcp-panel">
            <div className="gcp-card-head">
                <div>
                    <h2>
                        <span className="gcp-head-icon"><KeyRound size={13} aria-hidden="true" /></span>
                        Partner OAuth Configuration
                    </h2>
                    <p className="gcp-subtle">Platform-level GoCardless partner credentials used to onboard gyms via OAuth.</p>
                </div>
            </div>

            <div className="gcp-form-grid">
                {textField('partner_client_id', 'Partner Client ID', 'GoCardless partner client ID')}
                {secretField('partner_client_secret', 'Partner Client Secret')}

                <div className="gcp-field">
                    <label htmlFor="gcp-partner_scope">OAuth Scope</label>
                    <div className="gcp-input-wrap">
                        <select
                            id="gcp-partner_scope"
                            value={form.partner_scope}
                            onChange={(event) => setField('partner_scope', event.target.value)}
                        >
                            <option value="read_write">read_write</option>
                            <option value="read_only">read_only</option>
                        </select>
                    </div>
                </div>
                {secretField('webhook_secret', 'Webhook Signing Secret', 'Legacy/default secret used when no environment-specific secret is set.')}

                {textField('authorize_base_sandbox', 'Sandbox Authorize Endpoint', 'https://connect-sandbox.gocardless.com/oauth/authorize')}
                {textField('authorize_base_live', 'Live Authorize Endpoint', 'https://connect.gocardless.com/oauth/authorize')}

                {textField('access_token_url_sandbox', 'Sandbox Token Endpoint', 'https://connect-sandbox.gocardless.com/oauth/access_token')}
                {textField('access_token_url_live', 'Live Token Endpoint', 'https://connect.gocardless.com/oauth/access_token')}
            </div>

            <div className="gcp-secrets">
                <p className="gcp-secrets-title">Secrets</p>
                <div className="gcp-form-grid">
                    {secretField('webhook_secret_sandbox', 'Sandbox Webhook Secret')}
                    {secretField('webhook_secret_live', 'Live Webhook Secret')}
                </div>
            </div>

            <div className="gcp-card-foot">
                <p className="gcp-lock-note">
                    <Lock size={13} aria-hidden="true" />
                    Secrets are encrypted at rest and never displayed in plain text. Rotate regularly.
                </p>
                <button type="button" className="gcp-btn is-primary" onClick={submit} disabled={saving}>
                    {saving ? <Loader2 size={14} className="gcp-spin" aria-hidden="true" /> : null}
                    Save Partner Settings
                </button>
            </div>
        </section>
    );
}
