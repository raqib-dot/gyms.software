import React, { useEffect, useMemo, useRef, useState } from 'react';
import { CalendarRange, Download, ListFilter, RefreshCw, Search } from 'lucide-react';

const STATUS_OPTIONS = [
    { key: 'succeeded', label: 'Succeeded' },
    { key: 'pending', label: 'Pending' },
    { key: 'failed', label: 'Failed' },
    { key: 'refunded', label: 'Refunded' },
];

const RANGE_OPTIONS = [
    { key: '3m', label: 'Last 3 months' },
    { key: '12m', label: 'Last 12 months' },
    { key: 'all', label: 'All time' },
];

/** Closes the popover on outside click or Escape. */
function usePopover() {
    const [open, setOpen] = useState(false);
    const wrapRef = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const handlePointerDown = (event) => {
            if (!wrapRef.current?.contains(event.target)) {
                setOpen(false);
            }
        };
        const handleKeyDown = (event) => {
            if (event.key === 'Escape') {
                setOpen(false);
            }
        };

        document.addEventListener('mousedown', handlePointerDown);
        document.addEventListener('keydown', handleKeyDown);

        return () => {
            document.removeEventListener('mousedown', handlePointerDown);
            document.removeEventListener('keydown', handleKeyDown);
        };
    }, [open]);

    return { open, setOpen, wrapRef };
}

function RangeMenu({ query, onApply }) {
    const { open, setOpen, wrapRef } = usePopover();
    const current = RANGE_OPTIONS.find((option) => option.key === query.range) ?? RANGE_OPTIONS[1];

    return (
        <div className="gcm-pop-wrap" ref={wrapRef}>
            <button type="button" className="gcm-button" aria-expanded={open} onClick={() => setOpen((value) => !value)}>
                <CalendarRange size={14} aria-hidden="true" />
                {current.label}
            </button>

            {open && (
                <div className="gcm-menu" role="menu">
                    {RANGE_OPTIONS.map((option) => (
                        <button
                            key={option.key}
                            type="button"
                            role="menuitem"
                            onClick={() => {
                                setOpen(false);
                                onApply({ range: option.key, page: 1 });
                            }}
                        >
                            {option.label}
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}

function StatusFilters({ query, onApply }) {
    const { open, setOpen, wrapRef } = usePopover();
    const [selected, setSelected] = useState(query.statuses ?? []);

    useEffect(() => {
        setSelected(query.statuses ?? []);
    }, [query.statuses]);

    const toggle = (key) => {
        setSelected((current) => (
            current.includes(key) ? current.filter((value) => value !== key) : [...current, key]
        ));
    };

    const activeCount = query.statuses?.length ?? 0;

    return (
        <div className="gcm-pop-wrap" ref={wrapRef}>
            <button type="button" className="gcm-button" aria-expanded={open} onClick={() => setOpen((value) => !value)}>
                <ListFilter size={14} aria-hidden="true" />
                Filters
                {activeCount > 0 && <span className="gcm-tab-count" data-tone="info">{activeCount}</span>}
            </button>

            {open && (
                <div className="gcm-pop">
                    <p className="gcm-pop-title">Payment status</p>
                    {STATUS_OPTIONS.map((option) => (
                        <label className="gcm-check" key={option.key}>
                            <input
                                type="checkbox"
                                checked={selected.includes(option.key)}
                                onChange={() => toggle(option.key)}
                            />
                            {option.label}
                        </label>
                    ))}
                    <div className="gcm-pop-actions">
                        <button
                            type="button"
                            className="gcm-button"
                            onClick={() => {
                                setSelected([]);
                                setOpen(false);
                                onApply({ statuses: [], page: 1 });
                            }}
                        >
                            Clear
                        </button>
                        <button
                            type="button"
                            className="gcm-button gcm-button-dark"
                            onClick={() => {
                                setOpen(false);
                                onApply({ statuses: selected, page: 1 });
                            }}
                        >
                            Apply
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}

export default function PaymentsPanel({ payments, query, loading, exportRoute, onApply, onRefresh }) {
    const [searchText, setSearchText] = useState(query.search ?? '');
    const searchBooted = useRef(false);

    // Debounced search so we do not hit the server on every keystroke.
    useEffect(() => {
        if (!searchBooted.current) {
            searchBooted.current = true;
            return undefined;
        }

        const timer = window.setTimeout(() => {
            onApply({ search: searchText.trim(), page: 1 });
        }, 400);

        return () => window.clearTimeout(timer);
    }, [searchText]); // eslint-disable-line react-hooks/exhaustive-deps

    const exportUrl = useMemo(() => {
        const params = new URLSearchParams();
        if (query.search) params.set('search', query.search);
        if (query.range && query.range !== '12m') params.set('range', query.range);
        if (query.statuses?.length) params.set('statuses', query.statuses.join(','));

        const suffix = params.toString();
        return suffix ? `${exportRoute}?${suffix}` : exportRoute;
    }, [exportRoute, query]);

    const { rows, pagination } = payments;

    return (
        <div className="gcm-panel" id="gcs-payments">
            <div className="gcm-toolbar">
                <h2 className="gcs-panel-title">Recent GoCardless payments</h2>

                <div className="gcm-tools">
                    <div className="gcm-search">
                        <Search size={14} aria-hidden="true" />
                        <input
                            type="search"
                            value={searchText}
                            placeholder="Search payments"
                            aria-label="Search payments by reference"
                            onChange={(event) => setSearchText(event.target.value)}
                        />
                    </div>
                    <RangeMenu query={query} onApply={onApply} />
                    <StatusFilters query={query} onApply={onApply} />
                    <a className="gcm-button" href={exportUrl}>
                        <Download size={14} aria-hidden="true" />
                        Export
                    </a>
                    <button type="button" className="gcm-button" onClick={onRefresh} aria-label="Refresh and re-sync">
                        <RefreshCw size={14} aria-hidden="true" />
                    </button>
                </div>
            </div>

            <div className="gcm-table-scroll">
                <table className={`gcm-table gcs-table${loading ? ' is-loading' : ''}`}>
                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Processed</th>
                            <th>Method</th>
                            <th className="gcs-th-action">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.length === 0 && (
                            <tr>
                                <td colSpan={6}>
                                    <div className="gcm-empty">
                                        <strong>No payments found</strong>
                                        {query.search || query.statuses?.length || query.range !== 'all'
                                            ? 'Try a wider date range or clear the filters.'
                                            : 'No GoCardless payments have been recorded for this member yet.'}
                                    </div>
                                </td>
                            </tr>
                        )}
                        {rows.map((row) => (
                            <tr key={row.id}>
                                <td className="gcs-ref">{row.reference}</td>
                                <td>
                                    <p className="gcm-cell-main">{row.amount}</p>
                                    {row.amount_note && <p className="gcm-cell-sub">{row.amount_note}</p>}
                                </td>
                                <td>
                                    <span className="gcm-badge" data-tone={row.status.tone}>{row.status.label}</span>
                                    {row.gocardless_status && (
                                        <p className="gcm-cell-sub gcs-provider-status" title="Status at GoCardless">
                                            GoCardless:{' '}
                                            <span className="gcm-chip" data-tone={row.gocardless_status.tone}>
                                                {row.gocardless_status.label}
                                            </span>
                                        </p>
                                    )}
                                    {row.instalment_schedule_id && (
                                        <p className="gcm-cell-sub">Instalment plan</p>
                                    )}
                                </td>
                                <td>{row.processed}</td>
                                <td>{row.method}</td>
                                <td className="gcs-td-action">
                                    <a className="gcm-row-button" href={row.url}>View payment</a>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <div className="gcm-pager">
                <span>
                    {pagination.total > 0
                        ? `Showing ${pagination.from} to ${pagination.to} of ${pagination.total} payments`
                        : 'No payments to show'}
                </span>
                <div className="gcs-pager-tools">
                    <div className="gcm-pager-buttons">
                        <button
                            type="button"
                            className="gcm-button"
                            aria-label="Previous page"
                            disabled={loading || pagination.page <= 1}
                            onClick={() => onApply({ page: query.page - 1 })}
                        >
                            ‹
                        </button>
                        <span className="gcs-page-current">{pagination.page}</span>
                        <button
                            type="button"
                            className="gcm-button"
                            aria-label="Next page"
                            disabled={loading || pagination.page >= pagination.last_page}
                            onClick={() => onApply({ page: query.page + 1 })}
                        >
                            ›
                        </button>
                    </div>
                    <select
                        className="gcs-per-page"
                        value={pagination.per_page}
                        aria-label="Payments per page"
                        onChange={(event) => onApply({ per_page: Number(event.target.value), page: 1 })}
                    >
                        {(pagination.per_page_options ?? [10, 25, 50]).map((option) => (
                            <option key={option} value={option}>{option} per page</option>
                        ))}
                    </select>
                </div>
            </div>
        </div>
    );
}
