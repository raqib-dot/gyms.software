import React from 'react';
import { formatNumber } from '../formatters';

export default function TopMethodsCard({ methods, days }) {
    const rows = Array.isArray(methods) ? methods : [];

    return (
        <section className="la-card la-panel la-methods">
            <div className="la-card-head">
                <h2>Sign-in methods</h2>
                <span className="la-head-hint">Last {days ?? 7} days</span>
            </div>

            {rows.length === 0 ? (
                <p className="la-empty">No attempts recorded in this window.</p>
            ) : (
                <div className="la-method-list">
                    {rows.map((row) => (
                        <div key={row.method} className="la-method-row" title={`${row.label}: ${formatNumber(row.count)} attempts (${row.share}%)`}>
                            <div className="la-method-meta">
                                <span className="la-method-label">{row.label}</span>
                                <span className="la-method-count">{formatNumber(row.count)} ({row.share}%)</span>
                            </div>
                            <div className="la-method-track">
                                <div className="la-method-bar" style={{ width: `${Math.max(1.5, row.share)}%` }} />
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </section>
    );
}
