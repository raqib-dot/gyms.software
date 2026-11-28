import React, { useEffect, useRef, useState } from 'react';
import { AlertCircle, Inbox, Search, X } from 'lucide-react';

export function Badge({ tone = 'slate', children }) {
    return <span className={`aeq-badge tone-${tone}`}>{children}</span>;
}

export function StatGrid({ stats }) {
    if (stats.length === 0) {
        return null;
    }

    return (
        <div className="aeq-stats">
            {stats.map((stat) => (
                <article className={`aeq-stat tone-${stat.tone || 'slate'}`} key={stat.key}>
                    <p className="aeq-stat-label">{stat.label}</p>
                    <p className="aeq-stat-value">{stat.value}</p>
                    <p className="aeq-stat-sub">{stat.sub}</p>
                </article>
            ))}
        </div>
    );
}

function Select({ label, value, onChange, options, allLabel }) {
    return (
        <label className="aeq-select-field">
            <span>{label}</span>
            <select value={value} onChange={(event) => onChange(event.target.value)}>
                <option value="">{allLabel}</option>
                {options.map((option) => (
                    <option key={option.value} value={option.value}>
                        {option.label}
                    </option>
                ))}
            </select>
        </label>
    );
}

export function FiltersBar({ filters, options, hasFilters, onApply, onReset }) {
    const [draft, setDraft] = useState(filters);

    useEffect(() => setDraft(filters), [filters]);

    const submit = (event) => {
        event.preventDefault();
        onApply({ ...draft, page: 1 });
    };

    const setField = (field) => (value) => setDraft((current) => ({ ...current, [field]: value }));

    return (
        <form className="aeq-filters" onSubmit={submit}>
            <label className="aeq-search">
                <Search size={16} aria-hidden="true" />
                <input
                    type="search"
                    value={draft.search}
                    onChange={(event) => setField('search')(event.target.value)}
                    placeholder="Search by name, email, gym, reference or message"
                    aria-label="Search enquiries"
                />
            </label>

            <Select
                label="Status"
                allLabel="Any status"
                value={draft.status}
                onChange={setField('status')}
                options={options.statuses || []}
            />
            <Select
                label="Topic"
                allLabel="Any topic"
                value={draft.topic}
                onChange={setField('topic')}
                options={options.topics || []}
            />
            <Select
                label="Priority"
                allLabel="Any priority"
                value={draft.priority}
                onChange={setField('priority')}
                options={options.priorities || []}
            />
            <Select
                label="Assigned to"
                allLabel="Anyone"
                value={draft.assignee}
                onChange={setField('assignee')}
                options={options.assignees || []}
            />

            <label className="aeq-select-field">
                <span>From</span>
                <input type="date" value={draft.from} onChange={(event) => setField('from')(event.target.value)} />
            </label>
            <label className="aeq-select-field">
                <span>To</span>
                <input type="date" value={draft.to} onChange={(event) => setField('to')(event.target.value)} />
            </label>

            <div className="aeq-filter-actions">
                <button type="submit" className="aeq-btn aeq-btn-primary">
                    Apply
                </button>
                <button
                    type="button"
                    className={`aeq-btn aeq-btn-ghost${hasFilters ? ' is-active' : ''}`}
                    onClick={onReset}
                    disabled={!hasFilters}
                >
                    Clear
                </button>
            </div>
        </form>
    );
}

export function BulkBar({ count, assignees, onClear, onStatus, onAssign }) {
    if (count === 0) {
        return null;
    }

    return (
        <div className="aeq-bulk" role="region" aria-label="Bulk actions">
            <strong>{count === 1 ? '1 enquiry selected' : `${count} enquiries selected`}</strong>
            <button type="button" className="aeq-btn aeq-btn-ghost" onClick={() => onStatus('open')}>
                Mark in progress
            </button>
            <button type="button" className="aeq-btn aeq-btn-ghost" onClick={() => onStatus('closed')}>
                Close
            </button>
            <label className="aeq-select-field aeq-bulk-assign">
                <span>Assign to</span>
                <select
                    value=""
                    onChange={(event) => {
                        const { value } = event.target;

                        if (value !== '') {
                            onAssign(value === 'unassigned' ? null : Number(value));
                        }
                    }}
                >
                    <option value="">Choose...</option>
                    {assignees.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </select>
            </label>
            <button type="button" className="aeq-link-btn" onClick={onClear}>
                Clear selection
            </button>
        </div>
    );
}

function pageNumbers(current, last) {
    if (last <= 7) {
        return Array.from({ length: last }, (_, index) => index + 1);
    }

    const pages = new Set([1, last, current, current - 1, current + 1]);

    return [...pages].filter((page) => page >= 1 && page <= last).sort((a, b) => a - b);
}

export function EnquiriesTable({
    enquiries,
    pagination,
    perPageOptions,
    selected,
    activeId,
    isLoading,
    hasFilters,
    onToggleRow,
    onToggleAll,
    onOpen,
    onPage,
    onPerPage,
    onResetFilters,
}) {
    const selectAllRef = useRef(null);
    const allSelected = enquiries.length > 0 && selected.size === enquiries.length;

    useEffect(() => {
        if (selectAllRef.current) {
            selectAllRef.current.indeterminate = selected.size > 0 && !allSelected;
        }
    }, [allSelected, selected.size]);

    const lastPage = Number(pagination.lastPage || 1);
    const currentPage = Number(pagination.page || 1);

    return (
        <section className="aeq-panel" aria-busy={isLoading ? 'true' : 'false'}>
            <div className="aeq-panel-head">
                <h2>All enquiries</h2>
                <span className="aeq-count">{pagination.total || 0}</span>
                {isLoading && <span className="aeq-refetch">Refreshing</span>}
            </div>

            <div className="aeq-table-wrap">
                <table className="aeq-table">
                    <thead>
                        <tr>
                            <th scope="col" className="aeq-col-check">
                                <input
                                    ref={selectAllRef}
                                    type="checkbox"
                                    checked={allSelected}
                                    onChange={onToggleAll}
                                    aria-label="Select every enquiry on this page"
                                />
                            </th>
                            <th scope="col">Reference</th>
                            <th scope="col">From</th>
                            <th scope="col">Message</th>
                            <th scope="col">Topic</th>
                            <th scope="col">Status</th>
                            <th scope="col">Assigned</th>
                            <th scope="col">Received</th>
                        </tr>
                    </thead>
                    <tbody>
                        {enquiries.length === 0 && (
                            <tr>
                                <td colSpan={8}>
                                    <div className="aeq-empty">
                                        <Inbox size={30} aria-hidden="true" />
                                        <p>{hasFilters ? 'No enquiries match these filters.' : 'No enquiries yet.'}</p>
                                        {hasFilters ? (
                                            <button type="button" className="aeq-link-btn" onClick={onResetFilters}>
                                                Clear the filters
                                            </button>
                                        ) : (
                                            <span>Messages sent through the contact page land here.</span>
                                        )}
                                    </div>
                                </td>
                            </tr>
                        )}

                        {enquiries.map((row) => (
                            <tr
                                key={row.id}
                                className={`${row.id === activeId ? 'is-active' : ''} ${
                                    row.awaitingReply ? 'is-waiting' : ''
                                }`.trim()}
                            >
                                <td className="aeq-col-check">
                                    <input
                                        type="checkbox"
                                        checked={selected.has(row.id)}
                                        onChange={() => onToggleRow(row.id)}
                                        aria-label={`Select ${row.reference}`}
                                    />
                                </td>
                                <td>
                                    <button type="button" className="aeq-ref" onClick={() => onOpen(row.id)}>
                                        {row.reference}
                                    </button>
                                    {row.priority.value !== 'normal' && (
                                        <Badge tone={row.priority.tone}>{row.priority.label}</Badge>
                                    )}
                                </td>
                                <td>
                                    <div className="aeq-person">
                                        <span className="aeq-avatar" aria-hidden="true">
                                            {row.initials}
                                        </span>
                                        <span className="aeq-person-text">
                                            <strong>{row.name}</strong>
                                            <small>{row.gymName || row.email}</small>
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <button type="button" className="aeq-preview" onClick={() => onOpen(row.id)}>
                                        {row.preview ||
                                            (row.topic.value === 'registration_waitlist'
                                                ? 'Wants an email when registration opens.'
                                                : 'No message. They only picked a topic.')}
                                    </button>
                                    {row.repliesCount > 0 && (
                                        <small className="aeq-replies">
                                            {row.repliesCount === 1 ? '1 reply sent' : `${row.repliesCount} replies sent`}
                                        </small>
                                    )}
                                </td>
                                <td>{row.topic.label}</td>
                                <td>
                                    <Badge tone={row.status.tone}>{row.status.label}</Badge>
                                    {row.awaitingReply && <Badge tone="blue">Waiting on us</Badge>}
                                </td>
                                <td>
                                    {row.assignee.assigned ? (
                                        <span className="aeq-assignee">{row.assignee.name}</span>
                                    ) : (
                                        <span className="aeq-unassigned">Unassigned</span>
                                    )}
                                </td>
                                <td>
                                    <span title={row.createdAbsolute}>{row.createdRelative}</span>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <div className="aeq-table-foot">
                <p>
                    Showing {pagination.from || 0} to {pagination.to || 0} of {pagination.total || 0}
                </p>

                {lastPage > 1 && (
                    <nav className="aeq-pager" aria-label="Pagination">
                        <button
                            type="button"
                            className="aeq-page"
                            onClick={() => onPage(currentPage - 1)}
                            disabled={currentPage <= 1}
                        >
                            Previous
                        </button>
                        {pageNumbers(currentPage, lastPage).map((page) => (
                            <button
                                type="button"
                                key={page}
                                className={`aeq-page${page === currentPage ? ' is-current' : ''}`}
                                onClick={() => onPage(page)}
                                aria-current={page === currentPage ? 'page' : undefined}
                            >
                                {page}
                            </button>
                        ))}
                        <button
                            type="button"
                            className="aeq-page"
                            onClick={() => onPage(currentPage + 1)}
                            disabled={currentPage >= lastPage}
                        >
                            Next
                        </button>
                    </nav>
                )}

                <label className="aeq-select-field aeq-rows">
                    <span>Rows</span>
                    <select value={pagination.perPage} onChange={(event) => onPerPage(Number(event.target.value))}>
                        {perPageOptions.map((option) => (
                            <option key={option} value={option}>
                                {option}
                            </option>
                        ))}
                    </select>
                </label>
            </div>
        </section>
    );
}

export function ErrorState({ message, onRetry }) {
    return (
        <div className="aeq-error" role="alert">
            <AlertCircle size={18} aria-hidden="true" />
            <p>{message}</p>
            {onRetry && (
                <button type="button" className="aeq-btn aeq-btn-ghost" onClick={onRetry}>
                    Try again
                </button>
            )}
        </div>
    );
}

export function Toast({ toast, onDismiss }) {
    if (!toast) {
        return null;
    }

    return (
        <div className={`aeq-toast tone-${toast.tone}`} role="status">
            <p>{toast.message}</p>
            <button type="button" onClick={onDismiss} aria-label="Dismiss">
                <X size={14} aria-hidden="true" />
            </button>
        </div>
    );
}
