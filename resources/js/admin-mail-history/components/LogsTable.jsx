import React, { useEffect, useRef, useState } from 'react';
import {
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    Bell,
    ChevronLeft,
    ChevronRight,
    Eye,
    FileCode2,
    Forward,
    Mail,
    MailX,
    MoreVertical,
} from 'lucide-react';
import { copyText, formatDateParts, formatNumber } from '../lib/format';

const COLUMNS = [
    { key: 'when', label: 'When' },
    { key: 'type', label: 'Type' },
    { key: 'status', label: 'Status' },
    { key: 'source', label: 'Source' },
    { key: 'gym', label: 'Gym' },
    { key: 'recipient', label: 'Recipient' },
    { key: 'subject', label: 'Subject' },
    { key: 'sender', label: 'Sender' },
    { key: 'destination', label: 'Destination', sortable: false },
];

const TYPE_TONES = {
    otp: 'is-amber',
    transactional: 'is-blue',
    marketing: 'is-violet',
    notification: 'is-slate',
};

const STATUS_TONES = {
    sent: 'is-green',
    delivered: 'is-green',
    opened: 'is-green',
    failed: 'is-rose',
    bounced: 'is-rose',
    pending: 'is-amber',
};

const SOURCE_ICONS = {
    mailable: <Mail size={13} aria-hidden="true" />,
    notification: <Bell size={13} aria-hidden="true" />,
    relay: <Forward size={13} aria-hidden="true" />,
    raw: <FileCode2 size={13} aria-hidden="true" />,
};

const RowMenu = ({ row, onResend }) => {
    const [open, setOpen] = useState(false);
    const ref = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const close = (event) => {
            if (!ref.current?.contains(event.target)) {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', close);
        return () => document.removeEventListener('mousedown', close);
    }, [open]);

    const copy = async (value) => {
        await copyText(value);
        setOpen(false);
    };

    return (
        <div ref={ref} style={{ position: 'relative' }}>
            <button
                type="button"
                className="amh-icon-btn"
                aria-label="More actions"
                aria-expanded={open}
                onClick={() => setOpen((value) => !value)}
            >
                <MoreVertical size={14} aria-hidden="true" />
            </button>
            {open ? (
                <div className="amh-row-menu" role="menu">
                    <a href={row.showUrl} role="menuitem">View details</a>
                    {row.resendUrl ? (
                        <button
                            type="button"
                            role="menuitem"
                            onClick={() => {
                                setOpen(false);
                                onResend(row);
                            }}
                        >
                            Resend email
                        </button>
                    ) : null}
                    <button type="button" role="menuitem" onClick={() => copy(row.recipientEmail)}>
                        Copy recipient
                    </button>
                    {row.messageId ? (
                        <button type="button" role="menuitem" onClick={() => copy(row.messageId)}>
                            Copy message ID
                        </button>
                    ) : null}
                    {row.errorMessage ? (
                        <button type="button" role="menuitem" onClick={() => copy(row.errorMessage)}>
                            Copy error message
                        </button>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
};

export default function LogsTable({ logs, pagination, sort, onSort, onPage, onResend }) {
    const pageNumbers = () => {
        const last = pagination.lastPage;
        const current = pagination.page;
        const pages = new Set([1, 2, 3, last, current - 1, current, current + 1]);
        return [...pages]
            .filter((page) => page >= 1 && page <= last)
            .sort((a, b) => a - b);
    };

    const sortIndicator = (key) => {
        if (sort.key !== key) {
            return <ArrowUpDown size={12} aria-hidden="true" />;
        }
        return sort.dir === 'asc'
            ? <ArrowUp size={12} aria-hidden="true" />
            : <ArrowDown size={12} aria-hidden="true" />;
    };

    let previousPage = 0;

    return (
        <section className="amh-card">
            <div className="amh-table-wrap">
                <table className="amh-table">
                    <thead>
                        <tr>
                            {COLUMNS.map((column) => (
                                <th key={column.key}>
                                    {column.sortable === false ? column.label : (
                                        <button
                                            type="button"
                                            className={`amh-th-sort${sort.key === column.key ? ' is-active' : ''}`}
                                            onClick={() => onSort(column.key)}
                                        >
                                            {column.label}
                                            {sortIndicator(column.key)}
                                        </button>
                                    )}
                                </th>
                            ))}
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {logs.length === 0 ? (
                            <tr>
                                <td colSpan={10} className="amh-table-empty">
                                    <MailX size={22} aria-hidden="true" style={{ display: 'block', margin: '0 auto 8px' }} />
                                    No email history entries match the selected filters.
                                </td>
                            </tr>
                        ) : logs.map((row) => {
                            const when = formatDateParts(row.when);
                            const typeTone = TYPE_TONES[row.emailType] ?? 'is-slate';
                            const statusTone = STATUS_TONES[row.status] ?? 'is-slate';

                            return (
                                <tr key={row.id}>
                                    <td>
                                        <span className="amh-table-strong">{when?.date ?? '—'}</span>
                                        <p className="amh-table-sub">{when?.time ?? ''}</p>
                                    </td>
                                    <td>
                                        <span className={`amh-pill ${typeTone}`}>{row.emailTypeLabel}</span>
                                    </td>
                                    <td>
                                        <span className={`amh-status ${statusTone}`}>
                                            <span className="amh-status-dot" aria-hidden="true" />
                                            {row.statusLabel}
                                        </span>
                                        {row.errorMessage ? (
                                            <p className="amh-error-note" title={row.errorMessage}>
                                                {row.errorMessage.length > 60 ? `${row.errorMessage.slice(0, 60)}…` : row.errorMessage}
                                            </p>
                                        ) : null}
                                    </td>
                                    <td>
                                        <span className="amh-source">
                                            <span className="amh-source-icon">
                                                {SOURCE_ICONS[row.sourceType] ?? SOURCE_ICONS.raw}
                                            </span>
                                            <span className="amh-table-strong">{row.sourceTypeLabel}</span>
                                        </span>
                                        {row.sourceClass ? <p className="amh-table-sub amh-mono">{row.sourceClass}</p> : null}
                                    </td>
                                    <td>
                                        {row.gymName
                                            ? (
                                                <>
                                                    <span className="amh-table-strong">{row.gymName}</span>
                                                    {row.gymSlug ? <p className="amh-table-sub">{row.gymSlug}</p> : null}
                                                </>
                                            )
                                            : <span className="amh-muted">—</span>}
                                    </td>
                                    <td>
                                        <span className="amh-table-strong">{row.recipientName || row.recipientEmail || '—'}</span>
                                        {row.recipientName && row.recipientEmail
                                            ? <p className="amh-table-sub">{row.recipientEmail}</p>
                                            : null}
                                    </td>
                                    <td>
                                        <div className="amh-subject">
                                            <span className="amh-table-strong">{row.subject || '—'}</span>
                                        </div>
                                    </td>
                                    <td>
                                        <span className="amh-table-strong">{row.senderEmail || row.senderName || '—'}</span>
                                        {row.senderName && row.senderEmail
                                            ? <p className="amh-table-sub">{row.senderName}</p>
                                            : null}
                                    </td>
                                    <td>
                                        {row.recipientEmail
                                            ? (
                                                <span className="amh-dest">
                                                    <span className="amh-dest-icon"><Mail size={13} aria-hidden="true" /></span>
                                                    <span>{row.recipientEmail}</span>
                                                </span>
                                            )
                                            : <span className="amh-muted">—</span>}
                                        <p className="amh-table-sub">{row.recipientType}</p>
                                    </td>
                                    <td>
                                        <div className="amh-row-actions">
                                            <a className="amh-icon-btn" href={row.showUrl} aria-label="View details" title="View details">
                                                <Eye size={14} aria-hidden="true" />
                                            </a>
                                            <RowMenu row={row} onResend={onResend} />
                                        </div>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            <div className="amh-table-foot">
                <p className="amh-subtle">
                    {pagination.total === 0
                        ? 'Showing 0 results'
                        : `Showing ${formatNumber(pagination.from)} to ${formatNumber(pagination.to)} of ${formatNumber(pagination.total)} results`}
                </p>
                <div className="amh-pager">
                    <button
                        type="button"
                        className="amh-pager-btn"
                        aria-label="Previous page"
                        disabled={pagination.page <= 1}
                        onClick={() => onPage(pagination.page - 1)}
                    >
                        <ChevronLeft size={14} aria-hidden="true" />
                    </button>
                    {pageNumbers().map((page) => {
                        const gap = page - previousPage > 1;
                        previousPage = page;

                        return (
                            <React.Fragment key={page}>
                                {gap ? <span className="amh-pager-ellipsis">…</span> : null}
                                <button
                                    type="button"
                                    className={`amh-pager-btn${page === pagination.page ? ' is-active' : ''}`}
                                    aria-current={page === pagination.page ? 'page' : undefined}
                                    onClick={() => onPage(page)}
                                >
                                    {page}
                                </button>
                            </React.Fragment>
                        );
                    })}
                    <button
                        type="button"
                        className="amh-pager-btn"
                        aria-label="Next page"
                        disabled={pagination.page >= pagination.lastPage}
                        onClick={() => onPage(pagination.page + 1)}
                    >
                        <ChevronRight size={14} aria-hidden="true" />
                    </button>
                </div>
            </div>
        </section>
    );
}
