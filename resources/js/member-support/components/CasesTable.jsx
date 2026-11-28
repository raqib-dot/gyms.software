import React, { useRef, useState } from 'react';
import {
    ArrowDown,
    ArrowUp,
    CheckCircle2,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Circle,
    CircleDot,
    Clock3,
    Loader2,
    MessageCircle,
    Minus,
    MoreHorizontal,
    UserRound,
} from 'lucide-react';
import RowActionMenu from './RowActionMenu';

const CATEGORY_TONES = {
    billing: 'is-blue',
    bug: 'is-amber',
    hardware: 'is-slate',
    account: 'is-purple',
    general: 'is-slate',
};

const STATUS_STYLE = {
    open: { icon: CircleDot, tone: 'is-blue' },
    waiting_on_staff: { icon: Clock3, tone: 'is-amber' },
    waiting_on_requester: { icon: UserRound, tone: 'is-purple' },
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
        <nav className="st-pager-pages" aria-label="Case pages">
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

const MenuButton = ({ supportCase, acting, onReply, onResolve, onReopen }) => {
    const anchorRef = useRef(null);
    const [open, setOpen] = useState(false);

    return (
        <>
            <button
                ref={anchorRef}
                type="button"
                className="ro-icon-button ms-row-menu-button"
                aria-haspopup="menu"
                aria-expanded={open}
                aria-label={`Case ${supportCase.reference} actions`}
                onClick={() => setOpen((value) => !value)}
            >
                <MoreHorizontal size={15} />
            </button>
            <RowActionMenu
                supportCase={supportCase}
                anchorRef={anchorRef}
                open={open}
                acting={acting}
                onClose={() => setOpen(false)}
                onReply={onReply}
                onResolve={onResolve}
                onReopen={onReopen}
            />
        </>
    );
};

/** The cases table with selection, row menus and pagination. */
export default function CasesTable({
    cases,
    pagination,
    perPageOptions,
    hasActiveFilters,
    selected,
    acting,
    onSelect,
    onClearFilters,
    onReply,
    onResolve,
    onReopen,
    onResolveSelected,
    onPage,
    onPerPage,
}) {
    if (cases.length === 0) {
        return (
            <section className="ro-card st-empty">
                <span className="st-empty-icon" aria-hidden="true">
                    <MessageCircle size={20} />
                </span>
                {hasActiveFilters ? (
                    <>
                        <h2>No cases match these filters</h2>
                        <p>Widen or clear the filters to see more.</p>
                        <button type="button" className="ro-button" onClick={onClearFilters}>
                            Clear Filters
                        </button>
                    </>
                ) : (
                    <>
                        <h2>No member cases yet</h2>
                        <p>When a member opens a support case from the member portal, it shows up here.</p>
                    </>
                )}
            </section>
        );
    }

    const allSelected = cases.length > 0 && cases.every((item) => selected.includes(item.id));
    const openSelectedCount = cases
        .filter((item) => selected.includes(item.id) && !item.is_closed)
        .length;

    const toggleAll = () => {
        onSelect(allSelected ? [] : cases.map((item) => item.id));
    };

    const toggleOne = (id) => {
        onSelect(selected.includes(id)
            ? selected.filter((value) => value !== id)
            : [...selected, id]);
    };

    return (
        <section className="ro-card st-table-card">
            <header className="ms-table-head">
                <span className="ms-table-count">
                    {pagination.total === 1 ? '1 case found' : `${pagination.total} cases found`}
                </span>
                {selected.length > 0 && (
                    <span className="ms-bulk">
                        <span>{selected.length} selected</span>
                        <button
                            type="button"
                            className="ro-button st-button-sm"
                            disabled={acting || openSelectedCount === 0}
                            title={openSelectedCount === 0 ? 'The selected cases are already resolved.' : undefined}
                            onClick={onResolveSelected}
                        >
                            {acting && <Loader2 size={13} className="animate-spin" />}
                            Mark resolved
                        </button>
                        <button
                            type="button"
                            className="ro-button st-button-sm"
                            onClick={() => onSelect([])}
                        >
                            Clear selection
                        </button>
                    </span>
                )}
            </header>

            <div className="st-table-scroll">
                <table className="st-table ms-table">
                    <thead>
                        <tr>
                            <th scope="col" className="ms-check-cell">
                                <input
                                    type="checkbox"
                                    checked={allSelected}
                                    aria-label="Select all cases on this page"
                                    onChange={toggleAll}
                                />
                            </th>
                            <th scope="col">Case ID</th>
                            <th scope="col">Member</th>
                            <th scope="col">Subject</th>
                            <th scope="col">Category</th>
                            <th scope="col">Priority</th>
                            <th scope="col">Status</th>
                            <th scope="col">Last Reply</th>
                            <th scope="col">Assigned To</th>
                            <th scope="col">Updated</th>
                            <th scope="col">
                                <span className="ro-sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {cases.map((item) => (
                            <tr key={item.id} className={selected.includes(item.id) ? 'is-selected' : undefined}>
                                <td className="ms-check-cell">
                                    <input
                                        type="checkbox"
                                        checked={selected.includes(item.id)}
                                        aria-label={`Select case ${item.reference}`}
                                        onChange={() => toggleOne(item.id)}
                                    />
                                </td>
                                <td className="st-ref">
                                    <a href={item.urls.show}>
                                        {item.unread && <span className="ms-unread-dot" title="Unread activity" />}
                                        {item.reference}
                                    </a>
                                </td>
                                <td>
                                    <span className="st-reply-by">
                                        <span className="st-avatar" aria-hidden="true">{item.member.initials}</span>
                                        <span className="st-reply-meta">
                                            <strong>{item.member.name}</strong>
                                            {item.member.member_number && <span>#{item.member.member_number}</span>}
                                        </span>
                                    </span>
                                </td>
                                <td className="st-subject">
                                    <a href={item.urls.show} className={item.unread ? 'is-unread' : undefined}>
                                        {item.subject}
                                    </a>
                                    {item.preview && <span className="st-preview">{item.preview}</span>}
                                </td>
                                <td>
                                    <span className={`st-pill ${CATEGORY_TONES[item.category.value] ?? 'is-slate'}`}>
                                        {item.category.label}
                                    </span>
                                </td>
                                <td>
                                    <Pill style={PRIORITY_STYLE[item.priority.value]} label={item.priority.label} />
                                </td>
                                <td>
                                    <Pill style={STATUS_STYLE[item.status.value]} label={item.status.label} />
                                </td>
                                <td>
                                    {item.last_reply ? (
                                        <span className="st-reply-meta">
                                            <strong>{item.last_reply.name}</strong>
                                            <span>{item.last_reply.time_ago}</span>
                                        </span>
                                    ) : (
                                        <span className="st-muted">—</span>
                                    )}
                                </td>
                                <td>
                                    {item.assignee ? (
                                        <span className="st-reply-by">
                                            <span className="st-avatar is-staff" aria-hidden="true">{item.assignee.initials}</span>
                                            <span className="st-reply-meta">
                                                <strong>{item.assignee.name}</strong>
                                            </span>
                                        </span>
                                    ) : (
                                        <span className="st-muted">Unassigned</span>
                                    )}
                                </td>
                                <td className="st-updated">
                                    <span title={item.updated.full ?? undefined}>{item.updated.time_ago}</span>
                                </td>
                                <td className="st-actions">
                                    <MenuButton
                                        supportCase={item}
                                        acting={acting}
                                        onReply={onReply}
                                        onResolve={onResolve}
                                        onReopen={onReopen}
                                    />
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <footer className="st-pager">
                <span className="st-pager-summary">
                    {pagination.total === 0
                        ? 'No cases'
                        : `Showing ${pagination.from}–${pagination.to} of ${pagination.total} ${pagination.total === 1 ? 'case' : 'cases'}`}
                </span>
                <Pager pagination={pagination} onPage={onPage} />
                <span className="ms-per-page">
                    <label htmlFor="ms-per-page-select" className="ro-sr-only">Cases per page</label>
                    <span className="ro-select">
                        <select
                            id="ms-per-page-select"
                            value={pagination.per_page}
                            onChange={(event) => onPerPage(Number(event.target.value))}
                        >
                            {perPageOptions.map((option) => (
                                <option key={option} value={option}>{option} / page</option>
                            ))}
                        </select>
                        <span className="ro-select-chevron" aria-hidden="true">
                            <ChevronDown size={14} />
                        </span>
                    </span>
                </span>
            </footer>
        </section>
    );
}
