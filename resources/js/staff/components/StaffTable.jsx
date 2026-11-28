import React, { useRef, useState } from 'react';
import { MoreHorizontal, Search, UsersRound, X } from 'lucide-react';

import { Avatar, EmptyBlock, Popover, RolePill, StatusPill, TwoFactorBadge } from './StaffBits';
import { SORTS } from '../hooks/useDirectory';

function Toolbar({ directory, onInvite }) {
    const { filters, setFilter, clearFilters, activeFilters, roleOptions, statusOptions } = directory;

    return (
        <div className="stf-toolbar">
            <label className="stf-search">
                <Search size={15} aria-hidden="true" />
                <input
                    type="search"
                    value={filters.search}
                    placeholder="Search name, email or phone"
                    aria-label="Search staff"
                    onChange={(event) => setFilter('search', event.target.value)}
                />
            </label>

            <select
                className="stf-select"
                value={filters.role}
                aria-label="Filter by role"
                onChange={(event) => setFilter('role', event.target.value)}
            >
                <option value="">All roles</option>
                {roleOptions.map((option) => (
                    <option key={option.value} value={option.value}>{option.label}</option>
                ))}
            </select>

            <select
                className="stf-select"
                value={filters.status}
                aria-label="Filter by status"
                onChange={(event) => setFilter('status', event.target.value)}
            >
                <option value="">All statuses</option>
                {statusOptions.map((option) => (
                    <option key={option.value} value={option.value}>{option.label}</option>
                ))}
            </select>

            <select
                className="stf-select"
                value={filters.sort}
                aria-label="Sort staff"
                onChange={(event) => setFilter('sort', event.target.value)}
            >
                {SORTS.map((option) => (
                    <option key={option.value} value={option.value}>Sort: {option.label}</option>
                ))}
            </select>

            {activeFilters > 0 && (
                <button type="button" className="stf-button stf-button-quiet" onClick={clearFilters}>
                    <X size={14} aria-hidden="true" />
                    Clear
                </button>
            )}

            <button type="button" className="stf-button stf-button-primary stf-toolbar-end" onClick={onInvite}>
                Invite staff
            </button>
        </div>
    );
}

function RowMenu({ person, onOpen, onChangeRole, onRemove }) {
    const anchorRef = useRef(null);
    const [open, setOpen] = useState(false);
    const close = () => setOpen(false);

    return (
        <>
            <button
                ref={anchorRef}
                type="button"
                className="stf-icon-button"
                aria-label={`Actions for ${person.name}`}
                aria-expanded={open}
                onClick={() => setOpen((current) => !current)}
            >
                <MoreHorizontal size={16} aria-hidden="true" />
            </button>
            <Popover open={open} anchorRef={anchorRef} onClose={close} align="end" label={`Actions for ${person.name}`}>
                <button type="button" role="menuitem" onClick={() => { close(); onOpen(person); }}>
                    Open details
                </button>
                {person.can_manage && (
                    <button type="button" role="menuitem" onClick={() => { close(); onChangeRole(person); }}>
                        Change role
                    </button>
                )}
                {person.can_manage && (
                    <button type="button" role="menuitem" data-danger="true" onClick={() => { close(); onRemove(person); }}>
                        Remove from gym
                    </button>
                )}
            </Popover>
        </>
    );
}

function TodayCell({ person, classesEnabled }) {
    if (!classesEnabled) {
        return <span className="stf-quiet">—</span>;
    }

    const { count, sessions } = person.today;

    if (count === 0) {
        return <span className="stf-quiet">No classes</span>;
    }

    return (
        <div className="stf-stack">
            <span className="stf-strong">{sessions[0].time_label}</span>
            <span className="stf-quiet">
                {count === 1 ? sessions[0].name : `${count} classes`}
            </span>
        </div>
    );
}

export default function StaffTable({ directory, classesEnabled, selectedId, onOpen, onChangeRole, onRemove, onInvite }) {
    const { rows, activeFilters, clearFilters } = directory;

    return (
        <section className="stf-panel">
            <Toolbar directory={directory} onInvite={onInvite} />

            {rows.length === 0
                ? (
                    <EmptyBlock
                        icon={UsersRound}
                        title={activeFilters > 0 ? 'No staff match these filters' : 'No staff yet'}
                        body={activeFilters > 0
                            ? 'Widen the search or clear a filter.'
                            : 'Invite the people who work here and they appear in this list once they accept.'}
                    >
                        {activeFilters > 0
                            ? <button type="button" className="stf-button stf-button-secondary" onClick={clearFilters}>Clear filters</button>
                            : <button type="button" className="stf-button stf-button-primary" onClick={onInvite}>Invite staff</button>}
                    </EmptyBlock>
                )
                : (
                    <div className="stf-table-scroll">
                        <table className="stf-table">
                            <thead>
                                <tr>
                                    <th scope="col">Staff member</th>
                                    <th scope="col">Role</th>
                                    <th scope="col">Today</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Access</th>
                                    <th scope="col">Security</th>
                                    <th scope="col">Last active</th>
                                    <th scope="col" className="stf-col-actions">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((person) => (
                                    <tr
                                        key={person.id}
                                        data-selected={selectedId === person.id ? 'true' : 'false'}
                                        onClick={() => onOpen(person)}
                                    >
                                        <td>
                                            <div className="stf-person">
                                                <Avatar person={person} />
                                                <div className="stf-stack">
                                                    <span className="stf-strong">
                                                        {person.name}
                                                        {person.is_self && <span className="stf-tag">You</span>}
                                                    </span>
                                                    <span className="stf-quiet">{person.email}</span>
                                                </div>
                                            </div>
                                        </td>
                                        <td><RolePill role={person.role} /></td>
                                        <td><TodayCell person={person} classesEnabled={classesEnabled} /></td>
                                        <td><StatusPill status={person.status} /></td>
                                        <td className="stf-quiet">{person.access.label}</td>
                                        <td><TwoFactorBadge security={person.security} /></td>
                                        <td className="stf-quiet">{person.last_active.label}</td>
                                        <td className="stf-col-actions" onClick={(event) => event.stopPropagation()}>
                                            <RowMenu
                                                person={person}
                                                onOpen={onOpen}
                                                onChangeRole={onChangeRole}
                                                onRemove={onRemove}
                                            />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
        </section>
    );
}
