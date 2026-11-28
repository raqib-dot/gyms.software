import React from 'react';
import { ChevronLeft, ChevronRight } from 'lucide-react';

const pageWindow = (current, last) => {
    const start = Math.max(1, current - 2);
    const end = Math.min(last, current + 2);
    const pages = [];

    for (let page = start; page <= end; page += 1) {
        pages.push(page);
    }

    return pages;
};

export default function PaginationControls({ pagination, rowsPerPage = [10, 25, 50, 100], onPage, onPerPage }) {
    const current = Number(pagination.current_page || 1);
    const last = Math.max(1, Number(pagination.last_page || 1));
    const pages = pageWindow(current, last);
    const from = Number(pagination.from || 0).toLocaleString();
    const to = Number(pagination.to || 0).toLocaleString();
    const total = Number(pagination.total || 0).toLocaleString();

    return (
        <div className="aus-pagination">
            <p>Showing {from} to {to} of {total} users</p>
            <div className="aus-pagination-controls">
                <select
                    value={pagination.per_page || 10}
                    onChange={(event) => onPerPage(Number(event.target.value))}
                    aria-label="Rows per page"
                >
                    {rowsPerPage.map((size) => <option value={size} key={size}>{size} per page</option>)}
                </select>
                <nav aria-label="Pagination">
                    <button type="button" disabled={current <= 1} aria-label="Previous page" onClick={() => onPage(current - 1)}>
                        <ChevronLeft size={16} aria-hidden="true" />
                    </button>
                    {pages.map((page) => (
                        <button type="button" className={page === current ? 'is-current' : ''} disabled={page === current} onClick={() => onPage(page)} key={page}>
                            {page}
                        </button>
                    ))}
                    <button type="button" disabled={current >= last} aria-label="Next page" onClick={() => onPage(current + 1)}>
                        <ChevronRight size={16} aria-hidden="true" />
                    </button>
                </nav>
            </div>
        </div>
    );
}
