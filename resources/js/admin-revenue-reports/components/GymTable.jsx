import React, { useEffect, useMemo, useRef, useState } from 'react';
import { ArrowDownRight, ArrowUpRight, ChevronDown, ChevronLeft, ChevronRight, Columns3, Download, Minus, Search } from 'lucide-react';
import { csvCell } from '../../admin-shared/csvCell.js';
import { formatMoney, formatNumber, formatTrendPct } from '../formatters';

const COLUMNS = [
    { key: 'revenue', label: 'Total Revenue' },
    { key: 'transactions', label: 'Transactions' },
    { key: 'avgPerDay', label: 'Avg Per Day' },
    { key: 'growth', label: 'Growth' },
];

const ROWS_PER_PAGE_OPTIONS = [5, 10, 25, 50];

const csvEscape = (value) => {
    const text = String(value ?? '');
    return /[",\r\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
};

/** Page numbers with ellipsis markers, e.g. [1, 2, 3, '…', 6]. */
const pageItems = (current, total) => {
    if (total <= 7) {
        return Array.from({ length: total }, (_, i) => i + 1);
    }
    const pages = new Set([1, 2, total - 1, total, current - 1, current, current + 1]);
    const sorted = [...pages].filter((page) => page >= 1 && page <= total).sort((a, b) => a - b);
    const items = [];
    sorted.forEach((page, i) => {
        if (i > 0 && page - sorted[i - 1] > 1) {
            items.push('…');
        }
        items.push(page);
    });
    return items;
};

export default function GymTable({ gyms, currency, hasComparison, gymBaseUrl }) {
    const [search, setSearch] = useState('');
    const [visibleColumns, setVisibleColumns] = useState(COLUMNS.map((column) => column.key));
    const [columnsOpen, setColumnsOpen] = useState(false);
    const [page, setPage] = useState(1);
    const [rowsPerPage, setRowsPerPage] = useState(5);
    const columnsRef = useRef(null);

    useEffect(() => {
        if (!columnsOpen) {
            return undefined;
        }
        const onClickOutside = (event) => {
            if (columnsRef.current && !columnsRef.current.contains(event.target)) {
                setColumnsOpen(false);
            }
        };
        document.addEventListener('mousedown', onClickOutside);
        return () => document.removeEventListener('mousedown', onClickOutside);
    }, [columnsOpen]);

    const filtered = useMemo(() => {
        const needle = search.trim().toLowerCase();
        return needle === '' ? gyms : gyms.filter((gym) => gym.name.toLowerCase().includes(needle));
    }, [gyms, search]);

    const totalPages = Math.max(1, Math.ceil(filtered.length / rowsPerPage));
    const safePage = Math.min(page, totalPages);
    const rows = filtered.slice((safePage - 1) * rowsPerPage, safePage * rowsPerPage);

    const isVisible = (key) => visibleColumns.includes(key);

    const toggleColumn = (key) => {
        setVisibleColumns((current) => (
            current.includes(key) ? current.filter((column) => column !== key) : [...current, key]
        ));
    };

    const exportCsv = () => {
        const header = ['Gym', ...COLUMNS.filter((column) => isVisible(column.key)).map((column) => column.label)];
        const lines = filtered.map((gym) => {
            const cells = [csvCell(gym.name)];
            if (isVisible('revenue')) cells.push(gym.revenue);
            if (isVisible('transactions')) cells.push(gym.transactions);
            if (isVisible('avgPerDay')) cells.push(gym.avgPerDay);
            if (isVisible('growth')) cells.push(gym.trendPct != null ? `${gym.trendPct}%` : '');
            return cells.map(csvEscape).join(',');
        });
        const blob = new Blob([[header.map(csvEscape).join(','), ...lines].join('\n')], { type: 'text/csv;charset=utf-8' });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = 'revenue-by-gym.csv';
        link.click();
        URL.revokeObjectURL(link.href);
    };

    const from = filtered.length === 0 ? 0 : (safePage - 1) * rowsPerPage + 1;
    const to = Math.min(filtered.length, safePage * rowsPerPage);

    return (
        <section className="arr-card arr-panel arr-table-panel">
            <div className="arr-panel-head">
                <div>
                    <h2>Revenue by Gym (Detailed)</h2>
                    <p>Per-gym totals for the selected period</p>
                </div>
                <div className="arr-panel-actions arr-table-actions">
                    <label className="arr-search">
                        <Search size={14} aria-hidden="true" />
                        <input
                            type="search"
                            placeholder="Search gym..."
                            value={search}
                            onChange={(event) => {
                                setSearch(event.target.value);
                                setPage(1);
                            }}
                        />
                    </label>
                    <div className="arr-columns" ref={columnsRef}>
                        <button type="button" className="arr-ghost-btn" onClick={() => setColumnsOpen((open) => !open)} aria-expanded={columnsOpen}>
                            <Columns3 size={13} aria-hidden="true" />
                            Columns
                            <ChevronDown size={12} aria-hidden="true" />
                        </button>
                        {columnsOpen && (
                            <div className="arr-menu">
                                {COLUMNS.map((column) => (
                                    <label key={column.key} className="arr-menu-check">
                                        <input
                                            type="checkbox"
                                            checked={isVisible(column.key)}
                                            onChange={() => toggleColumn(column.key)}
                                        />
                                        {column.label}
                                    </label>
                                ))}
                            </div>
                        )}
                    </div>
                    <button type="button" className="arr-ghost-btn" onClick={exportCsv}>
                        <Download size={13} aria-hidden="true" />
                        Export
                    </button>
                </div>
            </div>

            <div className="arr-table-scroll">
                <table className="arr-table">
                    <thead>
                        <tr>
                            <th>Gym</th>
                            {isVisible('revenue') && <th className="arr-num">Total Revenue</th>}
                            {isVisible('transactions') && <th className="arr-num">Transactions</th>}
                            {isVisible('avgPerDay') && <th className="arr-num">Avg Per Day</th>}
                            {isVisible('growth') && <th className="arr-num">Growth</th>}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.length === 0 && (
                            <tr>
                                <td colSpan={1 + visibleColumns.length} className="arr-table-empty">
                                    {search ? `No gyms matching “${search}”.` : 'No gyms with revenue in this period.'}
                                </td>
                            </tr>
                        )}
                        {rows.map((gym) => {
                            const TrendIcon = gym.direction === 'up' ? ArrowUpRight : gym.direction === 'down' ? ArrowDownRight : Minus;
                            return (
                                <tr key={gym.id}>
                                    <td>
                                        <a className="arr-table-gym" href={`${gymBaseUrl}/${gym.id}`}>{gym.name}</a>
                                    </td>
                                    {isVisible('revenue') && <td className="arr-num">{formatMoney(gym.revenue, currency)}</td>}
                                    {isVisible('transactions') && <td className="arr-num">{formatNumber(gym.transactions)}</td>}
                                    {isVisible('avgPerDay') && <td className="arr-num">{formatMoney(gym.avgPerDay, currency)}</td>}
                                    {isVisible('growth') && (
                                        <td className="arr-num">
                                            {gym.trendPct == null ? (
                                                <span className="arr-muted">—</span>
                                            ) : (
                                                <span className={`arr-growth arr-trend-${gym.direction}`}>
                                                    <TrendIcon size={13} aria-hidden="true" />
                                                    {formatTrendPct(gym.trendPct)}
                                                </span>
                                            )}
                                        </td>
                                    )}
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            <div className="arr-table-foot">
                <p>
                    Showing {formatNumber(from)} to {formatNumber(to)} of {formatNumber(filtered.length)} gyms
                    {!hasComparison && visibleColumns.includes('growth') ? ' · growth needs a comparison period' : ''}
                </p>
                <div className="arr-pagination">
                    <button
                        type="button"
                        className="arr-page-btn"
                        disabled={safePage <= 1}
                        onClick={() => setPage(safePage - 1)}
                        aria-label="Previous page"
                    >
                        <ChevronLeft size={14} aria-hidden="true" />
                    </button>
                    {pageItems(safePage, totalPages).map((item, i) => (
                        item === '…' ? (
                            <span key={`gap-${i}`} className="arr-page-gap">…</span>
                        ) : (
                            <button
                                key={item}
                                type="button"
                                className={`arr-page-btn${item === safePage ? ' is-active' : ''}`}
                                onClick={() => setPage(item)}
                                aria-current={item === safePage ? 'page' : undefined}
                            >
                                {item}
                            </button>
                        )
                    ))}
                    <button
                        type="button"
                        className="arr-page-btn"
                        disabled={safePage >= totalPages}
                        onClick={() => setPage(safePage + 1)}
                        aria-label="Next page"
                    >
                        <ChevronRight size={14} aria-hidden="true" />
                    </button>
                </div>
                <label className="arr-rows-per-page">
                    Rows per page
                    <select
                        value={rowsPerPage}
                        onChange={(event) => {
                            setRowsPerPage(Number(event.target.value));
                            setPage(1);
                        }}
                    >
                        {ROWS_PER_PAGE_OPTIONS.map((option) => (
                            <option key={option} value={option}>{option}</option>
                        ))}
                    </select>
                </label>
            </div>
        </section>
    );
}
