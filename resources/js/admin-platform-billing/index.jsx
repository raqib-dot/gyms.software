import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Download } from 'lucide-react';
import '../../css/admin-platform-billing.css';
import MetricCards from './components/MetricCards.jsx';
import HealthOverview from './components/HealthOverview.jsx';
import WorkspaceTabs from './components/WorkspaceTabs.jsx';
import { HealthScoreCard, ToolsCard } from './components/ToolsRail.jsx';

const readPayload = () => {
    try {
        const node = document.getElementById('admin-platform-billing-props');
        return node ? JSON.parse(node.textContent || '{}') : {};
    } catch {
        return {};
    }
};

const RANGE_OPTIONS = [
    { days: 7, label: 'Last 7 days' },
    { days: 14, label: 'Last 14 days' },
    { days: 30, label: 'Last 30 days' },
];

function PlatformBillingPage({ payload }) {
    const [rangeDays, setRangeDays] = useState(30);

    const routes = payload.routes || {};
    const subscriptions = payload.subscriptions || [];
    const failedPayments = payload.failedPayments || [];

    return (
        <div className="admin-platform-billing-react">
            <header className="pbx-page-head">
                <div>
                    <h1 className="pbx-page-title">Platform Billing</h1>
                    <p className="pbx-page-sub">
                        Stripe payments, subscriptions, revenue and billing health across the platform.
                    </p>
                </div>
                <div className="pbx-head-actions">
                    <select
                        className="pbx-select pbx-range-select"
                        value={rangeDays}
                        onChange={(event) => setRangeDays(Number(event.target.value))}
                        aria-label="Chart date range"
                    >
                        {RANGE_OPTIONS.map((option) => (
                            <option key={option.days} value={option.days}>{option.label}</option>
                        ))}
                    </select>
                    <a className="pbx-btn-secondary" href={routes.export}>
                        <Download size={14} aria-hidden="true" />
                        Export
                    </a>
                </div>
            </header>

            {!payload.stripeReady ? (
                <div className="pbx-banner is-warn" role="alert">
                    Stripe billing is not configured or enabled. Subscription and invoice data cannot be
                    loaded until Stripe keys are set in <a href={routes.billingSettings}>Billing Settings</a>.
                </div>
            ) : null}

            {(payload.fetchErrors || []).length > 0 ? (
                <div className="pbx-banner is-warn" role="alert">
                    <p className="pbx-banner-title">Some Stripe records could not be loaded:</p>
                    <ul>
                        {payload.fetchErrors.map((error) => <li key={error}>{error}</li>)}
                    </ul>
                </div>
            ) : null}

            <MetricCards metrics={payload.metrics} currency={payload.currency} />

            <div className="pbx-layout">
                <div className="pbx-main">
                    <HealthOverview
                        statusBreakdown={payload.statusBreakdown}
                        revenueSeries={payload.revenueSeries}
                        topPlans={payload.topPlans}
                        rangeDays={rangeDays}
                        currency={payload.currency}
                        mrrByCurrency={payload.metrics?.mrr?.byCurrency}
                    />
                    <WorkspaceTabs
                        subscriptions={subscriptions}
                        failedPayments={failedPayments}
                        invoices={payload.invoices || []}
                        planNames={payload.planNames || []}
                    />
                </div>
                <aside className="pbx-rail">
                    <ToolsCard routes={routes} hasRecentFailures={failedPayments.length > 0} />
                    <HealthScoreCard health={payload.health} />
                </aside>
            </div>
        </div>
    );
}

export const mountAdminPlatformBilling = (mountNode = document.getElementById('admin-platform-billing-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }
    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<PlatformBillingPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminPlatformBilling());
} else {
    mountAdminPlatformBilling();
}
