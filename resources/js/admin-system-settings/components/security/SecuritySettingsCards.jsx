import React from 'react';
import { Code2, Download, ExternalLink, KeyRound, RefreshCw, Users } from 'lucide-react';
import { Badge } from '../ui.jsx';
import {
    LockedRow,
    NumberRow,
    SecurityCard,
    TextRow,
    ToggleRow,
    UnavailableRow,
} from './securityPrimitives.jsx';

export function AuthenticationAccessCard({ form, setField, errors, managed }) {
    return (
        <SecurityCard icon={KeyRound} title="Authentication & Access" labelId="sys-sec-auth-title">
            <ToggleRow
                id="sys-sec-2fa-enforce"
                label="Enforce Two-Factor Authentication"
                hint="Software admins without confirmed 2FA are redirected to 2FA setup before they can use admin pages."
                checked={form.two_factor_enforce}
                onChange={(next) => setField('two_factor_enforce', next)}
            />
            <ToggleRow
                id="sys-sec-recovery-codes"
                label="Allow Backup Recovery Codes"
                hint="When off, recovery codes cannot be viewed, regenerated, or used to pass the 2FA challenge."
                checked={form.recovery_codes_enabled}
                onChange={(next) => setField('recovery_codes_enabled', next)}
            />
            <ToggleRow
                id="sys-sec-single-session"
                label="Single Session Per User"
                hint="Completing a sign-in removes the user's other active sessions."
                checked={form.single_session}
                onChange={(next) => setField('single_session', next)}
            />
            <NumberRow
                id="sys-sec-idle-timeout"
                label="Idle Session Timeout (minutes)"
                hint="Sessions expire after this many idle minutes (5–10080)."
                value={form.idle_timeout_minutes}
                min={5}
                max={10080}
                errors={errors}
                name="idle_timeout_minutes"
                onChange={(next) => setField('idle_timeout_minutes', next)}
            />
            <ToggleRow
                id="sys-sec-webauthn"
                label="Passwordless Login"
                hint="Passkey (WebAuthn) sign-in. Users enrol passkeys from their own profile."
                checked={form.webauthn_enabled}
                onChange={(next) => setField('webauthn_enabled', next)}
            />
            <LockedRow
                id="sys-sec-default-method"
                label="Default Login Method"
                state
                stateLabel={managed.default_login_method?.value || 'Email & Password'}
                reason={managed.default_login_method?.reason || ''}
            />
            <UnavailableRow
                id="sys-sec-trusted-devices"
                label="Trusted Device Duration (days)"
                reason={managed.trusted_devices?.reason || ''}
            />
        </SecurityCard>
    );
}

export function PasswordPolicyCard({ form, setField, errors, managed }) {
    return (
        <SecurityCard icon={KeyRound} title="Password Policy" labelId="sys-sec-password-title">
            <NumberRow
                id="sys-sec-pw-length"
                label="Minimum Password Length"
                value={form.password_min_length}
                min={8}
                max={64}
                errors={errors}
                name="password_min_length"
                onChange={(next) => setField('password_min_length', next)}
            />
            <ToggleRow
                id="sys-sec-pw-upper"
                label="Require Uppercase"
                checked={form.password_require_uppercase}
                onChange={(next) => setField('password_require_uppercase', next)}
            />
            <ToggleRow
                id="sys-sec-pw-lower"
                label="Require Lowercase"
                checked={form.password_require_lowercase}
                onChange={(next) => setField('password_require_lowercase', next)}
            />
            <ToggleRow
                id="sys-sec-pw-numbers"
                label="Require Numbers"
                checked={form.password_require_numbers}
                onChange={(next) => setField('password_require_numbers', next)}
            />
            <ToggleRow
                id="sys-sec-pw-symbols"
                label="Require Special Character"
                checked={form.password_require_symbols}
                onChange={(next) => setField('password_require_symbols', next)}
            />
            <UnavailableRow
                id="sys-sec-pw-expiry"
                label="Password Expiry (days)"
                reason={managed.password_expiry?.reason || ''}
            />
            <UnavailableRow
                id="sys-sec-pw-history"
                label="Password History Depth"
                reason={managed.password_history?.reason || ''}
            />
            <ToggleRow
                id="sys-sec-pw-common"
                label="Prevent Common Passwords"
                hint="New passwords are rejected when they appear in known data breaches (haveibeenpwned check)."
                checked={form.password_uncompromised}
                onChange={(next) => setField('password_uncompromised', next)}
            />
            <ToggleRow
                id="sys-sec-pw-first-login"
                label="Force Password Reset on First Login"
                hint="Newly created staff and admin accounts must set their own password at first sign-in."
                checked={form.password_force_reset_first_login}
                onChange={(next) => setField('password_force_reset_first_login', next)}
            />
        </SecurityCard>
    );
}

export function AdminAuditCard({ form, setField, errors, routes }) {
    return (
        <SecurityCard icon={Users} title="Admin & Audit" labelId="sys-sec-audit-title">
            <LockedRow
                id="sys-sec-audit-logging"
                label="Enable Audit Logging"
                state
                stateLabel="Always on"
                reason="Administrative operations are always audit-logged; logging cannot be switched off."
            />
            <NumberRow
                id="sys-sec-audit-retention"
                label="Retain Audit Logs (days)"
                hint="Older audit rows are pruned weekly."
                value={form.audit_retention_days}
                min={30}
                max={3650}
                errors={errors}
                name="audit_retention_days"
                onChange={(next) => setField('audit_retention_days', next)}
            />
            <ToggleRow
                id="sys-sec-notify-suspicious"
                label="Notify Admin on Suspicious Login"
                hint="Sends a security alert when a sign-in hits the rate limit."
                checked={form.alerts_notify_suspicious_login}
                onChange={(next) => setField('alerts_notify_suspicious_login', next)}
            />
            <ToggleRow
                id="sys-sec-notify-roles"
                label="Notify Admin on Role Changes"
                hint="Sends a security alert whenever any user's role changes."
                checked={form.alerts_notify_role_changes}
                onChange={(next) => setField('alerts_notify_role_changes', next)}
            />
            <TextRow
                id="sys-sec-alert-email"
                label="Email Security Alerts"
                type="email"
                value={form.alerts_email}
                placeholder="security@gyms.software"
                errors={errors}
                name="alerts_email"
                onChange={(next) => setField('alerts_email', next)}
            />
            <TextRow
                id="sys-sec-alert-webhook"
                label="Security Event Webhook URL"
                type="url"
                value={form.alerts_webhook_url}
                placeholder="https://hooks.gyms.software/security"
                errors={errors}
                name="alerts_webhook_url"
                hint="Alerts are POSTed as JSON, signed with the webhook secret (X-GymSoftware-Signature)."
                onChange={(next) => setField('alerts_webhook_url', next)}
            />
            <div className="sys-sec-card-buttons">
                <a className="sys-button sys-sec-small-button" href={routes.auditExport}>
                    <Download size={14} aria-hidden="true" />
                    Download Audit Log
                </a>
                <a className="sys-button sys-sec-small-button" href={routes.loginAttempts}>
                    <ExternalLink size={14} aria-hidden="true" />
                    View Login Activity
                </a>
            </div>
        </SecurityCard>
    );
}

export function ApiSecurityCard({ form, setField, errors, managed, onRotateApiKeys, onRotateWebhookSecret }) {
    const origins = managed.api_origins?.values || [];

    return (
        <SecurityCard
            icon={Code2}
            title="API & Integration Security"
            labelId="sys-sec-api-title"
            action={(
                <button type="button" className="sys-button sys-sec-small-button is-blue" onClick={onRotateApiKeys}>
                    <RefreshCw size={13} aria-hidden="true" />
                    Rotate API Keys
                </button>
            )}
        >
            <LockedRow
                id="sys-sec-signed-webhooks"
                label="Require Signed Webhooks"
                state
                stateLabel="Always on"
                reason={managed.signed_webhooks?.reason || ''}
            />
            <div className="sys-sec-row is-input">
                <span className="sys-sec-row-label" id="sys-sec-webhook-secret-label">Webhook Secret</span>
                <div className="sys-sec-row-control sys-sec-secret">
                    <input
                        type="password"
                        className="sys-sec-input is-secret"
                        value={form.alerts_webhook_secret_set ? '••••••••••••••••' : ''}
                        placeholder="Not set"
                        readOnly
                        aria-labelledby="sys-sec-webhook-secret-label"
                        title="The stored secret is not retrievable. Rotate it to get a new one."
                    />
                    <button type="button" className="sys-button sys-sec-small-button" onClick={onRotateWebhookSecret}>
                        Rotate
                    </button>
                </div>
            </div>
            <UnavailableRow
                id="sys-sec-api-ip"
                label="Restrict API by IP"
                reason={managed.api_ip_restrict?.reason || ''}
            />
            <div className="sys-sec-field">
                <span className="sys-sec-row-label">
                    Allowed API Origins (one per line)
                    <Badge tone="neutral">Environment managed</Badge>
                </span>
                <textarea
                    className="sys-sec-textarea"
                    readOnly
                    rows={3}
                    value={origins.join('\n')}
                    placeholder="No extra origins configured"
                    aria-label="Allowed API origins (environment managed, read-only)"
                    title={managed.api_origins?.reason || ''}
                />
            </div>
            <UnavailableRow
                id="sys-sec-token-expiry"
                label="Token Expiry (days)"
                reason={managed.token_expiry?.reason || ''}
            />
        </SecurityCard>
    );
}
