import React from 'react';
import { formatNumber } from '../formatters';
import { Select } from './FiltersBar';
import { IconChevronLeft, IconChevronRight } from './icons';

/** 1 2 3 4 5 … 13 style page list with the current page always visible. */
export const pageItems = (page, lastPage) => {
    if (lastPage <= 7) {
        return Array.from({ length: lastPage }, (_, index) => index + 1);
    }
    const items = new Set([1, lastPage, page - 1, page, page + 1]);
    if (page <= 4) {
        [2, 3, 4, 5].forEach((value) => items.add(value));
    }
    if (page >= lastPage - 3) {
        [lastPage - 4, lastPage - 3, lastPage - 2, lastPage - 1].forEach((value) => items.add(value));
    }
    const sorted = [...items].filter((value) => value >= 1 && value <= lastPage).sort((a, b) => a - b);
    const withGaps = [];
    sorted.forEach((value, index) => {
        if (index > 0 && value - sorted[index - 1] > 1) {
            withGaps.push(`gap-${value}`);
        }
        withGaps.push(value);
    });
    return withGaps;
};

export default function Pagination({ pagination, perPageOptions, onPage, onPerPage }) {
    const { page, lastPage, from, to, total, perPage } = pagination;

    return (
        <footer className="nl-table-footer">
            <p>
                {total > 0
                    ? <>Showing {formatNumber(from)} to {formatNumber(to)} of {formatNumber(total)} results</>
                    : 'No results'}
            </p>
            <div className="nl-footer-right">
                <Select ariaLabel="Rows per page" value={String(perPage)} onChange={(value) => onPerPage(Number(value))}>
                    {(perPageOptions ?? [10, 25, 50, 100]).map((option) => (
                        <option key={option} value={String(option)}>{option} per page</option>
                    ))}
                </Select>
                {total > 0 ? (
                    <nav className="nl-pager" aria-label="Launch pages">
                        <button type="button" disabled={page <= 1} onClick={() => onPage(page - 1)} aria-label="Previous page">
                            <IconChevronLeft />
                        </button>
                        {pageItems(page, lastPage).map((item) => (
                            typeof item === 'string'
                                ? <span key={item} aria-hidden="true">…</span>
                                : (
                                    <button
                                        key={item}
                                        type="button"
                                        className={item === page ? 'is-active' : undefined}
                                        aria-current={item === page ? 'page' : undefined}
                                        onClick={() => onPage(item)}
                                    >
                                        {item}
                                    </button>
                                )
                        ))}
                        <button type="button" disabled={page >= lastPage} onClick={() => onPage(page + 1)} aria-label="Next page">
                            <IconChevronRight />
                        </button>
                    </nav>
                ) : null}
            </div>
        </footer>
    );
}
