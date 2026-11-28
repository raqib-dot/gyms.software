import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
    ArrowDown,
    ArrowUp,
    Calendar,
    ChevronLeft,
    ChevronRight,
    Clock,
    RefreshCw,
    Search,
    X,
} from 'lucide-react';
import { formatNumber } from '../formatters';

const ENTRY_START = /^\[(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})[^\]]*\]\s+[\w-]+\.(\w+):/;

const DEFAULT_FROM = '00:00:00';
const DEFAULT_TO = '23:59:59';

/**
 * Group raw log lines into entries so filters keep stack traces attached
 * to the entry that produced them.
 */
const groupLines = (content) => {
    const entries = [];
    let current = null;

    content.split('\n').forEach((text, index) => {
        const match = ENTRY_START.exec(text);
        if (match) {
            current = { date: match[1], time: match[2], level: match[3].toLowerCase(), lines: [] };
            entries.push(current);
        } else if (current === null) {
            current = { date: null, time: null, level: null, lines: [] };
            entries.push(current);
        }
        current.lines.push({ no: index + 1, text });
    });

    return entries;
};

function Pager({ page, lastPage, onPage }) {
    const pages = [];
    for (let i = 1; i <= lastPage; i++) {
        if (i <= 3 || i === lastPage || Math.abs(i - page) <= 1) {
            pages.push(i);
        } else if (pages[pages.length - 1] !== '…') {
            pages.push('…');
        }
    }

    return (
        <div className="aer-pager">
            <button type="button" className="aer-page-btn" disabled={page <= 1} onClick={() => onPage(page - 1)} aria-label="Previous page">
                <ChevronLeft size={14} aria-hidden="true" />
            </button>
            {pages.map((item, index) => (item === '…' ? (
                <span key={`gap-${index}`} className="aer-page-gap">…</span>
            ) : (
                <button
                    key={item}
                    type="button"
                    className={`aer-page-btn${item === page ? ' is-active' : ''}`}
                    onClick={() => onPage(item)}
                >
                    {formatNumber(item)}
                </button>
            )))}
            <button type="button" className="aer-page-btn" disabled={page >= lastPage} onClick={() => onPage(page + 1)} aria-label="Next page">
                <ChevronRight size={14} aria-hidden="true" />
            </button>
        </div>
    );
}

export default function LogViewer({ file, state, linesPerPage, onLinesPerPage, onRefresh }) {
    const [date, setDate] = useState('');
    const [timeFrom, setTimeFrom] = useState(DEFAULT_FROM);
    const [timeTo, setTimeTo] = useState(DEFAULT_TO);
    const [level, setLevel] = useState('all');
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [goTo, setGoTo] = useState('');
    const bodyRef = useRef(null);
    const scrollIntentRef = useRef(null);

    // Reset filters and paging whenever a different file is loaded.
    useEffect(() => {
        setDate('');
        setTimeFrom(DEFAULT_FROM);
        setTimeTo(DEFAULT_TO);
        setLevel('all');
        setSearch('');
        setPage(1);
        setGoTo('');
    }, [file]);

    const entries = useMemo(() => groupLines(state.content ?? ''), [state.content]);

    const filtersActive = date !== '' || timeFrom !== DEFAULT_FROM || timeTo !== DEFAULT_TO || level !== 'all' || search.trim() !== '';

    const lines = useMemo(() => {
        const term = search.trim().toLowerCase();

        const kept = entries.filter((entry) => {
            if (!filtersActive) {
                return true;
            }
            // Preamble lines (before the first timestamped entry) match no filters.
            if (entry.date === null) {
                return false;
            }
            if (date !== '' && entry.date !== date) {
                return false;
            }
            if (entry.time < timeFrom || entry.time > timeTo) {
                return false;
            }
            if (level !== 'all' && entry.level !== level) {
                return false;
            }
            if (term !== '' && !entry.lines.some((line) => line.text.toLowerCase().includes(term))) {
                return false;
            }
            return true;
        });

        const flattened = kept.flatMap((entry) => entry.lines);
        // Drop a trailing blank line left by the final newline of the file.
        if (flattened.length > 0 && flattened[flattened.length - 1].text === '') {
            flattened.pop();
        }
        return flattened;
    }, [entries, filtersActive, date, timeFrom, timeTo, level, search]);

    const lastPage = Math.max(1, Math.ceil(lines.length / linesPerPage));
    const safePage = Math.min(page, lastPage);
    const pageLines = lines.slice((safePage - 1) * linesPerPage, safePage * linesPerPage);
    const showingFrom = lines.length === 0 ? 0 : (safePage - 1) * linesPerPage + 1;
    const showingTo = Math.min(lines.length, safePage * linesPerPage);

    // Apply Bottom/Top scroll intent after the target page renders.
    useEffect(() => {
        if (scrollIntentRef.current && bodyRef.current) {
            bodyRef.current.scrollTop = scrollIntentRef.current === 'bottom' ? bodyRef.current.scrollHeight : 0;
            scrollIntentRef.current = null;
        }
    });

    const goBottom = () => {
        scrollIntentRef.current = 'bottom';
        setPage(lastPage);
    };

    const goTop = () => {
        scrollIntentRef.current = 'top';
        setPage(1);
    };

    const jumpToLine = () => {
        const target = Number(goTo);
        if (!Number.isFinite(target) || target < 1) {
            return;
        }
        const index = lines.findIndex((line) => line.no >= target);
        setPage(index === -1 ? lastPage : Math.floor(index / linesPerPage) + 1);
    };

    const clearFilters = () => {
        setDate('');
        setTimeFrom(DEFAULT_FROM);
        setTimeTo(DEFAULT_TO);
        setLevel('all');
        setSearch('');
        setPage(1);
    };

    return (
        <section className="aer-col aer-col-viewer">
            <div className="aer-viewer-head">
                <p className="aer-viewer-title">{file ?? 'Select a log file to view its contents'}</p>
                <div className="aer-viewer-actions">
                    <button type="button" onClick={goBottom} disabled={!state.content}>
                        <ArrowDown size={13} aria-hidden="true" />
                        Bottom
                    </button>
                    <button type="button" onClick={goTop} disabled={!state.content}>
                        <ArrowUp size={13} aria-hidden="true" />
                        Top
                    </button>
                    <button type="button" onClick={onRefresh} disabled={!file}>
                        <RefreshCw size={13} aria-hidden="true" />
                        Refresh
                    </button>
                </div>
            </div>

            <div className="aer-viewer-filters">
                <label className="aer-filter-date">
                    <Calendar size={13} aria-hidden="true" />
                    <input type="date" value={date} onChange={(event) => { setDate(event.target.value); setPage(1); }} aria-label="Filter by date" />
                </label>
                <label className="aer-filter-time">
                    <Clock size={13} aria-hidden="true" />
                    <input type="time" step="1" value={timeFrom} onChange={(event) => { setTimeFrom(event.target.value || DEFAULT_FROM); setPage(1); }} aria-label="From time" />
                    <span aria-hidden="true">→</span>
                    <input type="time" step="1" value={timeTo} onChange={(event) => { setTimeTo(event.target.value || DEFAULT_TO); setPage(1); }} aria-label="To time" />
                </label>
                <select value={level} onChange={(event) => { setLevel(event.target.value); setPage(1); }} aria-label="Log level">
                    <option value="all">All Levels</option>
                    <option value="emergency">Emergency</option>
                    <option value="alert">Alert</option>
                    <option value="critical">Critical</option>
                    <option value="error">Error</option>
                    <option value="warning">Warning</option>
                    <option value="notice">Notice</option>
                    <option value="info">Info</option>
                    <option value="debug">Debug</option>
                </select>
                <span className="aer-filter-search">
                    <Search size={13} aria-hidden="true" />
                    <input
                        type="search"
                        placeholder="Search in logs..."
                        value={search}
                        onChange={(event) => { setSearch(event.target.value); setPage(1); }}
                    />
                </span>
                <button
                    type="button"
                    className="aer-icon-btn"
                    title="Clear filters"
                    onClick={clearFilters}
                    disabled={!filtersActive}
                >
                    <X size={14} aria-hidden="true" />
                </button>
            </div>

            <div className="aer-viewer-body" ref={bodyRef}>
                {state.loading && <p className="aer-viewer-note">Loading…</p>}
                {state.error && <p className="aer-viewer-note is-error">Error: {state.error}</p>}
                {!state.loading && !state.error && !file && (
                    <p className="aer-viewer-note">Select a node and log file to view its contents.</p>
                )}
                {!state.loading && !state.error && file && state.content !== null && (
                    <>
                        {state.truncated && (
                            <p className="aer-viewer-note">Showing the last portion of the file — download it for the full history.</p>
                        )}
                        {lines.length === 0 && (
                            <p className="aer-viewer-note">
                                {filtersActive ? 'No lines match the current filters.' : '(empty file)'}
                            </p>
                        )}
                        <table className="aer-lines">
                            <tbody>
                                {pageLines.map((line) => (
                                    <tr key={line.no}>
                                        <td className="aer-line-no">{line.no}</td>
                                        <td className="aer-line-text">{line.text || ' '}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </>
                )}
            </div>

            <footer className="aer-viewer-footer">
                <p>
                    Showing {formatNumber(showingFrom)} to {formatNumber(showingTo)} of {formatNumber(lines.length)} lines
                    {filtersActive && state.content !== null ? ' (filtered)' : ''}
                </p>
                <div className="aer-footer-controls">
                    <label className="aer-goto">
                        Go to line
                        <input
                            type="number"
                            min="1"
                            value={goTo}
                            onChange={(event) => setGoTo(event.target.value)}
                            onKeyDown={(event) => event.key === 'Enter' && jumpToLine()}
                            onBlur={() => goTo !== '' && jumpToLine()}
                        />
                    </label>
                    <Pager page={safePage} lastPage={lastPage} onPage={setPage} />
                    <select
                        className="aer-per-page"
                        value={linesPerPage}
                        onChange={(event) => { onLinesPerPage(Number(event.target.value)); setPage(1); }}
                        aria-label="Lines per page"
                    >
                        <option value={25}>25 / page</option>
                        <option value={50}>50 / page</option>
                        <option value={100}>100 / page</option>
                        <option value={200}>200 / page</option>
                    </select>
                </div>
            </footer>
        </section>
    );
}
