import React, { useMemo, useState } from 'react';
import {
    Bell,
    ChevronDown,
    ChevronRight,
    FileText,
    MessageSquare,
    Search,
    Send,
    Settings2,
    ShieldCheck,
} from 'lucide-react';
import { Badge, Spinner, Switch } from '../ui.jsx';
import {
    InfoHint,
    LockedRow,
    SecurityCard,
    TextRow,
    ToggleRow,
    UnavailableRow,
    relativeTime,
} from '../security/securityPrimitives.jsx';
import { SelectRow } from '../localization/LocalizationCards.jsx';

const SERVICE_STATUS_META = {
    active: { tone: 'green', label: 'Active' },
    incomplete: { tone: 'amber', label: 'Incomplete' },
    disabled: { tone: 'red', label: 'Disabled' },
};

export const formatPence = (pence, currency = 'GBP') => {
    const symbol = currency === 'GBP' ? '£' : `${currency} `;
    return `${symbol}${(Number(pence || 0) / 100).toLocaleString(undefined, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}`;
};

export function SmsOverviewCard({ overview, windows, windowDays, loadingWindow, onWindowChange, smsPackagesUrl }) {
    const status = SERVICE_STATUS_META[overview.serviceStatus] || SERVICE_STATUS_META.active;
    const windowLabel = `Last ${overview.windowDays} days`;

    const metric = (value, suffix = '') => (value === null || value === undefined
        ? '—'
        : `${Number(value).toLocaleString()}${suffix}`);

    return (
        <section className="sys-panel" aria-labelledby="sys-sms-overview-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-sms-overview-title">SMS Overview</h2>
                    <p>{status.label === 'Active' ? overview.serviceDetail : `${status.label} — ${overview.serviceDetail}`}</p>
                </div>
                <div className="sys-sms-overview-tools">
                    <label className="sys-sms-window">
                        <span className="sys-eml-visually-hidden">Time window</span>
                        <select
                            value={windowDays}
                            disabled={loadingWindow}
                            onChange={(event) => onWindowChange(Number(event.target.value))}
                        >
                            {(windows || [7, 30, 90]).map((days) => (
                                <option key={days} value={days}>Last {days} days</option>
                            ))}
                        </select>
                    </label>
                    <a className="sys-view-all" href={smsPackagesUrl}>View SMS Packages</a>
                </div>
            </header>

            <div className="sys-eml-metrics">
                <div className="sys-eml-metric">
                    <span className="sys-eml-metric-label">Messages Sent</span>
                    <span className="sys-eml-metric-value">{metric(overview.messagesSent)}</span>
                    <span className="sys-eml-metric-sub">{windowLabel}</span>
                </div>
                <div className="sys-eml-metric">
                    <span className="sys-eml-metric-label">Delivery Rate</span>
                    <span className="sys-eml-metric-value">{metric(overview.deliveryRate, '%')}</span>
                    <span className="sys-eml-metric-sub">
                        {overview.deliveryRate === null ? 'No delivery receipts yet' : 'Of messages with a receipt'}
                    </span>
                </div>
                <div className="sys-eml-metric">
                    <span className="sys-eml-metric-label">Failed Messages</span>
                    <span className={`sys-eml-metric-value ${Number(overview.failedMessages) > 0 ? 'is-red' : ''}`}>
                        {metric(overview.failedMessages)}
                    </span>
                    <span className="sys-eml-metric-sub">{windowLabel}</span>
                </div>
                <div className="sys-eml-metric">
                    <span className="sys-eml-metric-label">Response Rate</span>
                    <span className="sys-eml-metric-value">{metric(overview.responseRate, '%')}</span>
                    <span className="sys-eml-metric-sub">
                        {overview.responseRate === null ? 'No sends yet' : 'Replies vs messages sent'}
                    </span>
                </div>
                <div className="sys-eml-metric">
                    <span className="sys-eml-metric-label">Credit Balance</span>
                    <span className="sys-eml-metric-value">{formatPence(overview.creditBalancePence)}</span>
                    <span className="sys-eml-metric-sub">Across all gym add-ons</span>
                </div>
            </div>
        </section>
    );
}

export function GatewayConfigurationCard({ form, gateway, errors, saving, testing, setField, onSave, onTest, managed }) {
    const [showToken, setShowToken] = useState(false);
    const [showAdvanced, setShowAdvanced] = useState(false);
    const lastTest = gateway.lastTest || null;

    return (
        <SecurityCard icon={Settings2} title="SMS Gateway Configuration" labelId="sys-sms-gateway-title">
            <p className="sys-eml-card-sub">Configure your SMS service provider.</p>

            <SelectRow
                id="sys-sms-provider"
                label="Provider"
                value={form.provider}
                options={(gateway.providers || []).map((choice) => ({ value: choice.value, label: choice.label }))}
                helper={managed.provider?.reason}
                onChange={(value) => setField('provider', value)}
            />
            <TextRow
                id="sys-sms-account-sid"
                label="Account SID"
                name="account_sid"
                errors={errors}
                value={form.account_sid}
                placeholder="AC..."
                onChange={(value) => setField('account_sid', value)}
            />

            <div className="sys-sec-field sys-sms-secret-field">
                <label className="sys-sec-row-label" htmlFor="sys-sms-auth-token">Auth Token</label>
                <div className="sys-sms-secret-row">
                    <input
                        id="sys-sms-auth-token"
                        type={showToken ? 'text' : 'password'}
                        className="sys-sec-input"
                        value={form.auth_token}
                        placeholder={gateway.auth_token_set ? '********' : 'Not set'}
                        autoComplete="off"
                        onChange={(event) => setField('auth_token', event.target.value)}
                    />
                    <button
                        type="button"
                        className="sys-button sys-sec-small-button"
                        onClick={() => setShowToken((current) => !current)}
                        aria-pressed={showToken}
                    >
                        {showToken ? 'Hide' : 'Show'}
                    </button>
                </div>
                <small className="sys-helper">
                    Stored encrypted, never shown again. Leave blank to keep the saved token.
                </small>
            </div>

            <div className="sys-sec-row">
                <span className="sys-sec-row-label" id="sys-sms-status-label">
                    Status
                    <InfoHint text="Based on the last connection test. Run Test Connection to refresh it." />
                </span>
                {lastTest ? (
                    <Badge tone={lastTest.ok ? 'green' : 'red'}>{lastTest.ok ? 'Connected' : 'Failed'}</Badge>
                ) : (
                    <Badge tone="neutral">Not tested</Badge>
                )}
            </div>

            <button
                type="button"
                className="sys-sms-advanced-toggle"
                aria-expanded={showAdvanced}
                onClick={() => setShowAdvanced((current) => !current)}
            >
                {showAdvanced ? <ChevronDown size={14} aria-hidden="true" /> : <ChevronRight size={14} aria-hidden="true" />}
                Advanced Settings
            </button>

            {showAdvanced ? (
                <div className="sys-sms-advanced">
                    <TextRow
                        id="sys-sms-webhook-base"
                        label="Webhook Base URL"
                        name="webhook_base_url"
                        errors={errors}
                        value={form.webhook_base_url}
                        placeholder="https://admin.example.com"
                        hint="Used for gyms on the admin node only. Gyms on other nodes give Twilio their own node's address."
                        onChange={(value) => setField('webhook_base_url', value)}
                    />
                    {gateway.webhook_inbound_url ? (
                        <div className="sys-sms-webhook-urls">
                            <span className="sys-sec-row-label">For gyms on the admin node, Twilio posts to</span>
                            <code>{gateway.webhook_inbound_url}</code>
                            <code>{gateway.webhook_status_url}</code>
                        </div>
                    ) : (
                        <small className="sys-helper">
                            When this is empty, gyms on the admin node use the admin node's own address. Gyms on other nodes always use their own node's address.
                        </small>
                    )}
                </div>
            ) : null}

            <div className="sys-sec-card-buttons">
                <button type="button" className="sys-button sys-button-primary" onClick={onSave} disabled={saving}>
                    {saving ? <Spinner size={13} /> : null}
                    Save Gateway Settings
                </button>
                <button type="button" className="sys-button" onClick={onTest} disabled={testing}>
                    {testing ? <Spinner size={13} /> : null}
                    Test Connection
                </button>
            </div>

            {lastTest ? (
                <p className={`sys-eml-last-test ${lastTest.ok ? 'is-ok' : 'is-failed'}`}>
                    Last test {lastTest.ok ? 'passed' : 'failed'} {relativeTime(lastTest.testedAt)} &mdash; {lastTest.message}
                </p>
            ) : null}
        </SecurityCard>
    );
}

export function MessagingSettingsCard({ form, gateway, errors, saving, setField, onSave, managed }) {
    const webhookSet = String(gateway.webhook_base_url || '').trim() !== '';

    return (
        <SecurityCard icon={MessageSquare} title="Messaging Settings" labelId="sys-sms-messaging-title">
            <p className="sys-eml-card-sub">Configure global SMS behavior.</p>

            <TextRow
                id="sys-sms-sender"
                label="Default Sender ID"
                name="platform_sender"
                errors={errors}
                value={form.platform_sender}
                placeholder="GYMSOFT or +447..."
                hint="Used for platform broadcasts. Gyms send from their own provisioned numbers."
                onChange={(value) => setField('platform_sender', value)}
            />
            <TextRow
                id="sys-sms-messaging-service"
                label="Messaging Service SID"
                name="platform_messaging_service_sid"
                errors={errors}
                value={form.platform_messaging_service_sid}
                placeholder="MG..."
                hint="Takes priority over the sender ID when set. Twilio then picks the sender per destination country."
                onChange={(value) => setField('platform_messaging_service_sid', value)}
            />

            <ToggleRow
                id="sys-sms-unicode"
                label="Enable Unicode Support"
                checked={form.unicode_enabled}
                hint="When off, member messages must use the basic SMS character set (160 characters per segment). Unicode messages fit only 70."
                onChange={(next) => setField('unicode_enabled', next)}
            />
            <LockedRow
                id="sys-sms-concatenation"
                label="Message Concatenation"
                state
                stateLabel="Automatic"
                reason={managed.concatenation?.reason}
            />
            <LockedRow
                id="sys-sms-delivery-reports"
                label="Delivery Reports"
                state={webhookSet}
                stateLabel={webhookSet ? 'On' : 'Needs webhook URL'}
                reason={managed.delivery_reports?.reason}
            />
            <UnavailableRow
                id="sys-sms-link-tracking"
                label="Link Tracking"
                reason={managed.link_tracking?.reason}
            />
            <UnavailableRow
                id="sys-sms-default-country"
                label="Default Country Code"
                reason={managed.default_country?.reason}
            />

            <div className="sys-sec-card-buttons">
                <button type="button" className="sys-button sys-button-primary" onClick={onSave} disabled={saving}>
                    {saving ? <Spinner size={13} /> : null}
                    Save Messaging Settings
                </button>
            </div>
        </SecurityCard>
    );
}

export function ComplianceCard({ form, compliance, errors, saving, setField, onSave, managed }) {
    return (
        <SecurityCard icon={ShieldCheck} title="Compliance & Protection" labelId="sys-sms-compliance-title">
            <p className="sys-eml-card-sub">Opt-out keywords, opt-in keyword and quiet hours.</p>

            <TextRow
                id="sys-sms-opt-out"
                label="Opt-out Keywords"
                name="opt_out_keywords"
                errors={errors}
                value={form.opt_out_keywords}
                placeholder="STOP"
                onChange={(value) => setField('opt_out_keywords', value)}
            />
            <small className="sys-helper sys-sms-field-note">
                Members can reply with any of these words to stop receiving SMS. Separate keywords with commas.
                {Number(compliance.optedOutUsers) > 0
                    ? ` ${Number(compliance.optedOutUsers).toLocaleString()} ${compliance.optedOutUsers === 1 ? 'user has' : 'users have'} opted out.`
                    : ''}
            </small>

            <TextRow
                id="sys-sms-opt-in"
                label="Opt-in Keyword"
                name="opt_in_keyword"
                errors={errors}
                value={form.opt_in_keyword}
                placeholder="START"
                onChange={(value) => setField('opt_in_keyword', value)}
            />
            <small className="sys-helper sys-sms-field-note">
                Replying with this word re-subscribes a member who opted out.
            </small>

            <ToggleRow
                id="sys-sms-quiet-hours"
                label="Quiet Hours"
                checked={form.quiet_hours_enabled}
                hint="Blocks Reach broadcast SMS during these hours. Verification codes and member conversations still send."
                onChange={(next) => setField('quiet_hours_enabled', next)}
            />
            {form.quiet_hours_enabled ? (
                <div className="sys-sms-quiet-times">
                    <TextRow
                        id="sys-sms-quiet-from"
                        label="From"
                        type="time"
                        name="quiet_hours_from"
                        errors={errors}
                        value={form.quiet_hours_from}
                        onChange={(value) => setField('quiet_hours_from', value)}
                    />
                    <TextRow
                        id="sys-sms-quiet-to"
                        label="To"
                        type="time"
                        name="quiet_hours_to"
                        errors={errors}
                        value={form.quiet_hours_to}
                        onChange={(value) => setField('quiet_hours_to', value)}
                    />
                </div>
            ) : null}

            <UnavailableRow
                id="sys-sms-rate-limit"
                label="Rate Limit"
                reason={managed.rate_limit?.reason}
            />

            <div className="sys-sec-card-buttons">
                <button type="button" className="sys-button sys-button-primary" onClick={onSave} disabled={saving}>
                    {saving ? <Spinner size={13} /> : null}
                    Save Compliance Settings
                </button>
            </div>
        </SecurityCard>
    );
}

const COLLAPSED_TEMPLATE_COUNT = 6;

export function SmsTemplatesCard({ templates, automationsUrl, onPreview, managed }) {
    const [search, setSearch] = useState('');
    const [expanded, setExpanded] = useState(false);

    const filtered = useMemo(() => templates.filter((template) => {
        const needle = search.trim().toLowerCase();
        return needle === '' || template.name.toLowerCase().includes(needle);
    }), [templates, search]);

    const visible = expanded ? filtered : filtered.slice(0, COLLAPSED_TEMPLATE_COUNT);

    return (
        <SecurityCard icon={FileText} title="SMS Templates" labelId="sys-sms-templates-title">
            <p className="sys-eml-card-sub">{managed.template_editing?.reason}</p>

            <div className="sys-eml-template-toolbar">
                <span className="sys-sms-template-count">
                    {templates.length === 0
                        ? 'No templates'
                        : `${templates.length} ${templates.length === 1 ? 'template' : 'templates'}`}
                </span>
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
                            <th scope="col">Length</th>
                            <th scope="col">Last Updated</th>
                            <th scope="col"><span className="sys-eml-visually-hidden">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {visible.length === 0 ? (
                            <tr>
                                <td colSpan={6} className="sys-eml-table-empty">
                                    {templates.length === 0
                                        ? 'No SMS templates yet. Create them in Reach Automations.'
                                        : 'No templates match this search.'}
                                </td>
                            </tr>
                        ) : visible.map((template) => (
                            <tr key={template.uuid}>
                                <td>{template.name}</td>
                                <td className="sys-eml-table-muted">Marketing</td>
                                <td>
                                    <Badge tone="green">Active</Badge>
                                </td>
                                <td className="sys-eml-table-muted">
                                    {Number(template.characters).toLocaleString()} chars &middot; {template.segments} seg
                                </td>
                                <td className="sys-eml-table-muted">
                                    {template.updatedAt ? new Date(template.updatedAt).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }) : '—'}
                                </td>
                                <td className="sys-eml-table-actions">
                                    <button type="button" className="sys-sec-link" onClick={() => onPreview(template.uuid)}>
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

            <a className="sys-sec-link sys-sms-templates-manage" href={automationsUrl}>
                Manage in Reach Automations &rarr;
            </a>
        </SecurityCard>
    );
}

export function SmsNotificationsCard({ form, notifications, saving, setToggle, onSave, managed }) {
    return (
        <SecurityCard icon={Bell} title="SMS Notifications" labelId="sys-sms-notifications-title">
            <p className="sys-eml-card-sub">Switch system SMS categories on or off.</p>

            <div className="sys-toggle-rows sys-eml-toggle-rows">
                {notifications.map((category) => (
                    <div className="sys-toggle-row" key={category.key}>
                        <span className="sys-eml-toggle-icon" aria-hidden="true"><Send size={13} /></span>
                        <div className="sys-toggle-copy">
                            <span className="sys-toggle-label" id={`sys-sms-notif-${category.key}-label`}>{category.label}</span>
                            <span className="sys-toggle-description">{category.description}</span>
                        </div>
                        <span className="sys-toggle-control">
                            <Switch
                                checked={Boolean(form.notifications[category.key])}
                                labelledBy={`sys-sms-notif-${category.key}-label`}
                                onChange={(next) => setToggle(category.key, next)}
                            />
                        </span>
                    </div>
                ))}
            </div>

            <LockedRow
                id="sys-sms-phone-verification"
                label="Phone Verification Codes"
                state
                stateLabel="Always on"
                reason={managed.phone_verification?.reason}
            />

            <small className="sys-helper">
                Switching a category off blocks those messages when the platform tries to send them.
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
