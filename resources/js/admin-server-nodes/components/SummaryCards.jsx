import React from 'react';
import { Server, Database, Activity, AlertTriangle } from 'lucide-react';
import { formatNumber, formatPct } from '../formatters';

function SummaryCard({ icon: Icon, tone, label, children, note, footer }) {
    return (
        <section className={`srv-card srv-kpi is-${tone}`}>
            <header>
                <span className="srv-kpi-icon" aria-hidden="true"><Icon size={17} /></span>
                <h3>{label}</h3>
            </header>
            <div className="srv-kpi-value">{children}</div>
            <footer>
                <span>{note}</span>
                {footer ? <span className="srv-kpi-footer">{footer}</span> : null}
            </footer>
        </section>
    );
}

export default function SummaryCards({ summary, alerts }) {
    const capacity = summary.tenantCapacity;
    const usedPct = capacity ? Math.round((summary.tenantsTotal / capacity) * 100) : null;
    const topAlert = alerts.length > 0 ? alerts[0] : null;
    const notHealthy = summary.nodesTotal - summary.nodesHealthy;

    return (
        <div className="srv-kpi-grid">
            <SummaryCard
                icon={Server}
                tone="blue"
                label="Healthy nodes"
                note={notHealthy === 0
                    ? 'Every node is responding'
                    : `${notHealthy} ${notHealthy === 1 ? 'node needs' : 'nodes need'} a look`}
                footer={summary.nodesTotal > 0
                    ? formatPct((summary.nodesHealthy / summary.nodesTotal) * 100) + ' healthy'
                    : null}
            >
                <strong>{formatNumber(summary.nodesHealthy)}</strong>
                <small>of {formatNumber(summary.nodesTotal)}</small>
            </SummaryCard>

            <SummaryCard
                icon={Database}
                tone="violet"
                label="Tenant capacity"
                note={capacity != null
                    ? `${formatNumber(summary.placementsAvailable)} placements available`
                    : 'No tenant limit set on every node'}
                footer={usedPct != null ? `${usedPct}% used` : null}
            >
                <strong>{formatNumber(summary.tenantsTotal)}</strong>
                {capacity != null ? <small>of {formatNumber(capacity)}</small> : <small>tenants</small>}
                {usedPct != null ? (
                    <span className="srv-meter" role="presentation">
                        <span style={{ width: `${Math.min(100, usedPct)}%` }} />
                    </span>
                ) : null}
            </SummaryCard>

            <SummaryCard
                icon={Activity}
                tone="green"
                label="Average utilisation"
                note="Across CPU, RAM and disk"
                footer={summary.avgUtilisationPct != null
                    ? (summary.avgUtilisationPct < 70 ? 'Normal range' : 'Running hot')
                    : null}
            >
                <strong>{formatPct(summary.avgUtilisationPct)}</strong>
            </SummaryCard>

            <SummaryCard
                icon={AlertTriangle}
                tone={alerts.length > 0 ? 'amber' : 'gray'}
                label="Active alerts"
                note={topAlert ? `${topAlert.title} on ${topAlert.node}` : 'Nothing needs review'}
                footer={topAlert ? 'Review now' : null}
            >
                <strong>{formatNumber(alerts.length)}</strong>
            </SummaryCard>
        </div>
    );
}
