import React from 'react';
import { formatNumber, percentDelta } from '../formatters';

const ICONS = {
    total: (
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <rect x="4" y="4" width="16" height="16" rx="3" />
            <path d="M9 12h6M9 8h6M9 16h4" />
        </svg>
    ),
    success: (
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <rect x="4" y="4" width="16" height="16" rx="3" />
            <path d="M8.5 12.5l2.5 2.5 4.5-5" />
        </svg>
    ),
    failed: (
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <path d="M12 3l9 16H3z" />
            <line x1="12" y1="10" x2="12" y2="14" />
            <line x1="12" y1="17" x2="12.01" y2="17" />
        </svg>
    ),
    blockedIps: (
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <circle cx="12" cy="12" r="9" />
            <line x1="5.5" y1="5.5" x2="18.5" y2="18.5" />
        </svg>
    ),
    uniqueIps: (
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <circle cx="12" cy="12" r="9" />
            <path d="M3 12h18M12 3c2.5 2.4 4 5.6 4 9s-1.5 6.6-4 9c-2.5-2.4-4-5.6-4-9s1.5-6.6 4-9z" />
        </svg>
    ),
    repeat: (
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <path d="M12 3l7 3v5c0 4.6-3 8.6-7 10-4-1.4-7-5.4-7-10V6z" />
            <line x1="12" y1="8" x2="12" y2="13" />
            <line x1="12" y1="16" x2="12.01" y2="16" />
        </svg>
    ),
};

function Delta({ delta, downIsGood }) {
    if (!delta) {
        return null;
    }
    const change = percentDelta(delta.current, delta.previous);
    if (change === null || !Number.isFinite(change)) {
        return <p className="la-stat-delta is-muted">No data for the previous day</p>;
    }
    const rounded = Math.round(change * 10) / 10;
    if (rounded === 0) {
        return <p className="la-stat-delta is-muted">Level with yesterday</p>;
    }
    const isUp = rounded > 0;
    const isGood = downIsGood ? !isUp : isUp;
    return (
        <p className={`la-stat-delta ${isGood ? 'is-good' : 'is-bad'}`}>
            <span aria-hidden="true">{isUp ? '↑' : '↓'}</span>
            {' '}{Math.abs(rounded)}% vs yesterday
        </p>
    );
}

export default function StatCards({ stats, deltas, security }) {
    const cards = [
        { key: 'total', label: 'Total attempts', tone: 'blue', value: stats?.total, delta: deltas?.total, downIsGood: false, icon: ICONS.total },
        { key: 'success', label: 'Successful', tone: 'green', value: stats?.success, delta: deltas?.success, downIsGood: false, icon: ICONS.success },
        { key: 'failed', label: 'Failed', tone: 'rose', value: stats?.failed, delta: deltas?.failed, downIsGood: true, icon: ICONS.failed },
        { key: 'blockedIps', label: 'Blocked IPs', tone: 'amber', value: security?.blockedIpCount, hint: 'Active manual blocks', icon: ICONS.blockedIps },
        { key: 'uniqueIps', label: 'Unique IPs', tone: 'blue', value: stats?.uniqueIps, delta: deltas?.uniqueIps, downIsGood: false, icon: ICONS.uniqueIps },
        { key: 'repeat', label: 'Repeat failures (24h)', tone: 'rose', value: security?.repeatFailureIps24h, hint: 'IPs with 3+ failed attempts', icon: ICONS.repeat },
    ];

    return (
        <div className="la-stat-grid">
            {cards.map((card) => (
                <section key={card.key} className={`la-card la-stat is-${card.tone}`}>
                    <div className="la-stat-top">
                        <span className="la-stat-icon" aria-hidden="true">{card.icon}</span>
                        <p className="la-stat-label">{card.label}</p>
                    </div>
                    <p className="la-stat-value">{formatNumber(card.value)}</p>
                    {card.delta ? (
                        <Delta delta={card.delta} downIsGood={card.downIsGood} />
                    ) : (
                        <p className="la-stat-delta is-muted">{card.hint}</p>
                    )}
                </section>
            ))}
        </div>
    );
}
