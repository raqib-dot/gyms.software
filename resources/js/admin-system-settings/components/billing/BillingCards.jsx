import React, { useMemo, useState } from 'react';
import {
    Bell,
    ChevronDown,
    ChevronRight,
    CreditCard,
    ExternalLink,
    FileText,
    Package,
    Percent,
    Search,
} from 'lucide-react';
import { Badge, Spinner } from '../ui.jsx';
import {
    InfoHint,
    LockedRow,
    SecurityCard,
    TextRow,
    UnavailableRow,
    relativeTime,
} from '../security/securityPrimitives.jsx';
import { SelectRow } from '../localization/LocalizationCards.jsx';

const SERVICE_STATUS_META = {
    active: { tone: 'green', label: 'Active' },
    incomplete: { tone: 'amber', label: 'Incomplete' },
    disabled: { tone: 'red', label: 'Disabled' },
};

const CURRENCY_SYMBOLS = { GBP: '£', USD: '$', EUR: '€' };

export const formatMinor = (minor, currency = 'GBP', { decimals = 2 } = {}) => {
    const symbol = CURRENCY_SYMBOLS[currency] || `${currency} `;
    return `${symbol}${(Number(minor || 0) / 100).toLocaleString(undefined, {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
    })}`;
};

const primaryRevenue = (monthlyRevenue) => (Array.isArray(monthlyRevenue) && monthlyRevenue.length > 0
    ? monthlyRevenue[0]
    : null);

export function BillingOverviewCard({ overview, windows, windowDays, loadingWindow, onWindowChange, billingPagesUrl, stripePartnerUrl }) {
    const status = SERVICE_STATUS_META[overview.serviceStatus] || SERVICE_STATUS_META.active;
    const windowLabel = `Last ${overview.windowDays} days`;
    const revenue = primaryRevenue(overview.monthlyRevenue);
    const extraCurrencies = Array.isArray(overview.monthlyRevenue) ? overview.monthlyRevenue.length - 1 : 0;

    const metric = (value) => (value === null || value === undefined ? '—' : Number(value).toLocaleString());

    return (
        <section className="sys-panel" aria-labelledby="sys-bil-overview-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-bil-overview-title">Billing Overview</h2>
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
                    {stripePartnerUrl ? <a className="sys-view-all" href={stripePartnerUrl}>Stripe Partner Overview</a> : null}
                    <a className="sys-view-all" href={billingPagesUrl}>View Billing Pages</a>
                </div>
            </header>

            <div className="sys-eml-metrics">
                <div className="sys-eml-metric">
                    <span className="sys-eml-metric-label">Monthly Revenue</span>
                    <span className="sys-eml-metric-value">
                        {revenue ? formatMinor(revenue.monthlyMinor, revenue.currency, { decimals: 0 }) : '—'}
                    </span>
                    <span className="sys-eml-metric-sub">
                        {revenue
                            ? `Estimated from active subscriptions${extraCurrencies > 0 ? ` (+${extraCurrencies} more ${extraCurrencies === 1 ? 'currency' : 'currencies'})` : ''}`
                            : 'No active subscriptions yet'}
                    </span>
                </div>
                <div className="sys-eml-metric">
                    <span className="sys-eml-metric-label">Active Subscriptions</span>
                    <span className="sys-eml-metric-value">{metric(overview.activeSubscriptions)}</span>
                    <span className="sys-eml-metric-sub">Gyms with a paid package</span>
                </div>
                <div className="sys-eml-metric">
                    <span className="sys-eml-metric-label">Gyms on Trial</span>
                    <span className="sys-eml-metric-value">{metric(overview.trialGyms)}</span>
                    <span className="sys-eml-metric-sub">Not yet paying</span>
                </div>
                <div className="sys-eml-metric">
                    <span className="sys-eml-metric-label">Failed Payments</span>
                    <span className={`sys-eml-metric-value ${Number(overview.failedPayments) > 0 ? 'is-red' : ''}`}>
                        {metric(overview.failedPayments)}
                    </span>
                    <span className="sys-eml-metric-sub">{windowLabel}</span>
                </div>
                <div className="sys-eml-metric">
                    <span className="sys-eml-metric-label">Past Due</span>
                    <span className={`sys-eml-metric-value ${Number(overview.pastDueGyms) > 0 ? 'is-amber' : ''}`}>
                        {metric(overview.pastDueGyms)}
                    </span>
                    <span className="sys-eml-metric-sub">Gyms behind on payment</span>
                </div>
            </div>
        </section>
    );
}

export function BillingProviderCard({ form, provider, errors, saving, testing, setField, onSave, onTest, managed }) {
    const [showSecret, setShowSecret] = useState(false);
    const [showWebhookSecret, setShowWebhookSecret] = useState(false);
    const [showAdvanced, setShowAdvanced] = useState(false);
    const lastTest = provider.lastTest || null;

    return (
        <SecurityCard icon={CreditCard} title="Billing Provider" labelId="sys-bil-provider-title">
            <p className="sys-eml-card-sub">Stripe account for platform subscriptions.</p>

            <SelectRow
                id="sys-bil-provider"
                label="Provider"
                value={form.provider}
                options={(provider.providers || []).map((choice) => ({ value: choice.value, label: choice.label }))}
                helper={managed.provider?.reason}
                onChange={(value) => setField('provider', value)}
            />

            <TextRow
                id="sys-bil-publishable-key"
                label="Publishable Key"
                name="publishable_key"
                errors={errors}
                value={form.publishable_key}
                placeholder="pk_..."
                onChange={(value) => setField('publishable_key', value)}
            />

            <div className="sys-sec-field sys-sms-secret-field">
                <label className="sys-sec-row-label" htmlFor="sys-bil-secret-key">Secret Key</label>
                <div className="sys-sms-secret-row">
                    <input
                        id="sys-bil-secret-key"
                        type={showSecret ? 'text' : 'password'}
                        className="sys-sec-input"
                        value={form.secret_key}
                        placeholder={provider.secret_key_set ? '********' : 'Not set'}
                        autoComplete="off"
                        onChange={(event) => setField('secret_key', event.target.value)}
                    />
                    <button
                        type="button"
                        className="sys-button sys-sec-small-button"
                        onClick={() => setShowSecret((current) => !current)}
                        aria-pressed={showSecret}
                    >
                        {showSecret ? 'Hide' : 'Show'}
                    </button>
                </div>
                <small className="sys-helper">
                    Stored encrypted, never shown again. Leave blank to keep the saved key.
                </small>
            </div>

            <div className="sys-sec-field sys-sms-secret-field">
                <label className="sys-sec-row-label" htmlFor="sys-bil-webhook-secret">Webhook Signing Secret</label>
                <div className="sys-sms-secret-row">
                    <input
                        id="sys-bil-webhook-secret"
                        type={showWebhookSecret ? 'text' : 'password'}
                        className="sys-sec-input"
                        value={form.webhook_secret}
                        placeholder={provider.webhook_secret_set ? '********' : 'Not set'}
                        autoComplete="off"
                        onChange={(event) => setField('webhook_secret', event.target.value)}
                    />
                    <button
                        type="button"
                        className="sys-button sys-sec-small-button"
                        onClick={() => setShowWebhookSecret((current) => !current)}
                        aria-pressed={showWebhookSecret}
                    >
                        {showWebhookSecret ? 'Hide' : 'Show'}
                    </button>
                </div>
                <small className="sys-helper">
                    From the webhook endpoint in the Stripe Dashboard. Used to verify events Stripe sends.
                </small>
            </div>

            <div className="sys-sec-row">
                <span className="sys-sec-row-label" id="sys-bil-status-label">
                    Status
                    <InfoHint text="Based on the last connection test. Run Test Connection to refresh it." />
                </span>
                <span className="sys-bil-status-badges">
                    {provider.key_mode ? (
                        <Badge tone={provider.key_mode === 'live' ? 'blue' : 'amber'}>
                            {provider.key_mode === 'live' ? 'Live keys' : 'Test keys'}
                        </Badge>
                    ) : null}
                    {lastTest ? (
                        <Badge tone={lastTest.ok ? 'green' : 'red'}>{lastTest.ok ? 'Connected' : 'Failed'}</Badge>
                    ) : (
                        <Badge tone="neutral">Not tested</Badge>
                    )}
                </span>
            </div>

            <button
                type="button"
                className="sys-sms-advanced-toggle"
                aria-expanded={showAdvanced}
                onClick={() => setShowAdvanced((current) => !current)}
            >
                {showAdvanced ? <ChevronDown size={14} aria-hidden="true" /> : <ChevronRight size={14} aria-hidden="true" />}
                Webhook Endpoint
            </button>

            {showAdvanced ? (
                <div className="sys-sms-advanced">
                    <div className="sys-sms-webhook-urls">
                        <span className="sys-sec-row-label">Stripe should post events to</span>
                        <code>{provider.webhook_endpoint}</code>
                    </div>
                    <small className="sys-helper">
                        Add this endpoint in the Stripe Dashboard and paste its signing secret above.
                        The platform listens for subscription and invoice events.
                    </small>
                </div>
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

            {lastTest ? (
                <p className={`sys-eml-last-test ${lastTest.ok ? 'is-ok' : 'is-failed'}`}>
                    Last test {lastTest.ok ? 'passed' : 'failed'} {relativeTime(lastTest.testedAt)} &mdash; {lastTest.message}
                </p>
            ) : null}
        </SecurityCard>
    );
}

export function InvoiceSettingsCard({ form, errors, saving, setField, onSave, managed }) {
    return (
        <SecurityCard icon={FileText} title="Invoice Settings" labelId="sys-bil-invoice-title">
            <p className="sys-eml-card-sub">Details shown on the PDF invoices gym owners download.</p>

            <TextRow
                id="sys-bil-company-name"
                label="Company Name"
                name="company_name"
                errors={errors}
                value={form.company_name}
                placeholder="gyms.software"
                onChange={(value) => setField('company_name', value)}
            />
            <TextRow
                id="sys-bil-billing-email"
                label="Billing Email"
                type="email"
                name="billing_email"
                errors={errors}
                value={form.billing_email}
                placeholder="billing@example.com"
                hint="Shown on invoices as the contact address for billing questions."
                onChange={(value) => setField('billing_email', value)}
            />
            <TextRow
                id="sys-bil-website"
                label="Website"
                name="website"
                errors={errors}
                value={form.website}
                placeholder="gyms.software"
                onChange={(value) => setField('website', value)}
            />

            <LockedRow
                id="sys-bil-stripe-receipts"
                label="Stripe Payment Receipts"
                state
                stateLabel="Stripe Dashboard"
                reason={managed.receipts?.reason}
            />

            <div className="sys-sec-card-buttons">
                <button type="button" className="sys-button sys-button-primary" onClick={onSave} disabled={saving}>
                    {saving ? <Spinner size={13} /> : null}
                    Save Invoice Settings
                </button>
            </div>
        </SecurityCard>
    );
}

export function TaxAndPayoutsCard({ managed }) {
    return (
        <SecurityCard icon={Percent} title="Tax & Payouts" labelId="sys-bil-tax-title">
            <p className="sys-eml-card-sub">
                Stripe handles these for the platform account. This card shows where each one is changed.
            </p>

            <LockedRow
                id="sys-bil-tax"
                label="Tax & VAT"
                state
                stateLabel="Stripe Dashboard"
                reason={managed.tax?.reason}
            />
            <LockedRow
                id="sys-bil-retries"
                label="Failed Payment Retries"
                state
                stateLabel="Automatic"
                reason={managed.retries?.reason}
            />
            <LockedRow
                id="sys-bil-refunds"
                label="Refunds"
                state
                stateLabel="Stripe Dashboard"
                reason={managed.refunds?.reason}
            />
            <LockedRow
                id="sys-bil-payouts"
                label="Payout Schedule"
                state
                stateLabel="Stripe Dashboard"
                reason={managed.payouts?.reason}
            />
            <UnavailableRow
                id="sys-bil-currency"
                label="Platform Currency"
                value="Per package"
                reason={managed.currency?.reason}
            />

            <a
                className="sys-sec-link sys-bil-dashboard-link"
                href="https://dashboard.stripe.com"
                target="_blank"
                rel="noreferrer"
            >
                Open Stripe Dashboard <ExternalLink size={12} aria-hidden="true" />
            </a>
        </SecurityCard>
    );
}

const PLAN_FILTERS = [
    { key: 'all', label: 'All' },
    { key: 'monthly', label: 'Monthly' },
    { key: 'yearly', label: 'Yearly' },
    { key: 'addons', label: 'Add-ons' },
];

const COLLAPSED_PLAN_COUNT = 6;

const planStatus = (plan) => {
    if (!plan.is_active) {
        return { tone: 'neutral', label: 'Archived' };
    }
    return plan.is_public ? { tone: 'green', label: 'Active' } : { tone: 'amber', label: 'Hidden' };
};

export function PlansCard({ plans, addons, packagesUrl, addonsUrl, managed }) {
    const [filter, setFilter] = useState('all');
    const [search, setSearch] = useState('');
    const [expanded, setExpanded] = useState(false);

    const showAddons = filter === 'addons';

    const filteredPlans = useMemo(() => plans.filter((plan) => {
        if (filter === 'monthly' && plan.billing_period !== 'monthly') {
            return false;
        }
        if (filter === 'yearly' && plan.billing_period !== 'yearly') {
            return false;
        }
        const needle = search.trim().toLowerCase();
        return needle === '' || plan.name.toLowerCase().includes(needle) || plan.code.toLowerCase().includes(needle);
    }), [plans, filter, search]);

    const filteredAddons = useMemo(() => addons.filter((addon) => {
        const needle = search.trim().toLowerCase();
        return needle === '' || addon.name.toLowerCase().includes(needle);
    }), [addons, search]);

    const visiblePlans = expanded ? filteredPlans : filteredPlans.slice(0, COLLAPSED_PLAN_COUNT);

    return (
        <SecurityCard icon={Package} title="Packages & Subscriptions" labelId="sys-bil-plans-title">
            <p className="sys-eml-card-sub">{managed.plan_editing?.reason}</p>

            <div className="sys-eml-template-toolbar">
                <div className="sys-eml-template-filters" role="group" aria-label="Filter packages">
                    {PLAN_FILTERS.map((entry) => (
                        <button
                            key={entry.key}
                            type="button"
                            className={`sys-eml-filter ${filter === entry.key ? 'is-active' : ''}`}
                            aria-pressed={filter === entry.key}
                            onClick={() => setFilter(entry.key)}
                        >
                            {entry.label}
                        </button>
                    ))}
                </div>
                <label className="sys-eml-template-search">
                    <Search size={13} aria-hidden="true" />
                    <input
                        type="search"
                        placeholder={showAddons ? 'Search add-ons...' : 'Search packages...'}
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        aria-label={showAddons ? 'Search add-ons' : 'Search packages'}
                    />
                </label>
            </div>

            <div className="sys-eml-table-wrap">
                {showAddons ? (
                    <table className="sys-eml-table">
                        <thead>
                            <tr>
                                <th scope="col">Add-on</th>
                                <th scope="col">Price</th>
                                <th scope="col">Stripe Price</th>
                            </tr>
                        </thead>
                        <tbody>
                            {filteredAddons.length === 0 ? (
                                <tr>
                                    <td colSpan={3} className="sys-eml-table-empty">No add-ons match this search.</td>
                                </tr>
                            ) : filteredAddons.map((addon) => (
                                <tr key={addon.key}>
                                    <td>{addon.name}</td>
                                    <td className="sys-eml-table-muted">
                                        {formatMinor(addon.unitAmountMinor, addon.currency)}/mo
                                    </td>
                                    <td>
                                        <Badge tone={addon.has_stripe_price ? 'green' : 'amber'}>
                                            {addon.has_stripe_price ? 'Linked' : 'Not linked'}
                                        </Badge>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                ) : (
                    <table className="sys-eml-table">
                        <thead>
                            <tr>
                                <th scope="col">Package</th>
                                <th scope="col">Billing</th>
                                <th scope="col">Price</th>
                                <th scope="col">Gyms</th>
                                <th scope="col">Status</th>
                                <th scope="col">Last Updated</th>
                                <th scope="col"><span className="sys-eml-visually-hidden">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {visiblePlans.length === 0 ? (
                                <tr>
                                    <td colSpan={7} className="sys-eml-table-empty">
                                        {plans.length === 0
                                            ? 'No packages yet. Create them on the Packages page.'
                                            : 'No packages match this filter.'}
                                    </td>
                                </tr>
                            ) : visiblePlans.map((plan) => {
                                const status = planStatus(plan);
                                return (
                                    <tr key={plan.id}>
                                        <td>
                                            {plan.name}
                                            {!plan.has_stripe_price && plan.is_active && plan.is_public ? (
                                                <InfoHint text="No Stripe price is attached, so checkout cannot start for this package." />
                                            ) : null}
                                        </td>
                                        <td className="sys-eml-table-muted">
                                            {plan.billing_period === 'yearly' ? 'Yearly' : 'Monthly'}
                                        </td>
                                        <td className="sys-eml-table-muted">
                                            {formatMinor(plan.priceMinor, plan.currency)}
                                        </td>
                                        <td className="sys-eml-table-muted">{Number(plan.gyms).toLocaleString()}</td>
                                        <td><Badge tone={status.tone}>{status.label}</Badge></td>
                                        <td className="sys-eml-table-muted">
                                            {plan.updatedAt
                                                ? new Date(plan.updatedAt).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' })
                                                : '—'}
                                        </td>
                                        <td className="sys-eml-table-actions">
                                            <a className="sys-sec-link" href={plan.editUrl}>Edit</a>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                )}
            </div>

            {!showAddons && filteredPlans.length > COLLAPSED_PLAN_COUNT ? (
                <button type="button" className="sys-button sys-eml-templates-toggle" onClick={() => setExpanded((current) => !current)}>
                    {expanded ? 'Show fewer packages' : `View All Packages (${filteredPlans.length})`}
                </button>
            ) : null}

            <div className="sys-bil-table-links">
                <a className="sys-sec-link" href={packagesUrl}>Manage Packages &rarr;</a>
                <a className="sys-sec-link" href={addonsUrl}>Manage Add-ons &rarr;</a>
            </div>
        </SecurityCard>
    );
}

export function BillingNotificationsCard({ managed }) {
    return (
        <SecurityCard icon={Bell} title="Billing Notifications" labelId="sys-bil-notifications-title">
            <p className="sys-eml-card-sub">What happens when billing events come in from Stripe.</p>

            <LockedRow
                id="sys-bil-notif-lifecycle"
                label="Subscription Updates"
                state
                stateLabel="Automatic"
                reason="Webhook events from Stripe update each gym's package and subscription status as they arrive."
            />
            <LockedRow
                id="sys-bil-notif-failures"
                label="Failed Payment Records"
                state
                stateLabel="Automatic"
                reason="Each failed payment Stripe reports is recorded and shown under Recent Billing Activity."
            />
            <LockedRow
                id="sys-bil-notif-receipts"
                label="Payment Receipt Emails"
                state
                stateLabel="Stripe Dashboard"
                reason={managed.receipts?.reason}
            />
            <UnavailableRow
                id="sys-bil-notif-alerts"
                label="Admin Email Alerts"
                reason="The platform does not email administrators about billing events. Failed payments appear in Recent Billing Activity on this page."
            />

            <small className="sys-helper">
                Failed payments are recorded as they happen and listed under Recent Billing Activity.
            </small>
        </SecurityCard>
    );
}
