import React, { useState } from 'react';
import { formatNumber, statusLabel } from '../formatters';

const TYPE_LABELS = {
    login: 'Login',
    logout: 'Logout',
    failed: 'Failed Login',
    pin: 'PIN',
    biometric: 'Biometric',
};

const METHOD_LABELS = {
    email: 'Email/Password',
    pin: 'PIN',
    biometric: 'Biometric',
    qr_code: 'QR Code',
};

const RISK_LABELS = { low: 'Low', medium: 'Medium', high: 'High' };

const pageWindow = (page, lastPage) => {
    const pages = new Set([1, lastPage, page - 1, page, page + 1]);
    return [...pages]
        .filter((candidate) => candidate >= 1 && candidate <= lastPage)
        .sort((a, b) => a - b);
};

export default function AttemptsTable({
    attempts,
    pagination,
    perPageOptions,
    hasActiveFilters,
    defaultBlockMinutes,
    blockUrl,
    onPage,
    onPerPage,
    onAction,
}) {
    const [busyId, setBusyId] = useState(null);

    const rows = Array.isArray(attempts) ? attempts : [];
    const page = pagination?.page ?? 1;
    const lastPage = pagination?.lastPage ?? 1;

    const toggleIp = async (attempt) => {
        if (busyId !== null) {
            return;
        }
        setBusyId(attempt.id);
        if (attempt.activeBlock) {
            await onAction(attempt.activeBlock.unblockUrl, { method: 'DELETE' });
        } else if (blockUrl && attempt.ip) {
            await onAction(blockUrl, {
                body: {
                    ip_address: attempt.ip,
                    duration_minutes: defaultBlockMinutes ?? 60,
                    reason: 'Blocked from login attempts table',
                },
            });
        }
        setBusyId(null);
    };

    const windowPages = pageWindow(page, lastPage);

    return (
        <section className="la-card la-table-card">
            <div className="la-panel la-card-head la-table-head">
                <h2>Attempt results</h2>
                <span className="la-head-hint">
                    Showing {formatNumber(pagination?.from ?? 0)}–{formatNumber(pagination?.to ?? 0)} of {formatNumber(pagination?.total ?? 0)}
                </span>
            </div>

            <div className="la-table-scroll">
                <table className="la-table">
                    <thead>
                        <tr>
                            <th>When</th>
                            <th>Status</th>
                            <th>Type / Method</th>
                            <th>Account</th>
                            <th>Role</th>
                            <th>Gym</th>
                            <th>IP / Device</th>
                            <th>Location</th>
                            <th>Risk</th>
                            <th>Failure reason</th>
                            <th aria-label="Actions" />
                        </tr>
                    </thead>
                    <tbody>
                        {rows.length === 0 ? (
                            <tr>
                                <td colSpan="11">
                                    <div className="la-table-empty">
                                        <h3>No login attempts found</h3>
                                        <p>{hasActiveFilters ? 'No attempts match the selected filters.' : 'No sign-in activity has been recorded yet.'}</p>
                                    </div>
                                </td>
                            </tr>
                        ) : rows.map((attempt) => (
                            <tr key={attempt.id}>
                                <td>
                                    <p className="la-cell-main">{attempt.when?.display ?? '—'}</p>
                                    <p className="la-cell-sub">{attempt.when?.human}</p>
                                </td>
                                <td>
                                    <span className={`la-badge is-status-${attempt.status}`}>{statusLabel(attempt.status)}</span>
                                </td>
                                <td>
                                    <p className="la-cell-main">{TYPE_LABELS[attempt.type] ?? attempt.type}</p>
                                    <p className="la-cell-sub">{METHOD_LABELS[attempt.method] ?? attempt.method}</p>
                                </td>
                                <td>
                                    <p className="la-cell-main">{attempt.account?.name ?? 'Unknown user'}</p>
                                    <p className="la-cell-sub">{attempt.account?.email ?? '—'}</p>
                                </td>
                                <td className="la-cell-plain">{attempt.role ?? '—'}</td>
                                <td className="la-cell-plain">{attempt.gym ?? '—'}</td>
                                <td>
                                    <p className="la-cell-main is-mono">{attempt.ip ?? '—'}</p>
                                    {attempt.isCurrentAdminIp ? <p className="la-cell-sub is-warn">Current admin IP</p> : null}
                                    <p className="la-cell-sub">
                                        {attempt.device ?? 'unknown'}
                                        {attempt.proxyType && attempt.proxyType !== 'direct' ? ` · ${attempt.proxyType}` : ''}
                                    </p>
                                </td>
                                <td className="la-cell-plain">{attempt.location ?? '—'}</td>
                                <td>
                                    <span className={`la-badge is-risk-${attempt.risk}`}>{RISK_LABELS[attempt.risk] ?? '—'}</span>
                                </td>
                                <td className="la-cell-reason">{attempt.failureReason ?? '—'}</td>
                                <td className="la-cell-actions">
                                    <a className="la-link" href={attempt.showUrl}>Details</a>
                                    {attempt.ip ? (
                                        <button
                                            type="button"
                                            className={`la-btn is-small${attempt.activeBlock ? '' : ' is-danger-ghost'}`}
                                            disabled={busyId !== null || (!attempt.activeBlock && attempt.isCurrentAdminIp)}
                                            title={!attempt.activeBlock && attempt.isCurrentAdminIp ? 'This is your current IP.' : undefined}
                                            onClick={() => toggleIp(attempt)}
                                        >
                                            {busyId === attempt.id
                                                ? 'Working…'
                                                : attempt.activeBlock ? 'Re-enable IP' : 'Disable IP'}
                                        </button>
                                    ) : null}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <div className="la-panel la-table-footer">
                <label className="la-rows-per-page">
                    Rows per page
                    <select
                        className="la-select"
                        value={pagination?.perPage ?? 25}
                        onChange={(event) => onPerPage(Number(event.target.value))}
                    >
                        {perPageOptions.map((option) => (
                            <option key={option} value={option}>{option}</option>
                        ))}
                    </select>
                </label>

                {lastPage > 1 ? (
                    <nav className="la-pagination" aria-label="Attempt results pages">
                        <button type="button" className="la-page-btn" disabled={page <= 1} onClick={() => onPage(page - 1)} aria-label="Previous page">
                            ‹
                        </button>
                        {windowPages.map((candidate, index) => {
                            const previous = windowPages[index - 1];
                            return (
                                <React.Fragment key={candidate}>
                                    {previous !== undefined && candidate - previous > 1 ? (
                                        <span className="la-page-gap">…</span>
                                    ) : null}
                                    <button
                                        type="button"
                                        className={`la-page-btn${candidate === page ? ' is-active' : ''}`}
                                        onClick={() => onPage(candidate)}
                                        aria-current={candidate === page ? 'page' : undefined}
                                    >
                                        {formatNumber(candidate)}
                                    </button>
                                </React.Fragment>
                            );
                        })}
                        <button type="button" className="la-page-btn" disabled={page >= lastPage} onClick={() => onPage(page + 1)} aria-label="Next page">
                            ›
                        </button>
                    </nav>
                ) : null}
            </div>
        </section>
    );
}
