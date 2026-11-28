import React from 'react';
import { formatPct } from '../lib/format';

export default function FunnelCard({ funnel }) {
    const steps = funnel?.steps ?? [];

    return (
        <section className="spc-card spc-panel">
            <div className="spc-card-head">
                <div>
                    <h2>Onboarding Funnel</h2>
                    <p className="spc-subtle">Stripe Connect onboarding progress.</p>
                </div>
            </div>

            {funnel?.basis ? (
                <ol className="spc-funnel">
                    {steps.map((step, index) => (
                        <li key={step.key} className="spc-funnel-step">
                            <span className="spc-funnel-num">{index + 1}</span>
                            <div className="spc-funnel-body">
                                <div className="spc-funnel-row">
                                    <span className="spc-funnel-label">{step.label}</span>
                                    <span className="spc-funnel-count">{step.count}</span>
                                    <span className="spc-funnel-pct">{formatPct(step.pct) ?? '—'}</span>
                                </div>
                                <div className="spc-funnel-track">
                                    <span
                                        className="spc-funnel-fill"
                                        style={{ width: `${Math.min(100, Math.max(0, step.pct ?? 0))}%` }}
                                    />
                                </div>
                            </div>
                        </li>
                    ))}
                </ol>
            ) : (
                <p className="spc-empty">No gyms have Stripe connection data yet.</p>
            )}

            <a className="spc-btn is-block" href="#gym-stripe-connections">View Gym Connections</a>
        </section>
    );
}
