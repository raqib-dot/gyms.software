import React from 'react';
import { secondsAgoLabel } from '../formatters';

export default function HeaderBar({ generatedAt, nowMs, loading, exportUrl, onRefresh }) {
    return (
        <header className="la-header">
            <div className="la-header-title">
                <span className="la-header-icon" aria-hidden="true">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                        <path d="M12 3l7 3v5c0 4.6-3 8.6-7 10-4-1.4-7-5.4-7-10V6z" />
                        <path d="M9.5 12l2 2 3.5-3.5" />
                    </svg>
                </span>
                <div>
                    <h1>Login Attempts</h1>
                    <p>Security audit trail for successful and failed sign-in activity across the platform.</p>
                </div>
            </div>

            <div className="la-header-actions">
                <span className={`la-live-chip${loading ? ' is-loading' : ''}`}>
                    <span className="la-live-dot" aria-hidden="true" />
                    {loading ? 'Refreshing…' : (secondsAgoLabel(generatedAt, nowMs) ?? 'Live')}
                </span>
                <button type="button" className="la-btn" onClick={onRefresh} disabled={loading}>
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                        <path d="M3 12a9 9 0 1 0 2.64-6.36" />
                        <polyline points="3 3 3 9 9 9" />
                    </svg>
                    Refresh
                </button>
                {exportUrl ? (
                    <a className="la-btn" href={exportUrl}>
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
                            <polyline points="7 10 12 15 17 10" />
                            <line x1="12" y1="15" x2="12" y2="3" />
                        </svg>
                        Export CSV
                    </a>
                ) : null}
                <a className="la-btn is-primary" href="#la-security-controls">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                        <rect x="3" y="11" width="18" height="10" rx="2" />
                        <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                    </svg>
                    Block an IP
                </a>
            </div>
        </header>
    );
}
