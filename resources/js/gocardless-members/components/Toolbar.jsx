import React, { useEffect, useRef, useState } from 'react';
import { CalendarRange, ChevronDown, Download, ListFilter, RefreshCw, Search } from 'lucide-react';

const STATUS_OPTIONS = [
    { key: 'active', label: 'Active' },
    { key: 'pending', label: 'Pending' },
    { key: 'cancelled', label: 'Cancelled' },
    { key: 'failed', label: 'Failed, expired or blocked' },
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

const shortDate = (value) => {
    if (!value) {
        return null;
    }

    const date = new Date(`${value}T00:00:00`);
    if (Number.isNaN(date.getTime())) {
        return null;
    }

    return date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
};

function DateRange({ query, onApply }) {
    const { open, setOpen, wrapRef } = usePopover();
    const [from, setFrom] = useState(query.from ?? '');
    const [to, setTo] = useState(query.to ?? '');

    useEffect(() => {
        setFrom(query.from ?? '');
        setTo(query.to ?? '');
    }, [query.from, query.to]);

    const label = query.from || query.to
        ? `${shortDate(query.from) ?? 'Any'} – ${shortDate(query.to) ?? 'Any'}`
        : 'All billing dates';

    return (
        <div className="gcm-pop-wrap" ref={wrapRef}>
            <button type="button" className="gcm-button" aria-expanded={open} onClick={() => setOpen((value) => !value)}>
                <CalendarRange size={14} aria-hidden="true" />
                {label}
            </button>

            {open && (
                <div className="gcm-pop">
                    <p className="gcm-pop-title">Next billing between</p>
                    <div className="gcm-pop-row">
                        <label htmlFor="gcm-date-from">From</label>
                        <input id="gcm-date-from" type="date" value={from} onChange={(event) => setFrom(event.target.value)} />
                    </div>
                    <div className="gcm-pop-row">
                        <label htmlFor="gcm-date-to">To</label>
                        <input id="gcm-date-to" type="date" value={to} onChange={(event) => setTo(event.target.value)} />
                    </div>
                    <div className="gcm-pop-actions">
                        <button
                            type="button"
                            className="gcm-button"
                            onClick={() => {
                                setFrom('');
                                setTo('');
                                setOpen(false);
                                onApply({ from: null, to: null, page: 1 });
                            }}
                        >
                            Clear
                        </button>
                        <button
                            type="button"
                            className="gcm-button gcm-button-dark"
                            onClick={() => {
                                setOpen(false);
                                onApply({ from: from || null, to: to || null, page: 1 });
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
                    <p className="gcm-pop-title">Mandate status</p>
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

function BulkActions({ exportUrl, onRefresh }) {
    const { open, setOpen, wrapRef } = usePopover();

    return (
        <div className="gcm-pop-wrap" ref={wrapRef}>
            <button
                type="button"
                className="gcm-button gcm-button-dark"
                aria-haspopup="menu"
                aria-expanded={open}
                onClick={() => setOpen((value) => !value)}
            >
                Bulk actions
                <ChevronDown size={14} aria-hidden="true" />
            </button>

            {open && (
                <div className="gcm-menu" role="menu">
                    {exportUrl && (
                        <a role="menuitem" href={exportUrl} onClick={() => setOpen(false)}>
                            <Download size={14} aria-hidden="true" />
                            Export current view as CSV
                        </a>
                    )}
                    <button
                        type="button"
                        role="menuitem"
                        onClick={() => {
                            setOpen(false);
                            onRefresh();
                        }}
                    >
                        <RefreshCw size={14} aria-hidden="true" />
                        Refresh and re-sync
                    </button>
                </div>
            )}
        </div>
    );
}

export default function Toolbar({ tabs, query, searchText, onSearchText, onApply, exportUrl, onRefresh }) {
    return (
        <div className="gcm-toolbar">
            <div className="gcm-tabs" role="tablist" aria-label="Member filters">
                {tabs.map((tab) => (
                    <button
                        key={tab.key || 'all'}
                        type="button"
                        role="tab"
                        aria-selected={query.filter === tab.key}
                        className={`gcm-tab${query.filter === tab.key ? ' is-active' : ''}`}
                        onClick={() => onApply({ filter: tab.key, page: 1 })}
                    >
                        {tab.label}
                        <span className="gcm-tab-count" data-tone={tab.tone}>{tab.count}</span>
                    </button>
                ))}
            </div>

            <div className="gcm-tools">
                <div className="gcm-search">
                    <Search size={14} aria-hidden="true" />
                    <input
                        type="search"
                        value={searchText}
                        placeholder="Search member or email"
                        aria-label="Search member or email"
                        onChange={(event) => onSearchText(event.target.value)}
                    />
                </div>
                <DateRange query={query} onApply={onApply} />
                <StatusFilters query={query} onApply={onApply} />
                <BulkActions exportUrl={exportUrl} onRefresh={onRefresh} />
            </div>
        </div>
    );
}
