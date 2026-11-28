import React, { useMemo, useState } from 'react';
import {
    Bell,
    FileText,
    Mail,
    Search,
    Send,
    Server,
    ShieldCheck,
} from 'lucide-react';
import { Badge, Spinner, Switch } from '../ui.jsx';
import {
    InfoHint,
    NumberRow,
    SecurityCard,
    TextRow,
    UnavailableRow,
    relativeTime,
} from '../security/securityPrimitives.jsx';
import { SelectRow } from '../localization/LocalizationCards.jsx';

const SERVICE_STATUS_META = {
    active: { tone: 'green', label: 'Active' },
    test: { tone: 'amber', label: 'Test mode' },
    incomplete: { tone: 'amber', label: 'Incomplete' },
    disabled: { tone: 'red', label: 'Disabled' },
};

export function EmailServiceOverviewCard({ overview, mailHistoryUrl }) {
    const status = SERVICE_STATUS_META[overview.serviceStatus] || SERVICE_STATUS_META.active;
    const windowLabel = `Last ${overview.windowDays} days`;

    const metric = (value, suffix = '') => (value === null || value === undefined
        ? '—'
        : `${Number(value).toLocaleString()}${suffix}`);

    return (
        <section className="sys-panel" aria-labelledby="sys-eml-overview-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-eml-overview-title">Email Service Overview</h2>
                    <p>Monitor your email service health and delivery performance.</p>
                </div>
                <a className="sys-view-all" href={mailHistoryUrl}>View Email Logs</a>
            </header>

            <div className="sys-eml-metrics">
                <div className="sys-eml-metric" title={overview.serviceDetail}>
                    <span className="sys-eml-metric-label">Service Status</span>
                    <span className={`sys-eml-metric-value is-${status.tone}`}>{status.label}</span>
                    <span className="sys-eml-metric-sub">{overview.serviceDetail}</span>
                </div>
                <div className="sys-eml-metric">
                    <span className="sys-eml-metric-label">Delivery Rate</span>
                    <span className="sys-eml-metric-value">{metric(overview.deliveryRate, '%')}</span>
                    <span className="sys-eml-metric-sub">{overview.deliveryRate === null ? 'No sends yet' : windowLabel}</span>
                </div>
                <div className="sys-eml-metric">
                    <span className="sys-eml-metric-label">Emails Sent</span>
                    <span className="sys-eml-metric-value">{metric(overview.emailsSent)}</span>
                    <span className="sys-eml-metric-sub">{windowLabel}</span>
                </div>
                <div className="sys-eml-metric">
                    <span className="sys-eml-metric-label">Bounce Rate</span>
                    <span className="sys-eml-metric-value">{metric(overview.bounceRate, '%')}</span>
                    <span className="sys-eml-metric-sub">{overview.bounceRate === null ? 'No sends yet' : windowLabel}</span>
                </div>
                <div className="sys-eml-metric">
                    <span className="sys-eml-metric-label">Spam Complaints</span>
                    <span className="sys-eml-metric-value">{metric(overview.spamComplaints)}</span>
                    <span className="sys-eml-metric-sub">{windowLabel}</span>
                </div>
            </div>
        </section>
    );
}

export function ProviderSettingsCard({ form, provider, errors, saving, testing, setField, onSave, onTest }) {
    return (
        <SecurityCard icon={Mail} title="Email Provider Settings" labelId="sys-eml-provider-title">
            <p className="sys-eml-card-sub">Configure your SMTP or email service provider.</p>

            <SelectRow
                id="sys-eml-provider"
                label="Provider"
                name="platform_mailer"
                errors={errors}
                value={form.platform_mailer}
                options={provider.choices.map((choice) => ({ value: choice.value, label: choice.label }))}
                onChange={(value) => setField('platform_mailer', value)}
            />
            <TextRow
                id="sys-eml-from-name"
                label="From Name"
                name="from_name"
                errors={errors}
                value={form.from_name}
                onChange={(value) => setField('from_name', value)}
            />
            <TextRow
                id="sys-eml-from-email"
                label="From Email"
                type="email"
                name="from_email"
                errors={errors}
                value={form.from_email}
                onChange={(value) => setField('from_email', value)}
            />
            <TextRow
                id="sys-eml-reply-to"
                label="Reply-To Email"
                type="email"
                name="reply_to_email"
                errors={errors}
                value={form.reply_to_email}
                onChange={(value) => setField('reply_to_email', value)}
            />

            <div className="sys-sec-row">
                <span className="sys-sec-row-label" id="sys-eml-return-path-label">
                    Return Path
                    <InfoHint text="Bounce reports go to this address instead of the from address." />
                </span>
                <Switch
                    checked={form.return_path_enabled}
                    labelledBy="sys-eml-return-path-label"
                    onChange={(next) => setField('return_path_enabled', next)}
                />
            </div>
            {form.return_path_enabled ? (
                <TextRow
                    id="sys-eml-return-path-email"
                    label="Bounce Address"
                    type="email"
                    name="return_path_email"
                    errors={errors}
                    value={form.return_path_email}
                    onChange={(value) => setField('return_path_email', value)}
                />
            ) : null}

            <div className="sys-sec-card-buttons">
                <button type="button" className="sys-button sys-button-primary" onClick={onSave} disabled={saving}>
                    {saving ? <Spinner size={13} /> : null}
                    Save Provider Settings
                </button>
                <button type="button" className="sys-button" onClick={onTest} disabled={testing}>
                    {testing ? <Spinner size={13} /> : null}
                    Test Connection
                </button>
            </div>
        </SecurityCard>
    );
}

const TRANSPORT_METHODS = [
    { key: 'smtp', label: 'SMTP' },
    { key: 'api', label: 'API' },
    { key: 'sendmail', label: 'Sendmail' },
];

const methodForTransport = (transport) => {
    if (transport === 'smtp') {
        return 'smtp';
    }
    if (transport === 'sendmail') {
        return 'sendmail';
    }
    if (transport === 'postmark' || transport === 'resend') {
        return 'api';
    }
    return null;
};

export function SmtpConfigurationCard({ form, smtp, provider, errors, saving, setField, onSave, onMethodChange, managed }) {
    const activeChoice = provider.choices.find((choice) => choice.value === form.platform_mailer) || null;
    const activeMethod = activeChoice ? methodForTransport(activeChoice.transport) : null;
    const smtpFieldsApply = form.platform_mailer === 'mailcow';
    const envManaged = form.platform_mailer === 'smtp';

    const availableMethods = TRANSPORT_METHODS.map((method) => ({
        ...method,
        mailer: firstMailerForMethod(provider.choices, method.key),
    }));

    return (
        <SecurityCard icon={Server} title="SMTP Configuration" labelId="sys-eml-smtp-title">
            <p className="sys-eml-card-sub">Configure SMTP settings for outgoing emails.</p>

            <fieldset className="sys-eml-methods">
                <legend className="sys-sec-row-label">Sending Method</legend>
                <div className="sys-eml-method-options">
                    {availableMethods.map((method) => (
                        <label key={method.key} className={`sys-eml-method ${method.mailer === null ? 'is-unavailable' : ''}`}>
                            <input
                                type="radio"
                                name="sys-eml-sending-method"
                                value={method.key}
                                checked={activeMethod === method.key}
                                disabled={method.mailer === null}
                                onChange={() => onMethodChange(method.mailer)}
                            />
                            {method.label}
                        </label>
                    ))}
                </div>
                <small className="sys-helper">
                    Changing the method switches the provider and saves straight away.
                </small>
            </fieldset>

            {envManaged ? (
                <div className="sys-sec-warning sys-eml-env-note">
                    {managed.smtp_env?.reason}
                </div>
            ) : null}

            <div className="sys-eml-host-row">
                <TextRow
                    id="sys-eml-smtp-host"
                    label="SMTP Host"
                    name="host"
                    errors={errors}
                    value={form.host}
                    placeholder="mail.example.com"
                    onChange={(value) => setField('host', value)}
                />
                <NumberRow
                    id="sys-eml-smtp-port"
                    label="Port"
                    name="port"
                    errors={errors}
                    value={form.port}
                    min={1}
                    max={65535}
                    onChange={(value) => setField('port', value)}
                />
            </div>

            <SelectRow
                id="sys-eml-smtp-encryption"
                label="Encryption"
                name="encryption"
                errors={errors}
                value={form.encryption}
                options={[
                    { value: 'smtp', label: 'STARTTLS (port 587)' },
                    { value: 'smtps', label: 'SSL/TLS (port 465)' },
                ]}
                onChange={(value) => setField('encryption', value)}
            />
            <TextRow
                id="sys-eml-smtp-username"
                label="Username"
                name="username"
                errors={errors}
                value={form.username}
                onChange={(value) => setField('username', value)}
            />
            <TextRow
                id="sys-eml-smtp-password"
                label="Password"
                type="password"
                name="password"
                errors={errors}
                value={form.password}
                placeholder={smtp.password_set ? '********' : 'Not set'}
                onChange={(value) => setField('password', value)}
            />

            <div className="sys-eml-host-row">
                <NumberRow
                    id="sys-eml-smtp-timeout"
                    label="Connection Timeout (sec)"
                    name="timeout"
                    errors={errors}
                    value={form.timeout}
                    min={1}
                    max={120}
                    onChange={(value) => setField('timeout', value)}
                />
                <TextRow
                    id="sys-eml-smtp-ehlo"
                    label="EHLO Domain"
                    name="ehlo_domain"
                    errors={errors}
                    value={form.ehlo_domain}
                    placeholder="example.com"
                    onChange={(value) => setField('ehlo_domain', value)}
                />
            </div>

            <UnavailableRow
                id="sys-eml-keep-alive"
                label="Keep Alive"
                reason={managed.keep_alive?.reason || 'Not available.'}
            />

            {!smtpFieldsApply && !envManaged ? (
                <small className="sys-helper">
                    These SMTP fields belong to the Mailcow SMTP provider. The selected provider does not use them.
                </small>
            ) : null}

            <div className="sys-sec-card-buttons">
                <button type="button" className="sys-button sys-button-primary" onClick={onSave} disabled={saving}>
                    {saving ? <Spinner size={13} /> : null}
                    Save SMTP Settings
                </button>
            </div>

            {smtp.lastTest ? (
                <p className={`sys-eml-last-test ${smtp.lastTest.ok ? 'is-ok' : 'is-failed'}`}>
                    Last test {smtp.lastTest.ok ? 'passed' : 'failed'} {relativeTime(smtp.lastTest.testedAt)} — {smtp.lastTest.message}
                </p>
            ) : null}
        </SecurityCard>
    );
}

const firstMailerForMethod = (choices, methodKey) => {
    const match = choices.find((choice) => methodForTransport(choice.transport) === methodKey
        && (methodKey !== 'smtp' || choice.value === 'mailcow' || choice.value === 'smtp'));
    return match ? match.value : null;
};

const AUTH_STATUS_META = {
    valid: { tone: 'green', label: 'Valid' },
    missing: { tone: 'red', label: 'Missing' },
    error: { tone: 'amber', label: 'Error' },
    unknown: { tone: 'neutral', label: 'Not checked' },
};

export function EmailAuthenticationCard({ authentication, form, errors, checking, savingSelector, setField, onSaveSelector, onCheck, managed }) {
    const lastCheck = authentication.lastCheck || null;

    const record = (key, label) => {
        const data = lastCheck?.records?.[key] || null;
        const meta = AUTH_STATUS_META[data?.status || 'unknown'] || AUTH_STATUS_META.unknown;

        return (
            <div className="sys-eml-auth-record" key={key}>
                <div className="sys-eml-auth-record-head">
                    <strong>{label}</strong>
                    <Badge tone={meta.tone}>{meta.label}</Badge>
                </div>
                <p className="sys-eml-auth-record-value">
                    {data?.value ? data.value : (data?.detail || 'Run Check Authentication to look up this record.')}
                </p>
            </div>
        );
    };

    return (
        <SecurityCard icon={ShieldCheck} title="Email Authentication" labelId="sys-eml-auth-title">
            <p className="sys-eml-card-sub">Improve deliverability with proper authentication.</p>

            {authentication.domain ? (
                <p className="sys-helper">
                    Records are checked on <strong>{authentication.domain}</strong>
                    {lastCheck?.checkedAt ? ` — last checked ${relativeTime(lastCheck.checkedAt)}.` : ' — not checked yet.'}
                </p>
            ) : (
                <p className="sys-helper">Set a from email address first — the checks run against its domain.</p>
            )}

            {record('spf', 'SPF Record')}
            {record('dkim', 'DKIM Signature')}
            {record('dmarc', 'DMARC Policy')}

            <div className="sys-eml-selector-row">
                <TextRow
                    id="sys-eml-dkim-selector"
                    label="DKIM Selector"
                    name="dkim_selector"
                    errors={errors}
                    value={form.dkim_selector}
                    placeholder="dkim"
                    onChange={(value) => setField('dkim_selector', value)}
                />
                <button type="button" className="sys-button sys-sec-small-button" onClick={onSaveSelector} disabled={savingSelector}>
                    {savingSelector ? <Spinner size={13} /> : null}
                    Save
                </button>
            </div>

            <UnavailableRow
                id="sys-eml-tracking-domain"
                label="Custom Tracking Domain"
                reason={managed.tracking_domain?.reason || 'Not available.'}
            />

            <div className="sys-sec-card-buttons">
                <button type="button" className="sys-button sys-button-primary" onClick={onCheck} disabled={checking}>
                    {checking ? <Spinner size={13} /> : null}
                    Check Authentication
                </button>
            </div>
        </SecurityCard>
    );
}

const TEMPLATE_TYPE_LABELS = {
    system: 'System',
    transactional: 'Transactional',
    marketing: 'Marketing',
    custom: 'Custom',
};

const TEMPLATE_FILTERS = ['all', 'system', 'transactional', 'marketing', 'custom'];

const COLLAPSED_TEMPLATE_COUNT = 6;

export function EmailTemplatesCard({ templates, onPreview }) {
    const [filter, setFilter] = useState('all');
    const [search, setSearch] = useState('');
    const [expanded, setExpanded] = useState(false);

    const filtered = useMemo(() => templates.filter((template) => {
        if (filter !== 'all' && template.type !== filter) {
            return false;
        }
        const needle = search.trim().toLowerCase();
        return needle === '' || template.name.toLowerCase().includes(needle);
    }), [templates, filter, search]);

    const visible = expanded ? filtered : filtered.slice(0, COLLAPSED_TEMPLATE_COUNT);

    return (
        <SecurityCard icon={FileText} title="Email Templates" labelId="sys-eml-templates-title">
            <p className="sys-eml-card-sub">Templates ship with the application — open one to see its source.</p>

            <div className="sys-eml-template-toolbar">
                <div className="sys-eml-template-filters" role="tablist" aria-label="Template type">
                    {TEMPLATE_FILTERS.map((key) => (
                        <button
                            key={key}
                            type="button"
                            role="tab"
                            aria-selected={filter === key}
                            className={`sys-eml-filter ${filter === key ? 'is-active' : ''}`}
                            onClick={() => setFilter(key)}
                        >
                            {key === 'all' ? 'All' : TEMPLATE_TYPE_LABELS[key]}
                        </button>
                    ))}
                </div>
                <label className="sys-eml-template-search">
                    <Search size={13} aria-hidden="true" />
                    <input
                        type="search"
                        placeholder="Search templates..."
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        aria-label="Search templates"
                    />
                </label>
            </div>

            <div className="sys-eml-table-wrap">
                <table className="sys-eml-table">
                    <thead>
                        <tr>
                            <th scope="col">Template Name</th>
                            <th scope="col">Type</th>
                            <th scope="col">Status</th>
                            <th scope="col">Last Updated</th>
                            <th scope="col"><span className="sys-eml-visually-hidden">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {visible.length === 0 ? (
                            <tr>
                                <td colSpan={5} className="sys-eml-table-empty">No templates match this filter.</td>
                            </tr>
                        ) : visible.map((template) => (
                            <tr key={template.key}>
                                <td>{template.name}</td>
                                <td className="sys-eml-table-muted">{TEMPLATE_TYPE_LABELS[template.type] || template.type}</td>
                                <td>
                                    <Badge tone={template.status === 'active' ? 'green' : 'red'}>
                                        {template.status === 'active' ? 'Active' : 'Missing'}
                                    </Badge>
                                </td>
                                <td className="sys-eml-table-muted">
                                    {template.updatedAt ? new Date(template.updatedAt).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }) : '—'}
                                </td>
                                <td className="sys-eml-table-actions">
                                    <button type="button" className="sys-sec-link" onClick={() => onPreview(template.key)}>
                                        View
                                    </button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {filtered.length > COLLAPSED_TEMPLATE_COUNT ? (
                <button type="button" className="sys-button sys-eml-templates-toggle" onClick={() => setExpanded((current) => !current)}>
                    {expanded ? 'Show fewer templates' : `View All Templates (${filtered.length})`}
                </button>
            ) : null}
        </SecurityCard>
    );
}

export function EmailNotificationsCard({ form, notifications, saving, setToggle, onSave, managed }) {
    return (
        <SecurityCard icon={Bell} title="Email Notifications" labelId="sys-eml-notifications-title">
            <p className="sys-eml-card-sub">Configure system-wide email notification preferences.</p>

            <div className="sys-toggle-rows sys-eml-toggle-rows">
                {notifications.map((category) => (
                    <div className="sys-toggle-row" key={category.key}>
                        <span className="sys-eml-toggle-icon" aria-hidden="true"><Send size={13} /></span>
                        <div className="sys-toggle-copy">
                            <span className="sys-toggle-label" id={`sys-eml-notif-${category.key}-label`}>{category.label}</span>
                            <span className="sys-toggle-description">{category.description}</span>
                        </div>
                        <span className="sys-toggle-control">
                            <Switch
                                checked={Boolean(form.notifications[category.key])}
                                labelledBy={`sys-eml-notif-${category.key}-label`}
                                onChange={(next) => setToggle(category.key, next)}
                            />
                        </span>
                    </div>
                ))}
            </div>

            <small className="sys-helper">
                Switching a category off skips those emails when the platform tries to send them.
                Sign-in and password emails cannot be switched off. {managed.security_alerts?.reason}
            </small>

            <div className="sys-sec-card-buttons">
                <button type="button" className="sys-button sys-button-primary sys-mnt-button-full" onClick={onSave} disabled={saving}>
                    {saving ? <Spinner size={13} /> : null}
                    Save Notification Settings
                </button>
            </div>
        </SecurityCard>
    );
}
