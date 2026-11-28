import React from 'react';
import {
    ArrowDown,
    ArrowUp,
    Bug,
    CheckCircle2,
    ChevronLeft,
    ChevronRight,
    Circle,
    CircleDot,
    Cpu,
    Headset,
    HelpCircle,
    Minus,
    Plus,
    Tag,
    Ticket,
    UserRound,
} from 'lucide-react';

const CATEGORY_ICONS = {
    billing: Tag,
    bug: Bug,
    hardware: Cpu,
    account: UserRound,
    general: HelpCircle,
};

const STATUS_STYLE = {
    open: { icon: CircleDot, tone: 'is-blue' },
    waiting_on_staff: { icon: Headset, tone: 'is-purple' },
    waiting_on_requester: { icon: UserRound, tone: 'is-amber' },
    closed: { icon: CheckCircle2, tone: 'is-green' },
};

const PRIORITY_STYLE = {
    low: { icon: ArrowDown, tone: 'is-green' },
    normal: { icon: Minus, tone: 'is-slate' },
    high: { icon: ArrowUp, tone: 'is-amber' },
    urgent: { icon: ArrowUp, tone: 'is-red' },
};

const Pill = ({ style, label }) => {
    const Icon = style?.icon ?? Circle;

    return (
        <span className={`st-pill ${style?.tone ?? 'is-slate'}`}>
            <Icon size={12} aria-hidden="true" />
            {label}
        </span>
    );
};

const Pager = ({ pagination, onPage }) => {
    const { current_page: current, last_page: last } = pagination;

    if (last <= 1) {
        return null;
    }

    const pages = [];
    for (let page = 1; page <= last; page += 1) {
        if (page === 1 || page === last || Math.abs(page - current) <= 1) {
            if (pages[pages.length - 1] && page - pages[pages.length - 1] > 1) {
                pages.push('gap-' + page);
            }
            pages.push(page);
        }
    }

    return (
        <nav className="st-pager-pages" aria-label="Ticket pages">
            <button
                type="button"
                className="st-page-button"
                disabled={current <= 1}
                aria-label="Previous page"
                onClick={() => onPage(current - 1)}
            >
                <ChevronLeft size={14} />
            </button>
            {pages.map((page) => (
                typeof page === 'number' ? (
                    <button
                        key={page}
                        type="button"
                        className={`st-page-button${page === current ? ' is-current' : ''}`}
                        aria-current={page === current ? 'page' : undefined}
                        onClick={() => page !== current && onPage(page)}
                    >
                        {page}
                    </button>
                ) : (
                    <span key={page} className="st-page-gap" aria-hidden="true">…</span>
                )
            ))}
            <button
                type="button"
                className="st-page-button"
                disabled={current >= last}
                aria-label="Next page"
                onClick={() => onPage(current + 1)}
            >
                <ChevronRight size={14} />
            </button>
        </nav>
    );
};

/** The tickets table with row actions and pagination. */
export default function TicketsTable({
    tickets,
    pagination,
    hasActiveFilters,
    createUrl,
    onClearFilters,
    onReply,
    onPage,
}) {
    if (tickets.length === 0) {
        return (
            <section className="ro-card st-empty">
                <span className="st-empty-icon" aria-hidden="true">
                    <Ticket size={20} />
                </span>
                {hasActiveFilters ? (
                    <>
                        <h2>No tickets match these filters</h2>
                        <p>Widen or clear the filters to see more.</p>
                        <button type="button" className="ro-button" onClick={onClearFilters}>
                            Clear Filters
                        </button>
                    </>
                ) : (
                    <>
                        <h2>No tickets yet</h2>
                        <p>When you raise a ticket with our support team, it shows up here.</p>
                        <a className="ro-button is-primary" href={createUrl}>
                            <Plus size={14} />
                            New Ticket
                        </a>
                    </>
                )}
            </section>
        );
    }

    return (
        <section className="ro-card st-table-card">
            <div className="st-table-scroll">
                <table className="st-table">
                    <thead>
                        <tr>
                            <th scope="col">Ticket</th>
                            <th scope="col">Subject</th>
                            <th scope="col">Category</th>
                            <th scope="col">Priority</th>
                            <th scope="col">Status</th>
                            <th scope="col">Last reply</th>
                            <th scope="col">Last updated</th>
                            <th scope="col">
                                <span className="ro-sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {tickets.map((ticket) => {
                            const CategoryIcon = CATEGORY_ICONS[ticket.category.value] ?? HelpCircle;

                            return (
                                <tr key={ticket.id}>
                                    <td className="st-ref">
                                        <a href={ticket.urls.show}>{ticket.reference}</a>
                                    </td>
                                    <td className="st-subject">
                                        <a href={ticket.urls.show}>{ticket.subject}</a>
                                        {ticket.preview && <span className="st-preview">{ticket.preview}</span>}
                                    </td>
                                    <td>
                                        <span className="st-category">
                                            <CategoryIcon size={14} aria-hidden="true" />
                                            {ticket.category.label}
                                        </span>
                                    </td>
                                    <td>
                                        <Pill style={PRIORITY_STYLE[ticket.priority.value]} label={ticket.priority.label} />
                                    </td>
                                    <td>
                                        <Pill style={STATUS_STYLE[ticket.status.value]} label={ticket.status.label} />
                                    </td>
                                    <td>
                                        {ticket.last_reply ? (
                                            <span className="st-reply-by">
                                                <span
                                                    className={`st-avatar${ticket.last_reply.is_staff ? ' is-staff' : ''}`}
                                                    aria-hidden="true"
                                                >
                                                    {ticket.last_reply.initials}
                                                </span>
                                                <span className="st-reply-meta">
                                                    <strong>{ticket.last_reply.name}</strong>
                                                    <span>{ticket.last_reply.time_ago}</span>
                                                </span>
                                            </span>
                                        ) : (
                                            <span className="st-muted">—</span>
                                        )}
                                    </td>
                                    <td className="st-updated">
                                        <span>{ticket.updated_at.date}</span>
                                        <span className="st-muted">{ticket.updated_at.time}</span>
                                    </td>
                                    <td className="st-actions">
                                        <a className="ro-button st-button-sm" href={ticket.urls.show}>
                                            View
                                        </a>
                                        <button
                                            type="button"
                                            className="ro-button is-primary st-button-sm"
                                            disabled={!ticket.can_reply}
                                            title={ticket.can_reply ? undefined : 'This ticket is resolved. Open it to view the conversation.'}
                                            onClick={() => onReply(ticket)}
                                        >
                                            Reply
                                        </button>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            <footer className="st-pager">
                <span className="st-pager-summary">
                    {pagination.total === 0
                        ? 'No tickets'
                        : `Showing ${pagination.from}–${pagination.to} of ${pagination.total} ${pagination.total === 1 ? 'ticket' : 'tickets'}`}
                </span>
                <Pager pagination={pagination} onPage={onPage} />
            </footer>
        </section>
    );
}
