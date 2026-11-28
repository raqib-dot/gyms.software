import React from 'react';
import { ArrowRight, MailCheck } from 'lucide-react';
import { formatDateTime, formatNumber } from '../lib/format';

export default function FailedJobsCard({ failedJobs, viewAllUrl }) {
    const rows = failedJobs?.rows ?? [];
    const total = failedJobs?.total ?? 0;

    return (
        <section className="amq-card amq-side">
            <div className="amq-side-head">
                <div>
                    <h2>
                        Recent Failed Mail Jobs
                        {total > 0 ? <span className="amq-pill is-rose">{formatNumber(total)}</span> : null}
                    </h2>
                    <p className="amq-subtle">Latest failed mail-related jobs from the database failed job table.</p>
                </div>
            </div>

            {rows.length === 0 ? (
                <div className="amq-side-empty">
                    <MailCheck size={26} aria-hidden="true" />
                    <p className="amq-table-strong">No failed mail jobs</p>
                    <p className="amq-table-sub">Nothing mail-related is sitting in the failed job table.</p>
                </div>
            ) : (
                <div className="amq-table-wrap">
                    <table className="amq-table is-side">
                        <thead>
                            <tr>
                                <th>When</th>
                                <th>Job</th>
                                <th>Recipient</th>
                                <th>Failure</th>
                                <th>Attempts</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((job) => (
                                <tr key={job.id}>
                                    <td className="amq-created">{formatDateTime(job.failedAt) ?? '—'}</td>
                                    <td>
                                        <p className="amq-table-sub">{`#${job.id}`}</p>
                                        <p className="amq-table-strong" title={job.fullName}>{job.name}</p>
                                    </td>
                                    <td className="amq-subject">{job.recipient ?? '—'}</td>
                                    <td className="amq-failure">{job.failureExcerpt || 'No exception text recorded.'}</td>
                                    <td><span className="amq-attempts is-rose">{`${job.maxTries} / ${job.maxTries}`}</span></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            <div className="amq-side-foot">
                <a href={viewAllUrl} className="amq-side-link">
                    View all failed mail jobs
                    <ArrowRight size={13} aria-hidden="true" />
                </a>
            </div>
        </section>
    );
}
