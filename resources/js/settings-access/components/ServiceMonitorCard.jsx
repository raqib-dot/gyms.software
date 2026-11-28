import React from 'react';
import { RefreshCw } from 'lucide-react';
import { Card, Select, Spark, Spinner, Status, Toggle } from './ui.jsx';

function Row({ row, onTest, testing }) {
    return (
        <tr>
            <td>
                <span className="ga-row-name">{row.name}</span>
                {row.location ? <span className="ga-row-sub">{row.location}</span> : null}
            </td>
            <td><span className="ga-chip">{row.typeLabel}</span></td>
            <td><Status tone={row.status.tone} label={row.status.label} /></td>
            <td className="ga-cell-detail">{row.detail}</td>
            <td>
                {row.activity ? (
                    <span className="ga-activity">
                        <Spark series={row.activity.series} tone={row.status.tone} label={row.activity.label} />
                        <span>{row.activity.count} {row.activity.label}</span>
                    </span>
                ) : <span className="ga-faint">—</span>}
            </td>
            <td>{row.response ?? <span className="ga-faint">—</span>}</td>
            <td>
                <span className="ga-row-name">{row.lastCheck.short}</span>
                <span className="ga-row-sub">{row.lastCheck.relative}</span>
            </td>
            <td className="ga-cell-actions">
                {row.canTest ? (
                    <button type="button" className="ga-btn ga-btn-sm" onClick={onTest} disabled={testing}>
                        {testing ? <Spinner size={13} /> : null}
                        Check
                    </button>
                ) : (
                    <span className="ga-faint">—</span>
                )}
            </td>
        </tr>
    );
}

/**
 * Every service and terminal in one table: what it is, whether it answered,
 * and when it was last heard from.
 */
export default function ServiceMonitorCard({
    monitor,
    typeFilter,
    onTypeFilter,
    onRefresh,
    refreshing,
    autoRefresh,
    onAutoRefresh,
    onTest,
    testing,
}) {
    const matches = (row) => typeFilter === 'all' || row.type === typeFilter;
    const services = (monitor.services ?? []).filter(matches);
    const terminals = (monitor.terminals ?? []).filter(matches);

    return (
        <Card
            id="ga-monitor"
            title="Service health"
            description={`Checked ${monitor.checkedAt?.relative ?? 'just now'}. Terminals send their own heartbeat. Services are asked when you check them.`}
            action={(
                <div className="ga-card-tools">
                    <Select
                        id="ga-monitor-type"
                        value={typeFilter}
                        onChange={onTypeFilter}
                        options={monitor.types ?? []}
                    />
                    <button type="button" className="ga-btn ga-btn-sm" onClick={onRefresh} disabled={refreshing}>
                        {refreshing ? <Spinner size={13} /> : <RefreshCw size={14} aria-hidden="true" />}
                        Refresh
                    </button>
                    <span className="ga-switch">
                        <span>Auto-refresh</span>
                        <Toggle checked={autoRefresh} onChange={onAutoRefresh} label="Refresh this table every 30 seconds" />
                    </span>
                </div>
            )}
        >
            <div className="ga-table-scroll">
                <table className="ga-table">
                    <thead>
                        <tr>
                            <th scope="col">Name</th>
                            <th scope="col">Type</th>
                            <th scope="col">Status</th>
                            <th scope="col">What it reports</th>
                            <th scope="col">Activity</th>
                            <th scope="col">Response</th>
                            <th scope="col">Last heard from</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {services.length ? (
                            <>
                                <tr className="ga-table-group"><th colSpan={8} scope="colgroup">Services</th></tr>
                                {services.map((row) => (
                                    <Row
                                        key={row.key}
                                        row={row}
                                        testing={testing}
                                        onTest={onTest}
                                    />
                                ))}
                            </>
                        ) : null}

                        {terminals.length ? (
                            <>
                                <tr className="ga-table-group"><th colSpan={8} scope="colgroup">Terminals</th></tr>
                                {terminals.map((row) => (
                                    <Row key={row.key} row={row} testing={testing} onTest={onTest} />
                                ))}
                            </>
                        ) : null}

                        {!services.length && !terminals.length ? (
                            <tr>
                                <td colSpan={8} className="ga-empty">Nothing matches that type.</td>
                            </tr>
                        ) : null}
                    </tbody>
                </table>
            </div>
        </Card>
    );
}
