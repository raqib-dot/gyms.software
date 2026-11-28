import React from 'react';
import { CopyButton } from './ui';

const TYPE_TONES = {
    CNAME: 'pi-tone-blue',
    MX: 'pi-tone-green',
    SRV: 'pi-tone-violet',
    TLSA: 'pi-tone-blue',
    TXT: 'pi-tone-neutral',
};

const STATUS_META = {
    verified: { label: 'Verified', tone: 'pi-tone-green' },
    pending: { label: 'Pending', tone: 'pi-tone-amber' },
    failed: { label: 'Failed', tone: 'pi-tone-rose' },
};

export default function DnsRecordsTable({ dns }) {
    const records = Array.isArray(dns?.records) ? dns.records : [];
    const statuses = Array.isArray(dns?.statuses) ? dns.statuses : [];

    const hasPriority = records.some((record) => record.priority !== undefined && record.priority !== null);
    const hasWeight = records.some((record) => record.weight !== undefined && record.weight !== null);
    const hasPort = records.some((record) => record.port !== undefined && record.port !== null);
    const hasStatus = statuses.length > 0;

    return (
        <div>
            <h4 className="pi-panel-title">{dns.title}</h4>
            <p className="pi-panel-sub" style={{ marginBottom: 10 }}>{dns.description}</p>

            {records.length > 0 ? (
                <div className="pi-table-wrap">
                    <div className="pi-table-scroll">
                        <table className="pi-table">
                            <thead>
                                <tr>
                                    <th>Type</th>
                                    <th>Host / Name</th>
                                    <th>Value</th>
                                    {hasPriority ? <th>Priority</th> : null}
                                    {hasWeight ? <th>Weight</th> : null}
                                    {hasPort ? <th>Port</th> : null}
                                    {hasStatus ? <th>Status</th> : null}
                                </tr>
                            </thead>
                            <tbody>
                                {records.map((record, index) => {
                                    const type = String(record.type ?? '').toUpperCase();
                                    const status = statuses[index] ?? record.status ?? 'unknown';
                                    const statusMeta = STATUS_META[status];

                                    return (
                                        <tr key={`${type}-${record.name}-${index}`}>
                                            <td>
                                                <span className={`pi-badge ${TYPE_TONES[type] ?? 'pi-tone-neutral'}`}>{type}</span>
                                            </td>
                                            <td>
                                                <span className="pi-copy-cell">
                                                    <span className="pi-mono">{record.name}</span>
                                                    <CopyButton value={record.name} />
                                                </span>
                                            </td>
                                            <td>
                                                <span className="pi-copy-cell">
                                                    <span className="pi-mono">{record.value}</span>
                                                    <CopyButton value={record.value} />
                                                </span>
                                            </td>
                                            {hasPriority ? <td className="pi-mono">{record.priority ?? '-'}</td> : null}
                                            {hasWeight ? <td className="pi-mono">{record.weight ?? '-'}</td> : null}
                                            {hasPort ? <td className="pi-mono">{record.port ?? '-'}</td> : null}
                                            {hasStatus ? (
                                                <td>
                                                    {statusMeta
                                                        ? <span className={`pi-badge ${statusMeta.tone}`}>{statusMeta.label}</span>
                                                        : <span className="pi-foot-note">-</span>}
                                                </td>
                                            ) : null}
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                </div>
            ) : null}
        </div>
    );
}
