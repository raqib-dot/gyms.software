import React, { useEffect, useRef } from 'react';
import { ChevronLeft, ChevronRight, MessageSquareText, MoreVertical } from 'lucide-react';
import { AssigneeAvatar, PriorityBadge, SlaBadge, StatusBadge } from './SupportAtoms';
import { EmptyTicketsState } from './SupportStates';

const buildPages = (current, last) => {
    if (last <= 5) {
        return Array.from({ length: last }, (_, index) => index + 1);
    }

    const pages = [1];
    const start = Math.max(2, current - 1);
    const end = Math.min(last - 1, current + 1);

    if (start > 2) {
        pages.push('ellipsis-start');
    }

    for (let page = start; page <= end; page += 1) {
        pages.push(page);
    }

    if (end < last - 1) {
        pages.push('ellipsis-end');
    }

    pages.push(last);
    return pages;
};

const replyLabel = (ticket) => {
    const count = Number(ticket.repliesCount ?? ticket.comments ?? 0);
    if (count <= 0) {
        return null;
    }

    return `${count} ${count === 1 ? 'reply' : 'replies'}`;
};

const rowMeta = (ticket) => {
    if (ticket.rowMeta) {
        return ticket.rowMeta;
    }

    return [
        ticket.gymName,
        ticket.ownerName || ticket.ownerEmail ? `Owner: ${ticket.ownerName || ticket.ownerEmail}` : null,
        ticket.productAreaLabel,
        ticket.createdAt ? `opened ${ticket.lastUpdatedRelative}` : null,
        replyLabel(ticket),
    ].filter(Boolean).join(' · ');
};

function SupportTicketRow({ ticket, selected, onToggle, onOpen }) {
    const replies = replyLabel(ticket);
    const assigneeName = ticket.assigneeName || 'Unassigned';
    const meta = replies ? rowMeta(ticket).replace(` · ${replies}`, '') : rowMeta(ticket);

    const displayMeta = (replies
        ? meta.replace(` \u00b7 ${replies}`, '').replace(` \u00c2\u00b7 ${replies}`, '')
        : meta).replaceAll('\u00c2\u00b7', '\u00b7');

    return (
        <tr className={selected ? 'is-selected' : ''}>
            <td>
                <input
                    type="checkbox"
                    checked={selected}
                    onChange={() => onToggle(ticket.id)}
                    aria-label={`Select ${ticket.ticketNumber}`}
                />
            </td>
            <td>
                <button type="button" className="asc-link-button asc-code-link" onClick={() => onOpen(ticket)}>
                    {ticket.ticketNumber}
                </button>
            </td>
            <td>
                <a className="asc-gym-cell" href={ticket.gymUrl ?? ticket.detailUrl} title={ticket.gymName}>
                    <AssigneeAvatar name={ticket.gymName} initials={ticket.gymInitials} />
                    <span>{ticket.gymName}</span>
                </a>
            </td>
            <td>
                <button type="button" className="asc-link-button asc-subject" onClick={() => onOpen(ticket)} title={`${ticket.subject} - ${displayMeta}`}>
                    <span className="asc-subject-title">
                        <span>{ticket.subject}</span>
                        {replies && <em>{replies}</em>}
                    </span>
                    <small>{displayMeta}</small>
                </button>
                <span className="asc-mobile-meta">{ticket.ownerEmail}</span>
            </td>
            <td>
                <span className="asc-assignee" title={assigneeName}>
                    <AssigneeAvatar
                        name={assigneeName}
                        initials={ticket.assigneeInitials}
                        assigned={Boolean(ticket.assigneeId)}
                    />
                    <span className="asc-assignee-label">{assigneeName}</span>
                </span>
            </td>
            <td><StatusBadge status={ticket.status} label={ticket.statusLabel} tone={ticket.statusTone} /></td>
            <td><PriorityBadge priority={ticket.priority} label={ticket.priorityLabel} tone={ticket.priorityTone} /></td>
            <td><SlaBadge status={ticket.slaStatus} label={ticket.slaRemainingLabel} /></td>
            <td>
                <span className="asc-updated" title={ticket.lastUpdatedAbsolute}>
                    {ticket.lastUpdatedRelative}
                </span>
            </td>
            <td>
                <button className="asc-action-button" type="button" onClick={() => onOpen(ticket)} aria-label={`Open ${ticket.ticketNumber}`}>
                    <MoreVertical size={17} aria-hidden="true" />
                </button>
            </td>
        </tr>
    );
}

export default function SupportTicketsTable({
    tickets,
    pagination,
    selectedIds,
    isRefetching,
    onToggle,
    onToggleAll,
    onOpenTicket,
    onPage,
    onRowsPerPage,
    onResetFilters,
    onViewClosed,
    onCreateTicket,
    rowsPerPageOptions = [5, 10, 25, 50],
}) {
    const currentPage = pagination.currentPage ?? pagination.current_page ?? 1;
    const lastPage = pagination.lastPage ?? pagination.last_page ?? 1;
    const perPage = pagination.perPage ?? pagination.per_page ?? 10;
    const pages = buildPages(currentPage, lastPage);
    const allSelected = tickets.length > 0 && tickets.every((ticket) => selectedIds.has(ticket.id));
    const someSelected = tickets.some((ticket) => selectedIds.has(ticket.id));
    const selectAllRef = useRef(null);
    const showSmallResultHelper = tickets.length > 0 && tickets.length <= 3;

    useEffect(() => {
        if (selectAllRef.current) {
            selectAllRef.current.indeterminate = someSelected && !allSelected;
        }
    }, [allSelected, someSelected]);

    return (
        <section className="asc-panel asc-ticket-panel" aria-busy={isRefetching ? 'true' : 'false'}>
            <div className="asc-panel-head">
                <div className="asc-title-count">
                    <h2>All Support Tickets</h2>
                    <span>{Number(pagination.total ?? 0).toLocaleString()}</span>
                </div>
                {isRefetching && <span className="asc-refetch-pill">Refreshing</span>}
            </div>

            <div className="asc-table-wrap">
                <table className="asc-ticket-table">
                    <thead>
                        <tr>
                            <th>
                                <input
                                    ref={selectAllRef}
                                    type="checkbox"
                                    checked={allSelected}
                                    onChange={(event) => onToggleAll(event.target.checked)}
                                    aria-label="Select all tickets"
                                />
                            </th>
                            <th>Ticket ID</th>
                            <th>Gym</th>
                            <th>Subject</th>
                            <th>Assignee</th>
                            <th>Status</th>
                            <th>Priority</th>
                            <th>SLA</th>
                            <th>Last Updated</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {tickets.length === 0 ? (
                            <tr>
                                <td colSpan="10">
                                    <EmptyTicketsState onReset={onResetFilters} />
                                </td>
                            </tr>
                        ) : tickets.map((ticket) => (
                            <SupportTicketRow
                                ticket={ticket}
                                selected={selectedIds.has(ticket.id)}
                                onToggle={onToggle}
                                onOpen={onOpenTicket}
                                key={ticket.id}
                            />
                        ))}
                    </tbody>
                </table>
            </div>

            {showSmallResultHelper && (
                <div className="asc-low-data-helper">
                    <div>
                        <strong>Only {tickets.length} {tickets.length === 1 ? 'ticket' : 'tickets'} in this view.</strong>
                        <span>Use filters to inspect other tickets, view closed requests, or create a new support ticket.</span>
                    </div>
                    <div>
                        <button type="button" onClick={onResetFilters}>Clear filters</button>
                        <button type="button" onClick={onViewClosed}>View closed tickets</button>
                        <button type="button" className="is-primary" onClick={onCreateTicket}>Create ticket</button>
                    </div>
                </div>
            )}

            <div className="asc-table-footer">
                <span>
                    Showing {Number(pagination.from ?? 0).toLocaleString()} to {Number(pagination.to ?? 0).toLocaleString()} of {Number(pagination.total ?? 0).toLocaleString()} tickets
                </span>
                <nav className="asc-pagination" aria-label="Pagination">
                    <button type="button" disabled={currentPage <= 1} onClick={() => onPage(currentPage - 1)} aria-label="Previous page">
                        <ChevronLeft size={16} aria-hidden="true" />
                    </button>
                    {pages.map((page) => (
                        String(page).startsWith('ellipsis') ? (
                            <span className="asc-page-ellipsis" key={page}>...</span>
                        ) : (
                            <button
                                className={page === currentPage ? 'is-active' : ''}
                                type="button"
                                onClick={() => onPage(page)}
                                key={page}
                            >
                                {page}
                            </button>
                        )
                    ))}
                    <button type="button" disabled={currentPage >= lastPage} onClick={() => onPage(currentPage + 1)} aria-label="Next page">
                        <ChevronRight size={16} aria-hidden="true" />
                    </button>
                </nav>
                <label className="asc-rows">
                    Rows per page
                    <select value={perPage} onChange={(event) => onRowsPerPage(Number(event.target.value))}>
                        {rowsPerPageOptions.map((option) => (
                            <option value={option} key={option}>{option}</option>
                        ))}
                    </select>
                </label>
                <span className="asc-table-hint">
                    <MessageSquareText size={13} aria-hidden="true" />
                    Click a row to inspect the thread
                </span>
            </div>
        </section>
    );
}
