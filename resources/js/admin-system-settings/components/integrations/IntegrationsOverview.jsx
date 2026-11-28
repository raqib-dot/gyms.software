import React from 'react';
import { CheckCircle2, Clock3, Plug, Webhook, XCircle } from 'lucide-react';

function Trend({ metric, downIsGood = false }) {
    const pct = metric?.trendPct;
    if (pct === null || pct === undefined) {
        return <span className="sys-int-metric-sub">no data for the previous period</span>;
    }

    const up = pct >= 0;
    const good = downIsGood ? !up : up;
    return (
        <span className={`sys-int-metric-trend ${good ? 'is-good' : 'is-bad'}`}>
            {up ? '↑' : '↓'} {Math.abs(pct)}% vs previous {metric?.windowDays || 30} days
        </span>
    );
}

const formatCount = (value) => Number(value || 0).toLocaleString();

export default function IntegrationsOverview({ overview }) {
    const windowDays = overview.windowDays || 30;

    const cards = [
        {
            key: 'total',
            icon: Plug,
            accent: 'blue',
            label: 'Total Integrations',
            value: formatCount(overview.totalIntegrations),
            sub: `${formatCount(overview.activeIntegrations)} active · ${formatCount(overview.inactiveIntegrations)} inactive`,
            tooltip: 'Integrations in the platform catalogue and how many are currently active.',
        },
        {
            key: 'successful',
            icon: CheckCircle2,
            accent: 'green',
            label: `Successful Calls (${windowDays}d)`,
            value: formatCount(overview.successfulCalls?.value),
            sub: <Trend metric={{ ...overview.successfulCalls, windowDays }} />,
            tooltip: 'Emails delivered, SMS messages sent and webhook events processed in the window.',
        },
        {
            key: 'failed',
            icon: XCircle,
            accent: 'red',
            label: `Failed Calls (${windowDays}d)`,
            value: formatCount(overview.failedCalls?.value),
            sub: <Trend metric={{ ...overview.failedCalls, windowDays }} downIsGood />,
            tooltip: 'Failed or bounced emails, failed webhook events and failed subscription payments in the window.',
        },
        {
            key: 'response',
            icon: Clock3,
            accent: 'purple',
            label: 'Avg. Response Time',
            value: overview.avgResponseMs === null || overview.avgResponseMs === undefined
                ? '—'
                : `${formatCount(overview.avgResponseMs)} ms`,
            sub: overview.avgResponseSamples
                ? `across ${overview.avgResponseSamples} connection ${overview.avgResponseSamples === 1 ? 'test' : 'tests'}`
                : 'run a connection test to measure',
            tooltip: 'Average duration of the most recent connection test of each integration.',
        },
        {
            key: 'webhooks',
            icon: Webhook,
            accent: 'amber',
            label: `Webhooks (${windowDays}d)`,
            value: formatCount(overview.webhookEvents?.value),
            sub: <Trend metric={{ ...overview.webhookEvents, windowDays }} />,
            tooltip: 'Webhook events received from payment providers in the window.',
        },
    ];

    return (
        <div className="sys-int-metrics" role="list" aria-label="Integration metrics">
            {cards.map(({ key, icon: Icon, accent, label, value, sub, tooltip }) => (
                <div key={key} className="sys-int-metric" role="listitem" title={tooltip}>
                    <span className={`sys-int-metric-icon is-${accent}`} aria-hidden="true">
                        <Icon size={16} />
                    </span>
                    <div className="sys-int-metric-body">
                        <span className="sys-int-metric-label">{label}</span>
                        <span className="sys-int-metric-value">{value}</span>
                        <span className="sys-int-metric-sub">{sub}</span>
                    </div>
                </div>
            ))}
        </div>
    );
}
