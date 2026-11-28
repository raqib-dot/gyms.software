import React, { useMemo, useState } from 'react';
import { ArrowDown, ArrowUp, ChevronDown, Search } from 'lucide-react';
import { formatMoney, formatNumber } from '../../reports-overview/helpers';
import { Delta } from './shared';

const PAGE_SIZES = [10, 25, 50];

/**
 * The daily revenue table: search, date sort, page size and paging all
 * happen client-side over the rows already in the payload.
 */
export default function BreakdownTable({ rows, symbol }) {
    const [search, setSearch] = useState('');
    const [descending, setDescending] = useState(true);
    const [pageSize, setPageSize] = useState(10);
    const [page, setPage] = useState(0);

    const filtered = useMemo(() => {
        const needle = search.trim().toLowerCase();
        const matched = needle === ''
            ? rows
            : rows.filter((row) => row.label.toLowerCase().includes(needle) || row.date.includes(needle));

        return descending ? matched : [...matched].reverse();
    }, [rows, search, descending]);

    const pages = Math.max(1, Math.ceil(filtered.length / pageSize));
    const currentPage = Math.min(page, pages - 1);
    const visible = filtered.slice(currentPage * pageSize, (currentPage + 1) * pageSize);

    return (
        <section className="ro-card">
            <div className="ro-card-head rr-table-head">
                <h2 className="ro-card-title">Revenue Breakdown</h2>
                <div className="rr-table-tools">
                    <label className="rr-table-show">
                        Show
                        <span className="ro-select">
                            <select
                                value={pageSize}
                                onChange={(event) => {
                                    setPageSize(Number(event.target.value));
                                    setPage(0);
                                }}
                                aria-label="Rows per page"
                            >
                                {PAGE_SIZES.map((size) => (
                                    <option key={size} value={size}>{size}</option>
                                ))}
                            </select>
                            <span className="ro-select-chevron" aria-hidden="true">
                                <ChevronDown size={14} />
                            </span>
                        </span>
                    </label>
                    <span className="rr-table-search">
                        <Search size={13} aria-hidden="true" />
                        <input
                            type="search"
                            placeholder="Search…"
                            value={search}
                            onChange={(event) => {
                                setSearch(event.target.value);
                                setPage(0);
                            }}
                            aria-label="Search the table by date"
                        />
                    </span>
                </div>
            </div>

            {visible.length === 0 ? (
                <p className="ro-empty">No days match this search.</p>
            ) : (
                <div className="rr-table-scroll">
                    <table className="rr-table">
                        <thead>
                            <tr>
                                <th>
                                    <button
                                        type="button"
                                        className="rr-table-sort"
                                        onClick={() => setDescending((value) => !value)}
                                    >
                                        Date
                                        {descending ? <ArrowDown size={12} /> : <ArrowUp size={12} />}
                                    </button>
                                </th>
                                <th className="num">Transactions</th>
                                <th className="num">Gross Revenue</th>
                                <th className="num">Refunds</th>
                                <th className="num">Net Revenue</th>
                                <th className="num">Avg Transaction</th>
                                <th className="num">Memberships</th>
                                <th className="num">Classes</th>
                                <th className="num">Shop</th>
                                <th className="num">Trend</th>
                            </tr>
                        </thead>
                        <tbody>
                            {visible.map((row) => (
                                <tr key={row.date}>
                                    <td className="rr-table-date">{row.label}</td>
                                    <td className="num">{formatNumber(row.count)}</td>
                                    <td className="num">{formatMoney(symbol, row.gross)}</td>
                                    <td className="num">{row.refunds > 0 ? formatMoney(symbol, row.refunds) : '—'}</td>
                                    <td className="num rr-table-strong">{formatMoney(symbol, row.net)}</td>
                                    <td className="num">{formatMoney(symbol, row.avg)}</td>
                                    <td className="num">{formatMoney(symbol, row.memberships)}</td>
                                    <td className="num">{formatMoney(symbol, row.classes)}</td>
                                    <td className="num">{formatMoney(symbol, row.shop)}</td>
                                    <td className="num"><Delta delta={row.trend} /></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {pages > 1 && (
                <div className="rr-table-pager">
                    <span>
                        {currentPage * pageSize + 1}–{Math.min((currentPage + 1) * pageSize, filtered.length)} of {filtered.length} days
                    </span>
                    <span className="rr-table-pager-buttons">
                        <button
                            type="button"
                            className="ro-button"
                            disabled={currentPage === 0}
                            onClick={() => setPage(currentPage - 1)}
                        >
                            Previous
                        </button>
                        <button
                            type="button"
                            className="ro-button"
                            disabled={currentPage >= pages - 1}
                            onClick={() => setPage(currentPage + 1)}
                        >
                            Next
                        </button>
                    </span>
                </div>
            )}
        </section>
    );
}
