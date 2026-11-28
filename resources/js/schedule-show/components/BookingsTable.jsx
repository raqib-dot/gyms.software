import React, { useEffect, useMemo, useState } from 'react';
import { Banknote, Check, CircleSlash, ScanLine, Search, UserRoundX } from 'lucide-react';
import { Avatar, Badge, RowMenu } from './bits';

const PAGE_SIZES = [10, 20, 50];

const FILTERS = [
    { value: 'all', label: 'All statuses' },
    { value: 'confirmed', label: 'Confirmed' },
    { value: 'checked_in', label: 'Checked in' },
    { value: 'not_checked_in', label: 'Not checked in' },
    { value: 'waitlisted', label: 'Waitlisted' },
    { value: 'cancelled', label: 'Cancelled' },
    { value: 'no_show', label: 'No-show' },
];

const matchesFilter = (booking, filter) => {
    switch (filter) {
        case 'all': return true;
        case 'confirmed': return ['confirmed', 'attended'].includes(booking.status);
        case 'checked_in': return booking.checkedIn;
        case 'not_checked_in': return ['confirmed', 'attended'].includes(booking.status) && !booking.checkedIn;
        default: return booking.status === filter;
    }
};

export default function BookingsTable({ bookings, canManage, busy, onAction, onRecordDropIn }) {
    const [query, setQuery] = useState('');
    const [filter, setFilter] = useState('all');
    const [pageSize, setPageSize] = useState(20);
    const [page, setPage] = useState(1);

    const filtered = useMemo(() => {
        const needle = query.trim().toLowerCase();

        return bookings.filter((booking) => {
            if (!matchesFilter(booking, filter)) {
                return false;
            }
            if (!needle) {
                return true;
            }

            return (booking.member?.name ?? '').toLowerCase().includes(needle)
                || booking.email.toLowerCase().includes(needle)
                || (booking.plan ?? '').toLowerCase().includes(needle);
        });
    }, [bookings, query, filter]);

    const pageCount = Math.max(1, Math.ceil(filtered.length / pageSize));

    useEffect(() => {
        setPage(1);
    }, [query, filter, pageSize]);

    useEffect(() => {
        if (page > pageCount) {
            setPage(pageCount);
        }
    }, [page, pageCount]);

    const start = (page - 1) * pageSize;
    const rows = filtered.slice(start, start + pageSize);

    const menuItems = (booking) => {
        if (!canManage) {
            return [];
        }

        const items = [];
        if (booking.canCheckIn) {
            items.push({ key: 'check-in', label: 'Check in', icon: ScanLine, onSelect: () => onAction(booking.urls.checkIn) });
        }
        if (booking.canNoShow) {
            items.push({ key: 'no-show', label: 'Mark no-show', icon: UserRoundX, onSelect: () => onAction(booking.urls.noShow) });
        }
        // Staff took the drop-in money at the desk and say so here.
        if (booking.canRecordDropInPayment && onRecordDropIn) {
            items.push({ key: 'drop-in-paid', label: 'Record drop-in payment', icon: Banknote, onSelect: () => onRecordDropIn(booking) });
        }
        if (booking.canCancel) {
            items.push({ key: 'cancel', label: 'Cancel booking', icon: CircleSlash, tone: 'red', onSelect: () => onAction(booking.urls.cancel) });
        }

        return items;
    };

    return (
        <section className="ssd-card">
            <div className="ssd-card-head">
                <h2>
                    Bookings <span className="ssd-card-count">({bookings.length})</span>
                </h2>
                <div className="ssd-table-controls">
                    <div className="ssd-search">
                        <Search size={14} aria-hidden="true" />
                        <input
                            type="search"
                            value={query}
                            placeholder="Search bookings…"
                            aria-label="Search bookings"
                            onChange={(event) => setQuery(event.target.value)}
                        />
                    </div>
                    <select
                        className="ssd-select"
                        style={{ width: 'auto' }}
                        value={filter}
                        aria-label="Filter bookings by status"
                        onChange={(event) => setFilter(event.target.value)}
                    >
                        {FILTERS.map((option) => (
                            <option key={option.value} value={option.value}>{option.label}</option>
                        ))}
                    </select>
                </div>
            </div>
            <div className="ssd-card-body" data-flush="true" style={{ marginTop: 12 }}>
                <div className="ssd-table-scroll">
                    <table className="ssd-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Member</th>
                                <th>Contact</th>
                                <th>Status</th>
                                <th>Booked at</th>
                                <th>Plan</th>
                                <th>Check-in</th>
                                {canManage && <th aria-label="Actions" />}
                            </tr>
                        </thead>
                        <tbody>
                            {rows.length === 0 ? (
                                <tr>
                                    <td className="ssd-table-empty" colSpan={canManage ? 8 : 7}>
                                        {bookings.length === 0
                                            ? 'No one has booked this session yet.'
                                            : 'No bookings match the current search or filter.'}
                                    </td>
                                </tr>
                            ) : rows.map((booking) => (
                                <tr key={booking.id}>
                                    <td className="ssd-cell-index">{booking.index}</td>
                                    <td>
                                        <span className="ssd-person">
                                            <Avatar person={booking.member} />
                                            {booking.member?.name ?? 'Member removed'}
                                        </span>
                                    </td>
                                    <td className="ssd-cell-muted">{booking.email || '—'}</td>
                                    <td><Badge tone={booking.statusTone}>{booking.statusLabel}</Badge></td>
                                    <td className="ssd-cell-muted">{booking.bookedAtLabel ?? '—'}</td>
                                    <td className="ssd-cell-muted">{booking.plan ?? '—'}</td>
                                    <td>
                                        {['confirmed', 'attended'].includes(booking.status) ? (
                                            <span className="ssd-checkin" data-state={booking.checkedIn ? 'in' : 'out'}>
                                                {booking.checkedIn
                                                    ? <><Check size={13} aria-hidden="true" /> Checked in{booking.checkedInAtLabel ? ` · ${booking.checkedInAtLabel}` : ''}</>
                                                    : <><ScanLine size={13} aria-hidden="true" /> Not checked in</>}
                                            </span>
                                        ) : (
                                            <span className="ssd-cell-muted">—</span>
                                        )}
                                    </td>
                                    {canManage && (
                                        <td style={{ textAlign: 'right' }}>
                                            {busy ? null : <RowMenu items={menuItems(booking)} label={`Actions for ${booking.member?.name ?? 'booking'}`} />}
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <div className="ssd-pagination">
                    <span>
                        {filtered.length === 0
                            ? 'Showing 0 of 0'
                            : `Showing ${start + 1} to ${Math.min(start + pageSize, filtered.length)} of ${filtered.length}`}
                    </span>
                    <div className="ssd-pagination-buttons">
                        <button
                            type="button"
                            className="ssd-page-button"
                            disabled={page <= 1}
                            aria-label="Previous page"
                            onClick={() => setPage((value) => value - 1)}
                        >
                            ‹
                        </button>
                        {Array.from({ length: pageCount }, (_, index) => index + 1).map((number) => (
                            <button
                                key={number}
                                type="button"
                                className="ssd-page-button"
                                data-active={number === page}
                                onClick={() => setPage(number)}
                            >
                                {number}
                            </button>
                        ))}
                        <button
                            type="button"
                            className="ssd-page-button"
                            disabled={page >= pageCount}
                            aria-label="Next page"
                            onClick={() => setPage((value) => value + 1)}
                        >
                            ›
                        </button>
                    </div>
                    <select
                        className="ssd-select"
                        style={{ width: 'auto' }}
                        value={pageSize}
                        aria-label="Rows per page"
                        onChange={(event) => setPageSize(Number(event.target.value))}
                    >
                        {PAGE_SIZES.map((size) => (
                            <option key={size} value={size}>{size} / page</option>
                        ))}
                    </select>
                </div>
            </div>
        </section>
    );
}
