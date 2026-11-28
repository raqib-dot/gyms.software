import React from 'react';
import { AlertTriangle, Globe2, Plus } from 'lucide-react';
import { formatNumber } from '../formatters';

function AlertItem({ alert }) {
    return (
        <div className={`srv-alert is-${alert.severity}`}>
            <p className="srv-alert-kicker">
                <span className="srv-dot" aria-hidden="true" />
                {alert.severity === 'critical' ? 'Critical' : alert.severity === 'warning' ? 'Warning' : 'Info'}
                <span className="srv-alert-node">{alert.node}</span>
            </p>
            <strong>{alert.title}</strong>
            <span>{alert.detail}</span>
        </div>
    );
}

export function OperationalAttention({ alerts }) {
    return (
        <section className="srv-card srv-rail-card">
            <header className="srv-rail-head">
                <h2>
                    <span className="srv-rail-icon is-amber" aria-hidden="true"><AlertTriangle size={15} /></span>
                    Operational attention
                </h2>
                {alerts.length > 0 ? <span className="srv-count-badge">{alerts.length}</span> : null}
            </header>
            {alerts.length === 0 ? (
                <p className="srv-rail-empty">No open alerts. Heartbeats, resources and capacity all look fine.</p>
            ) : (
                <div className="srv-alert-list">
                    {alerts.slice(0, 5).map((alert) => <AlertItem key={alert.id} alert={alert} />)}
                    {alerts.length > 5 ? (
                        <p className="srv-rail-empty">{alerts.length - 5} more on the Nodes tab.</p>
                    ) : null}
                </div>
            )}
        </section>
    );
}

export function CapacityByRegion({ regions, currentServer, urls }) {
    return (
        <section className="srv-card srv-rail-card">
            <header className="srv-rail-head">
                <h2>
                    <span className="srv-rail-icon is-blue" aria-hidden="true"><Globe2 size={15} /></span>
                    Capacity by region
                </h2>
            </header>

            {regions.length === 0 ? (
                <p className="srv-rail-empty">No tenant-hosting nodes registered yet.</p>
            ) : (
                <div className="srv-region-list">
                    {regions.map((entry) => {
                        const pct = entry.capacity ? Math.min(100, Math.round((entry.tenants / entry.capacity) * 100)) : null;
                        const free = entry.capacity != null ? Math.max(0, entry.capacity - entry.tenants) : null;

                        return (
                            <div className="srv-region" key={entry.region ?? 'none'}>
                                <p>
                                    <span>{entry.region ?? 'No region set'}</span>
                                    <strong>
                                        {formatNumber(entry.tenants)}{entry.capacity != null ? ` / ${formatNumber(entry.capacity)}` : ''}
                                    </strong>
                                </p>
                                <span className="srv-meter" role="presentation">
                                    <span style={{ width: pct != null ? `${pct}%` : '100%' }} className={pct == null ? 'is-unbounded' : ''} />
                                </span>
                                <small>
                                    {free != null
                                        ? `${formatNumber(free)} places available`
                                        : `${entry.nodeCount} ${entry.nodeCount === 1 ? 'node' : 'nodes'}, no limit set`}
                                </small>
                            </div>
                        );
                    })}
                </div>
            )}

            {currentServer.role === 'admin' && !currentServer.adminHostsTenants ? (
                <div className="srv-region srv-region-control">
                    <p>
                        <span>Control plane</span>
                        <strong>Admin</strong>
                    </p>
                    <span className="srv-meter is-dashed" role="presentation" />
                    <small>Tenant hosting disabled</small>
                </div>
            ) : null}

            <a className="srv-btn srv-btn-dashed" href={urls.create}>
                <Plus size={14} aria-hidden="true" />
                Add a capacity region
            </a>
        </section>
    );
}
