import React from 'react';
import { Clock } from 'lucide-react';
import PaginationControls from './PaginationControls';
import UserActionsMenu from './UserActionsMenu';
import { UserAvatar, UserRoleBadge, UserStatusBadge } from './UserBadges';
import { EmptyUsersState, UsersTableSkeleton } from './UsersStates';

const hasFilters = (filters = {}) => Boolean(filters.search || filters.role || filters.gym_id || filters.status);
const filteredEmptyTitle = 'No users match your filters';

export default function UsersTable({
    users,
    filters,
    pagination,
    rowsPerPage,
    selectedIds,
    loading = false,
    onToggle,
    onToggleAll,
    onEdit,
    onConfirm,
    onCreate,
    onClearFilters,
    onPage,
    onPerPage,
}) {
    const rows = Array.isArray(users) ? users : [];
    const allSelected = rows.length > 0 && rows.every((user) => selectedIds.has(user.id));
    const someSelected = rows.some((user) => selectedIds.has(user.id));

    return (
        <section className="aus-panel aus-table-panel" aria-busy={loading ? 'true' : 'false'} data-filtered-empty-title={filteredEmptyTitle}>
            <div className="aus-table-scroll">
                <table className="aus-table">
                    <colgroup>
                        <col className="aus-col-check" />
                        <col className="aus-col-user" />
                        <col className="aus-col-role" />
                        <col className="aus-col-gym" />
                        <col className="aus-col-status" />
                        <col className="aus-col-active" />
                        <col className="aus-col-joined" />
                        <col className="aus-col-actions" />
                    </colgroup>
                    <thead>
                        <tr>
                            <th>
                                <input
                                    type="checkbox"
                                    className="aus-checkbox"
                                    checked={allSelected}
                                    ref={(input) => {
                                        if (input) {
                                            input.indeterminate = !allSelected && someSelected;
                                        }
                                    }}
                                    aria-label="Select all visible users"
                                    onChange={(event) => onToggleAll(event.target.checked)}
                                />
                            </th>
                            <th>User</th>
                            <th>Role</th>
                            <th>Gym</th>
                            <th>Status</th>
                            <th>Last Active</th>
                            <th>Joined</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {loading && rows.length === 0 ? <UsersTableSkeleton /> : null}
                        {!loading && rows.length === 0 ? (
                            <tr>
                                <td colSpan="8">
                                    <EmptyUsersState
                                        filtered={hasFilters(filters)}
                                        onClearFilters={onClearFilters}
                                        onCreate={onCreate}
                                    />
                                </td>
                            </tr>
                        ) : null}
                        {rows.map((user) => (
                            <tr className={user.status === 'soft_deleted' ? 'is-deleted' : ''} key={user.id}>
                                <td>
                                    <input
                                        type="checkbox"
                                        className="aus-checkbox"
                                        checked={selectedIds.has(user.id)}
                                        aria-label={`Select ${user.name || user.email}`}
                                        onChange={() => onToggle(user.id)}
                                    />
                                </td>
                                <td>
                                    <div className="aus-user-cell">
                                        <UserAvatar user={user} />
                                        <div>
                                            <strong>{user.name || user.email || 'Unnamed User'}</strong>
                                            <small>{user.email}</small>
                                        </div>
                                    </div>
                                </td>
                                <td><UserRoleBadge role={user.role} label={user.role_label} /></td>
                                <td>
                                    {user.gym?.url ? (
                                        <a className="aus-gym-link" href={user.gym.url}>{user.gym.name}</a>
                                    ) : (
                                        <span className="aus-empty-value">-</span>
                                    )}
                                </td>
                                <td><UserStatusBadge status={user.status} label={user.status_label} /></td>
                                <td>
                                    <span className={`aus-active is-${user.last_active_at ? 'active' : 'idle'}`}>
                                        <span />
                                        {user.last_active_label || 'Never'}
                                    </span>
                                </td>
                                <td>
                                    <span className="aus-date">{user.created_label || '-'}</span>
                                    {user.deleted_at ? <small className="aus-deleted-date">Deleted user</small> : null}
                                </td>
                                <td>
                                    <UserActionsMenu
                                        user={user}
                                        onEdit={() => onEdit(user)}
                                        onConfirm={onConfirm}
                                    />
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {rows.length === 1 ? (
                <div className="aus-table-context">
                    <Clock size={14} aria-hidden="true" />
                    <span>Single result loaded from the current database filters.</span>
                </div>
            ) : null}

            <PaginationControls
                pagination={pagination}
                rowsPerPage={rowsPerPage}
                onPage={onPage}
                onPerPage={onPerPage}
            />
        </section>
    );
}
