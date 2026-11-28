import React, { useMemo, useState } from 'react';
import { ExternalLink, Search } from 'lucide-react';
import {
    cardBrandLabel,
    formatDate,
    formatDateTime,
    formatMoney,
    statusLabel,
    statusTone,
} from '../shared.js';

const PAGE_SIZES = [10, 25, 50];

function StatusBadge({ status }) {
    return <span className={`pbx-badge is-${statusTone(status)}`}>{statusLabel(status)}</span>;
}

function PaymentMethodCell({ method }) {
    if (!method || method.kind === 'none') {
        return <span className="pbx-muted">Unavailable</span>;
    }
    if (method.kind === 'card') {
        return (
            <span className="pbx-pm">
                <span className="pbx-pm-brand">{cardBrandLabel(method.brand)}</span>
                <span className="pbx-pm-last4">•••• {method.last4}</span>
                {method.expMonth && method.expYear ? (
                    <span className="pbx-pm-exp">
                        Exp {String(method.expMonth).padStart(2, '0')}/{String(method.expYear).slice(-2)}
                    </span>
                ) : null}
            </span>
        );
    }
    return <span className="pbx-muted">{method.label || 'Unavailable'}</span>;
}

function GymCell({ name, domain, url }) {
    return (
        <span className="pbx-gym">
            <span className="pbx-gym-avatar" aria-hidden="true">{(name || '?').charAt(0).toUpperCase()}</span>
            <span className="pbx-gym-text">
                {url ? <a href={url} className="pbx-gym-name">{name}</a> : <span className="pbx-gym-name">{name}</span>}
                {domain ? <span className="pbx-gym-domain">{domain}</span> : null}
            </span>
        </span>
    );
}

function NextPaymentCell({ row }) {
    const days = row.daysUntilDue;
    let note = null;
    if (typeof days === 'number') {
        if (days < 0) {
            note = <span className="pbx-due-note is-overdue">Overdue {Math.abs(days)} {Math.abs(days) === 1 ? 'day' : 'days'}</span>;
        } else if (days === 0) {
            note = <span className="pbx-due-note is-soon">Due today</span>;
        } else if (days <= 14) {
            note = <span className="pbx-due-note is-soon">in {days} {days === 1 ? 'day' : 'days'}</span>;
        }
    }
    return (
        <span className="pbx-stack">
            <span>{formatDate(row.nextPaymentDate)}</span>
            {note}
        </span>
    );
}

function Pagination({ page, pageCount, pageSize, onPage, onPageSize, total }) {
    return (
        <div className="pbx-pagination">
            <span className="pbx-pagination-info">
                {total === 0 ? 'No results' : `Showing ${Math.min((page - 1) * pageSize + 1, total)}–${Math.min(page * pageSize, total)} of ${total}`}
            </span>
            <div className="pbx-pagination-controls">
                <button type="button" className="pbx-page-btn" disabled={page <= 1} onClick={() => onPage(page - 1)} aria-label="Previous page">‹</button>
                <span className="pbx-page-current">{page}</span>
                <button type="button" className="pbx-page-btn" disabled={page >= pageCount} onClick={() => onPage(page + 1)} aria-label="Next page">›</button>
                <select
                    className="pbx-select pbx-page-size"
                    value={pageSize}
                    onChange={(event) => onPageSize(Number(event.target.value))}
                    aria-label="Rows per page"
                >
                    {PAGE_SIZES.map((size) => <option key={size} value={size}>{size} / page</option>)}
                </select>
            </div>
        </div>
    );
}

export default function WorkspaceTabs({ subscriptions, failedPayments, invoices, planNames }) {
    const dueRows = useMemo(
        () => subscriptions.filter((row) => row.isPastDue || row.isDueSoon),
        [subscriptions],
    );
    const activeRows = useMemo(
        () => subscriptions.filter((row) => ['active', 'trial', 'active_trial', 'trialing'].includes(row.status)),
        [subscriptions],
    );
    const pastDueRows = useMemo(
        () => subscriptions.filter((row) => row.isPastDue),
        [subscriptions],
    );

    const tabs = [
        { key: 'due', label: 'Due Payments', count: dueRows.length, kind: 'subscriptions' },
        { key: 'active', label: 'Active Subscriptions', count: null, kind: 'subscriptions' },
        { key: 'past_due', label: 'Past Due', count: pastDueRows.length, kind: 'subscriptions' },
        { key: 'failed', label: 'Failed Payments', count: failedPayments.length, kind: 'failed' },
        { key: 'invoices', label: 'Invoices', count: null, kind: 'invoices' },
    ];

    const [tab, setTab] = useState('due');
    const [search, setSearch] = useState('');
    const [plan, setPlan] = useState('');
    const [status, setStatus] = useState('');
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(10);

    const currentTab = tabs.find((entry) => entry.key === tab) || tabs[0];

    const baseRows = useMemo(() => {
        switch (tab) {
            case 'due': return dueRows;
            case 'active': return activeRows;
            case 'past_due': return pastDueRows;
            case 'failed': return failedPayments;
            case 'invoices': return invoices;
            default: return [];
        }
    }, [tab, dueRows, activeRows, pastDueRows, failedPayments, invoices]);

    const statusOptions = useMemo(
        () => [...new Set(baseRows.map((row) => row.status).filter(Boolean))],
        [baseRows],
    );

    const filteredRows = useMemo(() => {
        const query = search.trim().toLowerCase();
        return baseRows.filter((row) => {
            if (query !== '') {
                const haystack = [row.gymName, row.gymDomain, row.planName, row.number, row.invoiceId]
                    .filter(Boolean)
                    .join(' ')
                    .toLowerCase();
                if (!haystack.includes(query)) {
                    return false;
                }
            }
            if (plan !== '' && row.planName !== plan) {
                return false;
            }
            if (status !== '' && row.status !== status) {
                return false;
            }
            return true;
        });
    }, [baseRows, search, plan, status]);

    const pageCount = Math.max(1, Math.ceil(filteredRows.length / pageSize));
    const safePage = Math.min(page, pageCount);
    const pageRows = filteredRows.slice((safePage - 1) * pageSize, safePage * pageSize);

    const selectTab = (key) => {
        setTab(key);
        setPage(1);
        setStatus('');
    };

    const emptyText = {
        due: 'No payments due in the next 14 days.',
        active: 'No active subscriptions found.',
        past_due: 'No past due subscriptions.',
        failed: 'No failed payment attempts logged.',
        invoices: 'No Stripe invoices found in the last 30 days.',
    }[tab];

    return (
        <section className="pbx-card pbx-workspace" aria-label="Billing records">
            <div className="pbx-tabs" role="tablist">
                {tabs.map((entry) => (
                    <button
                        key={entry.key}
                        type="button"
                        role="tab"
                        aria-selected={tab === entry.key}
                        className={`pbx-tab${tab === entry.key ? ' is-active' : ''}`}
                        onClick={() => selectTab(entry.key)}
                    >
                        {entry.label}
                        {typeof entry.count === 'number' && entry.count > 0 ? (
                            <span className="pbx-tab-count">{entry.count}</span>
                        ) : null}
                    </button>
                ))}
            </div>

            <div className="pbx-filter-bar">
                <label className="pbx-search">
                    <Search size={14} aria-hidden="true" />
                    <input
                        type="search"
                        placeholder="Search by gym name, domain, or invoice…"
                        value={search}
                        onChange={(event) => { setSearch(event.target.value); setPage(1); }}
                        aria-label="Search records"
                    />
                </label>
                {currentTab.kind === 'subscriptions' ? (
                    <select
                        className="pbx-select"
                        value={plan}
                        onChange={(event) => { setPlan(event.target.value); setPage(1); }}
                        aria-label="Filter by plan"
                    >
                        <option value="">All Plans</option>
                        {planNames.map((name) => <option key={name} value={name}>{name}</option>)}
                    </select>
                ) : null}
                {statusOptions.length > 1 ? (
                    <select
                        className="pbx-select"
                        value={status}
                        onChange={(event) => { setStatus(event.target.value); setPage(1); }}
                        aria-label="Filter by status"
                    >
                        <option value="">All Statuses</option>
                        {statusOptions.map((option) => <option key={option} value={option}>{statusLabel(option)}</option>)}
                    </select>
                ) : null}
            </div>

            <div className="pbx-table-wrap">
                {currentTab.kind === 'subscriptions' ? (
                    <table className="pbx-table">
                        <thead>
                            <tr>
                                <th>Gym</th>
                                <th>Plan</th>
                                <th>Renewal Date</th>
                                <th>Next Payment</th>
                                <th>Amount Due</th>
                                <th>Status</th>
                                <th>Payment Method</th>
                                <th className="pbx-th-actions"><span className="sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {pageRows.length === 0 ? (
                                <tr><td colSpan={8} className="pbx-empty-cell">{emptyText}</td></tr>
                            ) : pageRows.map((row) => (
                                <tr key={`${row.gymId}-${row.status}`}>
                                    <td><GymCell name={row.gymName} domain={row.gymDomain} url={row.gymUrl} /></td>
                                    <td>
                                        <span className="pbx-stack">
                                            <span>{row.planName}</span>
                                            {row.billingPeriod ? <span className="pbx-plan-period">{row.billingPeriod}</span> : null}
                                        </span>
                                    </td>
                                    <td>{formatDate(row.renewalDate)}</td>
                                    <td><NextPaymentCell row={row} /></td>
                                    <td>
                                        <span className="pbx-stack">
                                            <span className="pbx-amount">{formatMoney(row.amountDueMinor, row.currency)}</span>
                                            <span className="pbx-muted">{row.currency}</span>
                                        </span>
                                    </td>
                                    <td><StatusBadge status={row.status} /></td>
                                    <td><PaymentMethodCell method={row.paymentMethod} /></td>
                                    <td className="pbx-td-actions">
                                        <a href={row.gymUrl} className="pbx-btn-view">View</a>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                ) : null}

                {currentTab.kind === 'failed' ? (
                    <table className="pbx-table">
                        <thead>
                            <tr>
                                <th>When</th>
                                <th>Gym</th>
                                <th>Invoice</th>
                                <th>Amount</th>
                                <th>Payment Method</th>
                                <th>Failure</th>
                            </tr>
                        </thead>
                        <tbody>
                            {pageRows.length === 0 ? (
                                <tr><td colSpan={6} className="pbx-empty-cell">{emptyText}</td></tr>
                            ) : pageRows.map((row) => (
                                <tr key={row.id}>
                                    <td>{formatDateTime(row.occurredAt)}</td>
                                    <td><GymCell name={row.gymName} url={row.gymUrl} /></td>
                                    <td><span className="pbx-mono">{row.invoiceId || 'N/A'}</span></td>
                                    <td><span className="pbx-amount">{formatMoney(row.amountMinor, row.currency)}</span></td>
                                    <td>{row.paymentMethod || <span className="pbx-muted">Unavailable</span>}</td>
                                    <td>
                                        <span className="pbx-stack">
                                            <span className="pbx-failure-code">{row.failureCode || 'payment_failed'}</span>
                                            {row.failureMessage ? <span className="pbx-muted pbx-failure-msg">{row.failureMessage}</span> : null}
                                        </span>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                ) : null}

                {currentTab.kind === 'invoices' ? (
                    <table className="pbx-table">
                        <thead>
                            <tr>
                                <th>Invoice</th>
                                <th>Gym</th>
                                <th>Date</th>
                                <th>Amount</th>
                                <th>Status</th>
                                <th className="pbx-th-actions"><span className="sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {pageRows.length === 0 ? (
                                <tr><td colSpan={6} className="pbx-empty-cell">{emptyText}</td></tr>
                            ) : pageRows.map((row) => (
                                <tr key={row.id}>
                                    <td><span className="pbx-mono">{row.number}</span></td>
                                    <td><GymCell name={row.gymName} /></td>
                                    <td>{formatDate(row.createdAt)}</td>
                                    <td><span className="pbx-amount">{formatMoney(row.amountMinor, row.currency)}</span></td>
                                    <td><StatusBadge status={row.status} /></td>
                                    <td className="pbx-td-actions">
                                        {row.hostedUrl ? (
                                            <a href={row.hostedUrl} target="_blank" rel="noreferrer" className="pbx-btn-view">
                                                Open <ExternalLink size={12} aria-hidden="true" />
                                            </a>
                                        ) : null}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                ) : null}
            </div>

            <Pagination
                page={safePage}
                pageCount={pageCount}
                pageSize={pageSize}
                total={filteredRows.length}
                onPage={setPage}
                onPageSize={(size) => { setPageSize(size); setPage(1); }}
            />
        </section>
    );
}
