import React from 'react';

const AUTO_REFRESH_OPTIONS = [
    { value: 0, label: 'Auto refresh: Off' },
    { value: 30, label: 'Auto refresh: 30s' },
    { value: 60, label: 'Auto refresh: 1m' },
    { value: 120, label: 'Auto refresh: 2m' },
];

export default function HeaderBar({ loading, autoRefresh, onAutoRefreshChange, onRefresh }) {
    return (
        <header className="csq-header">
            <div className="csq-header-title">
                <span className="csq-header-icon" aria-hidden="true">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                        <path d="M21 12a9 9 0 1 1-2.64-6.36" />
                        <polyline points="21 3 21 9 15 9" />
                    </svg>
                </span>
                <div>
                    <h1>Cluster Sync Queue</h1>
                    <p>Cross-node sync deliveries across admin and client nodes.</p>
                </div>
            </div>
            <div className="csq-header-actions">
                <button type="button" className="csq-btn" onClick={onRefresh} disabled={loading}>
                    <svg className={loading ? 'csq-spin' : undefined} width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                        <path d="M21 12a9 9 0 1 1-2.64-6.36" />
                        <polyline points="21 3 21 9 15 9" />
                    </svg>
                    Refresh
                </button>
                <select
                    className="csq-select"
                    value={autoRefresh}
                    onChange={(event) => onAutoRefreshChange(Number(event.target.value))}
                    aria-label="Auto refresh interval"
                >
                    {AUTO_REFRESH_OPTIONS.map((option) => (
                        <option key={option.value} value={option.value}>{option.label}</option>
                    ))}
                </select>
            </div>
        </header>
    );
}
