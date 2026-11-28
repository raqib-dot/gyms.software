import React from 'react';
import { ArrowRight } from 'lucide-react';
import { formatDateTime, formatNumber } from '../lib/format';

export default function PendingLogsCard({ pendingLogs, viewAllUrl }) {
    const rows = pendingLogs?.rows ?? [];
    const total = pendingLogs?.total ?? 0;

    return (
        <section className="amq-card amq-side">
            <div className="amq-side-head">
                <div>
                    <h2>
                        Pending Mail Logs
                        {total > 0 ? <span className="amq-pill is-amber">{`${formatNumber(total)} new`}</span> : null}
                    </h2>
                    <p className="amq-subtle">Log rows created as pending but not yet marked sent or failed.</p>
                </div>
            </div>

            <div className="amq-table-wrap">
                <table className="amq-table is-side">
                    <thead>
                        <tr>
                            <th>When</th>
                            <th>Recipient</th>
                            <th>Subject</th>
                            <th>Type</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.length === 0 ? (
                            <tr>
                                <td colSpan={5} className="amq-table-empty">
                                    <p className="amq-table-sub">No pending mail log rows were found.</p>
                                </td>
                            </tr>
                        ) : rows.map((log) => (
                            <tr key={log.id}>
                                <td className="amq-created">{formatDateTime(log.when) ?? '—'}</td>
                                <td>
                                    <p className="amq-table-strong">{log.recipientEmail || log.recipientName || '—'}</p>
                                    {log.gymName ? <p className="amq-table-sub">{log.gymName}</p> : null}
                                </td>
                                <td className="amq-subject">{log.subject || '—'}</td>
                                <td><span className="amq-pill is-violet">{log.typeLabel}</span></td>
                                <td><span className="amq-pill is-amber">Pending</span></td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <div className="amq-side-foot">
                <a href={viewAllUrl} className="amq-side-link">
                    View all pending mail logs
                    <ArrowRight size={13} aria-hidden="true" />
                </a>
            </div>
        </section>
    );
}
