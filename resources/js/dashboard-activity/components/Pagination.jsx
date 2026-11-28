import React from 'react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { formatNumber } from '../formatters';

const pageItems = (page, lastPage) => {
    if (lastPage <= 7) {
        return Array.from({ length: lastPage }, (_, i) => i + 1);
    }

    const pages = new Set([1, lastPage, page - 1, page, page + 1]);
    const sorted = [...pages].filter((p) => p >= 1 && p <= lastPage).sort((a, b) => a - b);
    const items = [];
    let previous = 0;
    sorted.forEach((p) => {
        if (previous && p - previous > 1) {
            items.push('…');
        }
        items.push(p);
        previous = p;
    });

    return items;
};

export default function Pagination({ pagination, perPageOptions, onPageChange, onPerPageChange }) {
    if (!pagination) {
        return null;
    }

    const { page, last_page: lastPage, total, from, to, per_page: perPage } = pagination;

    return (
        <div className="act-pagination">
            <span className="act-pagination-summary">
                {total > 0
                    ? `Showing ${formatNumber(from)} to ${formatNumber(to)} of ${formatNumber(total)} records`
                    : 'No records'}
            </span>
            <div className="act-pagination-pages">
                <button
                    type="button"
                    className="act-page-btn"
                    disabled={page <= 1}
                    onClick={() => onPageChange(page - 1)}
                    aria-label="Previous page"
                >
                    <ChevronLeft size={14} aria-hidden="true" />
                </button>
                {pageItems(page, lastPage).map((item, index) => (
                    item === '…' ? (
                        <span key={`gap-${index}`} className="act-page-gap">…</span>
                    ) : (
                        <button
                            key={item}
                            type="button"
                            className={`act-page-btn${item === page ? ' is-active' : ''}`}
                            aria-current={item === page ? 'page' : undefined}
                            onClick={() => onPageChange(item)}
                        >
                            {item}
                        </button>
                    )
                ))}
                <button
                    type="button"
                    className="act-page-btn"
                    disabled={page >= lastPage}
                    onClick={() => onPageChange(page + 1)}
                    aria-label="Next page"
                >
                    <ChevronRight size={14} aria-hidden="true" />
                </button>
            </div>
            <label className="act-per-page">
                Rows per page:
                <select
                    className="act-input act-per-page-select"
                    value={perPage}
                    onChange={(event) => onPerPageChange(Number(event.target.value))}
                >
                    {(perPageOptions ?? [10, 25, 50, 100]).map((option) => (
                        <option key={option} value={option}>{option}</option>
                    ))}
                </select>
            </label>
        </div>
    );
}
