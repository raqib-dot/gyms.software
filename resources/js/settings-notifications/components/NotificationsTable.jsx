import React from 'react';
import {
    Bell,
    CalendarClock,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    CreditCard,
    Landmark,
    MessageSquare,
    Maximize2,
    Minimize2,
    ReceiptText,
    RefreshCw,
    Search,
    SquarePen,
    UserCheck,
    UserPlus,
    UserX,
} from 'lucide-react';
import { Toggle } from './ui.jsx';

const ROW_ICONS = {
    new_member_registered: { icon: UserPlus, tone: 'green' },
    membership_expiring: { icon: CalendarClock, tone: 'blue' },
    membership_cancelled: { icon: UserX, tone: 'red' },
    payment_received: { icon: CreditCard, tone: 'green' },
    payment_failed: { icon: CreditCard, tone: 'red' },
    gocardless_payment_failed: { icon: Landmark, tone: 'red' },
    stripe_payment_failed: { icon: RefreshCw, tone: 'red' },
    platform_billing_failed: { icon: ReceiptText, tone: 'amber' },
    member_checked_in: { icon: UserCheck, tone: 'teal' },
    feedback_received: { icon: MessageSquare, tone: 'violet' },
};

const CHANNELS = ['email', 'sms', 'web'];

function RowDetails({ entry, roleLabels, canEdit, onToggleEnabled }) {
    const sentTo = entry.send_to === 'all'
        ? 'All staff'
        : entry.roles.map((role) => roleLabels[role] ?? role).join(', ') || 'Nobody';

    const channels = CHANNELS.filter((channel) => entry.channels[channel])
        .map((channel) => (channel === 'web' ? 'Web' : channel === 'sms' ? 'SMS' : 'Email'))
        .join(', ') || 'None';

    const options = [
        entry.options.include_member_details ? 'Member details included' : 'Member details hidden',
        entry.options.include_support_contact ? 'Support contact included' : null,
    ].filter(Boolean).join(' · ');

    return (
        <div className="nf-row-details">
            <dl>
                <div>
                    <dt>Sent to</dt>
                    <dd>{sentTo}</dd>
                </div>
                <div>
                    <dt>Delivery channels</dt>
                    <dd>{channels}</dd>
                </div>
                <div>
                    <dt>Options</dt>
                    <dd>{options}</dd>
                </div>
            </dl>
            <label className="nf-row-enabled">
                <Toggle
                    checked={entry.enabled}
                    disabled={!canEdit}
                    label={`${entry.name} enabled`}
                    onChange={(value) => onToggleEnabled(entry.key, value)}
                />
                <span>{entry.enabled ? 'Active' : 'Inactive'}</span>
            </label>
        </div>
    );
}

export default function NotificationsTable({
    entries,
    totalCount,
    page,
    pageCount,
    pageStart,
    pageEnd,
    search,
    status,
    canEdit,
    selectedKey,
    expandedKeys,
    allExpanded,
    roleLabels,
    onSearch,
    onStatus,
    onPage,
    onToggleChannel,
    onToggleEnabled,
    onSelect,
    onToggleExpanded,
    onToggleExpandAll,
}) {
    return (
        <section className="nf-card nf-table-card">
            <header className="nf-table-head">
                <div>
                    <h2>All Notifications</h2>
                    <p>Manage which notifications are sent to your staff and how.</p>
                </div>
                <div className="nf-table-tools">
                    <label className="nf-search">
                        <Search size={15} aria-hidden="true" />
                        <input
                            type="search"
                            value={search}
                            placeholder="Search notifications..."
                            aria-label="Search notifications"
                            onChange={(event) => onSearch(event.target.value)}
                        />
                    </label>
                    <select
                        className="nf-select nf-status-filter"
                        value={status}
                        aria-label="Filter by status"
                        onChange={(event) => onStatus(event.target.value)}
                    >
                        <option value="all">All Statuses</option>
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                    <button type="button" className="nf-btn" onClick={onToggleExpandAll}>
                        {allExpanded ? <Minimize2 size={14} aria-hidden="true" /> : <Maximize2 size={14} aria-hidden="true" />}
                        {allExpanded ? 'Collapse All' : 'Expand All'}
                    </button>
                </div>
            </header>

            <div className="nf-table-scroll">
                <table className="nf-table">
                    <thead>
                        <tr>
                            <th scope="col">Notification</th>
                            <th scope="col">Description</th>
                            <th scope="col">Email</th>
                            <th scope="col">SMS</th>
                            <th scope="col">Web</th>
                            <th scope="col">Status</th>
                            <th scope="col"><span className="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {entries.length === 0 ? (
                            <tr>
                                <td colSpan={7} className="nf-empty">
                                    No notifications match this search.
                                </td>
                            </tr>
                        ) : entries.map((entry) => {
                            const { icon: Icon, tone } = ROW_ICONS[entry.key] ?? { icon: Bell, tone: 'gray' };
                            const expanded = expandedKeys.has(entry.key);

                            return (
                                <React.Fragment key={entry.key}>
                                    <tr
                                        className={entry.key === selectedKey ? 'is-selected' : undefined}
                                        onClick={() => onSelect(entry.key)}
                                    >
                                        <td>
                                            <span className="nf-row-name">
                                                <span className={`nf-row-icon is-${tone}`}>
                                                    <Icon size={16} aria-hidden="true" />
                                                </span>
                                                {entry.name}
                                            </span>
                                        </td>
                                        <td className="nf-row-description">{entry.description}</td>
                                        {CHANNELS.map((channel) => (
                                            <td key={channel} onClick={(event) => event.stopPropagation()}>
                                                <Toggle
                                                    checked={entry.channels[channel]}
                                                    disabled={!canEdit}
                                                    label={`${entry.name} via ${channel}`}
                                                    onChange={(value) => onToggleChannel(entry.key, channel, value)}
                                                />
                                            </td>
                                        ))}
                                        <td>
                                            <span className={`nf-badge ${entry.enabled ? 'is-active' : 'is-inactive'}`}>
                                                {entry.enabled ? 'Active' : 'Inactive'}
                                            </span>
                                        </td>
                                        <td onClick={(event) => event.stopPropagation()}>
                                            <div className="nf-row-actions">
                                                <button
                                                    type="button"
                                                    className="nf-icon-btn"
                                                    title="Edit notification"
                                                    aria-label={`Edit ${entry.name}`}
                                                    onClick={() => onSelect(entry.key)}
                                                >
                                                    <SquarePen size={15} aria-hidden="true" />
                                                </button>
                                                <button
                                                    type="button"
                                                    className={`nf-icon-btn nf-chevron${expanded ? ' is-open' : ''}`}
                                                    title={expanded ? 'Hide details' : 'Show details'}
                                                    aria-label={`${expanded ? 'Hide' : 'Show'} details for ${entry.name}`}
                                                    aria-expanded={expanded}
                                                    onClick={() => onToggleExpanded(entry.key)}
                                                >
                                                    <ChevronDown size={15} aria-hidden="true" />
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    {expanded ? (
                                        <tr className="nf-details-row">
                                            <td colSpan={7}>
                                                <RowDetails
                                                    entry={entry}
                                                    roleLabels={roleLabels}
                                                    canEdit={canEdit}
                                                    onToggleEnabled={onToggleEnabled}
                                                />
                                            </td>
                                        </tr>
                                    ) : null}
                                </React.Fragment>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            <footer className="nf-table-foot">
                <p>
                    {totalCount === 0
                        ? 'No results'
                        : `Showing ${pageStart} to ${pageEnd} of ${totalCount} results`}
                </p>
                {pageCount > 1 ? (
                    <nav className="nf-pager" aria-label="Notification pages">
                        <button
                            type="button"
                            className="nf-icon-btn"
                            disabled={page <= 1}
                            aria-label="Previous page"
                            onClick={() => onPage(page - 1)}
                        >
                            <ChevronLeft size={15} aria-hidden="true" />
                        </button>
                        {Array.from({ length: pageCount }, (_, index) => index + 1).map((number) => (
                            <button
                                key={number}
                                type="button"
                                className={`nf-page-btn${number === page ? ' is-current' : ''}`}
                                aria-current={number === page ? 'page' : undefined}
                                onClick={() => onPage(number)}
                            >
                                {number}
                            </button>
                        ))}
                        <button
                            type="button"
                            className="nf-icon-btn"
                            disabled={page >= pageCount}
                            aria-label="Next page"
                            onClick={() => onPage(page + 1)}
                        >
                            <ChevronRight size={15} aria-hidden="true" />
                        </button>
                    </nav>
                ) : null}
            </footer>
        </section>
    );
}
