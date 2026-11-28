import React, { useState } from 'react';
import {
    AlertCircle,
    CheckCircle2,
    Download,
    ExternalLink,
    FilePlus2,
    RotateCcw,
    Settings,
    Webhook,
} from 'lucide-react';

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

function ToolLink({ href, icon: Icon, title, sub, external = false, onClick, busy = false }) {
    const body = (
        <>
            <span className="pbx-tool-icon"><Icon size={16} aria-hidden="true" /></span>
            <span className="pbx-tool-text">
                <span className="pbx-tool-title">
                    {title}
                    {external ? <ExternalLink size={11} aria-hidden="true" /> : null}
                </span>
                <span className="pbx-tool-sub">{sub}</span>
            </span>
        </>
    );

    if (onClick) {
        return (
            <button type="button" className="pbx-tool" onClick={onClick} disabled={busy}>
                {body}
            </button>
        );
    }
    return (
        <a
            className="pbx-tool"
            href={href}
            {...(external ? { target: '_blank', rel: 'noreferrer' } : {})}
        >
            {body}
        </a>
    );
}

export function ToolsCard({ routes, hasRecentFailures }) {
    const [retryBusy, setRetryBusy] = useState(false);
    const [retryResult, setRetryResult] = useState(null);

    const retryFailures = async () => {
        if (!window.confirm('Retry payment on all open failed invoices from the last 30 days?')) {
            return;
        }
        setRetryBusy(true);
        setRetryResult(null);
        // The server retries ten invoices a request; keep asking until none are left.
        const totals = { attempted: 0, paid: 0, skipped: 0, failed: 0 };
        let after = 0;
        let stopped = '';
        try {
            for (;;) {
                const response = await fetch(routes.retryFailures, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken(),
                        Accept: 'application/json',
                    },
                    body: JSON.stringify({ after }),
                });
                const data = await response.json().catch(() => ({}));
                if (!response.ok) {
                    stopped = data.message || 'Retry request failed.';
                    break;
                }
                totals.attempted += data.attempted || 0;
                totals.paid += data.paid || 0;
                totals.skipped += data.skipped || 0;
                totals.failed += data.failed || 0;
                if (!(data.remaining > 0) || !(data.next_after > after)) {
                    break;
                }
                after = data.next_after;
                setRetryResult({ ok: true, text: `${totals.attempted} invoices tried so far, ${data.remaining} to go.` });
            }
        } catch {
            stopped = 'Retry request failed.';
        }

        const summary = `${totals.paid} collected, ${totals.skipped} skipped, ${totals.failed} failed of ${totals.attempted} attempted.`;
        if (stopped) {
            setRetryResult({
                ok: false,
                text: totals.attempted === 0 ? stopped : `${summary} The retry stopped before reaching every invoice: ${stopped}`,
            });
        } else if (totals.attempted === 0) {
            setRetryResult({ ok: true, text: 'No failed invoices from the last 30 days to retry.' });
        } else {
            setRetryResult({ ok: totals.failed === 0, text: summary });
        }
        setRetryBusy(false);
    };

    return (
        <section className="pbx-card pbx-rail-card" aria-label="Platform billing tools">
            <h2 className="pbx-card-title">Platform Billing Tools</h2>
            <div className="pbx-tool-list">
                <ToolLink
                    href={routes.stripeInvoiceCreate}
                    icon={FilePlus2}
                    title="Create Invoice"
                    sub="One-time invoice in the Stripe Dashboard"
                    external
                />
                <ToolLink
                    icon={RotateCcw}
                    title="Retry Failed Payments"
                    sub={hasRecentFailures ? 'Retry open failed invoices (30 days)' : 'No recent failures to retry'}
                    onClick={retryFailures}
                    busy={retryBusy}
                />
                <ToolLink
                    href={routes.export}
                    icon={Download}
                    title="Export Transactions"
                    sub="CSV of subscriptions and failed payments"
                />
                <ToolLink
                    href={routes.stripeWebhookEvents}
                    icon={Webhook}
                    title="Webhook Logs"
                    sub="Stripe webhook events"
                    external
                />
                <ToolLink
                    href={routes.billingSettings}
                    icon={Settings}
                    title="Billing Settings"
                    sub="Stripe keys and platform billing"
                />
                <ToolLink
                    href={routes.stripeDashboard}
                    icon={ExternalLink}
                    title="Stripe Dashboard"
                    sub="Open Stripe Dashboard"
                    external
                />
            </div>
            {retryResult ? (
                <p className={`pbx-tool-result ${retryResult.ok ? 'is-ok' : 'is-error'}`} role="status" aria-live="polite">
                    {retryResult.text}
                </p>
            ) : null}
        </section>
    );
}

export function HealthScoreCard({ health }) {
    const score = typeof health?.score === 'number' ? health.score : null;
    const checks = health?.checks || [];
    const radius = 42;
    const circumference = 2 * Math.PI * radius;
    const tone = score === null ? 'gray' : score >= 90 ? 'green' : score >= 75 ? 'blue' : score >= 50 ? 'amber' : 'red';

    return (
        <section className="pbx-card pbx-rail-card" aria-label="Billing health score">
            <h2 className="pbx-card-title">Billing Health Score</h2>
            <div className="pbx-health-score">
                <div className={`pbx-score-ring tone-${tone}`} role="img" aria-label={`Score ${score ?? 'unknown'} of 100`}>
                    <svg viewBox="0 0 100 100" width="104" height="104">
                        <circle cx="50" cy="50" r={radius} className="pbx-score-track" />
                        {score !== null ? (
                            <circle
                                cx="50"
                                cy="50"
                                r={radius}
                                className="pbx-score-arc"
                                strokeDasharray={circumference}
                                strokeDashoffset={circumference * (1 - score / 100)}
                                transform="rotate(-90 50 50)"
                            />
                        ) : null}
                    </svg>
                    <div className="pbx-score-center">
                        <span className="pbx-score-value">{score ?? '—'}</span>
                        <span className="pbx-score-grade">{health?.grade || ''}</span>
                    </div>
                </div>
                <ul className="pbx-check-list">
                    {checks.map((check) => (
                        <li key={check.key}>
                            <span className={`pbx-check-icon ${check.ok ? 'is-ok' : 'is-warn'}`} aria-hidden="true">
                                {check.ok ? <CheckCircle2 size={15} /> : <AlertCircle size={15} />}
                            </span>
                            <span className="pbx-check-text">
                                <span className="pbx-check-label">{check.label}</span>
                                <span className="pbx-check-detail">{check.detail}</span>
                            </span>
                        </li>
                    ))}
                </ul>
            </div>
        </section>
    );
}
