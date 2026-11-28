import React, { useEffect, useMemo, useState } from 'react';
import { ExternalLink, KeyRound, ScrollText, Webhook, X, Zap } from 'lucide-react';
import { Badge, FieldError, Spinner, Switch, showToast } from '../ui.jsx';
import { relativeTime } from '../security/securityPrimitives.jsx';
import { HealthBadge, IntegrationIcon, StatusBadge } from './integrationsShared.jsx';
import { fetchIntegrationLogs } from '../../services/integrationsApi.js';

const buildFormState = (fields) => {
    const state = {};
    fields.forEach((field) => {
        if (field.type === 'secret') {
            state[field.name] = '';
            if (field.clearName) {
                state[field.clearName] = false;
            }
        } else if (field.type === 'boolean') {
            state[field.name] = Boolean(field.value);
        } else {
            state[field.name] = field.value === null || field.value === undefined ? '' : String(field.value);
        }
    });
    return state;
};

function SecretField({ field, form, errors, setField }) {
    const cleared = field.clearName ? Boolean(form[field.clearName]) : false;

    return (
        <label className="sys-field sys-int-field">
            <span className="sys-field-label">
                {field.label}
                {field.set && !cleared ? <Badge tone="green">Set</Badge> : <Badge tone="neutral">Not set</Badge>}
            </span>
            {field.multiline ? (
                <textarea
                    rows={4}
                    value={form[field.name]}
                    placeholder={field.set ? 'Leave blank to keep the saved value' : 'Paste the value'}
                    autoComplete="off"
                    spellCheck={false}
                    disabled={cleared}
                    onChange={(event) => setField(field.name, event.target.value)}
                />
            ) : (
                <input
                    type="password"
                    value={form[field.name]}
                    placeholder={field.set ? 'Leave blank to keep the saved value' : 'Paste the value'}
                    autoComplete="new-password"
                    disabled={cleared}
                    onChange={(event) => setField(field.name, event.target.value)}
                />
            )}
            {field.help ? <small className="sys-int-field-help">{field.help}</small> : null}
            {field.clearName && field.set ? (
                <label className="sys-int-clear">
                    <input
                        type="checkbox"
                        checked={cleared}
                        onChange={(event) => setField(field.clearName, event.target.checked)}
                    />
                    Remove the saved value
                </label>
            ) : null}
            <FieldError errors={errors} name={field.name} />
        </label>
    );
}

function Field({ field, form, errors, setField }) {
    if (field.type === 'secret') {
        return <SecretField field={field} form={form} errors={errors} setField={setField} />;
    }

    if (field.type === 'boolean') {
        return (
            <div className="sys-int-field sys-int-field-toggle">
                <span className="sys-field-label" id={`int-field-${field.name}`}>{field.label}</span>
                <Switch
                    checked={Boolean(form[field.name])}
                    labelledBy={`int-field-${field.name}`}
                    onChange={(next) => setField(field.name, next)}
                />
            </div>
        );
    }

    if (field.type === 'select') {
        return (
            <label className="sys-field sys-int-field">
                <span className="sys-field-label">{field.label}</span>
                <select
                    value={form[field.name]}
                    onChange={(event) => setField(field.name, event.target.value)}
                >
                    {(field.options || []).map((option) => (
                        <option key={option} value={option}>{option}</option>
                    ))}
                </select>
                {field.help ? <small className="sys-int-field-help">{field.help}</small> : null}
                <FieldError errors={errors} name={field.name} />
            </label>
        );
    }

    if (field.type === 'textarea') {
        return (
            <label className="sys-field sys-int-field sys-int-field-wide">
                <span className="sys-field-label">{field.label}</span>
                <textarea
                    rows={6}
                    value={form[field.name]}
                    spellCheck={false}
                    onChange={(event) => setField(field.name, event.target.value)}
                />
                {field.help ? <small className="sys-int-field-help">{field.help}</small> : null}
                <FieldError errors={errors} name={field.name} />
            </label>
        );
    }

    return (
        <label className="sys-field sys-int-field">
            <span className="sys-field-label">{field.label}</span>
            <input
                type={field.inputType || 'text'}
                value={form[field.name]}
                placeholder={field.placeholder || ''}
                autoComplete="off"
                onChange={(event) => setField(field.name, event.target.value)}
            />
            {field.help ? <small className="sys-int-field-help">{field.help}</small> : null}
            <FieldError errors={errors} name={field.name} />
        </label>
    );
}

export default function IntegrationDrawer({
    integration,
    initialSection = 'credentials',
    webhooks,
    routes,
    pending,
    errors,
    onClose,
    onSave,
    onTest,
    onToggle,
}) {
    const [form, setForm] = useState(() => buildFormState(integration.fields || []));
    const [section, setSection] = useState(initialSection);
    const [logs, setLogs] = useState(null);
    const [logsLoading, setLogsLoading] = useState(false);

    // Rebuild the form when a save refreshes the integration payload.
    useEffect(() => {
        setForm(buildFormState(integration.fields || []));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [integration.key]);

    useEffect(() => {
        const onKey = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [onClose]);

    const relatedEndpoints = useMemo(() => {
        const keys = integration.webhookProviders || [];
        return (webhooks?.endpoints || []).filter((endpoint) => keys.includes(endpoint.key));
    }, [integration, webhooks]);

    const setField = (name, value) => setForm((current) => ({ ...current, [name]: value }));

    useEffect(() => {
        if (initialSection === 'logs') {
            void loadLogs();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const loadLogs = async () => {
        setSection('logs');
        if (logs !== null || logsLoading) {
            return;
        }
        setLogsLoading(true);
        try {
            const response = await fetchIntegrationLogs(routes.logs, integration.key);
            setLogs(Array.isArray(response?.logs) ? response.logs : []);
        } catch (error) {
            showToast(error?.message || 'The logs could not be loaded.', 'error');
            setLogs([]);
        } finally {
            setLogsLoading(false);
        }
    };

    const copy = async (value) => {
        try {
            await navigator.clipboard.writeText(value);
            showToast('Copied to clipboard.');
        } catch {
            showToast('Copying is not available in this browser.', 'error');
        }
    };

    const saving = Boolean(pending[`save:${integration.key}`]);
    const testing = Boolean(pending[`test:${integration.key}`]);

    return (
        <div className="sys-int-drawer-backdrop" role="presentation" onMouseDown={(event) => {
            if (event.target === event.currentTarget) {
                onClose();
            }
        }}>
            <aside
                className="sys-int-drawer"
                role="dialog"
                aria-modal="true"
                aria-labelledby="sys-int-drawer-title"
            >
                <header className="sys-int-drawer-head">
                    <IntegrationIcon icon={integration.icon} accent={integration.accent} size={20} />
                    <div className="sys-int-drawer-title">
                        <h2 id="sys-int-drawer-title">{integration.name}</h2>
                        <p>{integration.description}</p>
                    </div>
                    <div className="sys-int-drawer-badges">
                        <StatusBadge status={integration.status} />
                        <HealthBadge health={integration.health} lastTest={integration.lastTest} />
                    </div>
                    <button type="button" className="sys-int-iconbtn" aria-label="Close" onClick={onClose}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </header>

                {integration.canToggle ? (
                    <div className="sys-int-drawer-toggle">
                        <span>{integration.enabled ? 'This integration is enabled.' : 'This integration is disabled.'}</span>
                        {pending[`toggle:${integration.key}`] ? <Spinner size={14} /> : (
                            <Switch
                                checked={Boolean(integration.enabled)}
                                onChange={(next) => onToggle(integration.key, next)}
                            />
                        )}
                    </div>
                ) : (
                    <div className="sys-int-drawer-toggle is-muted">
                        <span>Active whenever its credentials are configured — there is no separate switch.</span>
                    </div>
                )}

                <nav className="sys-int-drawer-tabs" aria-label="Integration sections">
                    <button
                        type="button"
                        className={section === 'credentials' ? 'is-active' : ''}
                        onClick={() => setSection('credentials')}
                    >
                        <KeyRound size={13} aria-hidden="true" /> Credentials &amp; Settings
                    </button>
                    <button
                        type="button"
                        className={section === 'webhooks' ? 'is-active' : ''}
                        onClick={() => setSection('webhooks')}
                    >
                        <Webhook size={13} aria-hidden="true" /> Webhooks
                    </button>
                    <button
                        type="button"
                        className={section === 'logs' ? 'is-active' : ''}
                        onClick={loadLogs}
                    >
                        <ScrollText size={13} aria-hidden="true" /> Logs
                    </button>
                </nav>

                {section === 'credentials' ? (
                    <form
                        className="sys-int-drawer-body"
                        onSubmit={(event) => {
                            event.preventDefault();
                            onSave(integration.key, form);
                        }}
                        noValidate
                    >
                        <div className="sys-int-drawer-fields">
                            {(integration.fields || []).map((field) => (
                                <Field key={field.name} field={field} form={form} errors={errors} setField={setField} />
                            ))}
                        </div>

                        <p className="sys-int-drawer-note">
                            Saved secrets are never shown again. Leaving a secret blank keeps the saved value.
                        </p>

                        <footer className="sys-int-drawer-foot">
                            <a className="sys-sec-link" href={routes.legacyPage} target="_blank" rel="noreferrer">
                                <ExternalLink size={13} aria-hidden="true" /> Advanced setup on the legacy page
                            </a>
                            <div className="sys-int-drawer-foot-actions">
                                <button
                                    type="button"
                                    className="sys-button"
                                    disabled={testing}
                                    onClick={() => onTest(integration.key)}
                                >
                                    {testing ? <Spinner size={13} /> : <Zap size={13} aria-hidden="true" />}
                                    Test Connection
                                </button>
                                <button type="submit" className="sys-button sys-button-primary" disabled={saving}>
                                    {saving ? <Spinner size={13} /> : null}
                                    Save Changes
                                </button>
                            </div>
                        </footer>
                    </form>
                ) : null}

                {section === 'webhooks' ? (
                    <div className="sys-int-drawer-body">
                        {relatedEndpoints.length === 0 ? (
                            <p className="sys-int-drawer-note">
                                This integration does not receive webhooks — it is called by the platform, not the other way round.
                            </p>
                        ) : (
                            <ul className="sys-int-endpoint-list">
                                {relatedEndpoints.map((endpoint) => (
                                    <li key={endpoint.key}>
                                        <div className="sys-int-endpoint-head">
                                            <strong>{endpoint.label}</strong>
                                            {endpoint.secretSet === null ? null : (
                                                <Badge tone={endpoint.secretSet ? 'green' : 'amber'}>
                                                    {endpoint.secretSet ? 'Signed' : 'No signing secret'}
                                                </Badge>
                                            )}
                                        </div>
                                        {endpoint.url ? (
                                            <div className="sys-int-endpoint-url">
                                                <code>{endpoint.url}</code>
                                                <button type="button" className="sys-sec-link" onClick={() => copy(endpoint.url)}>
                                                    Copy
                                                </button>
                                            </div>
                                        ) : null}
                                        <p>{endpoint.secretHint}</p>
                                        {endpoint.events !== null && endpoint.events !== undefined ? (
                                            <small>
                                                {endpoint.events} events in the last {webhooks.windowDays} days
                                                {endpoint.successRate !== null ? ` · ${endpoint.successRate}% success` : ''}
                                                {endpoint.lastDeliveryAt ? ` · last ${relativeTime(endpoint.lastDeliveryAt)}` : ''}
                                            </small>
                                        ) : (
                                            <small>Delivery counts are not recorded for this endpoint.</small>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                ) : null}

                {section === 'logs' ? (
                    <div className="sys-int-drawer-body">
                        {logsLoading ? (
                            <p className="sys-int-drawer-note"><Spinner size={14} /> Loading logs…</p>
                        ) : (logs || []).length === 0 ? (
                            <p className="sys-int-drawer-note">No recent activity is recorded for this integration.</p>
                        ) : (
                            <ul className="sys-int-log-list">
                                {logs.map((entry, index) => (
                                    <li key={index} className={entry.severity === 'danger' ? 'is-danger' : ''}>
                                        <div>
                                            <strong>{entry.title}</strong>
                                            {entry.detail ? <p>{entry.detail}</p> : null}
                                        </div>
                                        <time>{entry.at ? relativeTime(entry.at) : ''}</time>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                ) : null}
            </aside>
        </div>
    );
}
