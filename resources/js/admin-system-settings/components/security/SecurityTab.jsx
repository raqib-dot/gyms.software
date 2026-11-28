import React, { useEffect, useMemo, useState } from 'react';
import { Copy } from 'lucide-react';
import ConfirmationModal from '../ConfirmationModal.jsx';
import { Badge, Spinner, showToast } from '../ui.jsx';
import SecurityOverview from './SecurityOverview.jsx';
import NetworkProtectionCard from './NetworkProtectionCard.jsx';
import {
    AdminAuditCard,
    ApiSecurityCard,
    AuthenticationAccessCard,
    PasswordPolicyCard,
} from './SecuritySettingsCards.jsx';
import { EmergencyRecoveryCard, SecurityDangerZone, SecurityQuickActions } from './SecurityActions.jsx';
import { ComplianceStatusCard, RecentSecurityEventsCard, SecurityHealthCard } from './SecurityRail.jsx';
import { setMaintenanceMode } from '../../services/systemSettingsApi.js';
import {
    clearRememberedLogins,
    forcePasswordReset,
    revokeAllSessions,
    rotateWebhookSecret,
    runSecurityScan,
    saveComplianceRecord,
    saveSecuritySettings,
    setLockdown,
    setReadOnlyMode,
} from '../../services/securityApi.js';

const asString = (value) => (value === null || value === undefined ? '' : String(value));

const buildFormState = (settings = {}, allowlistValue = '') => ({
    two_factor_enforce: Boolean(settings.two_factor_enforce),
    recovery_codes_enabled: Boolean(settings.recovery_codes_enabled),
    webauthn_enabled: Boolean(settings.webauthn_enabled),
    single_session: Boolean(settings.single_session),
    idle_timeout_minutes: asString(settings.idle_timeout_minutes),
    login_throttle_enabled: Boolean(settings.login_throttle_enabled),
    login_max_attempts: asString(settings.login_max_attempts),
    login_lockout_minutes: asString(settings.login_lockout_minutes),
    password_min_length: asString(settings.password_min_length),
    password_require_uppercase: Boolean(settings.password_require_uppercase),
    password_require_lowercase: Boolean(settings.password_require_lowercase),
    password_require_numbers: Boolean(settings.password_require_numbers),
    password_require_symbols: Boolean(settings.password_require_symbols),
    password_uncompromised: Boolean(settings.password_uncompromised),
    password_force_reset_first_login: Boolean(settings.password_force_reset_first_login),
    api_rate_limit_enabled: Boolean(settings.api_rate_limit_enabled),
    api_rate_limit_per_minute: asString(settings.api_rate_limit_per_minute),
    audit_retention_days: asString(settings.audit_retention_days),
    alerts_email: asString(settings.alerts_email),
    alerts_notify_suspicious_login: Boolean(settings.alerts_notify_suspicious_login),
    alerts_notify_role_changes: Boolean(settings.alerts_notify_role_changes),
    alerts_webhook_url: asString(settings.alerts_webhook_url),
    ip_allowlist: asString(allowlistValue),
});

const serialiseForCompare = (value) => JSON.stringify(value, Object.keys(value).sort());

const isValidIpOrCidr = (candidate) => {
    const [ip, prefix, extra] = candidate.split('/');
    if (extra !== undefined) {
        return false;
    }

    const v4 = /^(25[0-5]|2[0-4]\d|1?\d?\d)(\.(25[0-5]|2[0-4]\d|1?\d?\d)){3}$/.test(ip);
    const v6 = /^[0-9a-fA-F:]+$/.test(ip) && ip.includes(':');
    if (!v4 && !v6) {
        return false;
    }

    if (prefix === undefined) {
        return true;
    }

    if (!/^\d{1,3}$/.test(prefix)) {
        return false;
    }

    const bits = Number(prefix);
    return v4 ? bits >= 0 && bits <= 32 : bits >= 0 && bits <= 128;
};

const intInRange = (raw, min, max) => {
    const value = Number(raw);
    return Number.isInteger(value) && value >= min && value <= max;
};

const validateSecurityForm = (form) => {
    const errors = {};
    const numeric = [
        ['idle_timeout_minutes', 5, 10080, 'Idle timeout must be between 5 and 10080 minutes.'],
        ['login_max_attempts', 3, 10, 'Max login attempts must be between 3 and 10.'],
        ['login_lockout_minutes', 1, 60, 'Lockout duration must be between 1 and 60 minutes.'],
        ['password_min_length', 8, 64, 'Minimum password length must be between 8 and 64.'],
        ['api_rate_limit_per_minute', 10, 1000, 'API rate limit must be between 10 and 1000 requests per minute.'],
        ['audit_retention_days', 30, 3650, 'Audit retention must be between 30 and 3650 days.'],
    ];

    numeric.forEach(([name, min, max, message]) => {
        if (!intInRange(form[name], min, max)) {
            errors[name] = [message];
        }
    });

    const email = form.alerts_email.trim();
    if (email !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
        errors.alerts_email = ['Enter a valid email address.'];
    }

    const webhook = form.alerts_webhook_url.trim();
    if (webhook !== '' && !webhook.startsWith('https://')) {
        errors.alerts_webhook_url = ['Webhook URL must start with https://'];
    }

    const seen = new Set();
    const lines = form.ip_allowlist.split(/\r\n|\r|\n/);
    for (let i = 0; i < lines.length; i += 1) {
        const line = lines[i].trim();
        if (line === '') {
            continue;
        }

        if (!isValidIpOrCidr(line)) {
            errors.ip_allowlist = [`Line ${i + 1} is not a valid IP address or CIDR range.`];
            break;
        }

        if (seen.has(line)) {
            errors.ip_allowlist = [`Duplicate entry: ${line}`];
            break;
        }

        seen.add(line);
    }

    return errors;
};

const toBackendPayload = (form) => ({
    two_factor_enforce: form.two_factor_enforce,
    recovery_codes_enabled: form.recovery_codes_enabled,
    webauthn_enabled: form.webauthn_enabled,
    single_session: form.single_session,
    idle_timeout_minutes: Number(form.idle_timeout_minutes),
    login_throttle_enabled: form.login_throttle_enabled,
    login_max_attempts: Number(form.login_max_attempts),
    login_lockout_minutes: Number(form.login_lockout_minutes),
    password_min_length: Number(form.password_min_length),
    password_require_uppercase: form.password_require_uppercase,
    password_require_lowercase: form.password_require_lowercase,
    password_require_numbers: form.password_require_numbers,
    password_require_symbols: form.password_require_symbols,
    password_uncompromised: form.password_uncompromised,
    password_force_reset_first_login: form.password_force_reset_first_login,
    api_rate_limit_enabled: form.api_rate_limit_enabled,
    api_rate_limit_per_minute: Number(form.api_rate_limit_per_minute),
    audit_retention_days: Number(form.audit_retention_days),
    alerts_email: form.alerts_email.trim(),
    alerts_notify_suspicious_login: form.alerts_notify_suspicious_login,
    alerts_notify_role_changes: form.alerts_notify_role_changes,
    alerts_webhook_url: form.alerts_webhook_url.trim(),
    ip_allowlist: form.ip_allowlist,
});

export default function SecurityTab({ security }) {
    const routes = security.routes || {};
    const managed = security.managed || {};

    const [formState, setFormState] = useState(() => buildFormState(security.settings, security.allowlist?.value));
    const [initialState, setInitialState] = useState(() => buildFormState(security.settings, security.allowlist?.value));
    const [errors, setErrors] = useState({});
    const [isSaving, setIsSaving] = useState(false);

    const [ops, setOps] = useState(() => ({
        maintenance: Boolean(security.settings?.maintenance),
        read_only: Boolean(security.settings?.read_only),
        lockdown: Boolean(security.settings?.lockdown),
        alerts_webhook_secret_set: Boolean(security.settings?.alerts_webhook_secret_set),
    }));

    const [overview, setOverview] = useState(() => security.overview || {});
    const [health, setHealth] = useState(() => security.health || null);
    const [events, setEvents] = useState(() => (Array.isArray(security.events) ? security.events : []));
    const [compliance, setCompliance] = useState(() => security.compliance || { items: [], statuses: [] });
    const [allowlistMeta, setAllowlistMeta] = useState(() => security.allowlist || { currentIp: '', currentIpCovered: false });

    const [pending, setPending] = useState({});
    const [modal, setModal] = useState(null);
    const [lockdownPhrase, setLockdownPhrase] = useState('');
    const [lockdownReason, setLockdownReason] = useState('');
    const [revealedSecret, setRevealedSecret] = useState('');

    const isDirty = useMemo(
        () => serialiseForCompare(formState) !== serialiseForCompare(initialState),
        [formState, initialState],
    );

    useEffect(() => {
        const onBeforeUnload = (event) => {
            if (!isDirty) {
                return;
            }

            event.preventDefault();
            event.returnValue = '';
        };

        window.addEventListener('beforeunload', onBeforeUnload);
        return () => window.removeEventListener('beforeunload', onBeforeUnload);
    }, [isDirty]);

    const setField = (name, value) => {
        setFormState((current) => ({ ...current, [name]: value }));
        setErrors((current) => {
            if (!current[name]) {
                return current;
            }

            const next = { ...current };
            delete next[name];
            return next;
        });
    };

    const setPendingFlag = (key, value) => setPending((current) => ({ ...current, [key]: value }));

    const applyEvents = (next) => {
        if (Array.isArray(next)) {
            setEvents(next);
        }
    };

    const handleSave = async () => {
        if (isSaving) {
            return;
        }

        const validationErrors = validateSecurityForm(formState);
        if (Object.keys(validationErrors).length > 0) {
            setErrors(validationErrors);
            showToast('Check the highlighted fields and try again.', 'error');
            return;
        }

        setIsSaving(true);
        try {
            const response = await saveSecuritySettings(routes.update, toBackendPayload(formState));
            const fresh = response?.security;
            const nextState = fresh?.settings
                ? buildFormState(fresh.settings, fresh.allowlist?.value ?? formState.ip_allowlist)
                : formState;

            setFormState(nextState);
            setInitialState(nextState);
            setErrors({});
            if (fresh?.overview) {
                setOverview(fresh.overview);
            }
            if (fresh?.allowlist) {
                setAllowlistMeta(fresh.allowlist);
            }
            if (fresh?.settings) {
                setOps((current) => ({
                    ...current,
                    maintenance: Boolean(fresh.settings.maintenance),
                    read_only: Boolean(fresh.settings.read_only),
                    lockdown: Boolean(fresh.settings.lockdown),
                    alerts_webhook_secret_set: Boolean(fresh.settings.alerts_webhook_secret_set),
                }));
            }
            applyEvents(fresh?.events);
            showToast(response?.message || 'Security settings saved.');
        } catch (error) {
            setErrors(error?.errors || {});
            showToast(error?.message || 'Security settings could not be saved.', 'error');
        } finally {
            setIsSaving(false);
        }
    };

    const handleDiscard = () => {
        setFormState(initialState);
        setErrors({});
    };

    const runOperation = async (key, operation, { close = true } = {}) => {
        setPendingFlag(key, true);
        try {
            const response = await operation();
            applyEvents(response?.events);
            if (response?.settings) {
                setOps((current) => ({
                    ...current,
                    read_only: Boolean(response.settings.read_only),
                    lockdown: Boolean(response.settings.lockdown),
                }));
            }
            showToast(response?.message || 'Done.');
            if (close) {
                setModal(null);
            }
            return response;
        } catch (error) {
            showToast(error?.message || 'The action failed.', 'error');
            return null;
        } finally {
            setPendingFlag(key, false);
        }
    };

    const confirmMaintenance = async () => {
        const nextEnabled = modal?.type === 'maintenance-on';
        setPendingFlag('maintenance', true);
        try {
            const response = await setMaintenanceMode(routes.maintenance, nextEnabled);
            setOps((current) => ({ ...current, maintenance: Boolean(response?.maintenance?.enabled) }));
            showToast(response?.message || 'Maintenance mode updated.');
            setModal(null);
        } catch (error) {
            showToast(error?.message || 'Maintenance mode could not be updated.', 'error');
        } finally {
            setPendingFlag('maintenance', false);
        }
    };

    const confirmLockdown = async () => {
        const nextEnabled = modal?.type === 'lockdown-on';
        const response = await runOperation('lockdown', () => setLockdown(
            routes.lockdown,
            nextEnabled,
            nextEnabled ? lockdownPhrase : '',
            nextEnabled ? lockdownReason : '',
        ));

        if (response) {
            setLockdownPhrase('');
            setLockdownReason('');
        }
    };

    const confirmRunScan = async () => {
        setPendingFlag('scan', true);
        try {
            const response = await runSecurityScan(routes.scan);
            if (response?.health) {
                setHealth(response.health);
            }
            if (response?.overview) {
                setOverview(response.overview);
            }
            applyEvents(response?.events);
            showToast(response?.message || 'Security scan finished.');
        } catch (error) {
            showToast(error?.message || 'Security scan failed.', 'error');
        } finally {
            setPendingFlag('scan', false);
        }
    };

    const confirmRotateSecret = async () => {
        const response = await runOperation('rotateSecret', () => rotateWebhookSecret(routes.rotateWebhookSecret), { close: false });
        if (response?.secret) {
            setOps((current) => ({ ...current, alerts_webhook_secret_set: true }));
            setRevealedSecret(response.secret);
            setModal({ type: 'secret-reveal' });
        } else {
            setModal(null);
        }
    };

    const saveCompliance = async (framework, status, note) => {
        setPendingFlag(`compliance-${framework}`, true);
        try {
            const response = await saveComplianceRecord(routes.compliance, { framework, status, note });
            if (response?.compliance) {
                setCompliance(response.compliance);
            }
            applyEvents(response?.events);
            showToast(response?.message || 'Compliance status recorded.');
        } catch (error) {
            showToast(error?.message || 'Compliance status could not be saved.', 'error');
        } finally {
            setPendingFlag(`compliance-${framework}`, false);
        }
    };

    return (
        <>
            <div className="sys-layout is-security">
                <div className="sys-main-column">
                    <SecurityOverview overview={overview} />

                    <div className="sys-sec-grid">
                        <AuthenticationAccessCard form={formState} setField={setField} errors={errors} managed={managed} />
                        <PasswordPolicyCard form={formState} setField={setField} errors={errors} managed={managed} />
                        <NetworkProtectionCard
                            form={formState}
                            setField={setField}
                            errors={errors}
                            managed={managed}
                            blockedIps={security.blockedIps || { items: [], total: 0 }}
                            allowlist={allowlistMeta}
                            routes={routes}
                        />
                        <AdminAuditCard form={formState} setField={setField} errors={errors} routes={routes} />
                        <ApiSecurityCard
                            form={{ ...formState, alerts_webhook_secret_set: ops.alerts_webhook_secret_set }}
                            setField={setField}
                            errors={errors}
                            managed={managed}
                            onRotateApiKeys={() => setModal({ type: 'api-keys-info' })}
                            onRotateWebhookSecret={() => setModal({ type: 'rotate-secret' })}
                        />
                        <EmergencyRecoveryCard
                            form={ops}
                            pending={{
                                maintenance: Boolean(pending.maintenance),
                                readOnly: Boolean(pending.readOnly),
                                lockdown: Boolean(pending.lockdown),
                                revokeSessions: Boolean(pending.revokeSessions),
                            }}
                            onMaintenanceToggle={(next) => setModal({ type: next ? 'maintenance-on' : 'maintenance-off' })}
                            onReadOnlyToggle={(next) => setModal({ type: next ? 'read-only-on' : 'read-only-off' })}
                            onLockdown={() => setModal({ type: ops.lockdown ? 'lockdown-off' : 'lockdown-on' })}
                            onRevokeSessions={() => setModal({ type: 'revoke-sessions' })}
                            onRecoveryCodesInfo={() => setModal({ type: 'recovery-codes-info' })}
                        />
                    </div>

                    <SecurityQuickActions
                        pending={{
                            scan: Boolean(pending.scan),
                            clearRemembered: Boolean(pending.clearRemembered),
                            rotateSecret: Boolean(pending.rotateSecret),
                        }}
                        scan={overview.scan}
                        routes={routes}
                        onRunScan={confirmRunScan}
                        onClearTrustedDevices={() => setModal({ type: 'clear-remembered' })}
                        onRotateSecrets={() => setModal({ type: 'rotate-secret' })}
                    />

                    <SecurityDangerZone
                        pending={{
                            revokeSessions: Boolean(pending.revokeSessions),
                            forceReset: Boolean(pending.forceReset),
                        }}
                        managed={managed}
                        routes={routes}
                        onRevokeSessions={() => setModal({ type: 'revoke-sessions' })}
                        onForcePasswordReset={() => setModal({ type: 'force-reset' })}
                    />
                </div>

                <aside className="sys-side-column" aria-label="Security status">
                    <SecurityHealthCard health={health} onViewReport={() => setModal({ type: 'report' })} />
                    <RecentSecurityEventsCard events={events} viewAllUrl={routes.loginAttempts} />
                    <ComplianceStatusCard compliance={compliance} onManage={() => setModal({ type: 'compliance' })} />
                </aside>
            </div>

            {isDirty ? (
                <div className="sys-sec-savebar" role="status" aria-live="polite">
                    <span>You have unsaved security changes.</span>
                    <div className="sys-sec-savebar-buttons">
                        <button type="button" className="sys-button" onClick={handleDiscard} disabled={isSaving}>
                            Discard Changes
                        </button>
                        <button type="button" className="sys-button sys-button-primary" onClick={handleSave} disabled={isSaving}>
                            {isSaving ? <Spinner size={14} /> : null}
                            Save Security Settings
                        </button>
                    </div>
                </div>
            ) : null}

            <ConfirmationModal
                open={modal?.type === 'maintenance-on' || modal?.type === 'maintenance-off'}
                title={modal?.type === 'maintenance-on' ? 'Enable Maintenance Mode' : 'Disable Maintenance Mode'}
                confirmLabel={modal?.type === 'maintenance-on' ? 'Enable Maintenance Mode' : 'Disable Maintenance Mode'}
                tone={modal?.type === 'maintenance-on' ? 'danger' : 'primary'}
                loading={Boolean(pending.maintenance)}
                onCancel={() => setModal(null)}
                onConfirm={confirmMaintenance}
            >
                {modal?.type === 'maintenance-on' ? (
                    <p>
                        Public access will become unavailable and visitors will see the maintenance page.
                        Software administrators, sign-in pages, kiosks, and payment webhooks keep working.
                    </p>
                ) : (
                    <p>The public platform will become available again for everyone.</p>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'read-only-on' || modal?.type === 'read-only-off'}
                title={modal?.type === 'read-only-on' ? 'Enable Read-Only Mode' : 'Disable Read-Only Mode'}
                confirmLabel={modal?.type === 'read-only-on' ? 'Enable Read-Only Mode' : 'Disable Read-Only Mode'}
                tone={modal?.type === 'read-only-on' ? 'danger' : 'primary'}
                loading={Boolean(pending.readOnly)}
                onCancel={() => setModal(null)}
                onConfirm={() => runOperation('readOnly', () => setReadOnlyMode(routes.readOnly, modal?.type === 'read-only-on'))}
            >
                {modal?.type === 'read-only-on' ? (
                    <p>
                        Users who are not software admins can keep browsing, but the server will refuse
                        every change they try to make (saving, creating, deleting) until this is turned off.
                    </p>
                ) : (
                    <p>Users will be able to make changes again.</p>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'lockdown-on' || modal?.type === 'lockdown-off'}
                title={modal?.type === 'lockdown-on' ? 'Emergency Lockdown' : 'End Emergency Lockdown'}
                confirmLabel={modal?.type === 'lockdown-on' ? 'Lock Down Now' : 'End Lockdown'}
                tone={modal?.type === 'lockdown-on' ? 'danger' : 'primary'}
                loading={Boolean(pending.lockdown)}
                confirmDisabled={modal?.type === 'lockdown-on' && lockdownPhrase.trim().toUpperCase() !== (security.lockdownPhrase || 'LOCKDOWN')}
                onCancel={() => setModal(null)}
                onConfirm={confirmLockdown}
            >
                {modal?.type === 'lockdown-on' ? (
                    <>
                        <p>
                            Everything goes offline for everyone except software admins — including gym owners,
                            staff, members, kiosks, and payment webhooks. Sign-in pages and the uptime endpoint
                            stay reachable so you can get back in and end the lockdown.
                        </p>
                        <label className="sys-field sys-sec-modal-field">
                            <span className="sys-field-label">Type {security.lockdownPhrase || 'LOCKDOWN'} to confirm</span>
                            <input
                                type="text"
                                value={lockdownPhrase}
                                placeholder={security.lockdownPhrase || 'LOCKDOWN'}
                                autoComplete="off"
                                onChange={(event) => setLockdownPhrase(event.target.value)}
                            />
                        </label>
                        <label className="sys-field sys-sec-modal-field">
                            <span className="sys-field-label">Reason (recorded in the audit log)</span>
                            <input
                                type="text"
                                value={lockdownReason}
                                placeholder="e.g. suspected credential leak"
                                onChange={(event) => setLockdownReason(event.target.value)}
                            />
                        </label>
                    </>
                ) : (
                    <p>The platform becomes reachable again for all users, kiosks and webhooks.</p>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'revoke-sessions'}
                title="Revoke All Sessions"
                confirmLabel="Revoke All Sessions"
                tone="danger"
                loading={Boolean(pending.revokeSessions)}
                onCancel={() => setModal(null)}
                onConfirm={() => runOperation('revokeSessions', () => revokeAllSessions(routes.revokeSessions))}
            >
                <p>
                    Every user on every device is signed out immediately. <strong>Your current session
                    stays active.</strong> The action is recorded in the audit log.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'clear-remembered'}
                title="Clear Trusted Devices"
                confirmLabel="Clear Remembered Sign-ins"
                tone="danger"
                loading={Boolean(pending.clearRemembered)}
                onCancel={() => setModal(null)}
                onConfirm={() => runOperation('clearRemembered', () => clearRememberedLogins(routes.clearRememberedLogins))}
            >
                <p>
                    Every "remember me" sign-in is cleared for all users, so remembered devices will ask
                    for credentials again. Active sessions are not ended by this action.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'force-reset'}
                title="Force Password Reset"
                confirmLabel="Force Reset for Everyone"
                tone="danger"
                loading={Boolean(pending.forceReset)}
                onCancel={() => setModal(null)}
                onConfirm={() => runOperation('forceReset', () => forcePasswordReset(routes.forcePasswordReset))}
            >
                <p>
                    Every user — including you — must set a new password at their next sign-in.
                    This cannot be undone per user from this page and is recorded in the audit log.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'rotate-secret'}
                title="Rotate Webhook Secret"
                confirmLabel="Rotate Secret"
                tone="danger"
                loading={Boolean(pending.rotateSecret)}
                onCancel={() => setModal(null)}
                onConfirm={confirmRotateSecret}
            >
                <p>
                    This rotates the signing secret for the security event webhook. Your receiving
                    endpoint must be updated with the new secret or its signature checks will fail.
                </p>
                <p>
                    Application keys, kiosk credentials and cluster tokens are <strong>not</strong> touched —
                    they cannot be rotated safely at runtime from this page.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'secret-reveal'}
                title="New Webhook Secret"
                confirmLabel="Done"
                onCancel={() => { setModal(null); setRevealedSecret(''); }}
                onConfirm={() => { setModal(null); setRevealedSecret(''); }}
            >
                <p>Copy the secret now — it is stored encrypted and will not be shown again.</p>
                <div className="sys-sec-secret-reveal">
                    <code>{revealedSecret}</code>
                    <button
                        type="button"
                        className="sys-button sys-sec-small-button"
                        onClick={() => {
                            navigator.clipboard?.writeText(revealedSecret)
                                .then(() => showToast('Secret copied to clipboard.'))
                                .catch(() => showToast('Copy failed — select and copy it manually.', 'error'));
                        }}
                    >
                        <Copy size={13} aria-hidden="true" />
                        Copy
                    </button>
                </div>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'api-keys-info'}
                title="Rotate API Keys"
                confirmLabel="Open Server Nodes"
                onCancel={() => setModal(null)}
                onConfirm={() => window.location.assign(routes.serverNodes)}
            >
                <p>{managed.api_keys?.reason || 'There are no user-facing API keys on this platform.'}</p>
                <p>
                    The only machine credentials are kiosk terminal tokens (rotated from each gym's
                    kiosk page) and cluster node tokens (rotated from Server Nodes).
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'recovery-codes-info'}
                title="Backup Recovery Codes"
                confirmLabel="Open My Recovery Codes"
                onCancel={() => setModal(null)}
                onConfirm={() => window.location.assign(routes.recoveryCodes)}
            >
                <p>
                    Recovery codes are personal to each account and are generated when 2FA is enabled.
                    Viewing yours opens your own 2FA page; regenerating them requires your current
                    password and invalidates the previous codes.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'report'}
                title="Security Scan Report"
                confirmLabel="Close"
                onCancel={() => setModal(null)}
                onConfirm={() => setModal(null)}
            >
                {health ? (
                    <ul className="sys-sec-report-list">
                        {(health.checks || []).map((check) => (
                            <li key={check.key} className={`is-${check.status}`}>
                                <Badge tone={check.status === 'pass' ? 'green' : (check.status === 'fail' ? 'red' : 'amber')}>
                                    {check.status === 'pass' ? 'Pass' : (check.status === 'fail' ? 'Failed' : 'Advice')}
                                </Badge>
                                <div>
                                    <strong>{check.label}</strong>
                                    <span>{check.detail}</span>
                                </div>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <p>No scan has been run yet.</p>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'compliance'}
                title="Compliance Center"
                confirmLabel="Close"
                onCancel={() => setModal(null)}
                onConfirm={() => setModal(null)}
            >
                <p>
                    Record your organisation's assessment for each framework. These are administrator-managed
                    records, not automated legal claims.
                </p>
                <div className="sys-sec-compliance-editor">
                    {compliance.items.map((item) => (
                        <ComplianceEditorRow
                            key={item.key}
                            item={item}
                            statuses={compliance.statuses || []}
                            pending={Boolean(pending[`compliance-${item.key}`])}
                            onSave={saveCompliance}
                        />
                    ))}
                </div>
            </ConfirmationModal>
        </>
    );
}

const STATUS_LABELS = {
    not_assessed: 'Not assessed',
    in_progress: 'In progress',
    compliant: 'Compliant',
};

function ComplianceEditorRow({ item, statuses, pending, onSave }) {
    const [status, setStatus] = useState(item.status);
    const [note, setNote] = useState(item.note || '');
    const dirty = status !== item.status || note !== (item.note || '');

    return (
        <div className="sys-sec-compliance-row">
            <strong>{item.label}</strong>
            <select
                value={status}
                aria-label={`${item.label} status`}
                onChange={(event) => setStatus(event.target.value)}
            >
                {statuses.map((option) => (
                    <option key={option} value={option}>{STATUS_LABELS[option] || option}</option>
                ))}
            </select>
            <input
                type="text"
                value={note}
                placeholder="Note (auditor, date, evidence link)"
                aria-label={`${item.label} note`}
                onChange={(event) => setNote(event.target.value)}
            />
            <button
                type="button"
                className="sys-button sys-sec-small-button"
                disabled={!dirty || pending}
                onClick={() => onSave(item.key, status, note)}
            >
                {pending ? <Spinner size={12} /> : null}
                Save
            </button>
        </div>
    );
}
