import React, { useRef, useState } from 'react';
import { ChevronDown, ChevronLeft, ChevronRight } from 'lucide-react';
import Popover from './Popover';

/**
 * First and last page always show; the rest is a window around the current page
 * with ellipses standing in for the gaps.
 */
const pageItems = (current, last) => {
    if (last <= 7) {
        return Array.from({ length: last }, (_, index) => index + 1);
    }

    const window = new Set([1, last, current, current - 1, current + 1]);
    if (current <= 3) {
        [2, 3, 4].forEach((page) => window.add(page));
    }
    if (current >= last - 2) {
        [last - 3, last - 2, last - 1].forEach((page) => window.add(page));
    }

    const pages = [...window].filter((page) => page >= 1 && page <= last).sort((a, b) => a - b);

    return pages.reduce((items, page, index) => {
        if (index > 0 && page - pages[index - 1] > 1) {
            items.push(`gap-${page}`);
        }
        items.push(page);
        return items;
    }, []);
};

export default function PaginationFooter({ pagination, totals, perPageOptions, onPage, onPerPage }) {
    const perPageRef = useRef(null);
    const [perPageOpen, setPerPageOpen] = useState(false);
    const { current_page: current, last_page: last, from, to, total } = pagination;

    return (
        <div className="pay-footer">
            <p className="pay-footer-summary">
                Showing {Number(from).toLocaleString()}–{Number(to).toLocaleString()} of{' '}
                {Number(total).toLocaleString()} payments
                {totals?.gross && <span className="pay-footer-total"> · {totals.gross} in total</span>}
            </p>

            <div className="pay-footer-rows">
                <span>Rows per page</span>
                <button
                    ref={perPageRef}
                    type="button"
                    className="pay-sort-control"
                    aria-haspopup="menu"
                    aria-expanded={perPageOpen}
                    onClick={() => setPerPageOpen((open) => !open)}
                >
                    {pagination.per_page}
                    <ChevronDown size={15} aria-hidden="true" />
                </button>
                <Popover
                    open={perPageOpen}
                    anchorRef={perPageRef}
                    onClose={() => setPerPageOpen(false)}
                    label="Rows per page"
                    className="pay-popover-list"
                >
                    {perPageOptions.map((size) => (
                        <button
                            key={size}
                            type="button"
                            role="menuitemradio"
                            aria-checked={size === pagination.per_page}
                            className={size === pagination.per_page ? 'is-selected' : ''}
                            onClick={() => {
                                setPerPageOpen(false);
                                onPerPage(size);
                            }}
                        >
                            {size}
                        </button>
                    ))}
                </Popover>
            </div>

            <nav className="pay-pager" aria-label="Pagination">
                <button
                    type="button"
                    aria-label="Previous page"
                    disabled={current <= 1}
                    onClick={() => onPage(current - 1)}
                >
                    <ChevronLeft size={16} aria-hidden="true" />
                </button>

                {pageItems(current, last).map((item) => (
                    typeof item === 'number' ? (
                        <button
                            key={item}
                            type="button"
                            className={item === current ? 'is-current' : ''}
                            aria-current={item === current ? 'page' : undefined}
                            onClick={() => onPage(item)}
                        >
                            {item}
                        </button>
                    ) : (
                        <span key={item} className="pay-pager-gap" aria-hidden="true">…</span>
                    )
                ))}

                <button
                    type="button"
                    aria-label="Next page"
                    disabled={current >= last}
                    onClick={() => onPage(current + 1)}
                >
                    <ChevronRight size={16} aria-hidden="true" />
                </button>
            </nav>
        </div>
    );
}
