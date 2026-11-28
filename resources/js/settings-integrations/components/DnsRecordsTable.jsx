import React from 'react';
import { CopyButton } from './ui';

const TYPE_TONES = {
    CNAME: 'si-tone-blue',
    MX: 'si-tone-green',
    SRV: 'si-tone-violet',
    TLSA: 'si-tone-blue',
    TXT: 'si-tone-neutral',
};

const STATUS_META = {
    verified: { label: 'Verified', tone: 'si-tone-green' },
    pending: { label: 'Pending', tone: 'si-tone-amber' },
    failed: { label: 'Failed', tone: 'si-tone-rose' },
};

export default function DnsRecordsTable({ dns }) {
    const records = Array.isArray(dns?.records) ? dns.records : [];
    const statuses = Array.isArray(dns?.statuses) ? dns.statuses : [];

    const hasPriority = records.some((record) => record.priority !== undefined && record.priority !== null);
    const hasWeight = records.some((record) => record.weight !== undefined && record.weight !== null);
    const hasPort = records.some((record) => record.port !== undefined && record.port !== null);
    const hasStatus = statuses.length > 0;

    return (
        <div data-owner-mailcow-dns-settings>
            <h4 className="si-panel-title">{dns.title}</h4>
            <p className="si-panel-sub" style={{ marginBottom: 10 }}>{dns.description}</p>

            {records.length > 0 ? (
                <div className="si-table-wrap">
                    <div className="si-table-scroll">
                        <table className="si-table">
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
                                                <span className={`si-badge ${TYPE_TONES[type] ?? 'si-tone-neutral'}`}>{type}</span>
                                            </td>
                                            <td>
                                                <span className="si-copy-cell">
                                                    <span className="si-mono">{record.name}</span>
                                                    <CopyButton value={record.name} />
                                                </span>
                                            </td>
                                            <td>
                                                <span className="si-copy-cell">
                                                    <span className="si-mono">{record.value}</span>
                                                    <CopyButton value={record.value} />
                                                </span>
                                            </td>
                                            {hasPriority ? <td className="si-mono">{record.priority ?? '-'}</td> : null}
                                            {hasWeight ? <td className="si-mono">{record.weight ?? '-'}</td> : null}
                                            {hasPort ? <td className="si-mono">{record.port ?? '-'}</td> : null}
                                            {hasStatus ? (
                                                <td>
                                                    {statusMeta
                                                        ? <span className={`si-badge ${statusMeta.tone}`}>{statusMeta.label}</span>
                                                        : <span className="si-foot-note">-</span>}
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

            <p className="si-foot-note" style={{ marginTop: 10 }}>
                Add these records where the domain nameservers are managed. A full nameserver change is not required unless
                your registrar tells you DNS is hosted elsewhere.
            </p>
        </div>
    );
}
