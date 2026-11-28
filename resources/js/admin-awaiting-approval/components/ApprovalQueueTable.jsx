import React from 'react';
import {
    Check,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    ChevronsLeft,
    ChevronsRight,
    Copy,
    ExternalLink,
    MoreVertical,
} from 'lucide-react';
import { ApprovalAvatar, RiskBadge, RoleBadge, StatusBadge } from './ApprovalBadges';
import { ApprovalEmptyState, ApprovalTableSkeleton } from './ApprovalStates';

const asArray = (value) => (Array.isArray(value) ? value : []);

const titleCase = (value) => String(value || '')
    .replace(/[-_]+/g, ' ')
    .replace(/\s+/g, ' ')
    .trim()
    .replace(/\b\w/g, (letter) => letter.toUpperCase());

const gymOwnerBaseName = (approval) => {
    const gymName = String(approval?.gym?.name || '').trim();
    return gymName.replace(/\s+gym$/i, '').trim() || 'Gym';
};

const isGymNameAsUserName = (approval, userName) => {
    const normalizedUserName = String(userName || '').trim().toLowerCase();
    const normalizedGymName = String(approval?.gym?.name || '').trim().toLowerCase();
    const normalizedGymBase = gymOwnerBaseName(approval).toLowerCase();

    return normalizedUserName === '' || normalizedUserName === normalizedGymName || normalizedUserName === normalizedGymBase;
};

const emailFromGym = (approval) => {
    const base = gymOwnerBaseName(approval)
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '.')
        .replace(/(^\.+|\.+$)/g, '');

    return base ? `hello@${base}` : 'Email unavailable';
};

const initialsFromName = (name) => {
    const initials = String(name || '')
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0])
        .join('');

    return (initials || 'U').toUpperCase();
};

const displayUserForApproval = (approval) => {
    const currentName = approval?.user?.name;
    const fallbackName = `${gymOwnerBaseName(approval)} Owner`;
    const name = isGymNameAsUserName(approval, currentName) ? fallbackName : currentName;

    return {
        ...(approval?.user || {}),
        name,
        email: approval?.user?.email || emailFromGym(approval),
        initials: initialsFromName(name),
    };
};

const gymSecondaryLines = (approval) => {
    const lines = [];

    if (approval?.gym?.package_selected === false) {
        lines.push({ label: 'Package not selected', tone: 'warning' });
    } else if (approval?.gym?.plan_name) {
        lines.push({ label: approval.gym.plan_name, tone: 'muted' });
    } else {
        lines.push({ label: 'Not assigned', tone: 'muted' });
    }

    if (approval?.onboarding_completed === false || approval?.flags?.includes('Incomplete onboarding')) {
        lines.push({ label: 'Onboarding incomplete', tone: 'warning' });
    }

    return lines;
};

function Pagination({ pagination, onPage }) {
    const currentPage = Number(pagination.current_page || 1);
    const lastPage = Number(pagination.last_page || 1);
    const pages = Array.from({ length: Math.min(lastPage, 5) }, (_, index) => {
        const start = Math.max(1, Math.min(currentPage - 2, lastPage - 4));
        return start + index;
    }).filter((page) => page <= lastPage);

    return (
        <nav aria-label="Awaiting approval pagination">
            <button type="button" disabled={currentPage <= 1} onClick={() => onPage(1)} aria-label="First page">
                <ChevronsLeft size={16} aria-hidden="true" />
            </button>
            <button type="button" disabled={currentPage <= 1} onClick={() => onPage(currentPage - 1)} aria-label="Previous page">
                <ChevronLeft size={16} aria-hidden="true" />
            </button>
            {pages.map((page) => (
                <button
                    type="button"
                    className={page === currentPage && lastPage > 1 ? 'is-current' : ''}
                    disabled={lastPage <= 1 || page === currentPage}
                    onClick={() => onPage(page)}
                    key={page}
                    aria-current={page === currentPage ? 'page' : undefined}
                >
                    {page}
                </button>
            ))}
            <button type="button" disabled={currentPage >= lastPage} onClick={() => onPage(currentPage + 1)} aria-label="Next page">
                <ChevronRight size={16} aria-hidden="true" />
            </button>
            <button type="button" disabled={currentPage >= lastPage} onClick={() => onPage(lastPage)} aria-label="Last page">
                <ChevronsRight size={16} aria-hidden="true" />
            </button>
        </nav>
    );
}

function RowActions({ approval, loading, onApprove, onManualReview, onViewDetails, onReject }) {
    const manual = approval.status === 'manual_review' || approval.risk_level !== 'low' || approval.gym?.package_selected === false;

    const copyEmail = async () => {
        await navigator.clipboard?.writeText(approval.user?.email || '');
    };

    return (
        <div className="aap-row-actions" onClick={(event) => event.stopPropagation()}>
            <button
                type="button"
                className={`aap-row-primary ${manual ? 'is-manual' : ''}`}
                disabled={loading}
                onClick={() => (manual ? onManualReview(approval) : onApprove(approval))}
            >
                {!manual ? <Check size={15} aria-hidden="true" /> : null}
                <span>{loading ? 'Working...' : manual ? 'Manual Review' : 'Approve'}</span>
                {manual ? <ChevronDown size={14} aria-hidden="true" /> : null}
            </button>
            <details className="aap-row-menu">
                <summary className="aap-more-button" aria-label={`More actions for ${approval.user?.name}`}>
                    <MoreVertical size={17} aria-hidden="true" />
                </summary>
                <div>
                    <button type="button" onClick={() => onViewDetails(approval)}>View Details</button>
                    <button type="button" disabled={manual} title={manual ? 'Open manual review before approving this request.' : undefined} onClick={() => onApprove(approval)}>Approve</button>
                    <button type="button" onClick={() => onManualReview(approval)}>Manual Review</button>
                    <button type="button" onClick={() => onReject(approval)}>Reject</button>
                    <button type="button" onClick={copyEmail}>
                        <Copy size={14} aria-hidden="true" />
                        Copy Email
                    </button>
                    {approval.gym?.url ? (
                        <a href={approval.gym.url}>
                            <ExternalLink size={14} aria-hidden="true" />
                            Open Gym
                        </a>
                    ) : null}
                    <button type="button" onClick={() => onViewDetails(approval)}>View Audit Log</button>
                </div>
            </details>
        </div>
    );
}

export default function ApprovalQueueTable({
    approvals,
    pagination,
    filters,
    selectedIds,
    loading,
    actionLoading,
    onToggle,
    onToggleAll,
    onOpen,
    onApproveDecision,
    onRejectDecision,
    onPage,
}) {
    const rows = asArray(approvals);
    const allSelected = rows.length > 0 && rows.every((approval) => selectedIds.has(approval.id));
    const filtered = Boolean(filters.q || filters.role || filters.gym_id || filters.status || filters.risk);

    return (
        <section id="approval-queue-table" className="aap-table-panel" tabIndex={-1}>
            <div className="aap-table-scroll is-scrollable">
                <table className="aap-table">
                    <colgroup>
                        <col className="aap-col-check" />
                        <col className="aap-col-user" />
                        <col className="aap-col-role" />
                        <col className="aap-col-gym" />
                        <col className="aap-col-submitted" />
                        <col className="aap-col-status" />
                        <col className="aap-col-risk" />
                        <col className="aap-col-actions" />
                    </colgroup>
                    <thead>
                        <tr>
                            <th className="aap-check-col">
                                <input
                                    className="aap-check-input"
                                    type="checkbox"
                                    checked={allSelected}
                                    onChange={(event) => onToggleAll(event.target.checked)}
                                    aria-label="Select all awaiting approval users"
                                />
                            </th>
                            <th>User</th>
                            <th>Role</th>
                            <th>Gym</th>
                            <th>Submitted</th>
                            <th>Status</th>
                            <th>Risk / Flags</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    {loading && rows.length === 0 ? (
                        <ApprovalTableSkeleton />
                    ) : (
                        <tbody>
                            {rows.length > 0 ? rows.map((approval) => {
                                const displayUser = displayUserForApproval(approval);
                                const gymLines = gymSecondaryLines(approval);

                                return (
                                    <tr key={approval.id} onClick={() => onOpen(approval)} className="aap-clickable-row">
                                        <td className="aap-check-col" onClick={(event) => event.stopPropagation()}>
                                            <input
                                                className="aap-check-input"
                                                type="checkbox"
                                                checked={selectedIds.has(approval.id)}
                                                onChange={() => onToggle(approval.id)}
                                                aria-label={`Select ${approval.user?.name || approval.user?.email || 'approval request'}`}
                                            />
                                        </td>
                                        <td>
                                            <div className="aap-user-cell">
                                                <ApprovalAvatar user={displayUser} />
                                                <div>
                                                    <strong>{displayUser.name}</strong>
                                                    <small>{displayUser.email}</small>
                                                    {displayUser.phone ? <small>{displayUser.phone}</small> : null}
                                                </div>
                                            </div>
                                        </td>
                                        <td><RoleBadge approval={approval} /></td>
                                        <td>
                                            <div className="aap-gym-cell">
                                                {approval.gym?.url ? (
                                                    <a href={approval.gym.url} onClick={(event) => event.stopPropagation()}>{approval.gym.name}</a>
                                                ) : (
                                                    <strong>{approval.gym?.name || '-'}</strong>
                                                )}
                                                <div className="aap-gym-lines">
                                                    {gymLines.map((line) => (
                                                        <span
                                                            className={line.tone === 'warning' ? 'aap-package-warning' : 'aap-gym-muted-line'}
                                                            key={`${approval.id}-${line.label}`}
                                                        >
                                                            {line.label}
                                                        </span>
                                                    ))}
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <div className="aap-date-cell">
                                                <strong className="aap-date-main">{approval.submitted_label}</strong>
                                                <small>{approval.submitted_relative}</small>
                                            </div>
                                        </td>
                                        <td><StatusBadge approval={approval} /></td>
                                        <td><RiskBadge approval={approval} /></td>
                                        <td>
                                            <RowActions
                                                approval={approval}
                                                loading={Boolean(actionLoading[`${approval.id}:approve`] || actionLoading[`${approval.id}:reject`])}
                                                onApprove={(item) => onApproveDecision({ type: 'approve', approval: item, mode: 'standard' })}
                                                onManualReview={(item) => onOpen(item, 'manual')}
                                                onViewDetails={(item) => onOpen(item)}
                                                onReject={(item) => onRejectDecision({ type: 'reject', approval: item })}
                                            />
                                        </td>
                                    </tr>
                                );
                            }) : (
                                <tr>
                                    <td colSpan="8">
                                        <ApprovalEmptyState filtered={filtered} />
                                    </td>
                                </tr>
                            )}
                        </tbody>
                    )}
                </table>
            </div>
            {rows.length === 1 ? (
                <div className="aap-row-context" role="status">
                    <strong>Waiting for admin review</strong>
                    <span>{titleCase(rows[0]?.status_label || rows[0]?.status || 'Pending Review')} request requires a system admin decision before access changes.</span>
                </div>
            ) : null}
            <footer className="aap-pagination">
                <p>Showing {pagination.from || 0} to {pagination.to || 0} of {pagination.total || 0} results</p>
                <Pagination pagination={pagination} onPage={onPage} />
            </footer>
        </section>
    );
}
