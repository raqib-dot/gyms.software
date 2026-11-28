import React from 'react';
import { ArrowDownToLine, CheckCircle2, ChevronRight, History, Lightbulb, LineChart, Zap } from 'lucide-react';

const insightRows = [
    ['todays_pending', "Today's Pending"],
    ['approved_today', 'Approved Today'],
    ['rejected_today', 'Rejected Today'],
    ['avg_approval_time', 'Avg Approval Time'],
];

export default function ApprovalSidePanel({
    insights,
    historyUrl,
    readyCount = 0,
    approvingReady = false,
    exporting = false,
    onApproveReady,
    onExport,
}) {
    return (
        <div className="aap-side-stack">
            <section className="aap-side-card aap-insights-card">
                <header>
                    <LineChart size={18} aria-hidden="true" />
                    <h2>Approval Insights</h2>
                </header>
                <div className="aap-insight-list">
                    {insightRows.filter(([key]) => insights?.[key] !== undefined).map(([key, label]) => (
                        <div key={key}>
                            <span>{label}</span>
                            <strong>{insights?.[key]}</strong>
                        </div>
                    ))}
                </div>
                <a href={historyUrl || '/admin/users?status=active'}>
                    <History size={16} aria-hidden="true" />
                    <span>View Approval History</span>
                </a>
            </section>

            <section className="aap-side-card">
                <header>
                    <Lightbulb size={18} aria-hidden="true" />
                    <h2>Approval Tips</h2>
                </header>
                <div className="aap-tip-list">
                    {[
                        'Review user details carefully before approving.',
                        'Check if the correct package has been selected.',
                        'Use Manual Review for incomplete or suspicious signups.',
                    ].map((tip) => (
                        <div key={tip}>
                            <CheckCircle2 size={16} aria-hidden="true" />
                            <span>{tip}</span>
                        </div>
                    ))}
                </div>
                <a className="aap-text-link" href="/admin/users">
                    <span>View full guidelines</span>
                    <ChevronRight size={16} aria-hidden="true" />
                </a>
            </section>

            <section className="aap-side-card">
                <header>
                    <Zap size={18} aria-hidden="true" />
                    <h2>Quick Actions</h2>
                </header>
                <button type="button" className="aap-quick-button is-approve" disabled={readyCount === 0 || approvingReady} onClick={onApproveReady}>
                    <CheckCircle2 size={17} aria-hidden="true" />
                    <span>{approvingReady ? 'Approving...' : 'Approve All Ready'}</span>
                </button>
                {readyCount === 0 ? <p className="aap-quick-helper">No ready approvals available</p> : null}
                <button type="button" className="aap-quick-button is-export" disabled={exporting} onClick={onExport}>
                    <ArrowDownToLine size={17} aria-hidden="true" />
                    <span>{exporting ? 'Exporting...' : 'Export Pending List'}</span>
                </button>
            </section>
        </div>
    );
}
